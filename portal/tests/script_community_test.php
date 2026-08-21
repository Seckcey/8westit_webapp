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

/* ── 5. Complete community provenance and secret-safe failures ─────────────────────────────── */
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
