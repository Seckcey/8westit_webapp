'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const sha = (text) => crypto.createHash('sha256').update(text).digest('hex');

const MIGRATION = read('portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql');
const CATALOG = read('tools/deploy/migration_lib.sh');
const CONTRACT = read('tools/deploy/managed_customer_identity_outbox_migration_contract.php');
const APPLIER = read('tools/deploy/apply_managed_customer_identity_outbox_migration.php');
const REMOTE = read('tools/deploy/remote_migrate.sh');
const CONFIRM = read('tools/deploy/confirm_migration.sh');
const WORKFLOW = read('.github/workflows/deploy-production.yml');
const CI = read('.github/workflows/ci.yml');
const ATTRIBUTES = read('.gitattributes');
const STORAGE = read('portal/lib/managed_customer_identity.php');
const V2 = read('portal/lib/managed_customer_identity_v2.php');
const TENANCY = read('portal/lib/tenancy.php');
const OPERATOR = read('portal/lib/managed_customer_operator.php');
const CLIENTS = read('portal/public/clients.php');
const MIGRATION_DB_TEST = read('tools/deploy/tests/managed_customer_identity_migration_db_test.php');
const MYSQL_RUNTIME_TEST = read('portal/tests/managed_customer_mysql_test.php');

const FULL = '4de96d087aa460e240603e37a9bdbafc3f1629586b092eb20420bd1ff089235c';
const EXEC = '3f750d26729aeed6711da1cc17cb7e74c80877e175adefd751f10b2d6c36726c';
const REL = 'portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql';

function sourceFiles(root) {
  const out = [];
  if (!fs.existsSync(root)) return out;
  for (const entry of fs.readdirSync(root, { withFileTypes: true })) {
    const full = path.join(root, entry.name);
    if (entry.isDirectory()) out.push(...sourceFiles(full));
    else if (/\.(?:php|js|mjs|sh)$/i.test(entry.name)) out.push(full);
  }
  return out;
}

function localPhpRequireClosure(entry) {
  const seen = new Set();
  const pending = [entry];
  while (pending.length > 0) {
    const file = pending.pop();
    if (seen.has(file)) continue;
    seen.add(file);
    const source = read(`portal/lib/${file}`);
    for (const match of source.matchAll(
      /require_once\s+__DIR__\s*\.\s*'\/([A-Za-z0-9_.-]+\.php)'\s*;/g
    )) {
      if (!seen.has(match[1])) pending.push(match[1]);
    }
  }
  return [...seen].sort();
}

test('identity outbox migration bytes and catalog/applier pins agree', () => {
  assert.match(ATTRIBUTES,
    /^portal\/db\/migrations\/2026-08-29_managed_customer_identity_outbox\.sql text eol=lf$/m,
    'the digest-pinned migration must remain LF in fresh Windows checkouts');
  assert.equal(Buffer.byteLength(MIGRATION), 12610, 'migration size drift');
  assert.equal(sha(MIGRATION), FULL, 'full SHA-256 drift');
  const at = MIGRATION.indexOf('SET NAMES utf8mb4;');
  assert.ok(at >= 0, 'executable marker missing');
  assert.equal(sha(MIGRATION.slice(at)), EXEC, 'executable SHA-256 drift');
  for (const pin of [
    'MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX="managed_customer_identity_outbox"',
    `MPM_REPO_PATH_MANAGED_CUSTOMER_IDENTITY_OUTBOX="${REL}"`,
    `MPM_FULL_SHA256_MANAGED_CUSTOMER_IDENTITY_OUTBOX="${FULL}"`,
    `MPM_EXEC_SHA256_MANAGED_CUSTOMER_IDENTITY_OUTBOX="${EXEC}"`,
    'MPM_MODE_MANAGED_CUSTOMER_IDENTITY_OUTBOX="100644"',
    'MPM_SIZE_BYTES_MANAGED_CUSTOMER_IDENTITY_OUTBOX="12610"',
    'MPM_TABLE_MANAGED_CUSTOMER_IDENTITY_OUTBOX="managed_customer_identity_outbox"',
  ]) assert.ok(CATALOG.includes(pin), `catalog pin missing: ${pin}`);
  for (const pin of [
    "const MP_MCIO_MIGRATION_ID = 'managed_customer_identity_outbox';",
    `const MP_MCIO_MIGRATION_REPO_PATH = '${REL}';`,
    `const MP_MCIO_MIGRATION_FULL_SHA256 = '${FULL}';`,
    `const MP_MCIO_MIGRATION_EXEC_SHA256 = '${EXEC}';`,
    'const MP_MCIO_MIGRATION_SIZE_BYTES = 12610;',
  ]) assert.ok(CONTRACT.includes(pin), `contract pin missing: ${pin}`);
  assert.match(CATALOG, /\$id" == "\$MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX"/,
    'catalog field lookup must have a dedicated branch');
  assert.match(CATALOG,
    /basename "\$MPM_REPO_PATH_MANAGED_CUSTOMER_IDENTITY_OUTBOX"[\s\S]*MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX/,
    'archive basename must reverse-map only to the fixed id');
});

