'use strict';

/** Linux native-agent portal contract guard. Behavioral details live in the paired PHP suites. */
const test = require('node:test');
const assert = require('node:assert');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const CAP = read('portal/lib/capabilities.php');
const INVENTORY = read('portal/lib/inventory.php');
const INVENTORY_API = read('portal/public/api/inventory.php');
const HEARTBEAT = read('portal/public/api/heartbeat.php');
const AGENT = read('portal/public/agent.php');
const REMOTE = read('portal/public/remote.php');
const LINUX_INSTALLER = read('portal/lib/linux_installer.php');
const LINUX_ENDPOINT = read('portal/public/linux-install.php');
const DEPLOY = read('portal/public/deploy.php');
const CONFIG = read('portal/config/config.sample.php');
const IGNORE = read('.gitignore');
const README = read('portal/installers/README.txt');
const CI = read('.github/workflows/ci.yml');
const DB_TEST = read('portal/tests/linux_inventory_db_test.php');
const LINUX_EXECUTABLES = Object.freeze([
  'agent-linux/packaging/postinst',
  'agent-linux/packaging/postrm',
  'agent-linux/packaging/preinst',
  'agent-linux/packaging/prerm',
  'agent-linux/scripts/build.sh',
  'agent-linux/scripts/install.sh',
  'agent-linux/scripts/package-deb.sh',
  'agent-linux/scripts/uninstall.sh',
]);

