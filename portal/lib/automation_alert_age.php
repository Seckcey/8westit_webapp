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

function automation_alert_age_eligible(array $alert, ?int $now = null): bool
{
    $value = $alert['opened_at'] ?? null;
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) return false;
    $opened = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if ($opened === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) return false;
    return $opened->getTimestamp() >= ($now ?? time()) - automation_max_alert_age_min() * 60;
}
