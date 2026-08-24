<?php
/**
 * Tenant community script sharing — pure, hermetic dark-contract tests.
 *
 *   php portal/tests/script_community_test.php
 *
 * No bootstrap, configuration, database, route, network, or execution library is loaded.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/script_community.php';

$PASS = 0; $FAIL = 0;
function ct(string $name, bool $condition): void
{
    global $PASS, $FAIL;
    if ($condition) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$publishedAt = '2026-08-21 12:34:56';
$importedAt = '2026-08-21 13:00:00';
$source = [
    'id' => 41,
    'tenant_id' => 7,
    'version' => 3,
    'name' => 'Repair — Reset print queue',
    'description' => 'Stops the spooler, clears queued jobs, and starts it again.',
    'language' => 'powershell',
    'platform' => 'powershell',
    'risk_level' => 'medium',
    'body' => "Stop-Service Spooler\r\nStart-Service Spooler\r\n",
    'generated_by_ai' => 0,
    'ai_review_status' => 'none',
    'catalog_key' => null,
    'catalog_revision' => null,
    'catalog_imported_at' => null,
    'community_publication_id' => null,
    'community_publisher_tenant_id' => null,
];

/* ── 1. Stable source identity and immutable revision ───────────────────────────────────────── */
ct('source identity has an exact ordered canonical representation',
    mp_community_source_identity(7, 41)
        === "mp-community-source-v1\n[[\"publisher_tenant_id\",7],[\"source_script_id\",41]]");
ct('community catalog key is pinned, lowercase, and bounded',
    mp_community_catalog_key(7, 41) === 'community_0a6ba1595f36d614a4eae2abd7bc29dd'
    && preg_match('/^community_[0-9a-f]{32}$/D', mp_community_catalog_key(7, 41)) === 1
    && strlen(mp_community_catalog_key(7, 41)) === 42);
ct('catalog key is stable but binds both tenant and source identity',
    mp_community_catalog_key('7', '41') === mp_community_catalog_key(7, 41)
    && mp_community_catalog_key(8, 41) !== mp_community_catalog_key(7, 41)
    && mp_community_catalog_key(7, 42) !== mp_community_catalog_key(7, 41)
    && mp_community_catalog_key(0, 41) === '');

$publish = mp_community_publish_snapshot($source, 7, 19, $publishedAt, 'approved');
ct('eligible source builds one detached snapshot', !empty($publish['ok'])
    && ($publish['reason'] ?? '') === 'published' && is_array($publish['snapshot'] ?? null));
$snapshot = $publish['snapshot'] ?? [];
$snapshot['id'] = '5000000001';
$revision = $snapshot['catalog_revision'] ?? '';
ct('publication revision is exact lowercase SHA-256', is_string($revision)
    && preg_match('/^[0-9a-f]{64}$/D', $revision) === 1
    && mp_community_revision($snapshot) === $revision);

$lfSource = array_merge($source, ['body' => "Stop-Service Spooler\nStart-Service Spooler\n"]);
$lfPublish = mp_community_publish_snapshot($lfSource, 7, 19, $publishedAt, 'approved');
ct('revision normalizes CRLF and lone CR in the body only', !empty($lfPublish['ok'])
    && ($lfPublish['snapshot']['catalog_revision'] ?? '') === $revision
    && mp_community_normalized_body_hash("a\rb\r\nc") === mp_community_normalized_body_hash("a\nb\nc"));

$revisionSensitive = true;
foreach (['name', 'description', 'risk_level', 'body', 'published_at'] as $field) {
    $changed = $snapshot;
    $changed[$field] = match ($field) {
        'risk_level' => 'high',
        'published_at' => '2026-08-21 12:34:57',
        default => (string)$changed[$field] . ' changed',
    };
    if (mp_community_revision($changed) === $revision) $revisionSensitive = false;
}
$changedRuntime = $snapshot;
$changedRuntime['language'] = 'cmd'; $changedRuntime['platform'] = 'cmd';
$changedActor = $snapshot; $changedActor['published_by'] = 20;
$changedVersion = $snapshot; $changedVersion['source_script_version'] = 4;
$changedSource = $snapshot; $changedSource['source_script_id'] = 42;
$changedSource['catalog_key'] = mp_community_catalog_key(7, 42);
$changedPublisher = $snapshot; $changedPublisher['publisher_tenant_id'] = 8;
$changedPublisher['catalog_key'] = mp_community_catalog_key(8, 41);
ct('revision binds every copied field plus source identity/version and publish actor/time',
    $revisionSensitive
    && mp_community_revision($changedRuntime) !== $revision
    && mp_community_revision($changedActor) !== $revision
    && mp_community_revision($changedVersion) !== $revision
    && mp_community_revision($changedSource) !== $revision
    && mp_community_revision($changedPublisher) !== $revision);
