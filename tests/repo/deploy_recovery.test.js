'use strict';
/**
 * Milepost repo guard — the INCIDENT-BOUND Phase 4A.4 recovery (failed run 29515119556).
 *
 * The hermetic scenario suite (tools/deploy/tests/run_recovery_scenarios.sh) proves the recovery LOGIC
 * behaves correctly for a given binding — it has to substitute the backup constants, because a test cannot
 * fabricate a 13.8MB file with the real production SHA-256. This file proves the other half: that the
 * binding compiled into the shipped script is EXACTLY the incident, that the recovery cannot become a
 * generic adoption console, and that the normal existing-table guard was not weakened to make it work.
 *
 * Both halves are required. Either alone would be a hole.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const REPO_ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const RECOVERY_REL = 'tools/deploy/recover_phase4a4_failed_verification_29515119556.sh';
const RECOVERY = read(RECOVERY_REL);
const RECEIVER = read('tools/deploy/receiver.sh');
const RUN_REMOTE = read('tools/deploy/run_remote.sh');
const REMOTE_MIGRATE = read('tools/deploy/remote_migrate.sh');
const APPLIER = read('tools/deploy/apply_phase4a4_migration.php');
const WORKFLOW = read('.github/workflows/deploy-production.yml');
const CI = read('.github/workflows/ci.yml');

/* ── 1. The compiled-in binding is EXACTLY the incident. These are the values a receipt will assert as
      fact, so a drifted constant would make the receipt lie. ─────────────────────────────────────────── */
test('the recovery script compiles in the exact incident binding', () => {
  const want = {
    MPR_FAILED_RUN_ID: '29515119556',
    MPR_ORIGINAL_TARGET_SHA: 'd57d1514e35148790e81c389cdbf9fba99042023',
    MPR_MIGRATION_ID: 'phase4a4_approval_table',
    MPR_TABLE: 'automation_approval_decisions',
    MPR_EXEC_SHA256: 'e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b',
    MPR_BACKUP_BASENAME: 'milepost-dbbackup-20260716T162020Z-d57d1514e35148790e81c389cdbf9fba99042023.sql',
    MPR_BACKUP_BYTES: '13800656',
    MPR_BACKUP_SHA256: '697f037d4a76d20fdcdf192ddaaccf5ea7ff4bc2f1f5b9da60fc486601171398',
    MPR_RECOVERY_REASON: 'post_apply_verifier_correction',
    MPR_RECEIPT_KIND: 'milepost-migration-recovery-receipt',
  };
  for (const [name, value] of Object.entries(want)) {
    const re = new RegExp(`^readonly ${name}="${value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}"$`, 'm');
    assert.match(RECOVERY, re, `${name} must be compiled in as exactly "${value}"`);
  }
});

test('the migration executable checksum pin agrees with migration_lib and the applier', () => {
  const libSha = read('tools/deploy/migration_lib.sh').match(/MPM_EXEC_SHA256_PHASE4A4="([0-9a-f]{64})"/);
  const appSha = APPLIER.match(/MP_MIG_EXEC_SHA256\s*=\s*'([0-9a-f]{64})'/);
  assert.ok(libSha && appSha, 'both pins must be present');
  assert.equal(libSha[1], appSha[1], 'migration_lib and applier exec-sha pins must agree');
  assert.match(RECOVERY, new RegExp(`readonly MPR_EXEC_SHA256="${libSha[1]}"`),
    'the recovery pin must equal the migration_lib pin');
});

/* ── 2. It is INCIDENT-BOUND, not a generic console. ─────────────────────────────────────────────────── */
test('the recovery runs no SQL and never invokes the applier apply/backup path', () => {
  assert.ok(!/\bapply\b\s+--portal-root/.test(RECOVERY), 'recovery must never call the applier apply subcommand');
  assert.ok(!/backup-defaults/.test(RECOVERY), 'recovery must never prepare dump credentials');
  assert.ok(!/mysqldump/.test(RECOVERY), 'recovery must never run mysqldump');
  assert.ok(!/\bmysql\b\s+-/.test(RECOVERY), 'recovery must never invoke a mysql client');
  for (const kw of ['CREATE TABLE', 'ALTER TABLE', 'DROP TABLE', 'INSERT INTO', 'TRUNCATE', 'UPDATE ', 'DELETE FROM']) {
    assert.ok(!RECOVERY.includes(kw), `recovery must contain no ${kw} statement`);
  }
  assert.match(RECOVERY, /introspect --portal-root/, 'recovery must verify via the read-only introspect');
});

