<?php
/**
 * The freshness line (lib/freshness.php): "Based on reports received by 2:15 pm."
 *
 * Hermetic: the real functions, no database, no configuration.
 *
 * What it proves:
 *   - the time is told on the signed-in person's own clock: their time zone and 12 or 24 hours, by the
 *     rules Audit trail uses (24 hours when chosen, or when left to locale and the locale is en-GB);
 *   - a missing time zone, or one PHP does not know, falls back to the suite default and still gives a time;
 *   - the line is one sentence with one machine-readable time, an optional further sentence and an
 *     optional Refresh link, and everything it prints is escaped;
 *   - the "some reports didn't load" callout says so, says what it means, and offers one way to try again.
 *
 *   php portal/tests/freshness_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
require __DIR__ . '/../lib/freshness.php';

$checks = 0;
function fresh_check(bool $ok, string $why): void { global $checks; if (!$ok) throw new RuntimeException($why); ++$checks; }
$out = static function (callable $render): string { ob_start(); $render(); return (string)ob_get_clean(); };

$moment = strtotime('2026-11-10 22:41:00 UTC');
$clock = static fn(array $prefs, ?int $at = null): string => mp_fresh_clock($at ?? $GLOBALS['moment'], $prefs);

// ── the person's own clock ──
fresh_check($clock(['time_zone' => 'America/Los_Angeles', 'time_format' => 'locale', 'locale' => 'en-US']) === '2:41 pm', '12 hours in Los Angeles');
fresh_check($clock(['time_zone' => 'America/Los_Angeles', 'time_format' => '24h', 'locale' => 'en-US']) === '14:41', '24 hours when that is the choice');
fresh_check($clock(['time_zone' => 'America/Los_Angeles', 'time_format' => '12h', 'locale' => 'en-GB']) === '2:41 pm', '12 hours when that is the choice, whatever the locale');
fresh_check($clock(['time_zone' => 'Europe/London', 'time_format' => 'locale', 'locale' => 'en-GB']) === '22:41', 'left to locale, en-GB reads 24 hours');
fresh_check($clock(['time_zone' => 'Asia/Tokyo', 'time_format' => 'locale', 'locale' => 'en-US']) === '7:41 am', 'the same moment in Tokyo');
fresh_check($clock(['time_zone' => 'UTC', 'time_format' => '24h']) === '22:41', 'UTC');
fresh_check($clock(['time_zone' => 'America/Los_Angeles', 'time_format' => '12h'], strtotime('2026-11-11 08:00:00 UTC')) === '12:00 am', 'midnight reads 12:00 am');
fresh_check($clock(['time_zone' => 'America/Los_Angeles', 'time_format' => '12h'], strtotime('2026-11-11 20:05:00 UTC')) === '12:05 pm', 'noon reads 12:05 pm');
fresh_check($clock(['time_zone' => 'America/Los_Angeles', 'time_format' => '24h'], strtotime('2026-11-11 08:00:00 UTC')) === '00:00', 'midnight reads 00:00');
// ── a zone that is not usable: the suite default, and still a time ──
foreach (['Not/A_Zone', '<script>alert(1)</script>', '', str_repeat('x', 80), 'America/Los Angeles', null, 42, ['x']] as $bad) {
    fresh_check($clock(['time_zone' => $bad, 'time_format' => '24h']) === '14:41', 'an unusable zone falls back to the suite default: ' . json_encode($bad));
}
fresh_check($clock([]) === '2:41 pm', 'no preferences at all: the suite default, 12 hours');
fresh_check($clock(['time_format' => 'locale', 'locale' => 'en-GB']) === '14:41', 'a missing zone keeps the chosen locale clock format');
// with no preferences passed it reads the session's, as the layout does
$_SESSION = ['suite_preferences' => ['time_zone' => 'Europe/Berlin', 'time_format' => '24h', 'locale' => 'en-US']];
fresh_check(mp_fresh_clock($moment) === '23:41', 'the signed-in person\'s preferences are read from the session');
// With nothing usable in the session it uses the suite's defaults, as the layout does for data-time-zone,
// so the two agree. The helper loads the real suite_preferences_defaults(), without a test stand-in.
$_SESSION = ['suite_preferences' => 'nonsense'];
fresh_check(mp_fresh_clock($moment) === '2:41 pm', 'a session value that is not a list is ignored: the suite\'s defaults');
$_SESSION = [];
fresh_check(mp_fresh_clock($moment) === '2:41 pm', 'no session preferences: the suite\'s defaults, not UTC');
fresh_check(str_contains((string)file_get_contents(__DIR__ . '/../lib/render.php'), "\$_SESSION['suite_preferences'] : suite_preferences_defaults();"), 'which is the fallback the layout uses');
$_SESSION = ['suite_preferences' => ['time_zone' => 'America/Los_Angeles', 'time_format' => 'locale', 'locale' => 'en-US']];

// ── the line ──
$line = $out(static fn() => mp_fresh_line('work_queue.php', '', $moment));
fresh_check($line === '<p class="mp-fresh-line muted small" data-fresh-line>Based on reports received by <time datetime="2026-11-10T22:41:00Z" data-fresh-time>2:41 pm</time>. <a href="work_queue.php">Refresh</a></p>', 'The line, with its time and a refresh: ' . $line);
fresh_check($out(static fn() => mp_fresh_line('', '', $moment)) === '<p class="mp-fresh-line muted small" data-fresh-line>Based on reports received by <time datetime="2026-11-10T22:41:00Z" data-fresh-time>2:41 pm</time>.</p>', 'With no address there is no link');
$more = $out(static fn() => mp_fresh_line('', 'An empty section can also mean a report did not load.', $moment));
fresh_check(str_ends_with($more, '</time>. An empty section can also mean a report did not load.</p>'), 'One more sentence can follow on the same line');
fresh_check(substr_count($line, '<time ') === 1 && substr_count($line, 'Based on reports received by') === 1, 'One sentence, one time');
$odd = $out(static fn() => mp_fresh_line('a.php?x=1&y="2"', '', $moment));
fresh_check(str_contains($odd, 'href="a.php?x=1&amp;y=&quot;2&quot;"') && !str_contains($odd, 'y="2"'), 'The address is escaped');
$now = $out(static fn() => mp_fresh_line('x.php'));
fresh_check(preg_match('~<time datetime="(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ)" data-fresh-time>\d{1,2}:\d\d (am|pm)</time>~', $now, $m) === 1 && abs(strtotime($m[1]) - time()) <= 5, 'With no moment given it is now');

// ── a report really did not load ──
$problem = $out(static fn() => mp_fresh_problem('index.php'));
fresh_check(str_contains($problem, 'role="status"') && str_contains($problem, '<div class="mp-panel-title">Some reports didn&#039;t load</div>')
    && str_contains($problem, 'What you see may be incomplete. <a class="btn-sm" href="index.php">Try again</a>'), 'The callout says so, says what it means and offers one way to try again');
fresh_check(substr_count($problem, '<a ') === 1 && stripos($problem, 'healthy') === false, 'One action, and no verdict');
// it wears the caution style the stylesheet has (.mp-panel.is-warn); "is-warning" is not a panel style
fresh_check(str_contains($problem, '<div class="mp-panel is-warn mp-fresh-problem" role="status">') && !str_contains($problem, 'is-warning'), 'The callout uses a panel style that exists');
fresh_check(preg_match('/\.mp-panel\.is-warn\{/', (string)file_get_contents(__DIR__ . '/../public/assets/css/app.css')) === 1, 'which the shared stylesheet defines');
// a page that knows which report it was says so in its own words, escaped
$named = $out(static fn() => mp_fresh_problem('noc.php', "Couldn't read computers", 'The list <b>did not</b> load.'));
fresh_check(str_contains($named, '<div class="mp-panel-title">Couldn&#039;t read computers</div>')
    && str_contains($named, '<div class="mp-panel-sub">The list &lt;b&gt;did not&lt;/b&gt; load. <a class="btn-sm" href="noc.php">Try again</a></div>'), 'Its own title and sentence, escaped');

// ── it only tells the time: nothing in the file reads a report or decides what is healthy ──
$source = (string)file_get_contents(__DIR__ . '/../lib/freshness.php');
fresh_check(preg_match('/\bdb\(|tenant_|->query\(|->prepare\(|\$_GET|\$_POST/', $source) === 0, 'The helper reads no data and no request');

echo "Freshness line: $checks checks passed\n";