ct('publication ids accept the full unsigned BIGINT decimal range without lossy coercion',
    mp_community_positive_bigint(41) === 41
    && mp_community_positive_bigint('4294967296') === '4294967296'
    && mp_community_positive_bigint('18446744073709551615') === '18446744073709551615'
    && mp_community_positive_bigint('18446744073709551616') === null
    && mp_community_positive_bigint('01') === null
    && mp_community_positive_bigint(1.0) === null
    && mp_community_positive_id('5000000001') === null);
$maxIdSnapshot = $snapshot;
$maxIdSnapshot['id'] = '18446744073709551615';
$maxIdPlan = mp_community_import_plan($maxIdSnapshot, 8, 23, $importedAt, 'active');
ct('snapshot validation and import planning preserve the maximum BIGINT publication id',
    mp_community_snapshot_problems($maxIdSnapshot) === []
    && !empty($maxIdPlan['ok'])
    && ($maxIdPlan['row']['community_publication_id'] ?? null) === '18446744073709551615');
$invalidUtf8 = $snapshot;
$invalidUtf8['name'] = "bad\xFFname";
ct('revision fails closed when canonical JSON encoding fails', mp_community_revision($invalidUtf8) === '');
$oversizedRevision = $snapshot;
$oversizedRevision['body'] = str_repeat('x', MP_COMMUNITY_BODY_MAX_BYTES + 1);
ct('revision refuses out-of-contract material before hashing it', mp_community_revision($oversizedRevision) === '');

/* ── 2. Exact publication eligibility ──────────────────────────────────────────────────────── */
ct('exact owned human-authored runnable approved source is eligible',
    mp_community_publish_eligibility($source, 7, 'approved') === ['ok' => true, 'reason' => 'eligible']);
ct('positive exact ownership and source identity/version are mandatory',
    (mp_community_publish_eligibility(array_merge($source, ['tenant_id' => 8]), 7, 'approved')['reason'] ?? '') === 'source_not_owned'
    && (mp_community_publish_eligibility(array_merge($source, ['tenant_id' => null]), 7, 'approved')['reason'] ?? '') === 'source_not_owned'
    && (mp_community_publish_eligibility(array_merge($source, ['id' => 0]), 7, 'approved')['reason'] ?? '') === 'invalid_source'
    && (mp_community_publish_eligibility(array_merge($source, ['version' => '03']), 7, 'approved')['reason'] ?? '') === 'invalid_source');
ct('AI-created or AI-reviewed sources are refused',
    (mp_community_publish_eligibility(array_merge($source, ['generated_by_ai' => 1]), 7, 'approved')['reason'] ?? '') === 'not_human_authored'
    && (mp_community_publish_eligibility(array_merge($source, ['ai_review_status' => 'approved']), 7, 'approved')['reason'] ?? '') === 'not_human_authored');
ct('built-in and community-derived sources cannot be republished',
    (mp_community_publish_eligibility(array_merge($source, ['catalog_key' => 'fix_restart_spooler']), 7, 'approved')['reason'] ?? '') === 'source_has_provenance'
    && (mp_community_publish_eligibility(array_merge($source,
        ['community_publication_id' => 901]), 7, 'approved')['reason'] ?? '') === 'source_has_provenance');
ct('language and platform must be the same supported Windows runtime',
    (mp_community_publish_eligibility(array_merge($source,
        ['language' => 'bash', 'platform' => 'bash']), 7, 'approved')['reason'] ?? '') === 'unsupported_runtime'
    && (mp_community_publish_eligibility(array_merge($source,
        ['platform' => 'cmd']), 7, 'approved')['reason'] ?? '') === 'unsupported_runtime');
ct('risk and bounded nonempty body are mandatory',
    (mp_community_publish_eligibility(array_merge($source, ['risk_level' => null]), 7, 'approved')['reason'] ?? '') === 'invalid_risk'
    && (mp_community_publish_eligibility(array_merge($source, ['body' => " \r\n\t"]), 7, 'approved')['reason'] ?? '') === 'invalid_body'
    && (mp_community_publish_eligibility(array_merge($source,
        ['body' => str_repeat('x', MP_COMMUNITY_BODY_MAX_BYTES + 1)]), 7, 'approved')['reason'] ?? '') === 'invalid_body'
    && !empty(mp_community_publish_eligibility(array_merge($source,
        ['body' => str_repeat('x', MP_COMMUNITY_BODY_MAX_BYTES)]), 7, 'approved')['ok']));
ct('approval state must be exactly approved',
    (mp_community_publish_eligibility($source, 7, 'pending')['reason'] ?? '') === 'not_approved'
    && (mp_community_publish_eligibility($source, 7, 'Approved')['reason'] ?? '') === 'not_approved');

