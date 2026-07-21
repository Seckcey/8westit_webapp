'use strict';

/**
 * macOS INSTALLER ENDPOINT GUARD — Phase 7, Slice 7.1b (hosted one-liner).
 *
 * Pins the security posture of portal/public/mac-install.php and its Add-Computers wiring:
 *   1. the endpoint is behind the DEFAULT-OFF `mac_agent.enabled` kill-switch and fails closed;
 *   2. token discipline mirrors Phase 1D: the shareable URL carries only a signed share token; the raw
 *      enrollment key travels ONLY over the ticket-authenticated sub-request (Authorization header),
 *      never in a URL, and the ticket is extracted ONLY via id_extract_install_ticket();
 *   3. app_secret hygiene: the endpoint refuses to run on a weak/sample app_secret;
 *   4. the audit line never records the key or the ticket;
 *   5. deploy.php's Mac one-liner is share-token based (no ?k= / raw key), gated on the same switch;
 *   6. the served install script writes a 0600 root-only config and never embeds the key server-side.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');

const EP = 'portal/public/mac-install.php';

test('mac_agent kill-switch exists in config.sample and defaults OFF', () => {
  const cfg = read('portal/config/config.sample.php');
  const m = cfg.match(/'mac_agent'\s*=>\s*\[([\s\S]{0,400}?)\]/);
  assert.ok(m, "config.sample.php must declare a 'mac_agent' block");
  assert.match(m[1], /'enabled'\s*=>\s*false/, 'mac_agent.enabled must default to false');
});

test('mac-install.php is gated on the switch and fails closed', () => {
  const src = read(EP);
  const gate = src.indexOf("cfg('mac_agent')");
  assert.ok(gate !== -1, 'endpoint must read the mac_agent switch');
  // The switch check must appear before any DB access or token verification.
  for (const later of ['db()->prepare', 'id_verify_share_token', 'id_verify_install_ticket']) {
    const pos = src.indexOf(later);
    assert.ok(pos === -1 || pos > gate, `${later} must come after the kill-switch gate`);
  }
  assert.match(src, /empty\(\$macCfg\['enabled'\]\)/, 'must fail closed when enabled is falsy');
  assert.match(src, /id_app_secret_ok\(/, 'must refuse a weak/sample app_secret');
});

test('the raw key never travels in a URL; ticket comes only from the Authorization header', () => {
  const src = read(EP);
  // Share-token mode must not read/emit the raw key into the generated script or any URL.
  assert.ok(!/[?&]k=/.test(src), 'no legacy ?k=<key> URLs anywhere in the mac endpoint');
  assert.ok(src.includes('id_extract_install_ticket($_SERVER)'),
    'ticket must be extracted only via id_extract_install_ticket (Authorization header)');
  assert.ok(!/\$_GET\[.(ticket|auth|token).\]/.test(src), 'ticket must not be accepted from query params');
  // The emitted bash script fetches the key over the ticket-authed sub-request, not an embedded literal.
  assert.ok(src.includes('mac-install.php?key=1'), 'script must fetch the key via the ticketed key mode');
  assert.ok(!src.includes('$dep[\'key_value\']" '), 'raw key must not be interpolated into the script');
  const scriptVar = src.slice(src.indexOf('$script ='));
  assert.ok(!scriptVar.includes('key_value'), 'the served script must not embed the enrollment key server-side');
});

test('audit never records the key or the ticket', () => {
  const src = read(EP);
  const audits = [...src.matchAll(/audit\([^;]*\);/gs)].map((m) => m[0]);
  assert.ok(audits.length >= 1, 'endpoint must audit downloads');
  for (const a of audits) {
    assert.ok(!/key_value|\$key\b|\$ticket\b/.test(a), `audit call must not include key/ticket: ${a}`);
  }
});

test('the served install script is root-gated and writes a 0600 config', () => {
  const src = read(EP);
  assert.ok(src.includes('id -u'), 'script must require root');
  assert.ok(src.includes('umask 077'), 'script must umask 077 before writing config');
  assert.ok(src.includes('chmod 600'), 'config.json must be chmod 600');
  assert.ok(src.includes('launchctl bootstrap system'), 'script must load the LaunchDaemon');
});

test('enroll (-once) runs BEFORE the daemon starts — no double-enroll race', () => {
  // Starting the daemon before -once races two fresh identities into two enrollments (a duplicate
  // dashboard row per Mac — observed in the 2026-07-21 dogfood). Both installers must persist the
  // identity via -once first; the daemon then reuses it (ensureEnrolled short-circuits on a token).
  for (const rel of [EP, 'agent-mac/install.sh']) {
    const s = read(rel);
    const once = s.indexOf('-once');
    const boot = s.indexOf('launchctl bootstrap system');
    assert.ok(once !== -1 && boot !== -1, `${rel}: must contain both -once and bootstrap`);
    assert.ok(once < boot, `${rel}: -once (enroll) must come before launchctl bootstrap (daemon start)`);
  }
});

test('deploy.php Mac one-liner is switch-gated and share-token based', () => {
  const dp = read('portal/public/deploy.php');
  assert.ok(dp.includes("cfg('mac_agent')"), 'deploy.php must gate the Mac UI on the switch');
  const mac = dp.slice(dp.indexOf('$macOneLiner'));
  assert.ok(mac.includes('id_make_share_token'), 'the one-liner must carry a signed share token');
  assert.ok(!/mac-install\.php\?k=|key_value/.test(mac.slice(0, 400)),
    'the one-liner must never carry the raw key');
});

test('binary streaming is arch-whitelisted and path-contained', () => {
  const src = read(EP);
  assert.ok(src.includes("!== 'arm64' && $arch !== 'amd64'"), 'arch must be whitelisted to two literals');
  assert.ok(src.includes('realpath('), 'binary path must be realpath-contained');
  assert.ok(src.includes("installers/mac"), 'binaries live in installers/mac (outside the DocumentRoot)');
});
