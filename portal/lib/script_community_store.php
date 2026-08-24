<?php
/**
 * Closed transactional adapter for tenant-to-tenant Script Community sharing.
 *
 * This module only reads/writes the private `scripts` library, immutable community publication
 * snapshots, terminal withdrawal evidence, approval decisions, tenant/user authority, and the audit
 * ledger. Its bounded read APIs are consumed only by admin GET review pages, and each mutation is exposed
 * only through its matching reviewed POST action. It creates no execution, schedule, automation, job,
 * agent call, or schema change.
 * Imported rows are deliberately inert library content.
 */
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/script_catalog.php';
require_once __DIR__ . '/script_audit.php';
require_once __DIR__ . '/script_community.php';
require_once __DIR__ . '/automation_approval.php';

/** Fixed outward failures. Driver text and caller-controlled material never leave this adapter. */
function mp_community_store_refusal(string $reason): array
{
    $messages = [
        'invalid_request' => 'The community-library request is invalid.',
        'transaction_active' => 'The community-library operation requires its own transaction.',
        'tenant_mismatch' => 'The requested tenant does not match the active tenant scope.',
        'tenant_inactive' => 'The tenant is not active.',
        'actor_not_admin' => 'An active tenant administrator is required.',
        'source_missing' => 'The source script is unavailable.',
        'stale_source' => 'The source script changed before publication.',
        'publication_missing' => 'The publication is unavailable.',
        'publication_not_owned' => 'The publication is not owned by this tenant.',
        'revision_mismatch' => 'The publication revision changed.',
        'source_withdrawn' => 'This source version was already withdrawn.',
        'not_visible' => 'The publication is not visible to this tenant.',
        'catalog_conflict' => 'A different local script already uses this community identity.',
        'name_conflict' => 'A different local script already uses this name.',
        'upgrade_required' => 'A linked local copy exists and requires a confirmed upgrade.',
        'local_copy_missing' => 'The local community copy is unavailable.',
        'stale_local' => 'The local community copy changed.',
        'confirmation_required' => 'A confirmed upgrade is required.',
        'approval_not_stale' => 'The prior approval did not become stale.',
        'storage_unavailable' => 'Community-library storage is unavailable.',
    ];
    return ['ok' => false, 'reason' => $reason, 'error' => $messages[$reason] ?? $messages['storage_unavailable']];
}

/** Canonical positive INT UNSIGNED request value. */
function mp_community_store_int_id($value): ?int
{
    return mp_community_positive_id($value);
}

/** Canonical positive BIGINT UNSIGNED request value, normalized to a decimal string for PDO. */
function mp_community_store_bigint($value): ?string
{
    $id = mp_community_positive_bigint($value);
    return $id === null ? null : (string)$id;
}

/** Numeric comparison for canonical unsigned BIGINT decimal strings. */
function mp_community_store_bigint_compare(string $left, string $right): int
{
    $length = strlen($left) <=> strlen($right);
    return $length !== 0 ? $length : strcmp($left, $right);
}

/** Run one mutation in a transaction owned exclusively by this adapter. */
function mp_community_store_mutation(PDO $pdo, callable $write): array
{
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    try {
        if (!$pdo->beginTransaction() || !$pdo->inTransaction()) {
            throw new RuntimeException('community transaction unavailable');
        }
        $result = $write();
        if (!is_array($result)) throw new RuntimeException('community result unavailable');
        if (empty($result['ok'])) {
            $pdo->rollBack();
            return $result;
        }
        if (!$pdo->commit()) throw new RuntimeException('community commit unavailable');
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $ignored) {}
        }
        return mp_community_store_refusal('storage_unavailable');
    }
}

/** Run one bounded, consistent read without accepting an ambient transaction. */
function mp_community_store_read(PDO $pdo, callable $read): array
{
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    try {
        if (!$pdo->beginTransaction() || !$pdo->inTransaction()) {
            throw new RuntimeException('community read transaction unavailable');
        }
        $result = $read();
        if (!is_array($result)) throw new RuntimeException('community read result unavailable');
        if (!$pdo->commit()) throw new RuntimeException('community read commit unavailable');
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $ignored) {}
        }
        return mp_community_store_refusal('storage_unavailable');
    }
}

/** Lock tenant registry rows one at a time in ascending numeric order. */
function mp_community_store_lock_tenants(PDO $pdo, array $tenantIds): array
{
    $ids = [];
    foreach ($tenantIds as $value) {
        $id = mp_community_store_int_id($value);
        if ($id === null) return mp_community_store_refusal('invalid_request');
        $ids[$id] = $id;
    }
    sort($ids, SORT_NUMERIC);
    $rows = [];
    $statement = $pdo->prepare('SELECT id, status FROM tenants WHERE id=? FOR UPDATE');
    foreach ($ids as $id) {
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!is_array($row) || mp_community_store_int_id($row['id'] ?? null) !== $id) {
            return mp_community_store_refusal('tenant_inactive');
        }
        $rows[$id] = $row;
    }
    return ['ok' => true, 'reason' => 'tenants_locked', 'rows' => $rows];
}

/** Recheck an actor as an active administrator of the exact tenant while holding the user row. */
function mp_community_store_lock_admin(PDO $pdo, int $tenantId, int $actorId, bool $forUpdate = true): array
{
    $statement = $forUpdate
        ? tenant_prepare(
            $pdo,
            'SELECT id, tenant_id, role, is_active FROM users WHERE tenant_id=? AND id=? FOR UPDATE',
            $tenantId
        )
        : tenant_prepare(
            $pdo,
            'SELECT id, tenant_id, role, is_active FROM users WHERE tenant_id=? AND id=?',
            $tenantId
        );
    $statement->execute([$tenantId, $actorId]);
    $row = $statement->fetch();
    if (!is_array($row)
        || mp_community_store_int_id($row['id'] ?? null) !== $actorId
        || mp_community_store_int_id($row['tenant_id'] ?? null) !== $tenantId
        || ($row['role'] ?? null) !== 'admin'
        || mp_community_flag($row['is_active'] ?? null) !== 1) {
        return mp_community_store_refusal('actor_not_admin');
    }
    return ['ok' => true, 'reason' => 'admin_locked', 'row' => $row];
}

/** Browser reads do not take an actor parameter: derive it from the authenticated user and recheck it. */
function mp_community_store_current_actor_id(): ?int
{
    if (!function_exists('current_user')) return null;
    try { $user = current_user(); } catch (Throwable $e) { return null; }
    return is_array($user) ? mp_community_store_int_id($user['id'] ?? null) : null;
}

/** Cheap authority precheck before an operation performs immutable/publication lock-set hints. */
function mp_community_store_precheck_admin(PDO $pdo, int $tenantId, int $actorId): array
{
    $tenant = $pdo->prepare('SELECT status FROM tenants WHERE id=?');
    $tenant->execute([$tenantId]);
    if ($tenant->fetchColumn() !== 'active') return mp_community_store_refusal('tenant_inactive');
    return mp_community_store_lock_admin($pdo, $tenantId, $actorId, false);
}