/* ── 3. Snapshot exactness, bounded validation, and visibility ──────────────────────────────── */
ct('snapshot copies exact source fields and derives review requirement',
    ($snapshot['name'] ?? null) === $source['name']
    && ($snapshot['description'] ?? null) === $source['description']
    && ($snapshot['language'] ?? null) === $source['language']
    && ($snapshot['platform'] ?? null) === $source['platform']
    && ($snapshot['risk_level'] ?? null) === $source['risk_level']
    && ($snapshot['body'] ?? null) === $source['body']
    && ($snapshot['review_required'] ?? null) === 1
    && ($snapshot['publisher_tenant_id'] ?? null) === 7
    && ($snapshot['source_script_id'] ?? null) === 41
    && ($snapshot['source_script_version'] ?? null) === 3
    && ($snapshot['published_by'] ?? null) === 19
    && ($snapshot['published_at'] ?? null) === $publishedAt
    && array_key_exists('withdrawn_by', $snapshot) && $snapshot['withdrawn_by'] === null
    && array_key_exists('withdrawn_at', $snapshot) && $snapshot['withdrawn_at'] === null);
$lowPublish = mp_community_publish_snapshot(array_merge($source, ['risk_level' => 'low']), 7, 19, $publishedAt, 'approved');
ct('low risk computes review_required zero while medium/high compute one',
    ($lowPublish['snapshot']['review_required'] ?? null) === 0
    && ($snapshot['review_required'] ?? null) === 1
    && (mp_community_publish_snapshot(array_merge($source, ['risk_level' => 'high']),
        7, 19, $publishedAt, 'approved')['snapshot']['review_required'] ?? null) === 1);
ct('exact active unwithdrawn publication is visible',
    mp_community_snapshot_problems($snapshot) === []
    && mp_community_visibility($snapshot, 'active') === ['ok' => true, 'reason' => 'visible']);
ct('visibility refuses inactive publishers and invalid snapshots',
    (mp_community_visibility($snapshot, 'suspended')['reason'] ?? '') === 'publisher_inactive'
    && (mp_community_visibility(array_merge($snapshot,
        ['catalog_revision' => str_repeat('0', 64)]), 'active')['reason'] ?? '') === 'invalid_snapshot');

$malformed = array_merge($snapshot, [
    'id' => 0,
    'catalog_key' => "community_" . str_repeat('A', 32),
    'catalog_revision' => strtoupper(str_repeat('a', 64)),
    'publisher_tenant_id' => 0,
    'source_script_version' => 0,
    'name' => '',
    'description' => str_repeat('d', MP_COMMUNITY_DESCRIPTION_MAX_CHARS + 1),
    'language' => 'bash',
    'platform' => 'cmd',
    'risk_level' => 'critical',
    'review_required' => 0,
    'body' => '',
    'published_at' => '2026-02-30 00:00:00',
    'withdrawn_by' => 19,
    'withdrawn_at' => null,
]);
$malformedProblems = mp_community_snapshot_problems($malformed);
ct('malformed snapshot returns only bounded stable validation codes', count($malformedProblems) > 8
    && count($malformedProblems) <= 32
    && count($malformedProblems) === count(array_unique($malformedProblems))
    && array_reduce($malformedProblems, static fn(bool $ok, $v): bool => $ok && is_string($v)
        && preg_match('/^[a-z_]+$/D', $v) === 1, true));

/* ── 4. Inert private-copy planning and withdrawal independence ────────────────────────────── */
$plan = mp_community_import_plan($snapshot, 8, 23, $importedAt, 'active');
$row = $plan['row'] ?? [];
ct('visible foreign publication plans one create for a private target-tenant copy', !empty($plan['ok'])
    && ($plan['action'] ?? '') === 'create'
    && ($row['tenant_id'] ?? null) === 8
    && ($row['community_publication_id'] ?? null) === '5000000001'
    && ($row['community_publisher_tenant_id'] ?? null) === 7
    && ($row['created_by'] ?? null) === 23);
ct('import copies exact reviewed content and complete stable provenance',
    ($row['name'] ?? null) === $snapshot['name']
    && ($row['description'] ?? null) === $snapshot['description']
    && ($row['language'] ?? null) === $snapshot['language']
    && ($row['platform'] ?? null) === $snapshot['platform']
    && ($row['risk_level'] ?? null) === $snapshot['risk_level']
    && ($row['body'] ?? null) === $snapshot['body']
    && ($row['catalog_key'] ?? null) === $snapshot['catalog_key']
    && ($row['catalog_revision'] ?? null) === $snapshot['catalog_revision']
    && ($row['catalog_imported_at'] ?? null) === $importedAt);
