<?php
/**
 * Milepost — Phase 6.3: Westy diagnostics permission levels (docs/PHASE_6_3_WESTY_DIAGNOSTICS.md §3).
 *
 * WHY THIS EXISTS. Westy may now EXECUTE read-only diagnostic probes on managed devices — the
 * 2026-09-02 founder directive that supersedes "Westy ADVISES, it never ACTS". What any probe may
 * do is governed by the acting user's level: 'ask' (prompt before EVERY probe, read-only included),
 * 'auto' (reviewed read-only probes run; mutations still prompt), and legacy 'yolo' (the same
 * exact-approval boundary). This file is the single read/write path for that level.
 *
 * THE TWO RULES THAT MAKE IT SAFE:
 *   1. FRESH READ EVERY CALL. The level is re-selected from users on EVERY probe execution (§3) —
 *      a user who flips yolo -> ask mid-session gets ask semantics on the very next probe. There is
 *      deliberately NO static/request cache anywhere in this file.
 *   2. FAIL CLOSED. A missing user, a value outside the ENUM vocabulary, a non-positive id, or a
 *      cross-tenant read all read as 'ask', the most restrictive level. The tenancy seam makes a
 *      forgotten scope a loud refusal (TenantScopeMissing), never a quiet fallback.
 *
 * WHO MAY SET (§3): a user may set their OWN level; setting ANOTHER user's requires role='admin'.
 * The actor and target rows are both read tenant-scoped inside the caller's transaction (this
 * function owns one only when the caller has none), so the permission check and the write can never
 * observe different rows.
 *
 * AUDIT: every successful change is written through mp_audit_write() ON THE SAME PDO, inside the
 * same commit boundary as the UPDATE, tenant-stamped and tenant-REQUIRED — a permission change that
 * cannot be attributed to a tenant is refused rather than written unattributed. The detail carries
 * identifiers and the from/to levels only; never a script body, secret, or session content.
 *
 * Storage: users.westy_permission ENUM('ask','auto','yolo') NOT NULL DEFAULT 'ask', added by the
 * pinned migration portal/db/migrations/2026-09-02_westy_diagnostics.sql. Pre-migration storage
 * fails LOUD (the SELECT errors), which is correct: the diagnostics surface cannot function without
 * its schema and must not guess a level.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';   // the scoping seam: users is a tenant-scoped table
require_once __DIR__ . '/westy_capability_policy.php';

/**
 * The acting user's CURRENT Westy permission level: 'ask', 'auto', or 'yolo'.
 * Fresh read on every call by construction. Anything unrecognized returns 'ask' (fail closed).
 */
function westy_permission_level(PDO $pdo, int $userId): string
{
    if ($userId <= 0) return 'ask';
    $tenantId = tenant_require();   // loud refusal when no tenant is in scope
    $lock=$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $st = tenant_prepare($pdo, 'SELECT westy_permission FROM users WHERE id=? AND tenant_id=?'.$lock);
    $st->execute([$userId, $tenantId]);
    $raw = $st->fetchColumn();
    if (!is_string($raw)) return 'ask';                       // no such user in this tenant
    return westy_policy_user_level($pdo,$userId,$raw);
}

/**
 * Set a user's level. The actor may set their own; setting another user's requires role='admin'.
 * The change and its tenant-stamped audit row commit together. Throws InvalidArgumentException on
 * an unknown level or bad id, TenantScopeMissing with no tenant in scope, RuntimeException when the
 * actor/target is absent from the tenant or the actor lacks the right.
 */
function westy_permission_set(PDO $pdo, int $userId, string $level, int $actorUserId): void
{
    if (!in_array($level, ['ask', 'auto', 'yolo'], true)) {
        throw new InvalidArgumentException('westy_permission_set: level must be ask, auto or yolo');
    }
    if ($userId <= 0 || $actorUserId <= 0) {
        throw new InvalidArgumentException('westy_permission_set: invalid user id');
    }
    $tenantId = tenant_require();

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) $pdo->beginTransaction();
    try {
        $actorSt = tenant_prepare($pdo, 'SELECT role FROM users WHERE id=? AND tenant_id=?');
        $actorSt->execute([$actorUserId, $tenantId]);
        $actorRole = $actorSt->fetchColumn();
        if (!is_string($actorRole)) {
            throw new RuntimeException('westy_permission_set: actor is not a user of this tenant');
        }

        $targetSt = tenant_prepare($pdo, 'SELECT westy_permission FROM users WHERE id=? AND tenant_id=?');
        $targetSt->execute([$userId, $tenantId]);
        $rawOld = $targetSt->fetchColumn();
        if (!is_string($rawOld)) {
            // Covers self-set too: a session user whose row vanished mid-request is refused, not
            // silently UPDATEd into zero rows and audited as if a change had happened.
            throw new RuntimeException('westy_permission_set: target user is not in this tenant');
        }
        if ($actorUserId !== $userId && $actorRole !== 'admin') {
            throw new RuntimeException('westy_permission_set: only an admin may change another user\'s level');
        }
        $old = in_array($rawOld, ['ask', 'auto', 'yolo'], true) ? $rawOld : 'ask';

        tenant_query(
            $pdo,
            'UPDATE users SET westy_permission=? WHERE id=? AND tenant_id=?',
            [$level, $userId, $tenantId],
            $tenantId
        );
        mp_audit_write(
            $pdo,
            $tenantId,
            $actorUserId,
            null,
            'westy_permission_set',
            'user_id=' . $userId . ' from=' . $old . ' to=' . $level,
            client_ip(),
            true   // tenant-attributed evidence or nothing
        );
        if ($ownTx) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $ignored) { /* connection lost mid-refusal */ }
        }
        throw $e;
    }
}
