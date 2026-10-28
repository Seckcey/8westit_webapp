'use strict';

/**
 * Westy Companion for Mac 0.1 guard: chat + remote support setup only, bundled with the agent behind an
 * operator pin, and installed by one identical, verified routine in the hosted and manual installers.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const COMPANION = path.join(REPO_ROOT, 'agent-mac', 'companion');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const swiftFiles = (dir) => fs.readdirSync(path.join(COMPANION, 'Sources', dir))
  .filter((f) => f.endsWith('.swift')).map((f) => read(`agent-mac/companion/Sources/${dir}/${f}`)).join('\n');
const installRoutine = (source) => {
  const begin = source.indexOf('#WESTY-COMPANION-INSTALL-BEGIN');
  const end = source.indexOf('#WESTY-COMPANION-INSTALL-END');
  assert.ok(begin >= 0 && end > begin, 'the companion install routine must be delimited');
  return source.slice(begin, end);
};
const canonicalPlist = (xml) => xml.replace(/<!--[\s\S]*?-->/g, '').trim().replace(/>\s+</g, '><');

test('hosted and manual installers run one identical, verify-first companion routine', () => {
  const hosted = read('portal/lib/mac_installer.php');
  const manual = read('agent-mac/companion/install-companion.sh');
  const routine = installRoutine(hosted);
  assert.equal(installRoutine(manual), routine, 'install-companion.sh must carry the hosted routine verbatim');
  const order = ['shasum -a 256 "$zip"', 'ditto -x -k "$zip"', 'CFBundleIdentifier raw "$staged', 'codesign --verify --strict --deep "$staged"',
    'spctl --assess --type execute "$staged"', '/usr/bin/ditto "$staged" "$app"'].map((needle) => routine.indexOf(needle));
  assert.ok(order.every((at, i) => at >= 0 && (i === 0 || at > order[i - 1])),
    'digest, unpack, identity, signature and Gatekeeper checks must all precede the copy into Applications');
  assert.match(routine, /codesign --verify --strict --deep "\$staged" \|\| \{[^}]*return 1; \}/,
    'an invalid code signature still refuses the companion');
  const gatekeeper = routine.split('\n').find((line) => line.includes('spctl --assess'));
  assert.doesNotMatch(gatekeeper, /return 1/, 'a companion that is not notarized installs on its release pin');
  assert.match(routine, /"\$version" != "0\.1\.0"/);
  assert.match(routine, /Another item already uses the Westy Companion name; it was left untouched/,
    'an unrelated app with the same name is never replaced');
  assert.match(routine, /chmod -R u\+rwX,go\+rX,go-w "\$app"/, 'the installed app is readable by every user and writable only by root');
  const heredoc = routine.match(/<<'PLIST'\n([\s\S]*?)\nPLIST/);
  assert.ok(heredoc, 'the routine must stage one exact LaunchAgent heredoc');
  assert.equal(canonicalPlist(heredoc[1]), canonicalPlist(read('agent-mac/companion/com.8westit.westy-companion.plist')),
    'hosted and tracked LaunchAgent XML must remain semantically identical');
  assert.match(heredoc[1], /<key>LimitLoadToSessionType<\/key>\s*<string>Aqua<\/string>/, 'the companion runs only in GUI login sessions');
  assert.doesNotMatch(heredoc[1], /KeepAlive/, 'a person can quit the companion; it returns at the next login');
});

test('the hosted installer bundles the companion only when pinned, after the agent is committed', () => {
  const hosted = read('portal/lib/mac_installer.php');
  const endpoint = read('portal/public/mac-install.php');
  assert.match(hosted, /EXPECTED_COMPANION_SHA="__MP_COMPANION_SHA__"/);
  assert.match(hosted, /\$companionSha !== '' && preg_match\('\/\^\[a-f0-9\]\{64\}\$\/D', \$companionSha\) !== 1/);
  const committed = hosted.indexOf('SUCCESS=1\n# The agent is committed.');
  const companion = hosted.indexOf('if [ -n "$EXPECTED_COMPANION_SHA" ]; then');
  assert.ok(committed > 0 && companion > committed, 'the optional companion can never roll back or block the agent');
  assert.match(hosted, /ticket_curl -fsSL "\$\{BASE\}\/mac-install\.php\?companion=1"/);
  assert.match(endpoint, /\$pinCompanion = mp_mac_companion_sha256\(\$macCfg\);/);
  const ticketMode = endpoint.indexOf('if ($wantBin || $wantKey || $wantCompanion) {');
  const ticketCheck = endpoint.indexOf('id_verify_install_ticket', ticketMode);
  const companionMode = endpoint.indexOf('if ($wantCompanion) {');
  assert.ok(ticketMode > 0 && ticketCheck > ticketMode && companionMode > ticketCheck, 'the companion download is ticket-authenticated');
  assert.match(endpoint, /\(string\)\$_GET\['companion'\] !== '1' \|\| \$pinCompanion === null\) \{ mac_fail\(404\); \}/,
    'an unpinned companion does not exist');
  assert.match(endpoint, /APP_ROOT \. '\/installers\/mac\/westy-companion\.zip'/);
  assert.match(endpoint, /hash_equals\(\(string\)\$pinCompanion, \$actual\)/, 'the endpoint hashes the same handle it streams');
  const config = read('portal/config/config.sample.php');
  assert.match(config, /'companion_sha256' => '',/, 'the companion is not bundled by default');
});

test('the companion starts now only when the agent\'s Westy socket exists, otherwise at the next login', () => {
  const hosted = read('portal/lib/mac_installer.php');
  const routine = installRoutine(hosted);
  const socket = routine.indexOf('[ -S /var/run/com.8westit.agent/westy.sock ]');
  const start = routine.indexOf('/bin/launchctl bootstrap "gui/${console_uid}" "$plist"');
  assert.ok(socket > 0 && start > socket, 'the companion is started for the console user only once the broker socket exists');
  assert.match(routine, /if \/bin\/launchctl bootstrap "gui\/\$\{console_uid\}" "\$plist" >\/dev\/null 2>&1; then COMPANION_STARTED=1; fi/,
    'only a successful start counts as started');
  assert.match(hosted, /if \[ "\$COMPANION_STARTED" = 1 \]; then\n\s*COMPANION_NOTE="==> Westy Companion is in the menu bar[^"\n]*"\n\s*else\n\s*COMPANION_NOTE="==> Westy Companion is installed and starts at the next login\."/,
    'the hosted installer says the menu bar only when the companion actually started');
  assert.match(read('agent-mac/companion/install-companion.sh'), /if \[ "\$COMPANION_STARTED" = 1 \]; then\n[^\n]*menu bar[^\n]*\n\s*else\n[^\n]*starts at the next login/,
    'the manual installer reports the same two outcomes');
});

test('the uninstaller removes only this product\'s companion, login item and socket directory', () => {
  const uninstall = read('agent-mac/uninstall.sh');
  assert.match(uninstall, /COMPANION_APP="\/Applications\/Westy Companion\.app"/);
  assert.match(uninstall, /CFBundleIdentifier raw "\$COMPANION_APP\/Contents\/Info\.plist"[^\n]*= "\$COMPANION_LABEL" \]; then\n\s*rm -rf "\$COMPANION_APP"/);
  assert.match(uninstall, /rm -f "\$COMPANION_PLIST"/);
  assert.match(uninstall, /WESTY_SOCKET_DIR="\/var\/run\/com\.8westit\.agent"[\s\S]*rm -rf "\$WESTY_SOCKET_DIR"/);
});

test('the app identity is a menu-bar accessory with no permission usage strings', () => {
  const info = read('agent-mac/companion/Resources/Info.plist');
  assert.match(info, /<key>CFBundleIdentifier<\/key>\s*<string>com\.8westit\.westy-companion<\/string>/);
  assert.match(info, /<key>CFBundleShortVersionString<\/key>\s*<string>0\.1\.1<\/string>/);
  assert.match(read('agent-mac/companion/build-app.sh'), /"\$version" == 0\.1\.1 /, 'the build accepts only this app version');
  const releaseBuild = read('tools/mac-release/build-companion.sh');
  assert.match(releaseBuild, /version="\$\(plutil -extract CFBundleShortVersionString raw "\$APP\/Contents\/Info\.plist"\)"/);
  assert.match(releaseBuild, /"companionVersion": "\$version",/, 'the release manifest names the version actually built');
  assert.match(info, /<key>LSUIElement<\/key>\s*<true\/>/);
  assert.match(info, /<key>LSMinimumSystemVersion<\/key>\s*<string>12\.0<\/string>/);
  assert.doesNotMatch(info, /UsageDescription/, 'the companion requests no camera, microphone, screen or automation access');
  const contract = swiftFiles('WestyCompanionCore');
  assert.match(contract, /companionVersion = "0\.1\.0"/);
  assert.match(read('agent-mac/westy_broker.go'), /westyCompanionVersion\s*=\s*"0\.1\.0"/);
  assert.match(read('portal/lib/desktop_sessions.php'), /MP_DESKTOP_MAC_COMPANION_VERSIONS = \['0\.1\.0','0\.2\.0'\]/,
    'the portal pairs the chat-only 0.1.0 and the control-capable 0.2.0 contract versions');
});

test('the companion is chat-only: no native bridge, capture, input, shell or credential path', () => {
  const app = swiftFiles('WestyCompanion');
  const core = swiftFiles('WestyCompanionCore');
  const all = app + '\n' + core;
  for (const [pattern, why] of [
    [/WKScriptMessageHandler|addUserScript|userContentController|evaluateJavaScript|WKURLSchemeHandler/, 'a page-to-native bridge'],
    [/CGEvent|AXUIElement|CGWindowListCreateImage|SCStream|SCShareableContent|CGDisplayStream/, 'screen capture or input control'],
    [/\bProcess\(|NSTask|posix_spawn|\/bin\/(?:ba|z)?sh|system\(/, 'command execution'],
    [/Keychain|SecItem|kSecClass|rustdesk_pass|auth_token|state\.json/i, 'a credential store or the agent token'],
  ]) {
    assert.doesNotMatch(all, pattern, `the companion must not contain ${why}`);
  }
  // The only bearer value it ever sends is the per-pairing native capability.
  assert.deepEqual(all.match(/"Bearer " \+ [a-z.]+/gi), ['"Bearer " + pairing.capability']);
  // Presence is the only portal operation it sends; the broker serves only pair and remote_status.
  assert.match(core, /"operation\\":\\"connection\\"/);
  assert.equal((all.match(/"operation/g) || []).length, 1);
  assert.match(core, /case pair\n\s*case remoteStatus = "remote_status"/);
  // The chat window stays on the Safeharbor origin and refuses downloads, permissions and new windows.
  assert.match(app, /decisionHandler\(navigationResponse\.canShowMIMEType \? \.allow : \.cancel\)/);
  assert.match(app, /decisionHandler\(\.deny\)/);
  assert.match(app, /createWebViewWith[\s\S]*?return nil/);
  assert.match(core, /return mainFrame && sameOrigin \? \.allow : \.deny/);
  assert.match(core, /guard userClicked, WestyContract\.strictHTTPS\(url\.absoluteString\) != nil else \{ return \.deny \}/);
  // The agent socket is trusted only when root owns it, and only root may answer.
  assert.match(app, /BrokerTrust\.trustsDirectory\(directory\)/);
  assert.match(app, /BrokerTrust\.trustsSocket\(socketFacts\)/);
  assert.match(app, /getsockopt\(fd, 0, 0x001,/);
  assert.match(app, /BrokerTrust\.trustsListener\(credVersion: credential\[0\], credUID: credential\[1\]\)/);
  // The capability never follows a redirect.
  assert.match(app, /willPerformHTTPRedirection[\s\S]*?completionHandler\(nil\)/);
});

test('the companion core passes its unit tests when a Swift toolchain is present', (t) => {
  try {
    execFileSync('swift', ['--version'], { stdio: 'ignore' });
  } catch {
    t.skip('swift is not installed here; the macOS native CI job builds and tests the companion');
    return;
  }
  const scratch = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'westy-companion-'));
  try {
    const out = execFileSync('swift', ['test', '--scratch-path', scratch], { cwd: COMPANION, encoding: 'utf8', stdio: 'pipe' });
    assert.match(out, /with 0 failures/);
  } catch (e) {
    assert.fail(`swift test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  } finally {
    fs.rmSync(scratch, { recursive: true, force: true });
  }
});
