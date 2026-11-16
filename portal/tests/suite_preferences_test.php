<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/suite_preferences.php';

function preference_check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$claims = [
    'sub' => 't1u2',
    '8west:theme' => 'dark',
    '8west:preferences' => [
        'schema' => '8west-user-preferences-v1', 'sub' => 't1u2', 'version' => 7,
        'appearance' => ['theme' => 'light', 'density' => 'compact', 'contrast' => 'high', 'motion' => 'reduce'],
        'regional' => ['locale' => 'en-GB', 'time_zone' => 'Europe/London', 'date_format' => 'dmy', 'time_format' => '24h'],
        'experience' => ['default_product' => null, 'westy_detail' => 'detailed'],
        'notifications' => ['enabled' => false, 'quiet_hours' => ['start' => '21:30', 'end' => '07:00']],
    ],
];
$preferences = suite_preferences_from_claim($claims);
preference_check($preferences['version'] === 7 && $preferences['theme'] === 'light', 'valid preferences were not applied');
preference_check($preferences['westy_detail'] === 'detailed' && $preferences['quiet_hours_start'] === '21:30', 'experience or notifications were lost');

$claims['8west:preferences']['sub'] = 't9u9';
$fallback = suite_preferences_from_claim($claims);
preference_check($fallback['version'] === 0 && $fallback['theme'] === 'dark', 'malformed preferences did not fail soft');

$_SESSION = [];
preference_check(mp_display_time_zone() === 'America/Los_Angeles', 'missing session preferences did not use the suite default');
foreach ([null, 'malformed', [], ['time_format' => '24h']] as $missing) {
    $_SESSION['suite_preferences'] = $missing;
    preference_check(mp_display_time_zone() === 'America/Los_Angeles', 'missing time zone did not use the suite default');
}
foreach (['Europe/London', 'Asia/Tokyo', 'Etc/GMT+5', 'UTC'] as $zone) {
    $_SESSION['suite_preferences'] = ['time_zone' => $zone];
    preference_check(mp_display_time_zone() === $zone, 'valid preferred time zone was not kept: ' . $zone);
}
foreach (['Not/A_Zone', '', '+05:00', '+0500', 'America/Los Angeles', str_repeat('x', 80), null, 42, ['UTC'], new stdClass()] as $zone) {
    $_SESSION['suite_preferences'] = ['time_zone' => $zone];
    preference_check(mp_display_time_zone() === 'America/Los_Angeles', 'unusable preferred time zone did not use the suite default');
}
$_SESSION['suite_preferences'] = ['time_zone' => 'Asia/Tokyo'];
preference_check(mp_display_time_zone(['time_zone' => 'Europe/London']) === 'Europe/London', 'explicit preferences did not override the session');
preference_check(mp_display_time_zone([]) === suite_preferences_defaults()['time_zone'], 'explicit empty preferences did not use the suite default');
$_SESSION = [];

echo "suite_preferences_test: ok\n";
