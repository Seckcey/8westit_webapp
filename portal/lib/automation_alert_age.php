<?php
/** Age policy for autonomous intake only. Staff-selected work keeps its existing behavior. */
declare(strict_types=1);

function automation_max_alert_age_min(): int
{
    $config = cfg('automation', []);
    $value = is_array($config) ? ($config['max_alert_age_min'] ?? 360) : 360;
    if (!is_int($value) && !is_string($value)) return 360;
    $minutes = filter_var($value, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 60)]]);
    return $minutes === false ? 360 : $minutes;
}

function automation_alert_age_cutoff(?int $now = null): string
{
    return gmdate('Y-m-d H:i:s', ($now ?? time()) - automation_max_alert_age_min() * 60);
}

function automation_alert_utc_timestamp(mixed $value): ?int
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) return null;
    $opened = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if ($opened === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) return null;
    return $opened->getTimestamp();
}

function automation_alert_age_eligible(array $alert, ?int $now = null): bool
{
    $opened=automation_alert_utc_timestamp($alert['opened_at']??null);
    return $opened!==null && $opened >= ($now ?? time()) - automation_max_alert_age_min() * 60;
}

/** Caller proves the item history. A queue created exactly at the age limit was still in-window. */
function automation_alert_age_deferred_eligible(array $alert,?string $latestQueue,int $now,int $maxAgeMin):bool
{
    $opened=automation_alert_utc_timestamp($alert['opened_at']??null);
    $latest=automation_alert_utc_timestamp($latestQueue);
    $window=$maxAgeMin*60;
    return $opened!==null && $latest!==null && $opened<$now-$window && $latest-$window<=$opened;
}
