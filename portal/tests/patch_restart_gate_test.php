<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/patch_restart_gate.php';

$now = strtotime('2026-11-20 01:00:00 UTC');
$cases = [
    // Policy, seconds remaining in one occurrence (null means none), minutes since install, admit.
    ['force',       null, 60, false],
    ['force',        600, 60, true],
    ['if_required', null, 60, false],
    ['if_required',  600, 60, true],
    ['never',       null, 60, false],
    ['never',        600, 60, false],
    ['force',         60, 60, false],
    ['if_required',  420, 60, true],
    ['if_required',  419, 60, false],
    ['force',        600, 59, false],
    ['if_required',  600, 59, false],
];
$failed = 0;
foreach ($cases as [$policy, $remaining, $elapsed, $expected]) {
    $covers = static fn(int $start, int $through): bool =>
        $remaining !== null && $start === $now && $through <= $now + $remaining;
    $actual = patch_restart_allowed($policy, $now - $elapsed * 60, 60, 300, $now, $covers);
    if ($actual !== $expected) {
        fwrite(STDERR, "$policy, window seconds " . ($remaining ?? 'none') . ", grace elapsed $elapsed min failed\n");
        ++$failed;
    }
}
if ($failed) exit(1);
echo count($cases) . " patch restart decisions passed\n";