test('the recovery takes exactly one argument and accepts no client-supplied binding', () => {
  assert.match(RECOVERY, /\[\[ "\$#" -eq 1 \]\]/, 'recovery must refuse anything but exactly one argument');
  // Nothing may read a binding value out of the environment.
  for (const v of ['MPR_BACKUP_BASENAME', 'MPR_BACKUP_SHA256', 'MPR_BACKUP_BYTES', 'MPR_TABLE',
                   'MPR_ORIGINAL_TARGET_SHA', 'MPR_FAILED_RUN_ID', 'MPR_EXEC_SHA256']) {
    assert.ok(!new RegExp(`${v}="\\$\\{${v}`).test(RECOVERY), `${v} must never fall back to the environment`);
    assert.ok(!new RegExp(`${v}=\\$\\{?${v}`).test(RECOVERY), `${v} must never be reassigned from an env var`);
  }
  // The binding constants are readonly so nothing later can rebind them.
  for (const v of ['MPR_BACKUP_BASENAME', 'MPR_BACKUP_SHA256', 'MPR_BACKUP_BYTES', 'MPR_ORIGINAL_TARGET_SHA']) {
    assert.match(RECOVERY, new RegExp(`^readonly ${v}=`, 'm'), `${v} must be readonly`);
  }
});

test('the recovery verifies the preserved backup exhaustively before writing anything', () => {
  for (const [re, why] of [
    [/is a symlink/, 'refuses a symlinked backup'],
    [/not a regular file/, 'requires a regular file'],
    [/mode is not 600/, 'requires mode 600'],
    [/size mismatch/, 'requires the exact byte size'],
    [/checksum mismatch/, 'requires the exact SHA-256'],
    [/basename mismatch/, 'requires the exact basename'],
    [/not owned by the deploy account/, 'requires the owning account'],
    [/does not resolve beneath the backup root/, 'requires containment under the backup root'],
    [/resolves inside the application root/, 'refuses a backup inside the application root'],
  ]) assert.match(RECOVERY, re, `the recovery must ${why}`);
});

test('the recovery requires an exact, empty, mismatch-free table', () => {
  assert.match(RECOVERY, /\[\[ "\$I_EXISTS" == "true" \]\]/, 'requires table_exists=true');
  assert.match(RECOVERY, /\[\[ "\$I_SCHEMA" == "true" \]\]/, 'requires schema_ok=true');
  assert.match(RECOVERY, /\[\[ "\$I_ROWS"\s+== "0"\s+\]\]/, 'requires row_count=0');
  assert.match(RECOVERY, /\[\[ "\$I_NMIS"\s+== "0"\s+\]\]/, 'requires an empty mismatch array');
});

/* ── 3. Receipt truthfulness + safe publication. ─────────────────────────────────────────────────────── */
test('the recovery receipt is bounded, honest, and discoverable by the existing guard', () => {
  const block = RECOVERY.slice(RECOVERY.indexOf('"kind": "$MPR_RECEIPT_KIND"'));
  assert.ok(block.length > 0, 'the receipt block must exist');
  for (const f of ['kind', 'migrationId', 'table', 'checksum', 'targetSha', 'recoveryBySha', 'failedRunId',
                   'recoveryReason', 'recoveredAtUtc', 'backupFile', 'backupSha256', 'schemaVerification',
                   'rowCount', 'verification']) {
    assert.ok(block.includes(`"${f}"`), `the receipt must carry ${f}`);
  }
  // It must NOT invent an apply time that was never captured.
  assert.ok(!/"appliedAtUtc"/.test(block), 'the receipt must not invent appliedAtUtc');
  // No credential/SQL/DSN/config field may ever appear in a receipt.
  for (const bad of ['pass', 'password', 'user', 'host', 'dsn', 'db_name', 'database']) {
    assert.ok(!new RegExp(`"${bad}"\\s*:`, 'i').test(block), `the receipt must not carry a ${bad} field`);
  }
  // Filename must match the glob the UNCHANGED guard discovers.
  assert.match(RECOVERY, /milepost-migration-receipt-\$RECOVERED_AT-\$MPR_ORIGINAL_TARGET_SHA\.json/,
    'the receipt filename must match the existing discovery glob');
  assert.match(RECOVERY, /"verification": "ok"/, 'the receipt must assert verification ok');
  assert.match(RECOVERY, /"rowCount": 0/, 'the receipt must assert zero rows');
  assert.match(RECOVERY, /"schemaVerification": "exact"/, 'the receipt must assert an exact schema');
});

test('the receipt is published privately, no-clobber, atomically, and re-verified', () => {
  assert.match(RECOVERY, /\[\[ -e "\$RECEIPT_FILE" \]\] && mp_die "receipt destination already exists/,
    'must refuse an existing destination');
  assert.match(RECOVERY, /mv -n "\$RECEIPT_TMP" "\$RECEIPT_FILE"/, 'must publish with a no-clobber atomic rename');
  assert.match(RECOVERY, /chmod 0600 "\$RECEIPT_TMP"/, 'the temp receipt must be mode 600 before publication');
  assert.match(RECOVERY, /R_MODE.*!= "600".*mp_die|\[\[ "\$R_MODE" == "600" \]\]/s, 'must verify the published mode');
  assert.match(RECOVERY, /a matching successful migration receipt already exists/, 'must refuse a duplicate receipt');
});