/** Recheck tenant status for a consistent read. */
function mp_community_store_read_tenant(PDO $pdo, int $tenantId): array
{
    $statement = $pdo->prepare('SELECT id, status FROM tenants WHERE id=? FOR SHARE');
    $statement->execute([$tenantId]);
    $row = $statement->fetch();
    if (!is_array($row) || ($row['status'] ?? null) !== 'active') {
        return mp_community_store_refusal('tenant_inactive');
    }
    $actorId = mp_community_store_current_actor_id();
    if ($actorId === null) return mp_community_store_refusal('actor_not_admin');
    $actor = tenant_prepare(
        $pdo,
        'SELECT id, tenant_id, role, is_active FROM users WHERE tenant_id=? AND id=? FOR SHARE',
        $tenantId
    );
    $actor->execute([$tenantId, $actorId]);
    $row = $actor->fetch();
    if (!is_array($row)
        || mp_community_store_int_id($row['tenant_id'] ?? null) !== $tenantId
        || ($row['role'] ?? null) !== 'admin'
        || mp_community_flag($row['is_active'] ?? null) !== 1) {
        return mp_community_store_refusal('actor_not_admin');
    }
    return ['ok' => true, 'reason' => 'admin_read_locked', 'row' => $row];
}

/** Publication ownership hint used only to establish the sorted tenant-lock set; rechecked under lock. */
function mp_community_store_publication_hint(PDO $pdo, string $publicationId): ?int
{
    $statement = $pdo->prepare(
        'SELECT publisher_tenant_id FROM script_community_publications WHERE id=?'
    );
    $statement->execute([$publicationId]);
    $value = $statement->fetchColumn();
    return $value === false ? null : mp_community_store_int_id($value);
}