ct('import payload is inert and creates no approval or execution state',
    ($row['generated_by_ai'] ?? null) === 0
    && ($row['ai_review_status'] ?? null) === 'none'
    && ($row['review_required'] ?? null) === 1
    && ($row['version'] ?? null) === 1
    && ($row['run_count'] ?? null) === 0
    && array_intersect(['is_enabled', 'enabled', 'schedule_id', 'automation_id', 'job_id', 'approval_state'],
        array_keys($row)) === []);
ct('same-tenant, inactive-publisher, and invalid import contexts are refused',
    (mp_community_import_plan($snapshot, 7, 23, $importedAt, 'active')['reason'] ?? '') === 'same_tenant'
    && (mp_community_import_plan($snapshot, 8, 23, $importedAt, 'closed')['reason'] ?? '') === 'publisher_inactive'
    && (mp_community_import_plan($snapshot, 8, 0, $importedAt, 'active')['reason'] ?? '') === 'invalid_import_context'
    && (mp_community_import_plan($snapshot, 8, 23, 'not-a-date', 'active')['reason'] ?? '') === 'invalid_import_context');
$otherTenantPlan = mp_community_import_plan($snapshot, 9, 24, $importedAt, 'active');
ct('different importing tenants receive independent private rows', !empty($otherTenantPlan['ok'])
    && ($otherTenantPlan['row']['tenant_id'] ?? null) === 9
    && ($otherTenantPlan['row']['catalog_key'] ?? null) === $row['catalog_key']
    && ($otherTenantPlan['row']['community_publication_id'] ?? null) === '5000000001'
    && ($otherTenantPlan['row']['created_by'] ?? null) === 24);

$beforeWithdrawal = $snapshot;
$withdraw = mp_community_withdrawal_plan(
    $snapshot, 'publisher', 7, 19, '2026-08-21 14:00:00', 'Publisher withdrew this revision.');
$withdrawalRecord = $withdraw['record'] ?? [];
$withdrawn = array_merge($snapshot, [
    'withdrawn_by' => $withdrawalRecord['withdrawn_by'] ?? null,
    'withdrawn_at' => $withdrawalRecord['withdrawn_at'] ?? null,
]);
ct('publisher authorization plans one separate exact withdrawal record', !empty($withdraw['ok'])
    && ($withdraw['action'] ?? '') === 'create'
    && ($withdraw['actor_mode'] ?? '') === 'publisher'
    && ($withdrawalRecord['publication_id'] ?? null) === '5000000001'
    && ($withdrawalRecord['catalog_key'] ?? null) === $snapshot['catalog_key']
    && ($withdrawalRecord['catalog_revision'] ?? null) === $snapshot['catalog_revision']
    && ($withdrawalRecord['publisher_tenant_id'] ?? null) === 7
    && ($withdrawalRecord['reason'] ?? null) === 'Publisher withdrew this revision.'
    && ($withdrawalRecord['withdrawn_by'] ?? null) === 19
    && ($withdrawalRecord['withdrawn_at'] ?? null) === '2026-08-21 14:00:00');
$earlyWithdrawal = array_merge($snapshot, [
    'withdrawn_by' => 19,
    'withdrawn_at' => '2026-08-21 12:34:55',
]);
ct('withdrawal evidence can never predate its immutable publication',
    in_array('invalid_withdrawal_order', mp_community_snapshot_problems($earlyWithdrawal), true)
    && (mp_community_withdrawal_plan(
        $snapshot, 'publisher', 7, 19, '2026-08-21 12:34:55', 'Impossible chronology'
    )['reason'] ?? '') === 'invalid_withdraw_context');
ct('withdrawal planning leaves the immutable publication byte-for-byte unchanged',
    $snapshot === $beforeWithdrawal
    && ($snapshot['catalog_revision'] ?? null) === $revision
    && mp_community_snapshot_problems($withdrawn) === []);
ct('withdrawal hides/refuses future imports but cannot mutate an existing copy',
    (mp_community_visibility($withdrawn, 'active')['reason'] ?? '') === 'withdrawn'
    && (mp_community_import_plan($withdrawn, 10, 25, $importedAt, 'active')['reason'] ?? '') === 'withdrawn'
    && $row === ($plan['row'] ?? null)
    && ($row['body'] ?? null) === $source['body']);
ct('platform operator authorization is explicit and preserves full publication identity',
    !empty(($platformWithdrawal = mp_community_withdrawal_plan(
        $snapshot, 'platform_operator', null, 99, '2026-08-21 14:01:00', '8 West containment action.'))['ok'])
    && ($platformWithdrawal['actor_mode'] ?? '') === 'platform_operator'
    && ($platformWithdrawal['record']['publication_id'] ?? null) === '5000000001'
    && ($platformWithdrawal['record']['publisher_tenant_id'] ?? null) === 7);