/* ── 4. The receiver matches every reviewed literal EXACTLY and nothing else. ───────────────────────── */
test('the receiver allow-lists exactly the reviewed literal commands and passes no arguments', () => {
  const m = RECOVERY_RECEIVER_CASES();
  assert.deepEqual(m, [
    'milepost-audit',
    'milepost-adopt',
    'milepost-deploy',
    'milepost-migrate-audit',
    'milepost-migrate',
    'milepost-migrate-recover-29515119556',
    'milepost-feed-config-plan-20260830',
    'milepost-feed-config-apply-20260830',
    'milepost-feed-config-finalize-20260830',
    'milepost-feed-config-recover-20260830',
    'milepost-feed-config-rollback-20260830',
  ], 'the receiver allow-list must be exactly these reviewed literals, in this order');

  // SSH_ORIGINAL_COMMAND is matched, never split/expanded/evaluated.
  assert.ok(!/\$\(.*SSH_ORIGINAL_COMMAND/.test(RECEIVER), 'must never command-substitute SSH_ORIGINAL_COMMAND');
  assert.ok(!/eval/.test(RECEIVER), 'the receiver must never eval');
  assert.match(RECEIVER, /cmd="\$\{SSH_ORIGINAL_COMMAND:-\}"/, 'must read the raw command into a variable');
  // The recovery runner is invoked with ONLY the archive (no mode).
  assert.match(RECEIVER, /bash "\$HERE\/\$RUNNER_SCRIPT" "\$ARCHIVE"/,
    'the recovery runner must receive only the archive');
  assert.match(RECEIVER, /recover\)\s+RUNNER_SCRIPT="recover_phase4a4_failed_verification_29515119556\.sh"/,
    'the recover runner must map to the incident script');
});

function RECOVERY_RECEIVER_CASES() {
  // Pull the literals out of the allow-list case block only (not the error text).
  const start = RECEIVER.indexOf('cmd="${SSH_ORIGINAL_COMMAND:-}"');
  const end = RECEIVER.indexOf('esac', start);
  const block = RECEIVER.slice(start, end);
  return [...block.matchAll(/^\s{2}(milepost-[a-z0-9-]+)\)/gm)].map((x) => x[1]);
}

test('the generic migration commands and their mapping are unchanged', () => {
  assert.match(RECEIVER, /milepost-migrate-audit\) RUNNER=migrate; MODE=audit/, 'migrate-audit mapping unchanged');
  assert.match(RECEIVER, /milepost-migrate\)\s+RUNNER=migrate; MODE=apply/, 'migrate mapping unchanged');
  assert.match(RUN_REMOTE, /migrate-audit\)\s+RCMD=milepost-migrate-audit/, 'run_remote migrate-audit unchanged');
  assert.match(RUN_REMOTE, /migrate-apply\)\s+RCMD=milepost-migrate/, 'run_remote migrate-apply unchanged');
  assert.match(RUN_REMOTE, /migrate-recover\)\s+RCMD=milepost-migrate-recover-29515119556/,
    'run_remote must map exactly one fixed recovery literal');
});

/* ── 5. THE CRITICAL INVARIANT: the normal existing-table guard is NOT weakened. ─────────────────────── */
test('remote_migrate.sh still demands exact schema + zero rows + a MATCHING RECEIPT', () => {
  assert.match(REMOTE_MIGRATE,
    /if \[\[ "\$PRE_SCHEMA_OK" == "true" && "\$PRE_ROWS" == "0" \]\] && RECEIPT="\$\(find_matching_receipt\)"; then/,
    'the idempotent-retry path must still require all three conditions together');
  assert.match(REMOTE_MIGRATE,
    /mp_die "REFUSED: table \$TABLE already exists but does not match the expected empty pinned schema with a matching receipt/,
    'the refusal for an unmatched existing table must remain');
  // No blanket escape hatch may have been added.
  assert.ok(!/MP_ADOPT|MP_FORCE|ADOPT_ANY|--adopt|force-adopt/i.test(REMOTE_MIGRATE),
    'remote_migrate must carry no adoption/force escape hatch');
  // find_matching_receipt must still require verification ok + the pinned checksum + the migration id.
  assert.match(REMOTE_MIGRATE, /\$j\["migrationId"\]\?\?""\)===\$argv\[2\] && \(\$j\["checksum"\]\?\?""\)===\$argv\[3\] && \(\$j\["verification"\]\?\?""\)==="ok"/,
    'receipt discovery must still bind migrationId + checksum + verification');
});

