<?php
/**
 * Phase 7 pool-activation readiness — read-only Stage-A snapshot and decision logic.
 *
 * This module never changes config or data. It intentionally emits only bounded counts and boolean
 * checks; no row values, credentials, enrollment keys, tokens, customer names, or arbitrary SQL are
 * accepted or returned. The owner-run CLI lives at cron/tenancy_pool_preflight.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';

/** The directly tenant-stamped tables established by T-2 plus T-6's tenant_settings table. */
function mp_pool_preflight_owner_tables(): array
{
    return mp_tenant_preflight_owner_tables();
}

/** Measure every invariant that makes the house-only ownership state safe. */
function mp_pool_measure_house_safety(PDO $pdo): array
{
    $tenantCount = (int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn();
    $houseAnchorCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM tenants WHERE id = 1 AND slug = '8west' AND status = 'active'"
    )->fetchColumn();

    $globalCounts = mp_tenant_preflight_global_counts($pdo);
    // audit_log is an application-level append-only ledger and is documented as never pruned. The
    // tenant-create action is transactionally coupled to admission, making this the durable one-way
    // marker that a non-house boundary was crossed even if current ownership is later reclaimed.
    $tenantAdmissionEvents = (int)$pdo->query(
        "SELECT COUNT(*) FROM audit_log WHERE action = 'tenant_create'"
    )->fetchColumn();

    return [
        // Admission is configuration state, but it is part of the same safety decision: with this
        // gate open, a web request could add tenant 2 between a rollback receipt and the config flip.
        'tenant_admission_disabled'  => mp_tenant_admission_slug() === null,
        'tenant_count'               => $tenantCount,
        'house_anchor_count'         => $houseAnchorCount,
        'owner_tables_checked'       => $globalCounts['owner_tables_checked'],
        'foreign_owner_rows'         => $globalCounts['foreign_owner_rows'],
        'agent_client_mismatches'    => $globalCounts['agent_client_mismatches'],
        'clientless_active_agents'   => $globalCounts['clientless_active_agents'],
        'reclaimed_nonhouse_agents'  => $globalCounts['reclaimed_nonhouse_agents'],
        'bad_active_enrollment_keys' => $globalCounts['bad_active_enrollment_keys'],
        'tenant_admission_events'    => $tenantAdmissionEvents,
    ];
}

/**
 * Collect one internally consistent, secret-free ownership snapshot.
 *
 * The rollback path deliberately calls this without validating tenancy.mode first. A malformed mode
 * is one of the failures rollback must recover from; it must not prevent us from proving that the
 * database is still the one-house-tenant shape where returning to `single` is safe.
 *
 * The CLI owns a fresh connection, so an existing transaction is ambiguous and refuses. A complete
 * second measurement after the consistent snapshot catches safety-relevant changes while the sweep
 * ran. The activation runbook separately keeps named-client admission disabled for the whole Stage-A
 * window and requires a last preflight immediately before acceptance; no finite read can prevent a
 * later administrative write on its own.
 */
function mp_pool_collect_snapshot(PDO $pdo, bool $includeRuntimeMode): array
{
    if ($pdo->inTransaction()) {
        throw new RuntimeException('pool preflight requires a standalone database connection');
    }

    $started = false;
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        $started = true;

        $mode = $includeRuntimeMode
            ? tenant_mode($pdo) // Validate mode and registry on this same consistent snapshot.
            : null;
        $measurement = mp_pool_measure_house_safety($pdo);
        $snapshot = $measurement;
        if ($includeRuntimeMode) $snapshot['runtime_mode'] = $mode;
    } finally {
        if ($started && $pdo->inTransaction()) $pdo->rollBack();
    }

    // This is intentionally outside the snapshot. If any safety aggregate changed while the longer
    // sweep ran, do not issue a receipt based on a now-stale ownership picture.
    if (mp_pool_measure_house_safety($pdo) !== $measurement) {
        throw new RuntimeException('house ownership changed during pool preflight');
    }
    $snapshot['safety_recheck_stable'] = true;
    return $snapshot;
}