/** Lock one immutable publication by its canonical BIGINT identity. */
function mp_community_store_lock_publication(PDO $pdo, string $publicationId): ?array
{
    $statement = $pdo->prepare(
        'SELECT id, catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
                source_script_version, name, description, language, platform, risk_level,
                review_required, body, published_by, published_at
           FROM script_community_publications WHERE id=? FOR UPDATE'
    );
    $statement->execute([$publicationId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** Lock the terminal withdrawal row/range and attach its paired evidence to a publication snapshot. */
function mp_community_store_attach_withdrawal(PDO $pdo, array $publication, bool $forUpdate = true): array
{
    $statement = $forUpdate
        ? $pdo->prepare(
            'SELECT publication_id, catalog_key, catalog_revision, publisher_tenant_id,
                    reason, withdrawn_by, withdrawn_at
               FROM script_community_withdrawals WHERE publication_id=? FOR UPDATE'
        )
        : $pdo->prepare(
            'SELECT publication_id, catalog_key, catalog_revision, publisher_tenant_id,
                    reason, withdrawn_by, withdrawn_at
               FROM script_community_withdrawals WHERE publication_id=?'
        );
    $statement->execute([(string)$publication['id']]);
    $withdrawal = $statement->fetch();
    if (is_array($withdrawal)) {
        $publicationId = mp_community_store_bigint($publication['id'] ?? null);
        $withdrawalId = mp_community_store_bigint($withdrawal['publication_id'] ?? null);
        $publisher = mp_community_store_int_id($publication['publisher_tenant_id'] ?? null);
        $withdrawalPublisher = mp_community_store_int_id($withdrawal['publisher_tenant_id'] ?? null);
        $reason = $withdrawal['reason'] ?? null;
        if ($publicationId === null || $withdrawalId !== $publicationId
            || $publisher === null || $withdrawalPublisher !== $publisher
            || !is_string($publication['catalog_key'] ?? null)
            || !is_string($withdrawal['catalog_key'] ?? null)
            || !hash_equals($publication['catalog_key'], $withdrawal['catalog_key'])
            || !is_string($publication['catalog_revision'] ?? null)
            || !is_string($withdrawal['catalog_revision'] ?? null)
            || !hash_equals($publication['catalog_revision'], $withdrawal['catalog_revision'])
            || !is_string($reason) || trim($reason) === '' || trim($reason) !== $reason
            || mp_community_text_length($reason) > MP_COMMUNITY_DESCRIPTION_MAX_CHARS
            || str_contains($reason, "\0")
            || !mp_community_datetime_valid($withdrawal['withdrawn_at'] ?? null)
            || !mp_community_datetime_valid($publication['published_at'] ?? null)
            || strcmp((string)$withdrawal['withdrawn_at'], (string)$publication['published_at']) < 0) {
            throw new RuntimeException('community withdrawal evidence mismatch');
        }
    }
    $publication['withdrawn_by'] = is_array($withdrawal) ? $withdrawal['withdrawn_by'] : null;
    $publication['withdrawn_at'] = is_array($withdrawal) ? $withdrawal['withdrawn_at'] : null;
    $publication['_withdrawal'] = is_array($withdrawal) ? $withdrawal : null;
    return $publication;
}

/** Read a publication and withdrawal in the caller's consistent-read transaction. */
function mp_community_store_read_publication(PDO $pdo, string $publicationId): ?array
{
    $statement = $pdo->prepare(
        'SELECT p.id, p.catalog_key, p.catalog_revision, p.publisher_tenant_id, p.source_script_id,
                p.source_script_version, p.name, p.description, p.language, p.platform, p.risk_level,
                p.review_required, p.body, p.published_by, p.published_at,
                t.status AS publisher_status, w.withdrawn_by, w.withdrawn_at
           FROM script_community_publications p
           JOIN tenants t ON t.id=p.publisher_tenant_id
           LEFT JOIN script_community_withdrawals w ON w.publication_id=p.id
          WHERE p.id=?'
    );
    $statement->execute([$publicationId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** Lock one exact tenant-owned source/private-copy row through the tenancy seam. */
function mp_community_store_lock_script(PDO $pdo, int $tenantId, int $scriptId): ?array
{
    $statement = tenant_prepare(
        $pdo,
        'SELECT * FROM scripts WHERE tenant_id=? AND id=? FOR UPDATE',
        $tenantId
    );
    $statement->execute([$tenantId, $scriptId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** Exact local-script pre-read used only to establish the upgrade lock set; rechecked under lock. */
function mp_community_store_script_hint(PDO $pdo, int $tenantId, int $scriptId): ?array
{
    $statement = tenant_prepare(
        $pdo,
        'SELECT id, tenant_id, community_publication_id FROM scripts WHERE tenant_id=? AND id=?',
        $tenantId
    );
    $statement->execute([$tenantId, $scriptId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** Same-transaction, tenant-required audit evidence containing identifiers/counts only. */
function mp_community_store_audit(
    PDO $pdo,
    int $tenantId,
    int $actorId,
    string $action,
    array $identifiers
): void {
    $parts = [];
    foreach ($identifiers as $key => $value) {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', (string)$key) !== 1) {
            throw new RuntimeException('invalid community audit key');
        }
        if (is_int($value)) {
            if ($value < 0) throw new RuntimeException('invalid community audit value');
            $encoded = (string)$value;
        } elseif (is_string($value) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            $encoded = $value;
        } else {
            throw new RuntimeException('invalid community audit value');
        }
        $parts[] = $key . '=' . $encoded;
    }
    mp_audit_write($pdo, $tenantId, $actorId, null, $action, implode(' ', $parts), client_ip(), true);
}

/** Validate an existing source-version publication against the still-locked source bytes. */
function mp_community_store_existing_publication_matches(array $publication, array $source): bool
{
    if (mp_community_snapshot_problems($publication, true) !== []) return false;
    $rebuilt = mp_community_publish_snapshot(
        $source,
        $publication['publisher_tenant_id'] ?? null,
        $publication['published_by'] ?? null,
        (string)($publication['published_at'] ?? ''),
        MP_APPROVAL_APPROVED
    );
    $expected = $rebuilt['snapshot'] ?? null;
    if (!is_array($expected)) return false;
    foreach ($expected as $field => $value) {
        if ($field === 'withdrawn_by' || $field === 'withdrawn_at') continue;
        if (!array_key_exists($field, $publication) || (string)$publication[$field] !== (string)$value) {
            return false;
        }
    }
    return true;
}

/** Publish one exact, approved, tenant-owned human-authored script version. */
function mp_community_publish(
    PDO $pdo,
    int $sourceId,
    int $actorId,
    string $expectedSourceFingerprint
): array {
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    if (mp_community_store_int_id($sourceId) === null
        || mp_community_store_int_id($actorId) === null
        || preg_match('/^[0-9a-f]{64}$/D', $expectedSourceFingerprint) !== 1) {
        return mp_community_store_refusal('invalid_request');
    }
    if (mp_community_store_current_actor_id() !== $actorId) {
        return mp_community_store_refusal('actor_not_admin');
    }

    return mp_community_store_mutation($pdo, static function () use (
        $pdo, $tenantId, $sourceId, $actorId, $expectedSourceFingerprint
    ): array {
        $tenants = mp_community_store_lock_tenants($pdo, [$tenantId]);
        if (empty($tenants['ok']) || ($tenants['rows'][$tenantId]['status'] ?? null) !== 'active') {
            return mp_community_store_refusal('tenant_inactive');
        }
        $admin = mp_community_store_lock_admin($pdo, $tenantId, $actorId);
        if (empty($admin['ok'])) return $admin;
        $source = mp_community_store_lock_script($pdo, $tenantId, $sourceId);
        if ($source === null) return mp_community_store_refusal('source_missing');

        $decisions = mp_lock_decisions($pdo, 'script', $sourceId);
        $fingerprint = automation_approval_script_fingerprint($source);
        if ($fingerprint === '' || !hash_equals($expectedSourceFingerprint, $fingerprint)) {
            return mp_community_store_refusal('stale_source');
        }
        $approvalState = automation_approval_script_state($source, $decisions);
        $eligibility = mp_community_publish_eligibility($source, $tenantId, $approvalState);
        if (empty($eligibility['ok'])) return $eligibility;
        $riskSignals = mp_script_risk_signals((string)$source['body']);
        $existingStatement = $pdo->prepare(
            'SELECT id, catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
                    source_script_version, name, description, language, platform, risk_level,
                    review_required, body, published_by, published_at
               FROM script_community_publications
              WHERE publisher_tenant_id=? AND source_script_id=? AND source_script_version=? FOR UPDATE'
        );
        $existingStatement->execute([$tenantId, $sourceId, (int)$source['version']]);
        $existing = $existingStatement->fetch();
        if (is_array($existing)) {
            $existing = mp_community_store_attach_withdrawal($pdo, $existing);
            if (!mp_community_store_existing_publication_matches($existing, $source)) {
                return mp_community_store_refusal('storage_unavailable');
            }
            if (($existing['withdrawn_at'] ?? null) !== null) {
                return mp_community_store_refusal('source_withdrawn');
            }
            return [
                'ok' => true,
                'reason' => 'already_published',
                'publication_id' => mp_community_store_bigint($existing['id']),
                'catalog_revision' => (string)$existing['catalog_revision'],
                'risk_signals' => $riskSignals,
            ];
        }

        $publishedAt = gmdate('Y-m-d H:i:s');
        $plan = mp_community_publish_snapshot($source, $tenantId, $actorId, $publishedAt, $approvalState);
        if (empty($plan['ok']) || !is_array($plan['snapshot'] ?? null)) return $plan;
        $snapshot = $plan['snapshot'];
        $insert = $pdo->prepare(
            'INSERT INTO script_community_publications
                (catalog_key,catalog_revision,publisher_tenant_id,source_script_id,source_script_version,
                 name,description,language,platform,risk_level,review_required,body,published_by,published_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $insert->execute([
            $snapshot['catalog_key'], $snapshot['catalog_revision'], $snapshot['publisher_tenant_id'],
            $snapshot['source_script_id'], $snapshot['source_script_version'], $snapshot['name'],
            $snapshot['description'], $snapshot['language'], $snapshot['platform'], $snapshot['risk_level'],
            $snapshot['review_required'], $snapshot['body'], $snapshot['published_by'], $snapshot['published_at'],
        ]);
        if ($insert->rowCount() !== 1) throw new RuntimeException('community publication insert failed');
        $publicationId = mp_community_store_bigint($pdo->lastInsertId());
        if ($publicationId === null) throw new RuntimeException('community publication id unavailable');
        $stored = mp_community_store_lock_publication($pdo, $publicationId);
        if ($stored === null) throw new RuntimeException('community publication readback unavailable');
        $stored = mp_community_store_attach_withdrawal($pdo, $stored);
        if (!mp_community_store_existing_publication_matches($stored, $source)
            || !hash_equals((string)$snapshot['catalog_revision'], (string)$stored['catalog_revision'])) {
            throw new RuntimeException('community publication readback mismatch');
        }
        mp_community_store_audit($pdo, $tenantId, $actorId, 'community_script_publish', [
            'publication_id' => $publicationId,
            'source_script_id' => $sourceId,
            'source_version' => (int)$source['version'],
        ]);
        return [
            'ok' => true,
            'reason' => 'published',
            'publication_id' => $publicationId,
            'catalog_revision' => (string)$stored['catalog_revision'],
            'risk_signals' => $riskSignals,
        ];
    });
}

/** Publisher-owned terminal withdrawal. There is deliberately no platform-operator mode here. */
function mp_community_withdraw(
    PDO $pdo,
    int|string $publicationId,
    int $actorId,
    string $expectedRevision,
    string $reason
): array {
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $publication = mp_community_store_bigint($publicationId);
    if ($publication === null || mp_community_store_int_id($actorId) === null
        || preg_match('/^[0-9a-f]{64}$/D', $expectedRevision) !== 1) {
        return mp_community_store_refusal('invalid_request');
    }
    if (mp_community_store_current_actor_id() !== $actorId) {
        return mp_community_store_refusal('actor_not_admin');
    }

    return mp_community_store_mutation($pdo, static function () use (
        $pdo, $tenantId, $publication, $actorId, $expectedRevision, $reason
    ): array {
        $tenants = mp_community_store_lock_tenants($pdo, [$tenantId]);
        if (empty($tenants['ok']) || ($tenants['rows'][$tenantId]['status'] ?? null) !== 'active') {
            return mp_community_store_refusal('tenant_inactive');
        }
        $admin = mp_community_store_lock_admin($pdo, $tenantId, $actorId);
        if (empty($admin['ok'])) return $admin;
        $snapshot = mp_community_store_lock_publication($pdo, $publication);
        if ($snapshot === null) return mp_community_store_refusal('not_visible');
        if (mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null) !== $tenantId) {
            return mp_community_store_refusal('not_visible');
        }
        $snapshot = mp_community_store_attach_withdrawal($pdo, $snapshot);
        if (mp_community_snapshot_problems($snapshot, true) !== []) {
            return mp_community_store_refusal('storage_unavailable');
        }
        if (!hash_equals($expectedRevision, (string)$snapshot['catalog_revision'])) {
            return mp_community_store_refusal('revision_mismatch');
        }
        $plan = mp_community_withdrawal_plan(
            $snapshot, 'publisher', $tenantId, $actorId, gmdate('Y-m-d H:i:s'), $reason
        );
        if (empty($plan['ok'])) return $plan;
        if (($plan['action'] ?? null) === 'none') {
            return ['ok' => true, 'reason' => 'already_withdrawn', 'publication_id' => $publication];
        }
        $record = $plan['record'] ?? null;
        if (!is_array($record)) throw new RuntimeException('community withdrawal plan unavailable');
        $insert = $pdo->prepare(
            'INSERT INTO script_community_withdrawals
                (publication_id,catalog_key,catalog_revision,publisher_tenant_id,reason,withdrawn_by,withdrawn_at)
             VALUES (?,?,?,?,?,?,?)'
        );
        $insert->execute([
            (string)$record['publication_id'], $record['catalog_key'], $record['catalog_revision'],
            $record['publisher_tenant_id'], $record['reason'], $record['withdrawn_by'], $record['withdrawn_at'],
        ]);
        if ($insert->rowCount() !== 1) throw new RuntimeException('community withdrawal insert failed');
        $stored = mp_community_store_attach_withdrawal($pdo, $snapshot);
        $withdrawal = $stored['_withdrawal'] ?? null;
        if (!is_array($withdrawal)
            || !hash_equals((string)$record['catalog_revision'], (string)$withdrawal['catalog_revision'])
            || (string)$record['publication_id'] !== (string)$withdrawal['publication_id']) {
            throw new RuntimeException('community withdrawal readback mismatch');
        }
        mp_community_store_audit($pdo, $tenantId, $actorId, 'community_script_withdraw', [
            'publication_id' => $publication,
        ]);
        return ['ok' => true, 'reason' => 'withdrawn', 'publication_id' => $publication];
    });
}

/** Safe browse summary: script body and actor/source identifiers are intentionally omitted. */
function mp_community_store_summary(array $snapshot): array
{
    return [
        'id' => mp_community_store_bigint($snapshot['id'] ?? null),
        'catalog_key' => (string)$snapshot['catalog_key'],
        'catalog_revision' => (string)$snapshot['catalog_revision'],
        'publisher_tenant_id' => mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null),
        'source_script_version' => mp_community_store_int_id($snapshot['source_script_version'] ?? null),
        'name' => (string)$snapshot['name'],
        'description' => (string)$snapshot['description'],
        'language' => (string)$snapshot['language'],
        'platform' => (string)$snapshot['platform'],
        'risk_level' => (string)$snapshot['risk_level'],
        'review_required' => (int)$snapshot['review_required'],
        'risk_signals' => mp_script_risk_signals((string)$snapshot['body']),
        'published_at' => (string)$snapshot['published_at'],
    ];
}

/**
 * Whitelisted publisher-owned review material. The caller must first attach and validate the
 * withdrawal evidence. Actor identifiers never leave this adapter through a Mine read.
 */
function mp_community_store_owned_view(array $snapshot, bool $includeBody): array
{
    if (mp_community_snapshot_problems($snapshot, true) !== []) {
        throw new RuntimeException('community owned snapshot invalid');
    }
    $withdrawal = $snapshot['_withdrawal'] ?? null;
    $withdrawn = ($snapshot['withdrawn_at'] ?? null) !== null;
    if ($withdrawn !== is_array($withdrawal)) {
        throw new RuntimeException('community owned withdrawal evidence unavailable');
    }
    $withdrawalReason = null;
    if ($withdrawn) {
        $withdrawalReason = $withdrawal['reason'] ?? null;
        if (!is_string($withdrawalReason) || trim($withdrawalReason) !== $withdrawalReason
            || strcmp((string)$snapshot['withdrawn_at'], (string)$snapshot['published_at']) < 0) {
            throw new RuntimeException('community owned withdrawal evidence invalid');
        }
    }

    $view = [
        'id' => mp_community_store_bigint($snapshot['id'] ?? null),
        'catalog_key' => (string)$snapshot['catalog_key'],
        'catalog_revision' => (string)$snapshot['catalog_revision'],
        'publisher_tenant_id' => mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null),
        'source_script_id' => mp_community_store_int_id($snapshot['source_script_id'] ?? null),
        'source_script_version' => mp_community_store_int_id($snapshot['source_script_version'] ?? null),
        'name' => (string)$snapshot['name'],
        'description' => (string)$snapshot['description'],
        'language' => (string)$snapshot['language'],
        'platform' => (string)$snapshot['platform'],
        'risk_level' => (string)$snapshot['risk_level'],
        'review_required' => (int)$snapshot['review_required'],
        'risk_signals' => mp_script_risk_signals((string)$snapshot['body']),
        'published_at' => (string)$snapshot['published_at'],
        'withdrawn' => $withdrawn,
        'withdrawn_at' => $withdrawn ? (string)$snapshot['withdrawn_at'] : null,
    ];
    if ($includeBody) {
        $view['body'] = (string)$snapshot['body'];
        $view['withdrawal_reason'] = $withdrawalReason;
    }
    return $view;
}

/** List this tenant's active and withdrawn publications with unsigned-BIGINT keyset pagination. */
function mp_community_mine(PDO $pdo, int|string|null $beforeId = null, int $limit = 20): array
{
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $before = $beforeId === null ? null : mp_community_store_bigint($beforeId);
    if (($beforeId !== null && $before === null) || $limit < 1 || $limit > 50) {
        return mp_community_store_refusal('invalid_request');
    }

    return mp_community_store_read($pdo, static function () use ($pdo, $tenantId, $before, $limit): array {
        $authority = mp_community_store_read_tenant($pdo, $tenantId);
        if (empty($authority['ok'])) return $authority;
        if ($before === null) {
            $statement = $pdo->prepare(
                'SELECT id, catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
                        source_script_version, name, description, language, platform, risk_level,
                        review_required, body, published_by, published_at
                   FROM script_community_publications
                  WHERE publisher_tenant_id=?
                  ORDER BY id DESC LIMIT 51'
            );
            $statement->execute([$tenantId]);
        } else {
            $statement = $pdo->prepare(
                'SELECT id, catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
                        source_script_version, name, description, language, platform, risk_level,
                        review_required, body, published_by, published_at
                   FROM script_community_publications
                  WHERE publisher_tenant_id=? AND id<?
                  ORDER BY id DESC LIMIT 51'
            );
            $statement->execute([$tenantId, $before]);
        }
        $rows = $statement->fetchAll();
        if (!is_array($rows)) throw new RuntimeException('community Mine rows unavailable');

        $validated = [];
        foreach ($rows as $row) {
            if (!is_array($row)
                || mp_community_store_int_id($row['publisher_tenant_id'] ?? null) !== $tenantId) {
                throw new RuntimeException('community Mine ownership mismatch');
            }
            $snapshot = mp_community_store_attach_withdrawal($pdo, $row, false);
            if (mp_community_snapshot_problems($snapshot, true) !== []) {
                throw new RuntimeException('community Mine snapshot invalid');
            }
            $validated[] = $snapshot;
        }

        $hasMore = count($validated) > $limit;
        $items = [];
        foreach (array_slice($validated, 0, $limit) as $snapshot) {
            $items[] = mp_community_store_owned_view($snapshot, false);
        }
        $next = $hasMore && $items !== []
            ? (string)$items[count($items) - 1]['id']
            : null;
        return ['ok' => true, 'reason' => 'listed', 'items' => $items, 'next_before_id' => $next];
    });
}

/** Return one owned frozen publication, including body and validated withdrawal reason for review. */
function mp_community_mine_detail(PDO $pdo, int|string $publicationId): array
{
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $publication = mp_community_store_bigint($publicationId);
    if ($publication === null) return mp_community_store_refusal('invalid_request');

    return mp_community_store_read($pdo, static function () use ($pdo, $tenantId, $publication): array {
        $authority = mp_community_store_read_tenant($pdo, $tenantId);
        if (empty($authority['ok'])) return $authority;
        $snapshot = mp_community_store_read_publication($pdo, $publication);
        if ($snapshot === null
            || mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null) !== $tenantId) {
            return mp_community_store_refusal('not_visible');
        }
        $snapshot = mp_community_store_attach_withdrawal($pdo, $snapshot, false);
        if (mp_community_snapshot_problems($snapshot, true) !== []) {
            throw new RuntimeException('community Mine detail invalid');
        }
        return [
            'ok' => true,
            'reason' => 'owned',
            'publication' => mp_community_store_owned_view($snapshot, true),
        ];
    });
}

/** Browse active, unwithdrawn, other-tenant publications with unsigned-BIGINT keyset pagination. */
function mp_community_browse(PDO $pdo, int|string|null $beforeId = null, int $limit = 20): array
{
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $before = $beforeId === null ? null : mp_community_store_bigint($beforeId);
    if (($beforeId !== null && $before === null) || $limit < 1 || $limit > 50) {
        return mp_community_store_refusal('invalid_request');
    }

    return mp_community_store_read($pdo, static function () use ($pdo, $tenantId, $before, $limit): array {
        $authority = mp_community_store_read_tenant($pdo, $tenantId);
        if (empty($authority['ok'])) return $authority;
        $items = [];
        $cursor = $before;
        $next = null;
        $batchLimit = 100;
        for ($batch = 0; $batch < 5 && count($items) < $limit; $batch++) {
            if ($cursor === null) {
                $statement = $pdo->prepare(
                    'SELECT p.id, p.catalog_key, p.catalog_revision, p.publisher_tenant_id,
                            p.source_script_id, p.source_script_version, p.name, p.description,
                            p.language, p.platform, p.risk_level, p.review_required, p.body,
                            p.published_by, p.published_at, t.status AS publisher_status,
                            NULL AS withdrawn_by, NULL AS withdrawn_at
                       FROM script_community_publications p
                       JOIN tenants t ON t.id=p.publisher_tenant_id
                       LEFT JOIN script_community_withdrawals w ON w.publication_id=p.id
                      WHERE p.publisher_tenant_id<>? AND t.status=\'active\'
                        AND w.publication_id IS NULL
                      ORDER BY p.id DESC LIMIT 100'
                );
                $statement->execute([$tenantId]);
            } else {
                $statement = $pdo->prepare(
                    'SELECT p.id, p.catalog_key, p.catalog_revision, p.publisher_tenant_id,
                            p.source_script_id, p.source_script_version, p.name, p.description,
                            p.language, p.platform, p.risk_level, p.review_required, p.body,
                            p.published_by, p.published_at, t.status AS publisher_status,
                            NULL AS withdrawn_by, NULL AS withdrawn_at
                       FROM script_community_publications p
                       JOIN tenants t ON t.id=p.publisher_tenant_id
                       LEFT JOIN script_community_withdrawals w ON w.publication_id=p.id
                      WHERE p.publisher_tenant_id<>? AND t.status=\'active\'
                        AND w.publication_id IS NULL AND p.id<?
                      ORDER BY p.id DESC LIMIT 100'
                );
                $statement->execute([$tenantId, $cursor]);
            }
            $rows = $statement->fetchAll();
            if (!is_array($rows) || $rows === []) { $next = null; break; }
            $unprocessedRowsRemain = false;
            foreach ($rows as $index => $row) {
                if (!is_array($row)) continue;
                $rowId = mp_community_store_bigint($row['id'] ?? null);
                if ($rowId !== null) { $cursor = $rowId; $next = $rowId; }
                if (mp_community_visibility($row, (string)$row['publisher_status'])['ok'] ?? false) {
                    $items[] = mp_community_store_summary($row);
                    if (count($items) >= $limit) {
                        $unprocessedRowsRemain = $index < count($rows) - 1;
                        break;
                    }
                }
            }
            if ($unprocessedRowsRemain) break;
            if (count($rows) < $batchLimit) { $next = null; break; }
        }
        return ['ok' => true, 'reason' => 'browsed', 'items' => $items, 'next_before_id' => $next];
    });
}

/** Visible detail returns frozen review material, never publisher-private user/source identifiers. */
function mp_community_detail(PDO $pdo, int|string $publicationId): array
{
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $publication = mp_community_store_bigint($publicationId);
    if ($publication === null) return mp_community_store_refusal('invalid_request');
    return mp_community_store_read($pdo, static function () use ($pdo, $tenantId, $publication): array {
        $authority = mp_community_store_read_tenant($pdo, $tenantId);
        if (empty($authority['ok'])) return $authority;
        $snapshot = mp_community_store_read_publication($pdo, $publication);
        if ($snapshot === null
            || mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null) === $tenantId) {
            return mp_community_store_refusal('not_visible');
        }
        $visible = mp_community_visibility($snapshot, (string)$snapshot['publisher_status']);
        if (empty($visible['ok'])) return mp_community_store_refusal('not_visible');
        return ['ok' => true, 'reason' => 'visible', 'publication' => [
            'id' => mp_community_store_bigint($snapshot['id'] ?? null),
            'catalog_key' => (string)$snapshot['catalog_key'],
            'catalog_revision' => (string)$snapshot['catalog_revision'],
            'publisher_tenant_id' => mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null),
            'source_script_version' => mp_community_store_int_id($snapshot['source_script_version'] ?? null),
            'name' => (string)$snapshot['name'],
            'description' => (string)$snapshot['description'],
            'language' => (string)$snapshot['language'],
            'platform' => (string)$snapshot['platform'],
            'risk_level' => (string)$snapshot['risk_level'],
            'review_required' => (int)$snapshot['review_required'],
            'risk_signals' => mp_script_risk_signals((string)$snapshot['body']),
            'body' => (string)$snapshot['body'],
            'published_at' => (string)$snapshot['published_at'],
        ]];
    });
}

/**
 * Return the complete old/new evidence for one possible confirmed private-copy upgrade.
 *
 * The caller selects only a visible target publication. The tenant-owned local script is resolved from
 * that target's stable catalogue lineage inside the authenticated tenant scope, then its exact imported
 * publication and current fingerprint are revalidated. The mutation adapter will lock and repeat every
 * invariant; this read exists only to bind one complete rendered review to a later single-use intent.
 */
function mp_community_upgrade_review(PDO $pdo, int|string $publicationId): array
{
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $publication = mp_community_store_bigint($publicationId);
    if ($publication === null) return mp_community_store_refusal('invalid_request');

    return mp_community_store_read($pdo, static function () use ($pdo, $tenantId, $publication): array {
        $authority = mp_community_store_read_tenant($pdo, $tenantId);
        if (empty($authority['ok'])) return $authority;
        $actorId = mp_community_store_int_id($authority['row']['id'] ?? null);
        if ($actorId === null) return mp_community_store_refusal('actor_not_admin');

        $target = mp_community_store_read_publication($pdo, $publication);
        if ($target === null
            || mp_community_store_int_id($target['publisher_tenant_id'] ?? null) === $tenantId) {
            return mp_community_store_refusal('not_visible');
        }
        $visible = mp_community_visibility($target, (string)($target['publisher_status'] ?? ''));
        if (empty($visible['ok'])) return mp_community_store_refusal('not_visible');

        $localStatement = tenant_prepare(
            $pdo,
            'SELECT * FROM scripts WHERE tenant_id=? AND catalog_key=?',
            $tenantId
        );
        $localStatement->execute([$tenantId, (string)$target['catalog_key']]);
        $local = $localStatement->fetch();
        if (!is_array($local)) return mp_community_store_refusal('local_copy_missing');

        $oldPublication = mp_community_store_bigint($local['community_publication_id'] ?? null);
        if ($oldPublication === null) return mp_community_store_refusal('local_copy_missing');
        $existing = mp_community_store_read_publication($pdo, $oldPublication);
        if ($existing === null) return mp_community_store_refusal('local_copy_missing');

        $plan = mp_community_import_upgrade_plan(
            $local,
            $existing,
            $target,
            $tenantId,
            $actorId,
            gmdate('Y-m-d H:i:s'),
            (string)($target['publisher_status'] ?? '')
        );
        if (empty($plan['ok'])) {
            $reason = (string)($plan['reason'] ?? 'storage_unavailable');
            if ($reason === 'existing_copy_mismatch') return mp_community_store_refusal('stale_local');
            if (in_array($reason, ['withdrawn', 'publisher_inactive'], true)) {
                return mp_community_store_refusal('not_visible');
            }
            return $plan;
        }

        $localId = mp_community_store_int_id($local['id'] ?? null);
        $localVersion = mp_community_store_int_id($local['version'] ?? null);
        $localFingerprint = automation_approval_script_fingerprint($local);
        if ($localId === null || $localVersion === null
            || preg_match('/^[0-9a-f]{64}$/D', $localFingerprint) !== 1) {
            throw new RuntimeException('community upgrade local evidence unavailable');
        }

        $localView = [
            'id' => $localId,
            'version' => $localVersion,
            'name' => (string)$local['name'],
            'description' => (string)$local['description'],
            'language' => (string)$local['language'],
            'platform' => (string)$local['platform'],
            'risk_level' => (string)$local['risk_level'],
            'review_required' => (int)$local['review_required'],
            'risk_signals' => mp_script_risk_signals((string)$local['body']),
            'body' => (string)$local['body'],
            'catalog_key' => (string)$local['catalog_key'],
            'catalog_revision' => (string)$local['catalog_revision'],
            'catalog_imported_at' => (string)$local['catalog_imported_at'],
            'publication_id' => $oldPublication,
            'publisher_tenant_id' => mp_community_store_int_id($existing['publisher_tenant_id'] ?? null),
            'source_script_version' => mp_community_store_int_id($existing['source_script_version'] ?? null),
            'published_at' => (string)$existing['published_at'],
            'fingerprint' => $localFingerprint,
        ];
        $targetView = [
            'id' => $publication,
            'catalog_key' => (string)$target['catalog_key'],
            'catalog_revision' => (string)$target['catalog_revision'],
            'publisher_tenant_id' => mp_community_store_int_id($target['publisher_tenant_id'] ?? null),
            'source_script_version' => mp_community_store_int_id($target['source_script_version'] ?? null),
            'name' => (string)$target['name'],
            'description' => (string)$target['description'],
            'language' => (string)$target['language'],
            'platform' => (string)$target['platform'],
            'risk_level' => (string)$target['risk_level'],
            'review_required' => (int)$target['review_required'],
            'risk_signals' => mp_script_risk_signals((string)$target['body']),
            'body' => (string)$target['body'],
            'published_at' => (string)$target['published_at'],
        ];
        return [
            'ok' => true,
            'reason' => ($plan['action'] ?? null) === 'none' ? 'up_to_date' : 'upgrade_available',
            'action' => (string)($plan['action'] ?? ''),
            'local' => $localView,
            'target' => $targetView,
        ];
    });
}

/** Import one visible immutable publication as a new, inert, tenant-owned private script. */
function mp_community_import(
    PDO $pdo,
    int|string $publicationId,
    int $actorId,
    string $expectedRevision
): array {
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $publication = mp_community_store_bigint($publicationId);
    if ($publication === null || mp_community_store_int_id($actorId) === null
        || preg_match('/^[0-9a-f]{64}$/D', $expectedRevision) !== 1) {
        return mp_community_store_refusal('invalid_request');
    }
    if (mp_community_store_current_actor_id() !== $actorId) {
        return mp_community_store_refusal('actor_not_admin');
    }
    try { $authority = mp_community_store_precheck_admin($pdo, $tenantId, $actorId); }
    catch (Throwable $e) { return mp_community_store_refusal('storage_unavailable'); }
    if (empty($authority['ok'])) return $authority;
    try { $publisherHint = mp_community_store_publication_hint($pdo, $publication); }
    catch (Throwable $e) { return mp_community_store_refusal('storage_unavailable'); }
    if ($publisherHint === null) return mp_community_store_refusal('not_visible');

    return mp_community_store_mutation($pdo, static function () use (
        $pdo, $tenantId, $publisherHint, $publication, $actorId, $expectedRevision
    ): array {
        $tenants = mp_community_store_lock_tenants($pdo, [$tenantId, $publisherHint]);
        if (empty($tenants['ok'])) return $tenants;
        if (($tenants['rows'][$tenantId]['status'] ?? null) !== 'active') {
            return mp_community_store_refusal('tenant_inactive');
        }
        $admin = mp_community_store_lock_admin($pdo, $tenantId, $actorId);
        if (empty($admin['ok'])) return $admin;
        $snapshot = mp_community_store_lock_publication($pdo, $publication);
        if ($snapshot === null) return mp_community_store_refusal('not_visible');
        $publisher = mp_community_store_int_id($snapshot['publisher_tenant_id'] ?? null);
        if ($publisher !== $publisherHint) return mp_community_store_refusal('storage_unavailable');
        $snapshot = mp_community_store_attach_withdrawal($pdo, $snapshot);
        $publisherStatus = (string)($tenants['rows'][$publisher]['status'] ?? '');
        $visible = $publisher !== $tenantId
            ? mp_community_visibility($snapshot, $publisherStatus)
            : ['ok' => false];
        if (empty($visible['ok'])) return mp_community_store_refusal('not_visible');
        if (!hash_equals($expectedRevision, (string)($snapshot['catalog_revision'] ?? ''))) {
            return mp_community_store_refusal('revision_mismatch');
        }
        $plan = mp_community_import_plan(
            $snapshot, $tenantId, $actorId, gmdate('Y-m-d H:i:s'), $publisherStatus
        );
        if (empty($plan['ok'])) return $plan;
        $byKey = tenant_prepare(
            $pdo,
            'SELECT * FROM scripts WHERE tenant_id=? AND catalog_key=? FOR UPDATE',
            $tenantId
        );
        $byKey->execute([$tenantId, (string)$snapshot['catalog_key']]);
        $keyRow = $byKey->fetch();
        $byName = tenant_prepare(
            $pdo,
            'SELECT * FROM scripts WHERE tenant_id=? AND name=? FOR UPDATE',
            $tenantId
        );
        $byName->execute([$tenantId, (string)$snapshot['name']]);
        $nameRow = $byName->fetch();

        foreach ([$keyRow, $nameRow] as $candidate) {
            if (is_array($candidate)
                && mp_community_imported_row_matches_snapshot($snapshot, $candidate, $tenantId)) {
                return [
                    'ok' => true,
                    'reason' => 'already_imported',
                    'script_id' => mp_community_store_int_id($candidate['id']),
                    'publication_id' => $publication,
                ];
            }
        }
        if (is_array($keyRow)) {
            $publisherId = mp_community_store_int_id($keyRow['community_publisher_tenant_id'] ?? null);
            if (mp_community_provenance_state($keyRow) === 'valid' && $publisherId === $publisher) {
                $rowPublication = mp_community_store_bigint($keyRow['community_publication_id'] ?? null);
                if ($rowPublication === $publication
                    && hash_equals((string)$snapshot['catalog_revision'], (string)$keyRow['catalog_revision'])) {
                    return mp_community_store_refusal('stale_local');
                }
                return mp_community_store_refusal('upgrade_required');
            }
            return mp_community_store_refusal('catalog_conflict');
        }
        if (is_array($nameRow)) return mp_community_store_refusal('name_conflict');

        $row = $plan['row'] ?? null;
        if (!is_array($row)) throw new RuntimeException('community import plan unavailable');
        $insert = tenant_prepare(
            $pdo,
            'INSERT INTO scripts
                (tenant_id,name,description,language,platform,body,risk_level,generated_by_ai,
                 ai_review_status,review_required,version,run_count,catalog_key,catalog_revision,
                 catalog_imported_at,community_publication_id,community_publisher_tenant_id,created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            $tenantId
        );
        $insert->execute([
            $row['tenant_id'], $row['name'], $row['description'], $row['language'], $row['platform'],
            $row['body'], $row['risk_level'], $row['generated_by_ai'], $row['ai_review_status'],
            $row['review_required'], $row['version'], $row['run_count'], $row['catalog_key'],
            $row['catalog_revision'], $row['catalog_imported_at'], (string)$row['community_publication_id'],
            $row['community_publisher_tenant_id'], $row['created_by'],
        ]);
        if ($insert->rowCount() !== 1) throw new RuntimeException('community import insert failed');
        $scriptId = mp_community_store_int_id($pdo->lastInsertId());
        if ($scriptId === null) throw new RuntimeException('community import id unavailable');
        $stored = mp_community_store_lock_script($pdo, $tenantId, $scriptId);
        if ($stored === null || !mp_community_imported_row_matches_snapshot($snapshot, $stored, $tenantId)) {
            throw new RuntimeException('community import readback mismatch');
        }
        mp_community_store_audit($pdo, $tenantId, $actorId, 'community_script_import', [
            'publication_id' => $publication,
            'script_id' => $scriptId,
        ]);
        return [
            'ok' => true,
            'reason' => 'imported',
            'script_id' => $scriptId,
            'publication_id' => $publication,
        ];
    });
}

/** Confirmed, forward-only in-place upgrade with exact local/publication CAS evidence. */
function mp_community_upgrade(
    PDO $pdo,
    int $scriptId,
    int|string $publicationId,
    int $actorId,
    string $expectedLocalFingerprint,
    string $expectedRevision,
    bool $confirmed
): array {
    try { $tenantId = tenant_require(); } catch (Throwable $e) {
        return mp_community_store_refusal('tenant_mismatch');
    }
    if ($pdo->inTransaction()) return mp_community_store_refusal('transaction_active');
    $targetPublication = mp_community_store_bigint($publicationId);
    if (mp_community_store_int_id($scriptId) === null || $targetPublication === null
        || mp_community_store_int_id($actorId) === null
        || preg_match('/^[0-9a-f]{64}$/D', $expectedLocalFingerprint) !== 1
        || preg_match('/^[0-9a-f]{64}$/D', $expectedRevision) !== 1) {
        return mp_community_store_refusal('invalid_request');
    }
    if (mp_community_store_current_actor_id() !== $actorId) {
        return mp_community_store_refusal('actor_not_admin');
    }
    try {
        $authority = mp_community_store_precheck_admin($pdo, $tenantId, $actorId);
        if (empty($authority['ok'])) return $authority;
        $scriptHint = mp_community_store_script_hint($pdo, $tenantId, $scriptId);
        $oldPublication = is_array($scriptHint)
            ? mp_community_store_bigint($scriptHint['community_publication_id'] ?? null) : null;
        $oldPublisherHint = $oldPublication === null
            ? null : mp_community_store_publication_hint($pdo, $oldPublication);
        $targetPublisherHint = mp_community_store_publication_hint($pdo, $targetPublication);
    } catch (Throwable $e) {
        return mp_community_store_refusal('storage_unavailable');
    }
    if ($targetPublisherHint === null) return mp_community_store_refusal('not_visible');

    return mp_community_store_mutation($pdo, static function () use (
        $pdo, $tenantId, $scriptId, $actorId, $oldPublication, $oldPublisherHint,
        $targetPublication, $targetPublisherHint, $expectedLocalFingerprint, $expectedRevision, $confirmed
    ): array {
        $tenantLockIds = [$tenantId, $targetPublisherHint];
        if ($oldPublisherHint !== null) $tenantLockIds[] = $oldPublisherHint;
        $tenants = mp_community_store_lock_tenants($pdo, $tenantLockIds);
        if (empty($tenants['ok'])) return $tenants;
        if (($tenants['rows'][$tenantId]['status'] ?? null) !== 'active') {
            return mp_community_store_refusal('tenant_inactive');
        }
        $admin = mp_community_store_lock_admin($pdo, $tenantId, $actorId);
        if (empty($admin['ok'])) return $admin;

        $publicationIds = [$targetPublication => $targetPublication];
        if ($oldPublication !== null && $oldPublisherHint !== null) {
            $publicationIds[$oldPublication] = $oldPublication;
        }
        $publicationIds = array_values($publicationIds);
        usort($publicationIds, 'mp_community_store_bigint_compare');
        $locked = [];
        foreach ($publicationIds as $id) {
            $row = mp_community_store_lock_publication($pdo, $id);
            if ($row === null) {
                return $id === $targetPublication
                    ? mp_community_store_refusal('not_visible')
                    : mp_community_store_refusal('local_copy_missing');
            }
            $locked[$id] = $row;
        }
        $snapshots = [];
        foreach ($publicationIds as $id) {
            $snapshots[$id] = mp_community_store_attach_withdrawal($pdo, $locked[$id]);
        }
        $targetSnapshot = $snapshots[$targetPublication] ?? null;
        if (!is_array($targetSnapshot)
            || mp_community_store_int_id($targetSnapshot['publisher_tenant_id'] ?? null) !== $targetPublisherHint) {
            return mp_community_store_refusal('storage_unavailable');
        }
        $publisherStatus = (string)($tenants['rows'][$targetPublisherHint]['status'] ?? '');
        $visible = $targetPublisherHint !== $tenantId
            ? mp_community_visibility($targetSnapshot, $publisherStatus)
            : ['ok' => false];
        if (empty($visible['ok'])) return mp_community_store_refusal('not_visible');

        // Resolve the complete target visibility bucket before reporting anything about the local copy.
        // Otherwise a caller could distinguish a hidden existing publication from a missing publication
        // by pairing it with a missing local script identity.
        if ($oldPublication === null || $oldPublisherHint === null) {
            return mp_community_store_refusal('local_copy_missing');
        }
        $existingSnapshot = $snapshots[$oldPublication] ?? null;
        if (!is_array($existingSnapshot)
            || mp_community_store_int_id($existingSnapshot['publisher_tenant_id'] ?? null) !== $oldPublisherHint) {
            return mp_community_store_refusal('local_copy_missing');
        }

        $script = mp_community_store_lock_script($pdo, $tenantId, $scriptId);
        if ($script === null
            || mp_community_store_bigint($script['community_publication_id'] ?? null) !== $oldPublication) {
            return mp_community_store_refusal('stale_local');
        }
        $decisions = mp_lock_decisions($pdo, 'script', $scriptId);
        $fingerprint = automation_approval_script_fingerprint($script);
        if ($fingerprint === '' || !hash_equals($expectedLocalFingerprint, $fingerprint)) {
            return mp_community_store_refusal('stale_local');
        }
        if (!hash_equals($expectedRevision, (string)($targetSnapshot['catalog_revision'] ?? ''))) {
            return mp_community_store_refusal('revision_mismatch');
        }
        $plan = mp_community_import_upgrade_plan(
            $script, $existingSnapshot, $targetSnapshot, $tenantId, $actorId,
            gmdate('Y-m-d H:i:s'), $publisherStatus
        );
        if (empty($plan['ok'])) return $plan;
        if (($plan['action'] ?? null) === 'none') {
            return [
                'ok' => true,
                'reason' => 'up_to_date',
                'script_id' => $scriptId,
                'publication_id' => $targetPublication,
            ];
        }
        if (!$confirmed) return mp_community_store_refusal('confirmation_required');
        $changes = $plan['changes'] ?? null;
        $expected = $plan['expected'] ?? null;
        if (!is_array($changes) || !is_array($expected)) {
            throw new RuntimeException('community upgrade plan unavailable');
        }
        $byName = tenant_prepare(
            $pdo,
            'SELECT id FROM scripts WHERE tenant_id=? AND name=? FOR UPDATE',
            $tenantId
        );
        $byName->execute([$tenantId, (string)$changes['name']]);
        $nameOwner = $byName->fetch();
        if (is_array($nameOwner)
            && mp_community_store_int_id($nameOwner['id'] ?? null) !== $scriptId) {
            return mp_community_store_refusal('name_conflict');
        }
        $runCount = (string)($script['run_count'] ?? '');
        $update = tenant_prepare(
            $pdo,
            'UPDATE scripts SET
                name=?,description=?,language=?,platform=?,body=?,risk_level=?,generated_by_ai=?,
                ai_review_status=?,review_required=?,catalog_key=?,catalog_revision=?,catalog_imported_at=?,
                community_publication_id=?,community_publisher_tenant_id=?,version=version+1
              WHERE tenant_id=? AND id=? AND version=? AND catalog_key=? AND catalog_revision=?
                AND community_publication_id=? AND community_publisher_tenant_id=?',
            $tenantId
        );
        $update->execute([
            $changes['name'], $changes['description'], $changes['language'], $changes['platform'],
            $changes['body'], $changes['risk_level'], $changes['generated_by_ai'],
            $changes['ai_review_status'], $changes['review_required'], $changes['catalog_key'],
            $changes['catalog_revision'], $changes['catalog_imported_at'],
            (string)$changes['community_publication_id'], $changes['community_publisher_tenant_id'],
            $tenantId, $scriptId, $plan['expected_version'], $expected['catalog_key'],
            $expected['catalog_revision'], (string)$expected['community_publication_id'],
            $expected['community_publisher_tenant_id'],
        ]);
        if ($update->rowCount() !== 1) return mp_community_store_refusal('stale_local');
        $stored = mp_community_store_lock_script($pdo, $tenantId, $scriptId);
        if ($stored === null
            || (int)$stored['version'] !== ((int)$plan['expected_version'] + 1)
            || (string)$stored['run_count'] !== $runCount
            || !mp_community_imported_row_matches_snapshot($targetSnapshot, $stored, $tenantId)) {
            throw new RuntimeException('community upgrade readback mismatch');
        }
        if (automation_approval_script_state($stored, $decisions) === MP_APPROVAL_APPROVED) {
            return mp_community_store_refusal('approval_not_stale');
        }
        mp_community_store_audit($pdo, $tenantId, $actorId, 'community_script_upgrade', [
            'script_id' => $scriptId,
            'from_publication_id' => $oldPublication,
            'to_publication_id' => $targetPublication,
            'version' => (int)$stored['version'],
        ]);
        return [
            'ok' => true,
            'reason' => 'upgraded',
            'script_id' => $scriptId,
            'publication_id' => $targetPublication,
            'version' => (int)$stored['version'],
        ];
    });
}
