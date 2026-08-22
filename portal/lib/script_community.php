<?php
/**
 * Pure contracts for dark-deployed tenant script sharing.
 *
 * This module deliberately has no bootstrap, database, session, route, approval mutation, scheduling,
 * automation, job, or agent dependency.  It only validates values and builds immutable publication and
 * inert import payloads for the separate transactional adapter.
 */
declare(strict_types=1);

const MP_COMMUNITY_BODY_MAX_BYTES = 262144;
const MP_COMMUNITY_NAME_MAX_CHARS = 160;
const MP_COMMUNITY_DESCRIPTION_MAX_CHARS = 500;

/** Accept a canonical positive MySQL INT UNSIGNED identifier without accepting floats or loose values. */
function mp_community_positive_id($value): ?int
{
    if (is_int($value)) {
        return $value > 0 && $value <= 4294967295 ? $value : null;
    }
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1) return null;
    $id = (int)$value;
    return $id > 0 && $id <= 4294967295 && (string)$id === $value ? $id : null;
}

/** Accept the full positive BIGINT UNSIGNED range without coercing a decimal string through native int. */
function mp_community_positive_bigint($value): int|string|null
{
    if (is_int($value)) return $value > 0 ? $value : null;
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/D', $value) !== 1) return null;
    $maximum = '18446744073709551615';
    if (strlen($value) > strlen($maximum)
        || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)) return null;
    return $value;
}

/** PDO/MySQL UTC DATETIME wire value. */
function mp_community_datetime_valid($value): bool
{
    if (!is_string($value)
        || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1
        || (int)substr($value, 0, 4) < 1000) return false;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    return $parsed instanceof DateTimeImmutable
        && ($errors === false || ((int)$errors['warning_count'] === 0 && (int)$errors['error_count'] === 0))
        && $parsed->format('Y-m-d H:i:s') === $value;
}

