'use strict';

/** macOS installer endpoint guard: default-off, immutable, secret-safe, and HTTPS-only. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const EP = 'portal/public/mac-install.php';
const HELPER = 'portal/lib/mac_installer.php';
const PROTECTED_AGENT_PATH = '/Library/Application Support/8WestIT/AgentRuntime/milepost-agent';

test('mac_agent kill-switch exists in config.sample and defaults OFF', () => {
  const cfg = read('portal/config/config.sample.php');
  const m = cfg.match(/'mac_agent'\s*=>\s*\[([\s\S]{0,500}?)\]/);
  assert.ok(m, "config.sample.php must declare a 'mac_agent' block");
  assert.match(m[1], /'enabled'\s*=>\s*false/, 'mac_agent.enabled must default to false');
  assert.match(m[1], /'sha256_arm64'\s*=>\s*''/);
  assert.match(m[1], /'sha256_amd64'\s*=>\s*''/);
});

test('mac-install.php is gated before token or database work and fails closed', () => {
  const src = read(EP);
  const gate = src.indexOf("cfg('mac_agent')");
  assert.ok(gate !== -1, 'endpoint must read the mac_agent switch');
  for (const later of ['tenant_resolve_by', 'id_verify_share_token', 'id_verify_install_ticket']) {
    const pos = src.indexOf(later);
    assert.ok(pos === -1 || pos > gate, `${later} must come after the kill-switch gate`);
  }
  assert.match(src, /empty\(\$macCfg\['enabled'\]\)/);
  assert.match(src, /id_app_secret_ok\(/);
});

test('raw key never travels in a URL and the install ticket comes only from Authorization', () => {
  const endpoint = read(EP);
  const installer = read(HELPER);
  assert.ok(!/[?&]k=/.test(endpoint), 'no legacy raw-key query URLs');
  assert.ok(endpoint.includes('id_extract_install_ticket($_SERVER)'));
  assert.ok(!/\$_GET\s*\[\s*['"](?:ticket|auth|token)['"]\s*\]/.test(endpoint),
    'ticket must not be read from query params');
  assert.ok(installer.includes('mac-install.php?key=1'));
  assert.match(endpoint, /\$script = mp_mac_installer_script\(/,
    'endpoint must consume the pure CI-renderable helper');
  assert.ok(!installer.includes('key_value'), 'rendered script must not embed the enrollment key');
  assert.match(installer,
    /ticket_curl\(\)[\s\S]*\/usr\/bin\/curl --proto '=https' --proto-redir '=https' --config -[\s\S]*header = "Authorization: Milepost-Install \$\{TICKET\}/,
    'ticket header must reach curl through stdin configuration');
  const curlLines = installer.split('\n').filter((line) => line.includes('curl'));
  assert.ok(curlLines.every((line) => !line.includes('-H') && !line.includes('--header') && !line.includes('$AUTH')),
    'ticket must never be expanded into curl argv');
});

test('audit never records the key or ticket', () => {
  const src = read(EP);
  const audits = [...src.matchAll(/audit\([^;]*\);/gs)].map((m) => m[0]);
  assert.ok(audits.length >= 1);
  for (const call of audits) {
    assert.ok(!/key_value|\$key\b|\$ticket\b/.test(call), `unsafe audit call: ${call}`);
  }
});

test('served 0.5 installer is root-gated, integrity-pinned, isolated, and recovery-ready', () => {
  const endpoint = read(EP);
  const installer = read(HELPER);
  assert.match(endpoint, /id_portal_url_is_cmd_safe\(\$baseUrl\)/);
  assert.match(installer, /BASE='__MP_BASE_URL__'/,
    'validated base URL must be a POSIX single-quoted literal');
  for (const invariant of ['id -u', 'umask 077', 'chmod 600', 'launchctl bootstrap system']) {
    assert.ok(installer.includes(invariant), `installer must retain ${invariant}`);
  }
  assert.match(installer, /BIN_DEST="\$\{RUNTIME_DIR\}\/milepost-agent"/);
  assert.match(installer, /install -d -o root -g wheel -m 0755[\s\S]*"\$RUNTIME_DIR"/,
    'root daemon must live below a root-owned non-writable runtime directory');
  assert.ok(installer.includes('<string>/Library/Application Support/8WestIT/AgentRuntime/milepost-agent</string>'),
    'LaunchDaemon must execute the protected runtime path');
  assert.ok(installer.includes('EXPECTED_VERSION="0.6.0"')
    && installer.includes('milepost-agent (macOS) ${EXPECTED_VERSION}'));
  assert.match(installer, /0\.6\.0 — native operations, managed Remote In, and Westy Companion/);
  assert.match(installer, /\/Users\/_milepostjobs UserShell \/usr\/bin\/false/,
    'the installer must create the native command identity as a non-login account');
  assert.match(installer, /milepost\.macos_operations_policy\.v1[^\n]*"service_labels":\[\],"allow_reboot":true/,
    'fresh privileged policy must stay finite and exclude arbitrary service control');
  assert.match(installer, /milepost-agent-watchdog[\s\S]*com\.8westit\.agent-update-watchdog/,
    'the independent update recovery watchdog must be installed with the agent');
});

test('hosted and tracked LaunchDaemons execute the same protected root-owned agent path', () => {
  const hosted = read(HELPER);
  const tracked = read('agent-mac/com.8westit.agent.plist');
  const hostedPlist = hosted.match(/cat > "\$TMP\/new-plist" <<'PLIST'\n([\s\S]*?)\nPLIST/);
  assert.ok(hostedPlist, 'hosted installer must stage one exact agent LaunchDaemon heredoc');
  const canonicalPlist = (xml) => xml
    .replace(/<!--[\s\S]*?-->/g, '')
    .trim()
    .replace(/>\s+</g, '><');
  assert.equal(canonicalPlist(hostedPlist[1]), canonicalPlist(tracked),
    'hosted and tracked LaunchDaemon XML must remain semantically identical');

  const trackedArgs = tracked.match(/<key>ProgramArguments<\/key>\s*<array>\s*<string>([^<]+)<\/string>/);
  assert.ok(trackedArgs, 'tracked LaunchDaemon must declare its first ProgramArgument');
  assert.equal(trackedArgs[1], PROTECTED_AGENT_PATH);

  const hostedPaths = [...hosted.matchAll(/<string>(\/Library\/Application Support\/8WestIT\/AgentRuntime\/milepost-agent)<\/string>/g)]
    .map((m) => m[1]);
  assert.deepEqual(hostedPaths, [PROTECTED_AGENT_PATH],
    'hosted installer must embed exactly the same protected ProgramArgument once');
  assert.doesNotMatch(tracked, /\/usr\/local\/bin\/milepost-agent/,
    'the root LaunchDaemon must never execute from a Homebrew-writable parent');

  const cleanupTargets = [
    [HELPER, 'LEGACY_BIN', true],
    ['agent-mac/install.sh', 'LEGACY_BIN_DEST', true],
    ['agent-mac/uninstall.sh', 'LEGACY_BIN_DEST', false],
  ];
  for (const [rel, variable, installer] of cleanupTargets) {
    const source = read(rel);
    assert.ok(source.includes(PROTECTED_AGENT_PATH) || source.includes('AgentRuntime'),
      `${rel} must use the protected runtime directory`);
    const legacyUses = source.match(/\/usr\/local\/bin\/milepost-agent/g) || [];
    assert.equal(legacyUses.length, 1, `${rel} must declare the legacy path exactly once`);
    const cleanup = `rm -f "$${variable}"`;
    assert.ok(source.includes(cleanup), `${rel} must remove only the exact legacy path variable`);
    const variableUses = source.split('\n').filter((line) => line.includes(`$${variable}`));
    assert.deepEqual(variableUses.map((line) => line.trim()), [cleanup],
      `${rel} must never execute or otherwise reuse the legacy path variable`);
    if (installer) {
      assert.ok(source.indexOf('launchctl bootstrap system') < source.indexOf(cleanup),
        `${rel} must remove the legacy binary only after the protected daemon bootstraps`);
    }
  }
});

test('binary bytes are operator-pinned and verified before execution', () => {
  const endpoint = read(EP);
  const installer = read(HELPER);
  assert.match(endpoint, /mp_mac_binary_sha256\(\$macCfg, 'arm64'\)/);
  assert.match(endpoint, /hash_update_stream\(\$hash, \$handle\)/,
    'server must hash the same open handle it streams');
  assert.match(endpoint, /hash_equals\(\(string\)\$expected, \$actual\)/);

  const download = installer.indexOf('ticket_curl -fsSL');
  const verify = installer.indexOf('/usr/bin/shasum -a 256');
  const chmod = installer.indexOf('chmod 0755');
  const execute = installer.indexOf('milepost-agent" -version');
  assert.ok(download >= 0 && verify > download && chmod > verify && execute > chmod,
    'download must be digest-verified before chmod, version execution, or install');
});

test('fresh enrollment precedes bootstrap while upgrades preserve config, UUID, and bearer state', () => {
  const hosted = read(HELPER);
  assert.match(hosted, /if \[ "\$HAD_CONFIG" != 1 \]; then[\s\S]*config\.json[\s\S]*chmod 600/,
    'hosted upgrades must not rewrite the identity-bearing config');
  assert.match(hosted, /STATE_SHA=''[\s\S]*state\.json[\s\S]*if \[ -z "\$STATE_SHA" \]; then[\s\S]*"\$BIN_DEST" -once[\s\S]*else[\s\S]*CURRENT_STATE_SHA[\s\S]*Existing agent identity changed during upgrade; refusing[\s\S]*\/bin\/launchctl bootstrap system "\$PLIST_DEST"/,
    'hosted fresh installs enroll once while upgrades verify the preserved UUID/bearer state');
  assert.ok(!hosted.includes('"$BIN_DEST" -once || true'));
  assert.match(hosted, /Enrollment is pending; the daemon is running and will retry/);

  const manual = read('agent-mac/install.sh');
  assert.match(manual, /if \[ ! -f "\$SUPPORT_DIR\/config\.json" \]; then[\s\S]*chmod 600/,
    'manual upgrades must not rewrite the identity-bearing config');
  assert.match(manual, /STATE_SHA=""[\s\S]*state\.json[\s\S]*if \[ -z "\$STATE_SHA" \] && ! "\$BIN_DEST" -once; then[\s\S]*INITIAL_VERIFICATION_OK=0[\s\S]*if \[ -n "\$STATE_SHA" \][\s\S]*Existing agent identity changed during upgrade[\s\S]*launchctl bootstrap system "\$PLIST_DEST"/,
    'manual fresh installs expose incomplete enrollment while upgrades verify preserved UUID/bearer state');
});

test('manual installer accepts the enrollment key only through stdin or a protected file', () => {
  const installer = read('agent-mac/install.sh');
  const readme = read('agent-mac/README.md');
  assert.doesNotMatch(installer, /(^|[\s"'])--key(?=[\s"')]|$)/m,
    'the reusable enrollment key must never be accepted as an argv value');
  assert.match(installer, /--key-stdin/);
  assert.match(installer, /--key-file/);
  assert.match(installer, /IFS= read -r -s -n 65 KEY/,
    'interactive stdin entry must suppress terminal echo and bound input');
  assert.match(installer, /\[ -L "\$KEY_FILE" \][\s\S]*\[ ! -f "\$KEY_FILE" \]/,
    'key files must reject links and non-regular files');
  assert.match(installer, /KEY_UID[\s\S]*"600"[\s\S]*KEY_SIZE[\s\S]*64\|65/,
    'key files must be root-owned, mode 0600, and bounded');
  assert.match(readme, /--key-stdin/);
  assert.match(readme, /--key-file \/absolute\/path/);
  assert.doesNotMatch(readme, /--key [A-Fa-f0-9]/,
    'README must not teach operators to put the enrollment key in shell history');
});

test('deploy.php one-liner is switch-gated, share-token based, and HTTPS-only', () => {
  const source = read('portal/public/deploy.php');
  assert.ok(source.includes("cfg('mac_agent')"));
  assert.match(source, /\$macEnabled[\s\S]{0,300}id_portal_url_is_cmd_safe\(\$baseUrl\)/,
    'unsafe base URLs must suppress the copy-paste root command entirely');
  const mac = source.slice(source.indexOf('$macOneLiner'));
  assert.ok(mac.includes('id_make_share_token'));
  assert.ok(!/mac-install\.php\?k=|key_value/.test(mac.slice(0, 500)));
  assert.match(mac, /--proto \\'=https\\' --proto-redir \\'=https\\'/,
    'root-run installer fetch and redirects must remain HTTPS-only');
});

test('binary streaming is architecture-whitelisted and path-contained', () => {
  const src = read(EP);
  assert.ok(src.includes("!== 'arm64' && $arch !== 'amd64'"));
  assert.ok(src.includes('realpath('));
  assert.ok(src.includes('installers/mac'));
});

test('the hosted installer commits only after one agent process keeps running', () => {
  const hosted = read(HELPER);
  const bootstrap = hosted.indexOf('/bin/launchctl bootstrap system "$PLIST_DEST"');
  const check = hosted.indexOf('if ! agent_stays_running; then');
  const committed = hosted.indexOf('SUCCESS=1\n# The agent is committed.');
  assert.ok(bootstrap > 0 && check > bootstrap && committed > check,
    'a crash-looping agent must fail into the rollback before the install is committed');
  assert.match(hosted, /if ! agent_stays_running; then\n[^\n]*\n\s*\/usr\/bin\/tail -n 1 "\$\{LOG_DIR\}\/agent\.log"[^\n]*\n\s*exit 1\n/,
    'the failure shows the agent\'s last log line, then exits into the rollback trap');
  const fn = hosted.match(/agent_stays_running\(\) \{\n[\s\S]*?\n\}\n/);
  assert.ok(fn, 'the stay-running check must be one function');

  // Run the real function against a stand-in launchctl that replays recorded `print` answers.
  const os = require('node:os');
  const { spawnSync } = require('node:child_process');
  const running = (pid) => `system/com.8westit.agent = {\n\tactive count = 1\n\ttype = LaunchDaemon\n\tstate = running\n\n`
    + `\tprogram = ${PROTECTED_AGENT_PATH}\n\tpid = ${pid}\n\tendpoints = {\n\t\tstate = active\n\t}\n}\n`;
  const scheduled = 'system/com.8westit.agent = {\n\ttype = LaunchDaemon\n\tstate = spawn scheduled\n\n\tlast exit code = 1\n}\n';
  const stays = (samples, failAt = -1) => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-stays-running-'));
    try {
      samples.forEach((sample, i) => fs.writeFileSync(path.join(dir, `sample-${i}`), sample));
      fs.writeFileSync(path.join(dir, 'count'), '0');
      const stub = path.join(dir, 'launchctl');
      fs.writeFileSync(stub, '#!/bin/bash\nd="$(dirname "$0")"; n="$(cat "$d/count")"; echo $((n + 1)) > "$d/count"\n'
        + `[ "$n" != ${failAt} ] || exit 113\n`
        + `if [ -f "$d/sample-$n" ]; then cat "$d/sample-$n"; else cat "$d/sample-${samples.length - 1}"; fi\n`, { mode: 0o755 });
      const script = 'set -euo pipefail\nLABEL=com.8westit.agent\n'
        + fn[0].split('/bin/launchctl').join(stub).split('/bin/sleep 3').join(':') + 'agent_stays_running\n';
      return spawnSync('bash', ['-c', script], { encoding: 'utf8' }).status === 0;
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  };
  assert.equal(stays([running(7835)]), true, 'one steady process passes');
  assert.equal(stays([running(7835), running(7835), scheduled]), false, 'a crash that leaves "spawn scheduled" fails');
  assert.equal(stays([running(7835), running(7835), running(8120)]), false, 'a restart with a new pid fails');
  assert.equal(stays([running(7835)], 4), false, 'an unreadable launchd answer fails');
  assert.equal(stays([scheduled]), false, 'an agent that never runs fails');
});
