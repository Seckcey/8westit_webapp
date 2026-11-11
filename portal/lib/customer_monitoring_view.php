<?php
/** Read-only presentation for the existing monitoring form. */
declare(strict_types=1);
require_once __DIR__ . '/policy.php';
require_once __DIR__ . '/alerts.php';

/** Resolve global and other client policies, with the alert engine's normal fallback. */
function mp_monitoring_inherited_placeholder(?array $assignments, string $metric, string $level, int $clientId, ?int $ownAssignmentId = null): string
{
    if ($assignments === null) return 'Unavailable';
    $clientScope = policy_scope_key('client', $clientId);
    if ($ownAssignmentId !== null && isset($assignments[$clientScope])) {
        $assignments[$clientScope] = array_values(array_filter($assignments[$clientScope],
            static fn(array $entry): bool => (int)($entry['assignment_id'] ?? 0) !== $ownAssignmentId));
    }
    $inherited = policy_resolve([['global', null], ['client', $clientId]], $assignments);
    $thresholds = (array)($inherited['thresholds'] ?? []);
    $raw = $thresholds[$metric] ?? null;
    if (is_array($raw) && array_key_exists('enabled', $raw) && !$raw['enabled']) return 'Off, inherited';
    $rule = alert_lookup_rule($thresholds, $metric, '');
    $value = $rule[$level] ?? null;
    return $value === null ? 'Not set, inherited' : (string)$value . ', inherited';
}