ct('foreign publisher, inferred platform mode, and invalid reasons are refused safely',
    (mp_community_withdrawal_plan($snapshot, 'publisher', 8, 19,
        '2026-08-21 14:00:00', 'Foreign attempt')['reason'] ?? '') === 'publication_not_owned'
    && (mp_community_withdrawal_plan($snapshot, 'platform_operator', 8, 99,
        '2026-08-21 14:00:00', 'Ambiguous mode')['reason'] ?? '') === 'invalid_actor_mode'
    && (mp_community_withdrawal_plan($snapshot, 'admin', null, 99,
        '2026-08-21 14:00:00', 'Inferred role')['reason'] ?? '') === 'invalid_actor_mode'
    && (mp_community_withdrawal_plan($snapshot, 'publisher', 7, 19,
        '2026-08-21 14:00:00', ' ')['reason'] ?? '') === 'invalid_withdraw_reason');
ct('a joined existing withdrawal produces an idempotent no-write plan',
    ($repeatWithdrawal = mp_community_withdrawal_plan($withdrawn, 'publisher', 7, 20,
        '2026-08-21 15:00:00', 'Repeated request'))['ok'] === true
    && ($repeatWithdrawal['action'] ?? '') === 'none'
    && array_key_exists('record', $repeatWithdrawal) && $repeatWithdrawal['record'] === null);

/* ── 5. Exact imported-copy matching and forward-only same-lineage upgrades ────────────────── */
$storedRow = array_merge($row, ['id' => 71]);
$pdoShapedRow = array_merge($storedRow, [
    'id' => '71',
    'tenant_id' => '8',
    'version' => '1',
    'generated_by_ai' => '0',
    'review_required' => '1',
    'community_publisher_tenant_id' => '7',
]);
ct('exact imported-row matcher accepts canonical PDO integer strings and exact copied bytes',
    mp_community_imported_row_matches_snapshot($snapshot, $storedRow, 8)
    && mp_community_imported_row_matches_snapshot($snapshot, $pdoShapedRow, '8'));
$maxMatchRow = array_merge($storedRow, [
    'community_publication_id' => '18446744073709551615',
]);
ct('exact imported-row matcher preserves the full unsigned BIGINT publication range',
    mp_community_imported_row_matches_snapshot($maxIdSnapshot, $maxMatchRow, 8));

$copiedFieldMismatchRefused = true;
foreach (['name', 'description', 'language', 'platform', 'body', 'risk_level'] as $field) {
    $changed = $storedRow;
    $changed[$field] = match ($field) {
        'language' => 'cmd',
        'platform' => 'cmd',
        'risk_level' => 'high',
        default => (string)$changed[$field] . ' changed',
    };
    if (mp_community_imported_row_matches_snapshot($snapshot, $changed, 8)) {
        $copiedFieldMismatchRefused = false;
    }
}
ct('every copied publication field is matched exactly', $copiedFieldMismatchRefused);
$lfStoredRow = array_merge($storedRow, [
    'body' => str_replace("\r\n", "\n", (string)$storedRow['body']),
]);
ct('matching is byte-exact even when a line-ending-only body change has the same revision hash',
    mp_community_normalized_body_hash((string)$storedRow['body'])
        === mp_community_normalized_body_hash((string)$lfStoredRow['body'])
    && !mp_community_imported_row_matches_snapshot($snapshot, $lfStoredRow, 8));
ct('tenant, identity, provenance, and review flag drift all fail exact matching',
    !mp_community_imported_row_matches_snapshot($snapshot, array_merge($storedRow, ['tenant_id' => 9]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot, $storedRow, 9)
    && !mp_community_imported_row_matches_snapshot($snapshot, array_merge($storedRow, ['id' => 0]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot, array_merge($storedRow, ['version' => 0]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['community_publication_id' => '5000000002']), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['community_publisher_tenant_id' => 6]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['catalog_key' => 'community_' . str_repeat('a', 32)]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['catalog_revision' => str_repeat('a', 64)]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['catalog_imported_at' => 'bad-time']), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['generated_by_ai' => 1]), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['ai_review_status' => 'approved']), 8)
    && !mp_community_imported_row_matches_snapshot($snapshot,
        array_merge($storedRow, ['review_required' => 0]), 8));
ct('operational history is outside immutable publication matching',
    mp_community_imported_row_matches_snapshot($snapshot, array_merge($storedRow, [
        'run_count' => 99,
        'created_by' => null,
        'created_at' => '2020-01-01 00:00:00',
        'updated_at' => '2030-01-01 00:00:00',
        'version' => 9,
    ]), 8));
ct('a valid later withdrawal does not rewrite or unmatch an existing private copy',
    mp_community_imported_row_matches_snapshot($withdrawn, $storedRow, 8));

