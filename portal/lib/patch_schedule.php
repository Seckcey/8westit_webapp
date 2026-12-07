<?php
declare(strict_types=1);

function patch_default_schedule_spec(): array
{
    return [
        'name'=>'Standard weekly updates', 'scope_type'=>'client', 'window_id'=>null, 'ring_order'=>['canary','early','broad'],
        'recurrence'=>'weekly', 'dow'=>3, 'dom'=>null, 'at_time'=>'18:00:00', 'advance_after_min'=>1440, 'max_failure_pct'=>20,
        'is_enabled'=>1, 'is_default'=>1, 'created_by'=>null,
    ];
}

/**
 * PURE: the UTC occurrence slot due now, or null. A late cron catches up one occurrence only.
 * Monthly days are restricted to 1..28, so every configured month has the requested day.
 */
function patch_schedule_due_slot(array $schedule, int $nowTs): ?string
{
    $rec = (string)($schedule['recurrence'] ?? '');
    if (!in_array($rec, ['daily', 'weekly', 'monthly'], true)) return null;
    $at = (string)($schedule['at_time'] ?? '03:00:00');
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $at)) return null;
    if (strlen($at) === 5) $at .= ':00';

    if ($rec === 'weekly' && (int)gmdate('w', $nowTs) !== (int)($schedule['dow'] ?? -1)) return null;
    if ($rec === 'monthly' && (int)gmdate('j', $nowTs) !== (int)($schedule['dom'] ?? 0)) return null;

    $slotTs = strtotime(gmdate('Y-m-d', $nowTs) . ' ' . $at . ' UTC');
    if ($slotTs === false || $nowTs < $slotTs) return null;
    $enabledTs = !empty($schedule['enabled_at']) ? strtotime((string)$schedule['enabled_at'] . ' UTC') : 0;
    if ($enabledTs !== false && $enabledTs > $slotTs) return null;
    $lastTs = !empty($schedule['last_run_at']) ? strtotime((string)$schedule['last_run_at'] . ' UTC') : 0;
    if ($lastTs !== false && $lastTs >= $slotTs) return null;
    return gmdate('Y-m-d H:i:s', $slotTs);
}

/** A baked recurring ring may leave offline and restart-waiting computers for later ticks. */
function patch_ring_may_advance(bool $recurring, int $advanceAfterMin, bool $baked, array $byState): bool
{
    $total = array_sum($byState);
    if ($total === 0) return true;
    if (!$baked) return false;
    if ($recurring && $advanceAfterMin > 0) return (int)($byState['installing'] ?? 0) === 0;
    return ($byState['verified'] ?? 0) + ($byState['failed'] ?? 0) === $total;
}

/** Check each ring first, then the whole run. Every enrolled target counts toward its denominator. */
function patch_rollout_halt_verdict(array $byRing, float $maxPct): ?array
{
    $minFailed = $maxPct === 0.0 ? 1 : 2;
    $check = static function (string $scope, int $failed, int $total) use ($minFailed, $maxPct): ?array {
        if ($total === 0 || $failed < $minFailed) return null;
        $pct = 100.0 * $failed / $total;
        return $pct >= $maxPct ? ['scope' => $scope, 'failed' => $failed, 'total' => $total, 'pct' => $pct] : null;
    };

    $runFailed = 0;
    $runTotal = 0;
    foreach ($byRing as $ring => $states) {
        $failed = $states['failed'] ?? 0;
        $total = array_sum($states);
        $halt = $check($ring, $failed, $total);
        if ($halt !== null) return $halt;
        $runFailed += $failed;
        $runTotal += $total;
    }
    return $check('run', $runFailed, $runTotal);
}

/** Expand one locked, enabled schedule. Its slot and resulting history commit together. */
function patch_schedule_expand(PDO $pdo, array $schedule, int $nowTs): ?int
{
    $tenant = tenant_require();
    if (!$pdo->inTransaction() || (int)$schedule['tenant_id'] !== $tenant) {
        throw new TenantLifecycleInvalid('patch schedule expansion requires its active tenant transaction');
    }
    $slot = patch_schedule_due_slot($schedule, $nowTs);
    if ($slot === null || !(int)$schedule['is_enabled']) return null;
    $id = (int)$schedule['id'];
    $claim = tenant_query($pdo, 'UPDATE patch_rollout_schedules SET last_run_at=? WHERE id=? AND tenant_id=?',
        [$slot, $id, $tenant]);
    if ($claim->rowCount() !== 1) throw new RuntimeException('schedule claim failed');

    // A stop consumes the slot. A pause leaves a run for the tick to resume.
    $reason = $schedule['scope_type'] === 'client' ? patch_client_block_reason($pdo, (int)$schedule['scope_id'], $nowTs) : null;
    if ($reason === 'updates_paused') $reason = null;
    // Only workstation rings may enter a recurring run, including runs copied from older templates.
    $saved = json_decode((string)$schedule['ring_order'], true);
    $rings = [];
    if (is_array($saved) && array_is_list($saved)) {
        foreach ($saved as $ring) {
            if (in_array($ring, ['canary', 'early', 'broad'], true) && !in_array($ring, $rings, true)) $rings[] = $ring;
        }
    }
    if (!$rings) $reason ??= 'no_ring';
    if ($reason !== null) {
        mp_audit_write($pdo, $tenant, null, null, 'patch_schedule_skip', "schedule#$id reason=$reason", '', true);
        return null;
    }
    // Only running predecessors are superseded, in the same transaction as their replacement.
    $old = tenant_query($pdo, "SELECT id FROM patch_rollouts WHERE tenant_id=? AND schedule_id=? AND status='running' ORDER BY id FOR UPDATE",
        [$tenant, $id])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($old as $rolloutId) {
        tenant_query($pdo, "UPDATE patch_rollouts SET status='completed' WHERE tenant_id=? AND schedule_id=? AND id=? AND status='running'",
            [$tenant, $id, $rolloutId]);
        mp_audit_write($pdo, $tenant, null, null, 'patch_rollout_superseded', "rollout#$rolloutId schedule#$id", '', true);
    }
    $name = mb_substr((string)$schedule['name'] . ' — ' . substr($slot, 0, 10), 0, 128);
    tenant_query($pdo, "INSERT INTO patch_rollouts
        (tenant_id,schedule_id,scheduled_for,name,scope_type,scope_id,window_id,ring_order,current_ring,status,advance_after_min,max_failure_pct,created_by)
        VALUES (?,?,?,?,?,?,?,?,'','running',?,?,?)",
        [$tenant, $id, $slot, $name, $schedule['scope_type'], $schedule['scope_id'], $schedule['window_id'],
         json_encode($rings, JSON_THROW_ON_ERROR), $schedule['advance_after_min'], $schedule['max_failure_pct'], $schedule['created_by']]);
    $rolloutId = (int)$pdo->lastInsertId();
    mp_audit_write($pdo, $tenant, null, null, 'patch_schedule_run', "schedule#$id rollout#$rolloutId", '', true);
    return $rolloutId;
}