/** Collect house-data rollback evidence without parsing or asserting the current mode. */
function mp_pool_house_snapshot(PDO $pdo): array
{
    return mp_pool_collect_snapshot($pdo, false);
}

/** Collect Stage-A evidence and assert the configured runtime mode on the same DB snapshot. */
function mp_pool_preflight_snapshot(PDO $pdo): array
{
    return mp_pool_collect_snapshot($pdo, true);
}

/**
 * Decide a house-only Stage-A snapshot. Every required field is exact and missing data fails closed.
 */
function mp_pool_house_decide(array $snapshot): array
{
    $expectedTableCount = count(mp_pool_preflight_owner_tables());
    $checks = [
        'tenant_admission_disabled'  => ($snapshot['tenant_admission_disabled'] ?? null) === true,
        'one_house_tenant_only'      => ($snapshot['tenant_count'] ?? null) === 1,
        'house_anchor_valid'         => ($snapshot['house_anchor_count'] ?? null) === 1,
        'owner_table_set_complete'   => ($snapshot['owner_tables_checked'] ?? null) === $expectedTableCount,
        'all_stamped_rows_are_house' => ($snapshot['foreign_owner_rows'] ?? null) === 0,
        'agent_client_lineage_valid' => ($snapshot['agent_client_mismatches'] ?? null) === 0,
        'no_clientless_live_agents'  => ($snapshot['clientless_active_agents'] ?? null) === 0,
        'no_reclaimed_tenant_history' => ($snapshot['reclaimed_nonhouse_agents'] ?? null) === 0,
        'active_keys_resolve_house'  => ($snapshot['bad_active_enrollment_keys'] ?? null) === 0,
        'no_prior_tenant_admission'  => ($snapshot['tenant_admission_events'] ?? null) === 0,
        'safety_recheck_stable'      => ($snapshot['safety_recheck_stable'] ?? null) === true,
    ];

    return [
        'ok'     => !in_array(false, $checks, true),
        'checks' => $checks,
        'counts' => [
            'tenant_count'               => is_int($snapshot['tenant_count'] ?? null) ? $snapshot['tenant_count'] : null,
            'owner_tables_checked'       => is_int($snapshot['owner_tables_checked'] ?? null) ? $snapshot['owner_tables_checked'] : null,
            'foreign_owner_rows'         => is_int($snapshot['foreign_owner_rows'] ?? null) ? $snapshot['foreign_owner_rows'] : null,
            'agent_client_mismatches'    => is_int($snapshot['agent_client_mismatches'] ?? null) ? $snapshot['agent_client_mismatches'] : null,
            'clientless_active_agents'   => is_int($snapshot['clientless_active_agents'] ?? null) ? $snapshot['clientless_active_agents'] : null,
            'reclaimed_nonhouse_agents'  => is_int($snapshot['reclaimed_nonhouse_agents'] ?? null) ? $snapshot['reclaimed_nonhouse_agents'] : null,
            'bad_active_enrollment_keys' => is_int($snapshot['bad_active_enrollment_keys'] ?? null) ? $snapshot['bad_active_enrollment_keys'] : null,
            'tenant_admission_events'    => is_int($snapshot['tenant_admission_events'] ?? null) ? $snapshot['tenant_admission_events'] : null,
        ],
    ];
}

/** Add the configured-mode assertion required for normal Stage-A pre/post-flip receipts. */
function mp_pool_preflight_decide(array $snapshot, string $expectedMode): array
{
    if ($expectedMode !== 'single' && $expectedMode !== 'pool') {
        throw new InvalidArgumentException('expected mode must be single or pool');
    }

    $decision = mp_pool_house_decide($snapshot);
    $decision['checks'] = [
        'runtime_mode_matches' => ($snapshot['runtime_mode'] ?? null) === $expectedMode,
    ] + $decision['checks'];
    $decision['ok'] = !in_array(false, $decision['checks'], true);
    return $decision;
}