$targetSource = array_merge($source, [
    'version' => 4,
    'name' => 'Repair — Reset print queue safely',
    'description' => 'Stops, clears, restarts, and verifies the print queue.',
    'risk_level' => 'high',
    'body' => "Stop-Service Spooler\r\nStart-Service Spooler\r\nGet-Service Spooler\r\n",
]);
$targetPublish = mp_community_publish_snapshot(
    $targetSource, 7, 20, '2026-08-21 16:00:00', 'approved');
$targetSnapshot = $targetPublish['snapshot'] ?? [];
$targetSnapshot['id'] = '5000000002';
$upgradeImportedAt = '2026-08-21 16:30:00';
$storedRowBeforeUpgrade = $storedRow;
$snapshotBeforeUpgrade = $snapshot;
$targetBeforeUpgrade = $targetSnapshot;
$upgradePlan = mp_community_import_upgrade_plan(
    $storedRow, $snapshot, $targetSnapshot, 8, 23, $upgradeImportedAt, 'active');
$upgradeChanges = $upgradePlan['changes'] ?? [];
ct('strictly newer same-lineage publication plans one tenant-owned update',
    !empty($upgradePlan['ok'])
    && ($upgradePlan['reason'] ?? '') === 'upgrade'
    && ($upgradePlan['action'] ?? '') === 'update'
    && ($upgradePlan['script_id'] ?? null) === 71
    && ($upgradePlan['target_tenant_id'] ?? null) === 8
    && ($upgradePlan['actor_id'] ?? null) === 23
    && ($upgradePlan['expected_version'] ?? null) === 1
    && ($upgradePlan['requires_approval_invalidation'] ?? null) === true);
ct('upgrade CAS evidence pins the complete old provenance without lossy BIGINT coercion',
    ($upgradePlan['expected']['catalog_key'] ?? null) === $snapshot['catalog_key']
    && ($upgradePlan['expected']['catalog_revision'] ?? null) === $snapshot['catalog_revision']
    && ($upgradePlan['expected']['community_publication_id'] ?? null) === '5000000001'
    && ($upgradePlan['expected']['community_publisher_tenant_id'] ?? null) === 7);
ct('upgrade changes copy the exact target and reset only review provenance',
    ($upgradeChanges['name'] ?? null) === $targetSnapshot['name']
    && ($upgradeChanges['description'] ?? null) === $targetSnapshot['description']
    && ($upgradeChanges['language'] ?? null) === $targetSnapshot['language']
    && ($upgradeChanges['platform'] ?? null) === $targetSnapshot['platform']
    && ($upgradeChanges['body'] ?? null) === $targetSnapshot['body']
    && ($upgradeChanges['risk_level'] ?? null) === $targetSnapshot['risk_level']
    && ($upgradeChanges['generated_by_ai'] ?? null) === 0
    && ($upgradeChanges['ai_review_status'] ?? null) === 'none'
    && ($upgradeChanges['review_required'] ?? null) === 1
    && ($upgradeChanges['catalog_key'] ?? null) === $targetSnapshot['catalog_key']
    && ($upgradeChanges['catalog_revision'] ?? null) === $targetSnapshot['catalog_revision']
    && ($upgradeChanges['catalog_imported_at'] ?? null) === $upgradeImportedAt
    && ($upgradeChanges['community_publication_id'] ?? null) === '5000000002'
    && ($upgradeChanges['community_publisher_tenant_id'] ?? null) === 7);
ct('upgrade plan cannot change ownership, history, version, approval rows, or activation objects',
    array_intersect([
        'id', 'tenant_id', 'created_by', 'created_at', 'updated_at', 'run_count', 'version',
        'approval_state', 'approval_decision', 'is_enabled', 'enabled', 'schedule_id', 'automation_id', 'job_id',
    ], array_keys($upgradeChanges)) === []);
ct('pure upgrade planning preserves all caller inputs',
    $storedRow === $storedRowBeforeUpgrade
    && $snapshot === $snapshotBeforeUpgrade
    && $targetSnapshot === $targetBeforeUpgrade);

$upToDatePlan = mp_community_import_upgrade_plan(
    $storedRow, $snapshot, $snapshot, 8, 23, $upgradeImportedAt, 'active');
ct('the exact current publication is an idempotent no-write plan',
    !empty($upToDatePlan['ok'])
    && ($upToDatePlan['reason'] ?? '') === 'up_to_date'
    && ($upToDatePlan['action'] ?? '') === 'none'
    && ($upToDatePlan['script_id'] ?? null) === 71
    && ($upToDatePlan['expected_version'] ?? null) === 1
    && array_key_exists('changes', $upToDatePlan) && $upToDatePlan['changes'] === null
    && ($upToDatePlan['requires_approval_invalidation'] ?? null) === false);