/* ── 6. Workflow gating + ordering. ──────────────────────────────────────────────────────────────────── */
test('the workflow offers exactly one fixed recovery selection and a distinct exact phrase', () => {
  assert.match(WORKFLOW, /migration_recovery:\s*\n\s*description:[^\n]*\n\s*required: false\s*\n\s*type: choice\s*\n\s*options:\s*\n\s*- none\s*\n\s*- phase4a4_failed_verifier_29515119556\s*\n\s*default: none/,
    'migration_recovery must be a fixed two-option choice defaulting to none');
  assert.match(WORKFLOW, /ADOPT VERIFIED EMPTY PHASE4A4 TABLE FROM FAILED RUN 29515119556/,
    'the distinct recovery phrase must be required');
  assert.ok(!/migration_recovery:\s*\n[\s\S]{0,200}type: string/.test(WORKFLOW),
    'migration_recovery must never be a free-text input');
});

test('the workflow refuses recovery outside deploy mode, wrong selection, or a wrong phrase', () => {
  const gate = WORKFLOW.slice(WORKFLOW.indexOf('Gate the incident-bound recovery'));
  assert.match(gate, /\[\[ "\$MP_MODE" == "deploy" \]\]/, 'recovery must require mode=deploy');
  assert.match(gate, /\[\[ "\$MP_MIGRATION" == "phase4a4_approval_table" \]\]/,
    'recovery must require the exact migration selection');
  assert.match(gate, /\[\[ "\$MP_RECOVERY" == "phase4a4_failed_verifier_29515119556" \]\]/,
    'recovery must require the exact recovery selection');
  assert.match(gate, /\[\[ "\$MP_RECOVERY_CONFIRMATION" == "ADOPT VERIFIED EMPTY PHASE4A4 TABLE FROM FAILED RUN 29515119556" \]\]/,
    'the phrase must be compared exactly, in full');
});

test('the recovery step runs BEFORE the normal migration and BEFORE the portal deploy', () => {
  const iRecover = WORKFLOW.indexOf('Run the incident-bound recovery');
  const iMigrate = WORKFLOW.indexOf('Apply/audit the protected migration');
  const iDeploy = WORKFLOW.indexOf('Stream the release to the restricted receiver');
  assert.ok(iRecover > 0 && iMigrate > 0 && iDeploy > 0, 'all three steps must exist');
  assert.ok(iRecover < iMigrate, 'recovery must precede the normal migration');
  assert.ok(iMigrate < iDeploy, 'the migration must precede the portal deploy');
  assert.match(WORKFLOW, /MODE: migrate-recover/, 'the recovery step must use the fixed migrate-recover mode');
});

/* ── 7. The corrected verifier + its real-fixture test are wired into CI. ────────────────────────────── */
test('the applier expects the InnoDB FK backing index', () => {
  assert.match(APPLIER, /'fk_aad_decided_by'\s*=>\s*\['decided_by'\],/,
    'mp_expected_signature must expect the FK backing index InnoDB creates');
  assert.match(APPLIER, /'fk_aad_decided_by'\s*=>\s*\['decided_by',\s*'users',\s*'id',\s*'SET NULL'\],/,
    'the expected foreign key itself must be unchanged');
});

test('the applier pure-test include guard is a constant, never an environment variable', () => {
  assert.match(APPLIER, /if \(defined\('MP_APPLIER_PURE_TESTS'\)\) \{ return; \}/,
    'the test include guard must be a defined() constant check');
  assert.ok(!/getenv\(\s*['"]MP_APPLIER_PURE_TESTS/.test(APPLIER),
    'the guard must never be reachable from the environment');
});

test('the new shell scripts are covered by the pinned ShellCheck list', () => {
  assert.match(CI, /'tools\/deploy\/recover_phase4a4_failed_verification_29515119556\.sh'/,
    'the recovery script must be ShellChecked');
  assert.match(CI, /'tools\/deploy\/tests\/run_recovery_scenarios\.sh'/,
    'the recovery scenario runner must be ShellChecked');
});

test('the migration SQL and its pins are untouched by this hotfix', () => {
  const mig = read('portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql');
  assert.match(mig, /CONSTRAINT fk_aad_decided_by FOREIGN KEY \(decided_by\) REFERENCES users\(id\) ON DELETE SET NULL/,
    'the DDL must still declare the FK exactly as before');
  assert.ok(!/KEY\s+fk_aad_decided_by/.test(mig),
    'the DDL must NOT declare an explicit index for the FK — InnoDB creates it, and the SQL is byte-frozen');
});