/** Canonical source identity used only to derive a stable, non-secret catalog key. */
function mp_community_source_identity($publisherTenantId, $sourceScriptId): string
{
    $publisher = mp_community_positive_id($publisherTenantId);
    $source = mp_community_positive_id($sourceScriptId);
    if ($publisher === null || $source === null) return '';
    $encoded = json_encode([
        ['publisher_tenant_id', $publisher],
        ['source_script_id', $source],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($encoded) ? "mp-community-source-v1\n" . $encoded : '';
}

/** Stable catalog key: community_ plus the first 32 lowercase hex characters of the source hash. */
function mp_community_catalog_key($publisherTenantId, $sourceScriptId): string
{
    $identity = mp_community_source_identity($publisherTenantId, $sourceScriptId);
    return $identity === '' ? '' : 'community_' . substr(hash('sha256', $identity), 0, 32);
}

/** Exact flag decoder for values returned by PDO (0/1 may be integers or decimal strings). */
function mp_community_flag($value): ?int
{
    if ($value === 0 || $value === '0') return 0;
    if ($value === 1 || $value === '1') return 1;
    return null;
}

/** Character bound for human-facing VARCHAR fields, conservatively byte-counted without mbstring. */
function mp_community_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

/** Normalize only script body line endings; all other publication fields remain byte-exact. */
function mp_community_normalized_body_hash(string $body): string
{
    return hash('sha256', str_replace(["\r\n", "\r"], "\n", $body));
}

/**
 * Immutable publication revision.  The ordered material includes source identity/version, every copied
 * execution/review field, and the publishing actor/time.  The raw body is represented only by its LF-
 * normalized hash so callers never need to place script contents in logs or error messages.
 */
function mp_community_revision(array $snapshot): string
{
    $publisher = mp_community_positive_id($snapshot['publisher_tenant_id'] ?? null);
    $source = mp_community_positive_id($snapshot['source_script_id'] ?? null);
    $sourceVersion = mp_community_positive_id($snapshot['source_script_version'] ?? null);
    $actor = mp_community_positive_id($snapshot['published_by'] ?? null);
    $key = $snapshot['catalog_key'] ?? null;
    $reviewRequired = mp_community_flag($snapshot['review_required'] ?? null);
    foreach (['name', 'description', 'language', 'platform', 'risk_level', 'body', 'published_at'] as $field) {
        if (!array_key_exists($field, $snapshot) || !is_string($snapshot[$field])) return '';
    }
    if ($publisher === null || $source === null || $sourceVersion === null || $actor === null
        || $reviewRequired === null || !is_string($key)
        || !hash_equals(mp_community_catalog_key($publisher, $source), $key)
        || !mp_community_datetime_valid($snapshot['published_at'])) return '';
    if (trim($snapshot['name']) === ''
        || mp_community_text_length($snapshot['name']) > MP_COMMUNITY_NAME_MAX_CHARS
        || str_contains($snapshot['name'], "\0")
        || mp_community_text_length($snapshot['description']) > MP_COMMUNITY_DESCRIPTION_MAX_CHARS
        || str_contains($snapshot['description'], "\0")
        || !in_array($snapshot['language'], ['powershell', 'cmd'], true)
        || $snapshot['platform'] !== $snapshot['language']
        || !in_array($snapshot['risk_level'], ['low', 'medium', 'high'], true)
        || $reviewRequired !== (in_array($snapshot['risk_level'], ['medium', 'high'], true) ? 1 : 0)
        || trim($snapshot['body']) === '' || strlen($snapshot['body']) > MP_COMMUNITY_BODY_MAX_BYTES
        || str_contains($snapshot['body'], "\0")) return '';

    $material = [
        ['catalog_key', $key],
        ['publisher_tenant_id', $publisher],
        ['source_script_id', $source],
        ['source_script_version', $sourceVersion],
        ['name', $snapshot['name']],
        ['description', $snapshot['description']],
        ['language', $snapshot['language']],
        ['platform', $snapshot['platform']],
        ['risk_level', $snapshot['risk_level']],
        ['review_required', $reviewRequired],
        ['body_sha256', mp_community_normalized_body_hash($snapshot['body'])],
        ['published_by', $actor],
        ['published_at', $snapshot['published_at']],
    ];
    $encoded = json_encode($material, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($encoded) ? hash('sha256', "mp-community-revision-v1\n" . $encoded) : '';
}

/** Refusal payloads are deliberately finite and contain no caller-controlled values. */
function mp_community_refusal(string $reason, string $error): array
{
    return ['ok' => false, 'reason' => $reason, 'error' => $error];
}

/**
 * Check whether an exact current-tenant script may be published.  This is a pure precondition contract;
 * a later database adapter must re-check it against a locked row and locked approval decision.
 */
function mp_community_publish_eligibility(
    array $script,
    $publisherTenantId,
    string $approvalState
): array {
    $publisher = mp_community_positive_id($publisherTenantId);
    $owner = mp_community_positive_id($script['tenant_id'] ?? null);
    if ($publisher === null || $owner === null || $owner !== $publisher) {
        return mp_community_refusal('source_not_owned', 'Only a script owned by the publishing tenant can be published.');
    }
    if (mp_community_positive_id($script['id'] ?? null) === null
        || mp_community_positive_id($script['version'] ?? null) === null) {
        return mp_community_refusal('invalid_source', 'The source script identity or version is invalid.');
    }
    if (mp_community_flag($script['generated_by_ai'] ?? null) !== 0
        || ($script['ai_review_status'] ?? null) !== 'none') {
        return mp_community_refusal('not_human_authored', 'Only human-authored scripts can be published.');
    }

    // Any source/import marker makes this a derived copy.  Republishing it would launder attribution.
    foreach ([
        'catalog_key', 'catalog_revision', 'catalog_imported_at',
        'community_publication_id', 'community_publisher_tenant_id',
        'community_source_script_id', 'community_revision', 'community_imported_at',
    ] as $field) {
        if (($script[$field] ?? null) !== null) {
            return mp_community_refusal('source_has_provenance', 'Imported or derived scripts cannot be published.');
        }
    }

    $language = $script['language'] ?? null;
    $platform = $script['platform'] ?? null;
    if (!is_string($language) || !is_string($platform)
        || !in_array($language, ['powershell', 'cmd'], true)
        || !in_array($platform, ['powershell', 'cmd'], true)
        || $platform !== $language) {
        return mp_community_refusal('unsupported_runtime', 'The source script runtime is not publishable.');
    }
    if (!isset($script['risk_level']) || !is_string($script['risk_level'])
        || !in_array($script['risk_level'], ['low', 'medium', 'high'], true)) {
        return mp_community_refusal('invalid_risk', 'The source script must declare a supported risk level.');
    }
    if (!isset($script['name']) || !is_string($script['name']) || trim($script['name']) === ''
        || mp_community_text_length($script['name']) > MP_COMMUNITY_NAME_MAX_CHARS
        || str_contains($script['name'], "\0")) {
        return mp_community_refusal('invalid_name', 'The source script name is invalid.');
    }
    if (!array_key_exists('description', $script) || !is_string($script['description'])
        || mp_community_text_length($script['description']) > MP_COMMUNITY_DESCRIPTION_MAX_CHARS
        || str_contains($script['description'], "\0")) {
        return mp_community_refusal('invalid_description', 'The source script description is invalid.');
    }
    $body = $script['body'] ?? null;
    if (!is_string($body) || trim($body) === '' || strlen($body) > MP_COMMUNITY_BODY_MAX_BYTES
        || str_contains($body, "\0")) {
        return mp_community_refusal('invalid_body', 'The source script body is missing or exceeds the publication limit.');
    }
    if ($approvalState !== 'approved') {
        return mp_community_refusal('not_approved', 'The exact source script version is not approved.');
    }
    return ['ok' => true, 'reason' => 'eligible'];
}

/** Build a detached immutable publication snapshot from an eligible locked source row. */
function mp_community_publish_snapshot(
    array $script,
    $publisherTenantId,
    $actorId,
    string $publishedAt,
    string $approvalState
): array {
    $eligible = mp_community_publish_eligibility($script, $publisherTenantId, $approvalState);
    if (empty($eligible['ok'])) return $eligible;
    $publisher = mp_community_positive_id($publisherTenantId);
    $actor = mp_community_positive_id($actorId);
    if ($publisher === null || $actor === null || !mp_community_datetime_valid($publishedAt)) {
        return mp_community_refusal('invalid_publish_context', 'The publishing actor or timestamp is invalid.');
    }
    $risk = (string)$script['risk_level'];
    $snapshot = [
        'catalog_key' => mp_community_catalog_key($publisher, $script['id']),
        'publisher_tenant_id' => $publisher,
        'source_script_id' => (int)$script['id'],
        'source_script_version' => (int)$script['version'],
        'name' => (string)$script['name'],
        'description' => (string)$script['description'],
        'language' => (string)$script['language'],
        'platform' => (string)$script['platform'],
        'risk_level' => $risk,
        'review_required' => in_array($risk, ['medium', 'high'], true) ? 1 : 0,
        'body' => (string)$script['body'],
        'published_by' => $actor,
        'published_at' => $publishedAt,
        'withdrawn_by' => null,
        'withdrawn_at' => null,
    ];
    $snapshot['catalog_revision'] = mp_community_revision($snapshot);
    if ($snapshot['catalog_revision'] === '') {
        return mp_community_refusal('invalid_snapshot', 'The publication snapshot could not be constructed.');
    }
    return ['ok' => true, 'reason' => 'published', 'snapshot' => $snapshot];
}

/** Stable validation codes for an immutable publication; values and script bodies never enter problems. */
function mp_community_snapshot_problems(array $snapshot, bool $requirePublicationId = true): array
{
    $problems = [];
    $add = static function (string $problem) use (&$problems): void {
        if (count($problems) < 32 && !in_array($problem, $problems, true)) $problems[] = $problem;
    };

    if ($requirePublicationId && mp_community_positive_bigint($snapshot['id'] ?? null) === null) $add('invalid_publication_id');
    $publisher = mp_community_positive_id($snapshot['publisher_tenant_id'] ?? null);
    $source = mp_community_positive_id($snapshot['source_script_id'] ?? null);
    if ($publisher === null) $add('invalid_publisher_tenant_id');
    if ($source === null) $add('invalid_source_script_id');
    if (mp_community_positive_id($snapshot['source_script_version'] ?? null) === null) $add('invalid_source_script_version');
    if (mp_community_positive_id($snapshot['published_by'] ?? null) === null) $add('invalid_published_by');

    $key = $snapshot['catalog_key'] ?? null;
    if (!is_string($key) || preg_match('/^community_[0-9a-f]{32}$/D', $key) !== 1) {
        $add('invalid_catalog_key');
    } elseif ($publisher !== null && $source !== null
        && !hash_equals(mp_community_catalog_key($publisher, $source), $key)) {
        $add('catalog_key_mismatch');
    }

    $name = $snapshot['name'] ?? null;
    if (!is_string($name) || trim($name) === '' || mp_community_text_length($name) > MP_COMMUNITY_NAME_MAX_CHARS
        || str_contains($name, "\0")) $add('invalid_name');
    $description = $snapshot['description'] ?? null;
    if (!is_string($description) || mp_community_text_length($description) > MP_COMMUNITY_DESCRIPTION_MAX_CHARS
        || str_contains($description, "\0")) $add('invalid_description');
    $language = $snapshot['language'] ?? null;
    $platform = $snapshot['platform'] ?? null;
    if (!is_string($language) || !in_array($language, ['powershell', 'cmd'], true)) $add('invalid_language');
    if (!is_string($platform) || !in_array($platform, ['powershell', 'cmd'], true)
        || (is_string($language) && $platform !== $language)) $add('invalid_platform');
    $risk = $snapshot['risk_level'] ?? null;
    if (!is_string($risk) || !in_array($risk, ['low', 'medium', 'high'], true)) $add('invalid_risk');
    $review = mp_community_flag($snapshot['review_required'] ?? null);
    if ($review === null || (is_string($risk) && in_array($risk, ['low', 'medium', 'high'], true)
        && $review !== (in_array($risk, ['medium', 'high'], true) ? 1 : 0))) $add('invalid_review_required');
    $body = $snapshot['body'] ?? null;
    if (!is_string($body) || trim($body) === '' || strlen($body) > MP_COMMUNITY_BODY_MAX_BYTES
        || str_contains($body, "\0")) $add('invalid_body');
    if (!mp_community_datetime_valid($snapshot['published_at'] ?? null)) $add('invalid_published_at');

    if (array_key_exists('generated_by_ai', $snapshot)
        && mp_community_flag($snapshot['generated_by_ai']) !== 0) $add('invalid_generated_by_ai');
    if (array_key_exists('ai_review_status', $snapshot)
        && $snapshot['ai_review_status'] !== 'none') $add('invalid_ai_review_status');

    $withdrawnBy = $snapshot['withdrawn_by'] ?? null;
    $withdrawnAt = $snapshot['withdrawn_at'] ?? null;
    if (($withdrawnBy === null) !== ($withdrawnAt === null)
        || ($withdrawnBy !== null && (mp_community_positive_id($withdrawnBy) === null
            || !mp_community_datetime_valid($withdrawnAt)))) $add('invalid_withdrawal');
    if ($withdrawnAt !== null
        && mp_community_datetime_valid($withdrawnAt)
        && mp_community_datetime_valid($snapshot['published_at'] ?? null)
        && strcmp($withdrawnAt, (string)$snapshot['published_at']) < 0) {
        $add('invalid_withdrawal_order');
    }

    $revision = $snapshot['catalog_revision'] ?? null;
    if (!is_string($revision) || preg_match('/^[0-9a-f]{64}$/D', $revision) !== 1) {
        $add('invalid_catalog_revision');
    } else {
        $expected = mp_community_revision($snapshot);
        if ($expected === '' || !hash_equals($expected, $revision)) $add('catalog_revision_mismatch');
    }
    return $problems;
}

/** A publication is browse/import-visible only while exact, unwithdrawn, and owned by an active publisher. */
function mp_community_visibility(array $snapshot, string $publisherStatus): array
{
    if (mp_community_snapshot_problems($snapshot, true) !== []) {
        return mp_community_refusal('invalid_snapshot', 'The publication snapshot is invalid.');
    }
    if (($snapshot['withdrawn_at'] ?? null) !== null) {
        return mp_community_refusal('withdrawn', 'The publication has been withdrawn.');
    }
    if ($publisherStatus !== 'active') {
        return mp_community_refusal('publisher_inactive', 'The publishing tenant is not active.');
    }
    return ['ok' => true, 'reason' => 'visible'];
}

/**
 * Build one separate, append-only withdrawal-row payload without mutating the immutable publication.
 * Authorization mode is explicit: a publisher action must carry the matching tenant, while a platform
 * operator action must carry no tenant identity.  The later transactional adapter remains responsible for
 * proving that mode from the locked session/role and for inserting under the publication lock.
 */
function mp_community_withdrawal_plan(
    array $snapshot,
    string $actorMode,
    $actorTenantId,
    $actorId,
    string $withdrawnAt,
    string $reason
): array {
    if (mp_community_snapshot_problems($snapshot, true) !== []) {
        return mp_community_refusal('invalid_snapshot', 'The publication snapshot is invalid.');
    }
    $publisher = mp_community_positive_id($snapshot['publisher_tenant_id'] ?? null);
    $actorTenant = mp_community_positive_id($actorTenantId);
    $actor = mp_community_positive_id($actorId);
    if ($actorMode === 'publisher') {
        if ($publisher === null || $actorTenant === null || $actorTenant !== $publisher) {
            return mp_community_refusal('publication_not_owned', 'The publisher authorization does not match this publication.');
        }
    } elseif ($actorMode === 'platform_operator') {
        if ($actorTenantId !== null) {
            return mp_community_refusal('invalid_actor_mode', 'Platform-operator withdrawal cannot claim a tenant identity.');
        }
    } else {
        return mp_community_refusal('invalid_actor_mode', 'The withdrawal authorization mode is invalid.');
    }
    if ($actor === null || !mp_community_datetime_valid($withdrawnAt)
        || strcmp($withdrawnAt, (string)$snapshot['published_at']) < 0) {
        return mp_community_refusal('invalid_withdraw_context', 'The withdrawing actor or timestamp is invalid.');
    }
    $normalizedReason = trim($reason);
    if ($normalizedReason === '' || mp_community_text_length($normalizedReason) > MP_COMMUNITY_DESCRIPTION_MAX_CHARS
        || str_contains($normalizedReason, "\0")) {
        return mp_community_refusal('invalid_withdraw_reason', 'A bounded withdrawal reason is required.');
    }
    if (($snapshot['withdrawn_at'] ?? null) !== null) {
        return ['ok' => true, 'reason' => 'already_withdrawn', 'action' => 'none',
                'actor_mode' => $actorMode, 'record' => null];
    }
    $record = [
        'publication_id' => mp_community_positive_bigint($snapshot['id']),
        'catalog_key' => (string)$snapshot['catalog_key'],
        'catalog_revision' => (string)$snapshot['catalog_revision'],
        'publisher_tenant_id' => $publisher,
        'reason' => $normalizedReason,
        'withdrawn_by' => $actor,
        'withdrawn_at' => $withdrawnAt,
    ];
    return ['ok' => true, 'reason' => 'withdraw', 'action' => 'create',
            'actor_mode' => $actorMode, 'record' => $record];
}

/**
 * Build an inert private scripts-row payload.  A transactional adapter must lock/revalidate the publication
 * and target tenant before inserting this data; the payload intentionally contains no activation object.
 */
function mp_community_import_plan(
    array $snapshot,
    $targetTenantId,
    $actorId,
    string $importedAt,
    string $publisherStatus
): array {
    $target = mp_community_positive_id($targetTenantId);
    $actor = mp_community_positive_id($actorId);
    if ($target === null || $actor === null || !mp_community_datetime_valid($importedAt)) {
        return mp_community_refusal('invalid_import_context', 'The importing tenant, actor, or timestamp is invalid.');
    }
    $visible = mp_community_visibility($snapshot, $publisherStatus);
    if (empty($visible['ok'])) return $visible;
    $publisher = (int)$snapshot['publisher_tenant_id'];
    if ($target === $publisher) {
        return mp_community_refusal('same_tenant', 'A tenant cannot import its own publication.');
    }

    $row = [
        'tenant_id' => $target,
        'name' => (string)$snapshot['name'],
        'description' => (string)$snapshot['description'],
        'language' => (string)$snapshot['language'],
        'platform' => (string)$snapshot['platform'],
        'body' => (string)$snapshot['body'],
        'risk_level' => (string)$snapshot['risk_level'],
        'generated_by_ai' => 0,
        'ai_review_status' => 'none',
        'review_required' => (int)$snapshot['review_required'],
        'version' => 1,
        'run_count' => 0,
        'catalog_key' => (string)$snapshot['catalog_key'],
        'catalog_revision' => (string)$snapshot['catalog_revision'],
        'catalog_imported_at' => $importedAt,
        'community_publication_id' => mp_community_positive_bigint($snapshot['id']),
        'community_publisher_tenant_id' => $publisher,
        'created_by' => $actor,
    ];
    return ['ok' => true, 'reason' => 'create', 'action' => 'create', 'row' => $row];
}

/**
 * Exact immutable-publication match for one stored tenant-owned private copy.  Operational history fields
 * (`run_count`, creator, and timestamps) are deliberately outside this comparison.  The local version only
 * has to be a valid positive counter because a no-op save may have advanced it without changing copied bytes.
 */
function mp_community_imported_row_matches_snapshot(
    array $snapshot,
    array $row,
    $targetTenantId
): bool {
    $target = mp_community_positive_id($targetTenantId);
    $rowTenant = mp_community_positive_id($row['tenant_id'] ?? null);
    if ($target === null || $rowTenant !== $target
        || mp_community_positive_id($row['id'] ?? null) === null
        || mp_community_positive_id($row['version'] ?? null) === null
        || mp_community_snapshot_problems($snapshot, true) !== []
        || mp_community_provenance_state($row) !== 'valid') return false;

    $publication = mp_community_positive_bigint($snapshot['id'] ?? null);
    $rowPublication = mp_community_positive_bigint($row['community_publication_id'] ?? null);
    $publisher = mp_community_positive_id($snapshot['publisher_tenant_id'] ?? null);
    $rowPublisher = mp_community_positive_id($row['community_publisher_tenant_id'] ?? null);
    if ($publication === null || $rowPublication === null || (string)$publication !== (string)$rowPublication
        || $publisher === null || $rowPublisher !== $publisher) return false;

    foreach (['name', 'description', 'language', 'platform', 'body', 'risk_level'] as $field) {
        if (!array_key_exists($field, $row) || !is_string($row[$field])
            || $row[$field] !== $snapshot[$field]) return false;
    }
    $key = $row['catalog_key'] ?? null;
    $revision = $row['catalog_revision'] ?? null;
    return is_string($key) && hash_equals((string)$snapshot['catalog_key'], $key)
        && is_string($revision) && hash_equals((string)$snapshot['catalog_revision'], $revision)
        && mp_community_datetime_valid($row['catalog_imported_at'] ?? null)
        && mp_community_flag($row['generated_by_ai'] ?? null) === 0
        && ($row['ai_review_status'] ?? null) === 'none'
        && mp_community_flag($row['review_required'] ?? null)
            === mp_community_flag($snapshot['review_required'] ?? null);
}

/**
 * Plan one explicit forward-only replacement of an exact private copy by a newer immutable publication from
 * the same publisher/source lineage.  A later transactional adapter must lock and re-run this contract, use
 * the returned old provenance/version as compare-and-swap evidence, increment `version` exactly once, and
 * make every approval for the prior fingerprint stale without deleting append-only decision history.
 */
function mp_community_import_upgrade_plan(
    array $existingRow,
    array $existingSnapshot,
    array $targetSnapshot,
    $targetTenantId,
    $actorId,
    string $importedAt,
    string $publisherStatus
): array {
    $target = mp_community_positive_id($targetTenantId);
    $actor = mp_community_positive_id($actorId);
    if ($target === null || $actor === null || !mp_community_datetime_valid($importedAt)) {
        return mp_community_refusal(
            'invalid_upgrade_context',
            'The importing tenant, actor, or timestamp is invalid.'
        );
    }
    if (mp_community_snapshot_problems($existingSnapshot, true) !== []) {
        return mp_community_refusal(
            'invalid_existing_snapshot',
            'The existing publication snapshot is invalid.'
        );
    }
    if (mp_community_snapshot_problems($targetSnapshot, true) !== []) {
        return mp_community_refusal(
            'invalid_target_snapshot',
            'The replacement publication snapshot is invalid.'
        );
    }

    $targetPublisher = mp_community_positive_id($targetSnapshot['publisher_tenant_id'] ?? null);
    if ($targetPublisher === $target) {
        return mp_community_refusal('same_tenant', 'A tenant cannot import its own publication.');
    }
    if (!mp_community_imported_row_matches_snapshot($existingSnapshot, $existingRow, $target)) {
        return mp_community_refusal(
            'existing_copy_mismatch',
            'The private copy no longer exactly matches its imported publication.'
        );
    }

    $existingPublisher = mp_community_positive_id($existingSnapshot['publisher_tenant_id'] ?? null);
    $existingSource = mp_community_positive_id($existingSnapshot['source_script_id'] ?? null);
    $targetSource = mp_community_positive_id($targetSnapshot['source_script_id'] ?? null);
    if ($existingPublisher !== $targetPublisher || $existingSource !== $targetSource
        || !hash_equals((string)$existingSnapshot['catalog_key'], (string)$targetSnapshot['catalog_key'])) {
        return mp_community_refusal(
            'lineage_mismatch',
            'The replacement publication is not from the same source lineage.'
        );
    }

    $visible = mp_community_visibility($targetSnapshot, $publisherStatus);
    if (empty($visible['ok'])) return $visible;

    $existingPublication = mp_community_positive_bigint($existingSnapshot['id'] ?? null);
    $targetPublication = mp_community_positive_bigint($targetSnapshot['id'] ?? null);
    $samePublication = $existingPublication !== null && $targetPublication !== null
        && (string)$existingPublication === (string)$targetPublication;
    if ($samePublication
        && hash_equals((string)$existingSnapshot['catalog_revision'], (string)$targetSnapshot['catalog_revision'])) {
        if (!mp_community_imported_row_matches_snapshot($targetSnapshot, $existingRow, $target)) {
            return mp_community_refusal(
                'existing_copy_mismatch',
                'The private copy no longer exactly matches its imported publication.'
            );
        }
        return [
            'ok' => true,
            'reason' => 'up_to_date',
            'action' => 'none',
            'script_id' => mp_community_positive_id($existingRow['id']),
            'expected_version' => mp_community_positive_id($existingRow['version']),
            'changes' => null,
            'requires_approval_invalidation' => false,
        ];
    }

    $existingSourceVersion = mp_community_positive_id($existingSnapshot['source_script_version'] ?? null);
    $targetSourceVersion = mp_community_positive_id($targetSnapshot['source_script_version'] ?? null);
    if ($samePublication || $existingSourceVersion === null || $targetSourceVersion === null
        || $targetSourceVersion <= $existingSourceVersion) {
        return mp_community_refusal(
            'not_forward',
            'Only a newer publication from the same source lineage can replace this copy.'
        );
    }

    $scriptId = mp_community_positive_id($existingRow['id'] ?? null);
    $expectedVersion = mp_community_positive_id($existingRow['version'] ?? null);
    if ($expectedVersion === 4294967295) {
        return mp_community_refusal(
            'version_exhausted',
            'The private copy cannot advance to another version.'
        );
    }

    $changes = [
        'name' => (string)$targetSnapshot['name'],
        'description' => (string)$targetSnapshot['description'],
        'language' => (string)$targetSnapshot['language'],
        'platform' => (string)$targetSnapshot['platform'],
        'body' => (string)$targetSnapshot['body'],
        'risk_level' => (string)$targetSnapshot['risk_level'],
        'generated_by_ai' => 0,
        'ai_review_status' => 'none',
        'review_required' => (int)$targetSnapshot['review_required'],
        'catalog_key' => (string)$targetSnapshot['catalog_key'],
        'catalog_revision' => (string)$targetSnapshot['catalog_revision'],
        'catalog_imported_at' => $importedAt,
        'community_publication_id' => $targetPublication,
        'community_publisher_tenant_id' => $targetPublisher,
    ];
    return [
        'ok' => true,
        'reason' => 'upgrade',
        'action' => 'update',
        'script_id' => $scriptId,
        'target_tenant_id' => $target,
        'actor_id' => $actor,
        'expected_version' => $expectedVersion,
        'expected' => [
            'catalog_key' => (string)$existingSnapshot['catalog_key'],
            'catalog_revision' => (string)$existingSnapshot['catalog_revision'],
            'community_publication_id' => $existingPublication,
            'community_publisher_tenant_id' => $existingPublisher,
        ],
        'changes' => $changes,
        'requires_approval_invalidation' => true,
    ];
}

/** Community-specific provenance state; ordinary legacy and built-in catalog provenance is "absent". */
function mp_community_provenance_state(array $row): string
{
    $key = $row['catalog_key'] ?? null;
    $publication = $row['community_publication_id'] ?? null;
    $publisher = $row['community_publisher_tenant_id'] ?? null;
    $hasCommunityMarker = $publication !== null || $publisher !== null
        || (is_string($key) && str_starts_with($key, 'community_'));
    if (!$hasCommunityMarker) return 'absent';

    $tenant = mp_community_positive_id($row['tenant_id'] ?? null);
    $publicationId = mp_community_positive_bigint($publication);
    $publisherId = mp_community_positive_id($publisher);
    $revision = $row['catalog_revision'] ?? null;
    $importedAt = $row['catalog_imported_at'] ?? null;
    if ($tenant === null || $publicationId === null || $publisherId === null || $tenant === $publisherId
        || !is_string($key) || preg_match('/^community_[0-9a-f]{32}$/D', $key) !== 1
        || !is_string($revision) || preg_match('/^[0-9a-f]{64}$/D', $revision) !== 1
        || !mp_community_datetime_valid($importedAt)) return 'malformed';
    return 'valid';
}

function mp_community_provenance_valid(array $row): bool
{
    return mp_community_provenance_state($row) === 'valid';
}
