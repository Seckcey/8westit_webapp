<?php
/** Read-only presentation for the existing monitoring form. */
declare(strict_types=1);
require_once __DIR__ . '/policy.php';
require_once __DIR__ . '/alerts.php';

/** Resolve only the policy above the client, with the alert engine's normal fallback. */
function mp_monitoring_inherited_placeholder(?array $assignments, string $metric, string $level): string
{
    if ($assignments === null) return 'Unavailable';
    $inherited = policy_resolve([['global', null]], $assignments);
    $rule = alert_lookup_rule((array)($inherited['thresholds'] ?? []), $metric, '');
    $value = $rule[$level] ?? null;
    return $value === null ? 'Not set, inherited' : (string)$value . ', inherited';
}
