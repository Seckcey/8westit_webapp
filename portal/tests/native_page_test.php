<?php
/**
 * Where an old Mac or Linux address goes (P16 slice 5): mp_native_page_moved() and mp_native_page_job() in
 * lib/native_page.php, run for real.
 *
 * Hermetic: the constant and the two functions are taken from the REAL lib/native_page.php source and run on
 * their own. No database, no configuration, no session.
 *
 * What it proves:
 *   - a GET of native_device.php goes to agent.php for the same computer, with its section, the job whose
 *     result to show, and the part of a section an old ?tab=services or ?tab=performance link named;
 *   - the id is the checked computer's, never one from the request;
 *   - a section that is not one of the five, a job that is not a positive whole number, and every other value
 *     in the request are dropped, so the address only ever has the shape agent.php?id=N[&tab=S][&job=N][#part].
 *
 *   php portal/tests/native_page_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$src = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/native_page.php'));
$take = static function (string $from, string $to) use ($src): string {
    $a = strpos($src, $from);
    $b = strpos($src, $to, (int)$a);
    if ($a === false || $b === false) throw new RuntimeException('not found in lib/native_page.php: ' . $from);
    return substr($src, $a, $b - $a);
};
eval($take('const MP_NATIVE_PAGE_TABS', "\n/**"));
eval($take('function mp_native_page_moved(', "\n/**"));
eval($take('function mp_native_page_job(', "\n/**"));

$checks = 0;
function np_check(bool $ok, string $what): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($what);
    $checks++;
    echo "ok $what\n";
}
$moved = static fn(array $q): string => mp_native_page_moved(7, $q);

np_check($moved([]) === 'agent.php?id=7', 'no section: the computer page as it opens');
foreach (['overview', 'software', 'run', 'activity', 'details'] as $tab) np_check($moved(['tab' => $tab]) === 'agent.php?id=7&tab=' . $tab, "section $tab is kept");
np_check($moved(['tab' => 'services']) === 'agent.php?id=7&tab=run#services', 'an old Services link lands on that part of Run');
np_check($moved(['tab' => 'performance', 'job' => '5']) === 'agent.php?id=7&tab=details&job=5#performance', 'an old Performance link lands on that part of Details');
np_check($moved(['tab' => 'activity', 'job' => '9101']) === 'agent.php?id=7&tab=activity&job=9101', 'a result link keeps its job (the browser keeps #result-N itself)');
np_check($moved(['id' => '8', 'tab' => 'run']) === 'agent.php?id=7&tab=run', 'the id is the checked computer\'s, never the request\'s');

// sections that are not the five
foreach (['//evil.example', 'https://evil.example', 'run#x', "run\r\nLocation: https://evil.example", 'RUN', 'timeline', ' run', ''] as $bad)
    np_check($moved(['tab' => $bad]) === 'agent.php?id=7', 'section ' . json_encode($bad) . ' is dropped');
np_check($moved(['tab' => ['run']]) === 'agent.php?id=7', 'a section sent as a list is dropped');

// jobs that are not a positive whole number
foreach (['0', '-1', '+5', '05', ' 5', '5 ', '5abc', '1e3', '0x1A', '5.0', '99999999999999999999', '', 'https://evil.example'] as $bad)
    np_check($moved(['tab' => 'activity', 'job' => $bad]) === 'agent.php?id=7&tab=activity', 'job ' . json_encode($bad) . ' is dropped');
np_check($moved(['job' => ['5']]) === 'agent.php?id=7', 'a job sent as a list is dropped');
np_check(mp_native_page_job(['job' => '42']) === 42 && mp_native_page_job([]) === 0 && mp_native_page_job(['job' => '0']) === 0
    && mp_native_page_job(['job' => '-3']) === 0 && mp_native_page_job(['job' => ['1']]) === 0, 'the job to show: a positive whole number, or none');

// nothing else from the request is carried
np_check($moved(['tab' => 'run', 'next' => 'https://evil.example', 'return' => '//evil.example', 'url' => 'javascript:alert(1)']) === 'agent.php?id=7&tab=run', 'every other value is dropped');

// whatever is asked, only one shape comes back
$shape = '/^agent\.php\?id=7(&tab=(overview|software|run|activity|details))?(&job=[1-9][0-9]*)?(#(services|performance))?$/';
$pool = ['run', 'services', 'performance', 'activity', '//x', '%2F%2Fx', "\n", '#', '?', '&tab=run', '1', '0', '-1', '12', 'é', str_repeat('a', 300)];
$odd = 0;
mt_srand(5);
for ($i = 0; $i < 2000; $i++) {
    $q = [];
    foreach (['tab', 'job', 'id', 'next'] as $k) if (mt_rand(0, 2) > 0) $q[$k] = mt_rand(0, 4) === 0 ? [$pool[mt_rand(0, count($pool) - 1)]] : $pool[mt_rand(0, count($pool) - 1)];
    if (!preg_match($shape, $moved($q))) $odd++;
}
np_check($odd === 0, '2000 made-up requests: every address is agent.php?id=7 with only a known section, job and part');

echo "Native page: $checks checks passed\n";