$sameRevisionDifferentBytes = array_merge($snapshot, [
    'body' => str_replace("\r\n", "\n", (string)$snapshot['body']),
]);
$incoherentNoOp = mp_community_import_upgrade_plan(
    $storedRow, $snapshot, $sameRevisionDifferentBytes, 8, 23, $upgradeImportedAt, 'active');
ct('same-id and same-revision no-op still requires an exact target snapshot byte match',
    mp_community_snapshot_problems($sameRevisionDifferentBytes, true) === []
    && !mp_community_imported_row_matches_snapshot($sameRevisionDifferentBytes, $storedRow, 8)
    && empty($incoherentNoOp['ok'])
    && ($incoherentNoOp['reason'] ?? '') === 'existing_copy_mismatch');
$upgradeFromWithdrawn = mp_community_import_upgrade_plan(
    $storedRow, $withdrawn, $targetSnapshot, 8, 23, $upgradeImportedAt, 'active');
ct('withdrawal of the immutable predecessor does not block an explicit newer replacement',
    !empty($upgradeFromWithdrawn['ok']) && ($upgradeFromWithdrawn['reason'] ?? '') === 'upgrade');

$invalidExisting = array_merge($snapshot, ['catalog_revision' => str_repeat('0', 64)]);
$invalidTarget = array_merge($targetSnapshot, ['catalog_revision' => str_repeat('0', 64)]);
ct('invalid context and either invalid snapshot use distinct fixed refusal buckets',
    (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $targetSnapshot, 0, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'invalid_upgrade_context'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $targetSnapshot, 8, 0, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'invalid_upgrade_context'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $targetSnapshot, 8, 23, 'bad-time', 'active')['reason'] ?? '')
            === 'invalid_upgrade_context'
    && (mp_community_import_upgrade_plan(
        $storedRow, $invalidExisting, $targetSnapshot, 8, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'invalid_existing_snapshot'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $invalidTarget, 8, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'invalid_target_snapshot');
ct('own-publication and locally changed copies are never overwritten',
    (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $targetSnapshot, 7, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'same_tenant'
    && (mp_community_import_upgrade_plan(
        array_merge($storedRow, ['body' => 'local edit']), $snapshot, $targetSnapshot,
        8, 23, $upgradeImportedAt, 'active')['reason'] ?? '') === 'existing_copy_mismatch');

$otherLineageSource = array_merge($targetSource, ['id' => 42]);
$otherLineagePublish = mp_community_publish_snapshot(
    $otherLineageSource, 7, 20, '2026-08-21 16:01:00', 'approved');
$otherLineageSnapshot = $otherLineagePublish['snapshot'] ?? [];
$otherLineageSnapshot['id'] = '5000000003';
$otherPublisherSource = array_merge($targetSource, ['tenant_id' => 9]);
$otherPublisherPublish = mp_community_publish_snapshot(
    $otherPublisherSource, 9, 20, '2026-08-21 16:01:01', 'approved');
$otherPublisherSnapshot = $otherPublisherPublish['snapshot'] ?? [];
$otherPublisherSnapshot['id'] = '5000000006';
ct('publisher/source/key lineage changes are refused before replacement visibility matters',
    (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $otherLineageSnapshot, 8, 23, $upgradeImportedAt, 'inactive')['reason'] ?? '')
            === 'lineage_mismatch'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $otherPublisherSnapshot, 8, 23, $upgradeImportedAt, 'inactive')['reason'] ?? '')
            === 'lineage_mismatch');
$withdrawnTarget = array_merge($targetSnapshot, [
    'withdrawn_by' => 20,
    'withdrawn_at' => '2026-08-21 16:15:00',
]);
ct('withdrawn targets and non-active publishers remain unavailable to upgrades',
    (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $withdrawnTarget, 8, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'withdrawn'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $targetSnapshot, 8, 23, $upgradeImportedAt, 'suspended')['reason'] ?? '')
            === 'publisher_inactive');

$republishedCurrent = mp_community_publish_snapshot(
    $source, 7, 20, '2026-08-21 16:02:00', 'approved')['snapshot'] ?? [];
$republishedCurrent['id'] = '5000000004';
$olderSource = array_merge($source, ['version' => 2]);
$olderSnapshot = mp_community_publish_snapshot(
    $olderSource, 7, 20, '2026-08-21 16:03:00', 'approved')['snapshot'] ?? [];