test('migration is additive, empty, binding-first, and guarded at the database boundary', () => {
  assert.equal((MIGRATION.match(/\bCREATE TABLE IF NOT EXISTS\b/g) || []).length, 2,
    'exactly two additive tables are allowed');
  assert.equal((MIGRATION.match(/\bCREATE TRIGGER\b/g) || []).length, 5,
    'exactly five immutable/business guards are required');
  assert.doesNotMatch(MIGRATION, /\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?(?:tenants|clients)\b/i,
    'migration must not backfill or mutate tenants/clients');
  assert.match(MIGRATION, /suite_customer_id <> '4ebaeefa-b101-47f8-ac76-e49ab309d272'/,
    'master tenant UUID must be blocked by the database');
  assert.match(MIGRATION, /UNIQUE KEY uq_mci_binding_customer \(suite_customer_id\)/,
    'suite customer UUID must be globally unique');
  assert.match(MIGRATION, /UNIQUE KEY uq_mci_binding_slug \(identity_tenant_slug\)/,
    'identity tenant slug must be permanent and globally unique');
  assert.match(MIGRATION,
    /FOREIGN KEY \(tenant_id\) REFERENCES tenants\(id\) ON DELETE RESTRICT/,
    'binding must belong to a Milepost tenant without depending on the mutable clients row');
  assert.doesNotMatch(MIGRATION, /REFERENCES clients\b/,
    'permanent identity history must not be cascade-coupled to clients');
  assert.match(MIGRATION, /trg_mci_binding_no_update[\s\S]*managed customer identity binding is immutable/,
    'binding updates must be refused');
  assert.match(MIGRATION, /trg_mci_binding_no_delete[\s\S]*managed customer identity binding is immutable/,
    'binding deletes must be refused');
  assert.match(MIGRATION, /JSON_LENGTH\(NEW\.payload_json\) <> 12/,
    'outbox insert guard must require the closed twelve-key v2 object');
  assert.match(MIGRATION, /JSON_CONTAINS_PATH\([\s\S]*'\$\.display_name'[\s\S]*'\$\.occurred_at'/,
    'outbox insert guard must require every exact v2 key');
  assert.match(MIGRATION, /JSON_TYPE\(JSON_EXTRACT\(NEW\.payload_json, '\$\.source_version'\)\) <> 'INTEGER'/,
    'direct SQL cannot use a string or floating source version');
  assert.match(MIGRATION, /payload_display_name[\s\S]*CHAR_LENGTH\(payload_display_name\) > 128[\s\S]*\[\[:cntrl:\]\]/,
    'direct SQL must enforce the v2 display-name boundary');
  assert.match(MIGRATION, /payload_occurred_datetime[\s\S]*STR_TO_DATE[\s\S]*UTC_TIMESTAMP\(\) \+ INTERVAL 300 SECOND/,
    'direct SQL must enforce a real whole-second UTC timestamp and future tolerance');
  assert.match(MIGRATION,
    /CAST\(SUBSTRING\(payload_occurred_at, 9, 2\) AS UNSIGNED\)[\s\S]*DAY\(LAST_DAY\(/,
    'direct SQL must reject calendar days beyond the end of their month');
  assert.match(MIGRATION, /previous_version[\s\S]*NEW\.source_version <> previous_version \+ 1/,
    'database guard must require ordered versions');
  assert.match(MIGRATION, /NEW\.source_version <> 1 OR NEW\.status <> 'active'/,
    'history must start at active version 1');
  assert.match(MIGRATION,
    /NEW\.id[\s\S]*NEW\.tenant_id[\s\S]*NEW\.suite_customer_id[\s\S]*NEW\.event_id[\s\S]*NEW\.source_version[\s\S]*NEW\.status[\s\S]*NEW\.payload_json[\s\S]*NEW\.created_at/,
    'delivery bookkeeping may change while every business field stays immutable');
  assert.match(MIGRATION, /trg_mci_outbox_no_delete[\s\S]*managed customer identity event is immutable/,
    'identity events cannot be deleted');
});

test('protected contract closes schema, trigger, and ordered S0/S1/S2 recovery', () => {
  for (const seam of [
    'mcio_payload_shape_ok', 'mcio_expected_binding_columns', 'mcio_expected_outbox_columns',
    'mcio_expected_binding_indexes', 'mcio_expected_outbox_indexes',
    'mcio_expected_binding_foreign_keys', 'mcio_expected_outbox_foreign_keys',
    'mcio_expected_binding_checks', 'mcio_expected_outbox_checks', 'mcio_trigger_mismatches',
    'mcio_normalize_trigger_statement', 'mcio_trigger_definition_from_create_statement',
    'mcio_expected_trigger_owners', 'mcio_expected_trigger_signatures',
    'mcio_reserved_trigger_owner_mismatches',
    "hash_equals($rule['action_sha256'], hash('sha256', $statement))",
    "'recovery_state'=>$state", "'row_count_is_managed_customer_identity_object_count'=>true",
    'post-binding S1 checkpoint verification failed', 'post-apply exact empty S2 verification failed',
    'GET_LOCK(?,0)',
  ]) assert.ok(CONTRACT.includes(seam), `strict migration seam missing: ${seam}`);
  assert.match(CONTRACT,
    /if \(\$state\s*===\s*'S0'\)[\s\S]*array_slice\(\$statements, 2, 3\)[\s\S]*S1[\s\S]*array_slice\(\$statements, 5, 4\)/,
    'fresh apply must checkpoint exact binding-only S1 before the outbox and its guards');
  assert.match(APPLIER, /mcio_payload_errors\(\$sql, true\)/,
    'applier must require exact raw bytes');
  assert.match(APPLIER, /mcio_migration_lock\(\$pdo\)[\s\S]*mcio_apply_statements/,
    'database transition must hold its dedicated advisory lock');
  assert.doesNotMatch(APPLIER, /echo[^\n]*(?:pass|dsn)|fwrite[^\n]*(?:pass|dsn)/i,
    'applier must not print credentials or connection strings');
});

test('remote runner admits only safe S0, empty S1, or receipted exact S2', () => {
  assert.match(REMOTE,
    /MPM_ID_MANAGED_CUSTOMER_IDENTITY_OUTBOX"\) APPLIER="\$HERE\/apply_managed_customer_identity_outbox_migration\.php"/,
    'selected id must map to its dedicated applier');
  assert.match(REMOTE,
    /apply_managed_customer_identity_outbox_migration\.php[\s\S]*managed_customer_identity_outbox_migration_contract\.php[\s\S]*migration applier is missing/,
    'server must refuse when newly attested tools are absent');
  assert.match(REMOTE,
    /MANAGED_CUSTOMER_IDENTITY_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,
    'populated exact S2 idempotency must require a strong receipt');
  assert.match(REMOTE,
    /PRE_RECOVERY_STATE" == "S0"[\s\S]*PRE_RECOVERY_STATE" == "S1"[\s\S]*not an admitted S0\/S1 state without a receipt/,
    'unreceipted apply must be limited to pristine S0 or exact empty binding-first S1');
  assert.match(REMOTE, /APPLY_BINDING_ROWS" == "0"[\s\S]*APPLY_IDENTITY_OUTBOX_ROWS" == "0"/,
    'first receipt must follow an exact empty S2 postflight');
  assert.match(REMOTE, /no backfill, sender, schedule, tenant, user, invitation, report, billing record, endpoint action, or Safeharbor change created/,
    'success text must preserve the dormant ownership boundary');
});

test('manual workflow, exact confirmations, first-release gate, and CI are wired', () => {
  assert.match(WORKFLOW, /^\s+- managed_customer_identity_outbox$/m,
    'manual workflow selection missing');
  assert.match(WORKFLOW, /APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION/,
    'workflow must disclose the exact per-id phrase');
  assert.match(CONFIRM,
    /managed_customer_identity_outbox_marker="portal\/db\/migrations\/2026-08-29_managed_customer_identity_outbox\.sql"/,
    'first release must compare the accepted tree with the migration marker');
  assert.match(CONFIRM, /managed_customer_identity_outbox must be applied before its first dormant portal release/,
    'portal streaming must refuse before both empty tables exist');
  assert.match(CONFIRM,
    /SYNCED MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/,
    'migration requires target-bound server-tool synchronization');
  assert.match(CONFIRM,
    /managed_customer_identity_outbox\)[\s\S]*APPLY MILEPOST MANAGED CUSTOMER IDENTITY OUTBOX MIGRATION/,
    'apply requires its own phrase');
  for (const invocation of [
    'php portal/tests/managed_customer_identity_test.php',
    'php portal/tests/managed_customer_identity_lifecycle_test.php',
    'php portal/tests/managed_customer_identity_upgrade_test.php',
    'php tools/deploy/tests/managed_customer_identity_outbox_verifier_test.php',
    'php tools/deploy/tests/managed_customer_identity_migration_db_test.php',
    'php portal/tests/managed_customer_identity_lifecycle_mysql_test.php',
  ]) assert.ok(CI.includes(invocation), `CI invocation missing: ${invocation}`);
});

test('managed-customer MySQL worker fixture contains its exact local require closure', () => {
  assert.match(MYSQL_RUNTIME_TEST,
    /managed_customer_identity_outbox_migration_contract\.php[\s\S]*mcio_apply_statements\s*\(/,
    'operator workers must receive the identity tables before their lifecycle wrapper runs');
  const fixture = MYSQL_RUNTIME_TEST.match(
    /\$libDir\s*=\s*\$fixture[\s\S]*?foreach\s*\(\s*\[([\s\S]*?)\]\s+as\s+\$file\s*\)/
  );
  assert.ok(fixture, 'managed-customer MySQL fixture allowlist is missing');
  const copied = [...fixture[1].matchAll(/'([A-Za-z0-9_.-]+\.php)'/g)]
    .map((match) => match[1]);
  assert.equal(new Set(copied).size, copied.length,
    'managed-customer MySQL fixture must not contain duplicate library entries');
  assert.deepEqual(copied.sort(), localPhpRequireClosure('managed_customer_operator.php'),
    'managed-customer MySQL fixture must match the operator worker require closure exactly');
});

test('transactional producer is tenant-scoped, operator-only, and keeps transport absent', () => {
  assert.ok(TENANCY.includes("'managed_customer_identity_bindings'"));
  assert.ok(TENANCY.includes("'managed_customer_identity_outbox'"));
  assert.match(STORAGE, /mp_active_tenant_write\(\$pdo, \$tenantId/,
    'binding and event must commit in the active tenant transaction');
  assert.match(STORAGE, /tenant_(?:query|prepare)\(/,
    'every storage query must pass through closed-world tenant enforcement');
  assert.match(STORAGE, /mp_managed_customer_identity_binding_matches/,
    'later versions must repeat the original onboarding facts');
  assert.match(STORAGE, /history must begin active at version 1/,
    'application guard must start history at active version 1');
  assert.match(STORAGE, /source version is not next/,
    'application guard must refuse version gaps');
  assert.match(V2, /MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID = '4ebaeefa-b101-47f8-ac76-e49ab309d272'/,
    'application v2 validator must block the provider master customer UUID');
  assert.match(V2, /owner_invite_email` stays null unless the caller supplies it explicitly/,
    'report delivery and identity invitation must remain separate choices');
  assert.doesNotMatch(STORAGE, /\b(?:curl_init|mail|stream_socket_client|fsockopen|getenv|cfg)\s*\(/i,
    'transactional producer must have no sender, secret, config, or schedule');
  const productionFiles = [
    ...sourceFiles(path.join(REPO_ROOT, 'portal', 'public')),
    ...sourceFiles(path.join(REPO_ROOT, 'portal', 'cron')),
  ];
  const directIdentityCallers = productionFiles.filter((file) => {
    const source = fs.readFileSync(file, 'utf8');
    return /managed_customer_identity\.php|mp_managed_customer_identity_(?:store|create_client|rename_client|delete_client)\s*\(/.test(source);
  }).map((file) => path.relative(REPO_ROOT, file).replaceAll('\\', '/'));
  assert.deepEqual(directIdentityCallers, ['portal/public/clients.php'],
    'only the existing client-delete route may directly load the lifecycle mirror');
  assert.match(CLIENTS, /mp_managed_customer_identity_delete_client\(\$pdo, tenant_require\(\), \$clientId\)/,
    'client deletion must mirror a bound identity lifecycle in the same outer transaction');
  assert.match(OPERATOR, /'create-identity' => 'APPLY MANAGED CUSTOMER IDENTITY CREATE'/,
    'the first binding must require its own exact operator confirmation');
  assert.match(OPERATOR, /milepost:managed-customer-identity-create-confirmation:v1/,
    'the onboarding confirmation must use its own domain');
  assert.match(OPERATOR, /'weekly_report_email' => \$weeklyReportEmail[\s\S]*hash_hmac\('sha256', \$canonical, \$subkey\)/,
    'the onboarding confirmation must use a purpose-separated HMAC bound to the normalized private facts');
  assert.match(OPERATOR, /id_app_secret_ok\(\$secret\)/,
    'the onboarding confirmation must fail closed unless the existing server-only secret is valid');
  assert.doesNotMatch(OPERATOR, /hash\('sha256',\s*\$weeklyReportEmail\)|hash\('sha256',\s*\$ownerInviteEmail\)/,
    'the operator must never emit guessable per-address hashes');
  for (const marker of [
    "'safeharbor_v1_queued' => true",
    "'safeharbor_v1_delivery' => 'existing_dispatch_policy_applies'",
    "'identity_v2_queued' => true",
    "'identity_v2_delivery' => 'not_configured'",
  ]) assert.ok(OPERATOR.includes(marker), `operator result must disclose the delivery boundary: ${marker}`);
  assert.match(OPERATOR, /mp_managed_customer_identity_create_client\(/,
    'the CLI-only operator must be the sole onboarding caller');
  assert.match(OPERATOR, /'upgrade-identity' => 'APPLY MANAGED CUSTOMER IDENTITY UPGRADE'/,
    'an existing customer identity upgrade must have a distinct operator confirmation');
  assert.match(OPERATOR, /milepost:managed-customer-identity-upgrade-confirmation:v1/,
    'the existing-customer plan must use a separate HMAC domain');
  assert.match(STORAGE,
    /mp_managed_customer_identity_upgrade_v1_history[\s\S]*mp_managed_customer_assert_active_sequence/,
    'identity upgrade must prove the complete active Safeharbor v1 lineage');
  assert.match(STORAGE,
    /mp_managed_customer_identity_upgrade_client[\s\S]*MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID/,
    'identity upgrade must independently refuse the master customer UUID');
  assert.match(STORAGE, /managed customer identity upgrade is partial or conflicting/,
    'identity upgrade must not silently repair partial bindings or event histories');
  assert.match(MYSQL_RUNTIME_TEST, /identity_upgrade_race[\s\S]*identity_slug_race/,
    'real MySQL must prove exact replay and permanent-slug race serialization');
  assert.match(OPERATOR, /mp_managed_customer_identity_rename_client\(/,
    'the operator rename path must preserve bound lifecycle contiguity');
  assert.doesNotMatch(CLIENTS, /mp_managed_customer_identity_create_client\(/,
    'ordinary browser customer creation must remain unbound');
  assert.match(STORAGE, /mp_managed_customer_identity_v1_event[\s\S]*mp_managed_customer_event_for_sequence/,
    'v2 lifecycle facts must derive from the exact frozen v1 source event');
  assert.match(STORAGE, /mp_managed_customer_identity_provider_tenant_slug\(\$pdo, \$tenantId\), \$tenantSlug/,
    'identity-bound production must recheck the exact admitted provider tenant');
  assert.match(MIGRATION_DB_TEST,
    /function mci_db_scoped_store[\s\S]*return tenant_scope\([\s\S]*mp_managed_customer_identity_store/,
    'raw-store MySQL checks must bind the exact tenant in pool mode');
  assert.equal((MIGRATION_DB_TEST.match(/mp_managed_customer_identity_store\s*\(/g) || []).length, 1,
    'the scoped MySQL helper must be the only raw-store call site in the migration test');
  assert.match(MIGRATION_DB_TEST, /\$wrongProviderScopeCleared = tenant_current\(\) === null/,
    'the wrong-provider refusal must prove tenant scope restoration');
});

test('PHP syntax and pure verifier pass locally when PHP is available', (t) => {
  try {
    for (const file of [
      'portal/lib/managed_customer_identity.php',
      'portal/tests/managed_customer_identity_test.php',
      'portal/tests/managed_customer_identity_lifecycle_test.php',
      'portal/tests/managed_customer_identity_upgrade_test.php',
      'portal/tests/managed_customer_identity_lifecycle_mysql_test.php',
      'tools/deploy/managed_customer_identity_outbox_migration_contract.php',
      'tools/deploy/apply_managed_customer_identity_outbox_migration.php',
      'tools/deploy/tests/managed_customer_identity_outbox_verifier_test.php',
      'tools/deploy/tests/managed_customer_identity_migration_db_test.php',
    ]) execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['portal/tests/managed_customer_identity_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['portal/tests/managed_customer_identity_lifecycle_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['portal/tests/managed_customer_identity_upgrade_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['tools/deploy/tests/managed_customer_identity_outbox_verifier_test.php'],
      { cwd: REPO_ROOT, stdio: 'pipe' });
  } catch (error) {
    if (error && error.code === 'ENOENT') { t.skip('PHP is unavailable locally'); return; }
    assert.fail(`protected verifier failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});
