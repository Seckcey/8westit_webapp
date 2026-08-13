<?php
declare(strict_types=1);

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