$olderSnapshot['id'] = '5000000005';
$reusedPublicationId = array_merge($targetSnapshot, ['id' => '5000000001']);
ct('same-version republishes, older sources, and reused publication ids are never forward',
    (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $republishedCurrent, 8, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'not_forward'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $olderSnapshot, 8, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'not_forward'
    && (mp_community_import_upgrade_plan(
        $storedRow, $snapshot, $reusedPublicationId, 8, 23, $upgradeImportedAt, 'active')['reason'] ?? '')
            === 'not_forward');
ct('an exhausted local UINT32 version refuses a write but an exact no-op remains safe',
    (mp_community_import_upgrade_plan(
        array_merge($storedRow, ['version' => '4294967295']), $snapshot, $targetSnapshot,
        8, 23, $upgradeImportedAt, 'active')['reason'] ?? '') === 'version_exhausted'
    && (mp_community_import_upgrade_plan(
        array_merge($storedRow, ['version' => '4294967295']), $snapshot, $snapshot,
        8, 23, $upgradeImportedAt, 'active')['reason'] ?? '') === 'up_to_date');
$maxTargetSnapshot = array_merge($targetSnapshot, ['id' => '18446744073709551615']);
$maxTargetPlan = mp_community_import_upgrade_plan(
    $storedRow, $snapshot, $maxTargetSnapshot, 8, 23, $upgradeImportedAt, 'active');
ct('upgrade planning preserves a maximum unsigned BIGINT target publication id',
    !empty($maxTargetPlan['ok'])
    && ($maxTargetPlan['changes']['community_publication_id'] ?? null) === '18446744073709551615');

$upgradeBodySentinel = 'MP_UPGRADE_SENSITIVE_BODY_' . bin2hex(random_bytes(8));
$sensitiveInvalidTarget = array_merge($targetSnapshot, [
    'body' => $upgradeBodySentinel,
    'catalog_revision' => str_repeat('0', 64),
]);
$sensitiveTargetRefusal = mp_community_import_upgrade_plan(
    $storedRow, $snapshot, $sensitiveInvalidTarget, 8, 23, $upgradeImportedAt, 'active');
$sensitiveExistingRefusal = mp_community_import_upgrade_plan(
    array_merge($storedRow, ['body' => $upgradeBodySentinel]), $snapshot, $targetSnapshot,
    8, 23, $upgradeImportedAt, 'active');
ct('upgrade refusal payloads contain only fixed safe reasons and never caller script bodies',
    ($sensitiveTargetRefusal['reason'] ?? '') === 'invalid_target_snapshot'
    && ($sensitiveExistingRefusal['reason'] ?? '') === 'existing_copy_mismatch'
    && !str_contains((string)json_encode($sensitiveTargetRefusal), $upgradeBodySentinel)
    && !str_contains((string)json_encode($sensitiveExistingRefusal), $upgradeBodySentinel));

/* ── 6. Complete community provenance and secret-safe failures ─────────────────────────────── */
ct('community provenance helper accepts the exact complete imported tuple',
    mp_community_provenance_state($row) === 'valid' && mp_community_provenance_valid($row));
$builtInRow = array_merge($row, [
    'catalog_key' => 'fix_restart_spooler',
    'community_publication_id' => null,
    'community_publisher_tenant_id' => null,
]);
ct('plain and built-in provenance are absent from the community contract',
    mp_community_provenance_state(['tenant_id' => 8, 'catalog_key' => null]) === 'absent'
    && mp_community_provenance_state($builtInRow) === 'absent');
ct('partial, wrong-case, same-tenant, and bad-time community provenance fail closed',
    mp_community_provenance_state(array_merge($row, ['community_publication_id' => null])) === 'malformed'
    && mp_community_provenance_state(array_merge($row,
        ['catalog_revision' => strtoupper((string)$row['catalog_revision'])])) === 'malformed'
    && mp_community_provenance_state(array_merge($row, ['tenant_id' => 7])) === 'malformed'
    && mp_community_provenance_state(array_merge($row, ['catalog_imported_at' => '2026-02-30 00:00:00'])) === 'malformed');

$sensitiveBodyFixture = 'MP_SENSITIVE_BODY_' . bin2hex(random_bytes(8));
$sensitiveRefusal = mp_community_publish_eligibility(
    array_merge($source, ['body' => $sensitiveBodyFixture]),
    7,
    'pending'
);
$sensitiveProblems = mp_community_snapshot_problems(
    array_merge($malformed, ['body' => $sensitiveBodyFixture])
);
ct('refusals and validation problems never expose script bodies',
    !str_contains((string)json_encode($sensitiveRefusal), $sensitiveBodyFixture)
    && !str_contains((string)json_encode($sensitiveProblems), $sensitiveBodyFixture));

$libSource = (string)file_get_contents(__DIR__ . '/../lib/script_community.php');
$forbiddenDependency = false;
foreach (token_get_all($libSource) as $token) {
    if (!is_array($token)) continue;
    if (in_array($token[0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)
        || ($token[0] === T_STRING && in_array(strtolower($token[1]),
            ['pdo', 'db', 'tenant_query', 'tenant_prepare'], true))) {
        $forbiddenDependency = true;
        break;
    }
}
ct('dark contract has no bootstrap, database, route, or external library dependency',
    !$forbiddenDependency);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