test('Linux 0.2.0 keeps health, native jobs, command, telemetry, privilege, and update as separate capabilities', () => {
  assert.match(CAP, /'linux_host_health'\s*=>\s*\[[\s\S]*?'platforms'\s*=>\s*\['linux'\][\s\S]*?'min_version'\s*=>\s*'0\.1\.0'/);
  const jobs = CAP.slice(CAP.indexOf('function mp_job_requirements'), CAP.indexOf('function mp_agent_job_decision'));
  assert.match(jobs, /'linux_operation'\s*=>\s*\['platforms'\s*=>\s*\['linux'\],\s*'capability'\s*=>\s*'native_jobs_linux',\s*'min_agent_version'\s*=>\s*'0\.2\.0'/);
  assert.doesNotMatch(jobs, /linux_host_health/, 'read-only health must not authorize execution');
  for (const capability of ['native_jobs_linux', 'native_command_linux', 'native_telemetry_linux', 'native_privileged_linux', 'native_update_linux']) {
    assert.match(CAP, new RegExp(`'${capability}'\\s*=>\\s*\\[[\\s\\S]*?'platforms'\\s*=>\\s*\\['linux'\\][\\s\\S]*?'min_version'\\s*=>\\s*'0\\.2\\.0'`));
  }
});

test('inventory is bounded, allowlisted, platform-honest, and stored behind tenant+agent+token locks', () => {
  for (const marker of [
    'MP_INVENTORY_MAX_ENCODED_BYTES', 'MP_INVENTORY_MAX_SOFTWARE', 'MP_INVENTORY_MAX_FAILED_UNITS',
    "milepost.linux_health.v1", 'memory_total_bytes', 'memory_available_bytes',
    'logged_in_session_count', 'mp_inventory_bounded_int', 'mp_inventory_bounded_float',
  ]) assert.ok(INVENTORY.includes(marker), `missing inventory contract marker: ${marker}`);
  assert.match(INVENTORY, /if \(\$platform !== 'linux' \|\| !\$linuxHealthAdvertised\)[\s\S]*?not authorized/);
  assert.match(INVENTORY_API, /mp_agent_platform\(\$agent\)[\s\S]*?mp_agent_supports_capability\(\$agent, 'linux_host_health'\)/);

  const store = INVENTORY.slice(INVENTORY.indexOf('function mp_inventory_store'));
  assert.doesNotMatch(store, /SELECT\s+(?:\*|a\.\*)\s+FROM agents/i,
    'inventory authorization must not pull RustDesk or other unrelated secret-bearing columns');
  assert.match(store, /SELECT id, os_name, capabilities_json, agent_version FROM agents/,
    'locked reauthorization reads only the minimum current policy projection');
  const active = store.indexOf('mp_active_tenant_write');
  const agent = store.indexOf('FROM agents');
  const owner = store.indexOf('tenant_id = ? AND is_archived = 0 AND auth_token_hash = ?');
  const lockedRead = store.indexOf('$currentAgent = $owner->fetch(PDO::FETCH_ASSOC)');
  const healthDecision = store.indexOf("mp_agent_supports_capability($currentAgent, 'linux_host_health')");
  const write = store.indexOf('INSERT INTO inventory');
  assert.ok(active >= 0 && agent > active && owner > agent && lockedRead > owner
    && healthDecision > lockedRead && write > healthDecision,
  'write order must be active tenant -> current owned/unarchived token -> locked health reauthorization -> upsert');
  assert.match(INVENTORY_API, /MP_INVENTORY_MAX_ENCODED_BYTES \+ 1/);
  assert.match(INVENTORY_API, /catch \(TenantLifecycleInvalid \$e\)[\s\S]*?agent_tenant_deny/);
});

test('heartbeat reports only claimable pending jobs and Linux stays out of Remote In', () => {
  const heartbeatWrite = HEARTBEAT.slice(HEARTBEAT.indexOf('$heartbeatTenantId'), HEARTBEAT.indexOf('// Count only work'));
  const tokenLock = heartbeatWrite.indexOf('is_archived = 0 AND auth_token_hash = ? FOR UPDATE');
  const tokenBind = heartbeatWrite.indexOf("(string)$agent['auth_token_hash']", tokenLock);
  const agentUpdate = heartbeatWrite.indexOf('UPDATE agents SET', tokenBind);
  assert.ok(tokenLock >= 0 && tokenBind > tokenLock && agentUpdate > tokenBind,
    'heartbeat must lock and revalidate the authenticated token snapshot before any agent write');
  const allowed = HEARTBEAT.indexOf('mp_agent_allowed_job_types($pendingAgent)');
  const count = HEARTBEAT.indexOf('job_type IN (', allowed);
  assert.ok(allowed >= 0 && count > allowed, 'pending count must derive from the exact allowed job types');
  assert.match(AGENT, /\$restrictedActions = \['update_agent', 'archive'\];/,
    'metadata and archive remain the only universally restricted-platform actions');
  assert.match(AGENT, /if \(\$agentPlatform === 'linux'\) \$restrictedActions\[\] = 'reset_token';/,
    'Linux alone adds its durable containment token revocation action');
  assert.match(AGENT, /if \(\$agentPlatform === 'windows' \|\| \$agentPlatform === 'linux'\):/,
    'the reset control stays hidden from Mac and unknown platforms');
  assert.match(AGENT, /Token revoked\. This Linux agent will stop[\s\S]*?requires explicit local re-enrollment/,
    'Linux token reset copy must disclose its fail-closed recovery contract');
  assert.match(REMOTE, /if \(!in_array\(\$remotePlatform, \['windows', 'macos'\], true\)\)[\s\S]*?http_response_code\(404\)/,
    'direct Linux Remote In access must fail before credential/session work');
  assert.match(AGENT, /\$hasRemoteSurface = \$isWindows \|\| \$agentPlatform === 'macos';/);
});

test('Linux delivery is default-off, architecture pinned, and keeps credentials out of URLs/argv/audit', () => {
  assert.match(CONFIG, /'linux_agent'\s*=>\s*\[[\s\S]*?'enabled'\s*=>\s*false[\s\S]*?'sha256_amd64'\s*=>\s*''[\s\S]*?'sha256_arm64'\s*=>\s*''/);
  assert.match(LINUX_INSTALLER, /function mp_linux_delivery_enabled[\s\S]*?\(\$config\['enabled'\] \?\? null\) === true/,
    'the kill-switch must accept literal true only');
  assert.match(LINUX_ENDPOINT, /if \(!mp_linux_delivery_enabled\(\$linuxCfg\)\) linux_install_fail/);
  assert.match(DEPLOY, /\$linuxEnabled = mp_linux_delivery_enabled\(\$linuxRaw\)/);
  assert.doesNotMatch(LINUX_ENDPOINT + DEPLOY, /(?:empty|!empty)\(\$linux(?:Cfg|Raw)\['enabled'\]\)/);
  assert.match(LINUX_ENDPOINT, /\$wantPackage && \$wantKey/);
  assert.match(LINUX_ENDPOINT, /id_extract_install_ticket\(\$_SERVER\)/);
  assert.doesNotMatch(LINUX_ENDPOINT, /\$_GET\[['"](?:ticket|auth)['"]\]/);
  assert.match(LINUX_ENDPOINT, /hash_update_stream\(\$hash, \$handle\)[\s\S]*?rewind\(\$handle\)[\s\S]*?fpassthru\(\$handle\)/,
    'the opened package inode must be the one hashed and streamed');
  assert.match(LINUX_ENDPOINT, /audit\(null, null, 'linux_agent_download', 'client='/);
  assert.doesNotMatch(LINUX_ENDPOINT, /audit\([^\n]*(?:\$ticket|\$key|key_value)/);

  assert.match(LINUX_INSTALLER, /curl --proto '=https' --config -/);
  assert.doesNotMatch(LINUX_INSTALLER, /\/usr\/bin\/printf/);
  assert.doesNotMatch(LINUX_INSTALLER, /\/usr\/bin\/[A-Za-z0-9._-]+[^\n]*"\$KEY"/);
  assert.match(LINUX_INSTALLER, /\/usr\/bin\/mv -T -- "\$CONFIG_TMP" "\$CONFIG_PATH"/);
  assert.match(LINUX_INSTALLER, /root:milepost-agent:640/);
  assert.match(LINUX_INSTALLER, /\/var\/lib\/milepost-agent-updater/);
  assert.match(LINUX_INSTALLER, /installed\.deb/);
  assert.match(LINUX_INSTALLER, /milepost\.linux_rollback\.v1[\s\S]*?installed\.json/,
    'the cached package must have root-owned hash and source-commit trust metadata');
  assert.match(LINUX_INSTALLER, /UPDATE_PUBLIC_KEY='__MP_UPDATE_PUBLIC_KEY__'/);
  assert.match(LINUX_INSTALLER, /update-public-key[\s\S]*?root:root:600:1[\s\S]*?mv -T -- "\$UPDATE_KEY_TMP" "\$UPDATE_KEY_PATH"/,
    'the canonical release key must be installed atomically as a root-only trust anchor');
  assert.match(LINUX_INSTALLER, /dpkg --force-confold --install "\$DEB"/,
    'unattended upgrades must preserve the root-owned helper policy');
  assert.match(LINUX_INSTALLER, /dpkg-deb --field "\$CACHE_TMP" Version/,
    'the exact verified installed package must become the root-owned future rollback artifact');
  const policy = read('agent-linux/packaging/helper-policy.json');
  assert.match(policy, /"allowed_services": \[\]/);
  for (const name of ['ca-certificates', 'curl', 'openssl', 'tzdata']) assert.ok(policy.includes(`"${name}"`));
  assert.match(policy, /"allow_reboot": true/);
  assert.match(LINUX_ENDPOINT, /mp_linux_source_commit\(\$linuxCfg\)[\s\S]*?cfg\('native_agent_management', \[\]\)[\s\S]*?\['update_public_key'\][\s\S]*?mp_linux_installer_script/,
    'the installer must source the public key from the shared native-agent management config');
});

test('deploy links carry only signed share tokens and artifact hygiene is explicit', () => {
  const linuxBlock = DEPLOY.slice(DEPLOY.indexOf('$linuxRaw'), DEPLOY.indexOf('// PRG:'));
  assert.match(linuxBlock, /id_make_share_token\(\$linuxSubkey, \$rowId\)/);
  assert.match(linuxBlock, /linux-install\.php\?t=/);
  assert.doesNotMatch(linuxBlock, /key_value|\?k=/);
  assert.match(DEPLOY, /Milepost for Linux 0\.2 supports Debian\/Ubuntu-style systemd computers on amd64 or arm64, with health reports, system checks and approved computer actions/);
  assert.match(DEPLOY, /A computer administrator must run the first upgrade from an older agent locally/);
  assert.match(DEPLOY, /Computer actions also require the approved customer scope, local policy and operator permissions/);
  assert.match(IGNORE, /agent-linux\/dist\//);
  assert.match(IGNORE, /portal\/installers\/linux\/milepost-agent-\*\.deb/);
  assert.match(README, /Never commit an installer or agent binary/);
  assert.match(README, /unprivileged milepost-agent systemd service/);
});

test('Linux portal tests and shell artifacts are wired into test-only CI with the destructive DB gate', () => {
  for (const command of [
    'php portal/tests/capabilities_test.php',
    'php portal/tests/inventory_test.php',
    'php portal/tests/linux_installer_test.php',
    'php portal/tests/linux_inventory_db_test.php',
  ]) assert.ok(CI.includes(command), `CI must execute ${command}`);
  const databaseJob = CI.match(
    /^  portal-db-tenancy:\s*$([\s\S]*?)(?=^  [a-z0-9-]+:\s*$|(?![\s\S]))/m
  );
  assert.ok(databaseJob, 'the portal-db-tenancy job must be readable by its YAML job boundary');
  const databaseRun = databaseJob[1].slice(
    databaseJob[1].indexOf('php portal/tests/remote_readiness_db_test.php')
  );
  assert.ok(databaseRun.length > 0, 'the database-suite run block must be readable');
  const remoteIndex = databaseRun.indexOf('php portal/tests/remote_readiness_db_test.php');
  const tenancyIndex = databaseRun.indexOf('php portal/tests/tenancy_db_test.php');
  const linuxIndex = databaseRun.indexOf('php portal/tests/linux_inventory_db_test.php');
  assert.ok(remoteIndex >= 0 && remoteIndex < tenancyIndex && tenancyIndex < linuxIndex,
    'macOS readiness must recreate its fixture before tenancy establishes the canonical DB consumed by Linux');
  assert.equal(databaseRun.trim().split(/\r?\n/).at(-1)?.trim(), 'php portal/tests/linux_inventory_db_test.php',
    'the additive Linux write-fence suite must run last so its throwaway-only ALTERs cannot affect existing suites');
  for (const script of LINUX_EXECUTABLES) {
    assert.ok(CI.includes(`'${script}'`), `ShellCheck list must pin ${script}`);
  }
  assert.match(CI, /expected_agent_executables=\([\s\S]*?git ls-files --stage -- "\$script"[\s\S]*?"\$mode" != '100755'/,
    'native CI must verify the executable bit before invoking Linux package sources');
  assert.match(CI, /mp_linux_installer_script[\s\S]*?\/bin\/bash -n "\$rendered_linux_installer"[\s\S]*?--shell=bash/,
    'CI must syntax-check and ShellCheck the rendered root bootstrap');
  assert.match(DB_TEST, /MILEPOST_TEST_DB_ALLOW_DROP'\) !== 'YES'/);
  assert.match(DB_TEST, /\^milepost_\[a-z0-9_\]\*test\[a-z0-9_\]\*\$\/D/);
  assert.match(DB_TEST, /information_schema\.columns/,
    'the MySQL fixture must inspect metadata before adding compatibility columns');
  assert.doesNotMatch(DB_TEST, /ADD COLUMN IF NOT EXISTS/,
    'the fixture must not use MariaDB-only ALTER TABLE syntax against MySQL 8');
  assert.doesNotMatch(DB_TEST, /DROP DATABASE|support\.8westit\.com|(?:mysql|db)\.[A-Za-z0-9.-]*8west/i,
    'the Linux DB test must stay on the inherited throwaway fixture and never name a live target');
});

test('every Linux package and installer shell source is tracked executable', () => {
  const output = execFileSync('git', ['ls-files', '--stage', '--', ...LINUX_EXECUTABLES], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).replace(/\r\n/g, '\n').trim();
  const entries = output === '' ? [] : output.split('\n').map((line) => {
    const match = line.match(/^(\d{6}) [0-9a-f]+ 0\t(.+)$/);
    assert.ok(match, `unexpected git index entry: ${line}`);
    return { mode: match[1], path: match[2] };
  });
  assert.deepEqual(entries.map((entry) => entry.path), LINUX_EXECUTABLES,
    'the index must contain the exact reviewed Linux executable source set');
  for (const entry of entries) {
    assert.equal(entry.mode, '100755', `${entry.path} must be committed with executable mode 100755`);
  }
});
