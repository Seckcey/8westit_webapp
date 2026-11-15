<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/script_run_writer_scan.php';
$manifest = json_decode(file_get_contents(__DIR__ . '/script_run_writers.json'), true, 512, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 2);
$writers = sr_scan_repository($root);
sr_scan_verify($writers, $manifest);
$checks = 1;
$check = static function (bool $ok, string $why) use (&$checks): void {
    if (!$ok) throw new RuntimeException($why); $checks++;
};
$reject = static function (callable $call, string $why) use ($check): void {
    try { $call(); } catch (RuntimeException) { $check(true, $why); return; }
    throw new RuntimeException('Scanner accepted ' . $why);
};
$check(count($writers) === 30, '29 listed writers plus the joined repair writer');
$check(count(array_unique(array_column($writers, 'file'))) === 13, 'thirteen writer files');
$unsafe = '<?php function extra($pdo) { $pdo->exec("UPDATE jobs SET status=1 WHERE id=1"); }';
$reject(static fn() => sr_scan_verify(array_merge($writers, sr_scan_source($unsafe, 'portal/lib/new.php')), $manifest), 'new file');
$file = $manifest[0]['file'];
$reject(static fn() => sr_scan_verify(sr_scan_source(file_get_contents($root . '/' . $file) . substr($unsafe, 5), $file),
    array_values(array_filter($manifest, static fn($r) => $r['file'] === $file))), 'extra statement in an existing file');
foreach ([
    '<?php $pdo->exec("UP" . "DATE LOW_PRIORITY IGNORE `jobs` AS j SET j.status=1 WHERE j.id=1");',
    '<?php $pdo->exec("UP" . ("DATE jobs SET status=1 WHERE id=1"));',
    '<?php $pdo->exec("UPDATE (jobs j JOIN things x ON x.id=j.id) SET j.status=1 WHERE j.id=1");',
    '<?php $pdo->exec("UPDATE things x JOIN `jobs` AS j ON j.id=x.id SET j.status=1 WHERE x.id=1");',
    '<?php /* script_run_id IS NULL */ $pdo->exec("UPDATE jobs SET status=1 WHERE id=1");',
    '<?php $pdo->exec("UPDATE jobs SET output=\'script_run_id IS NULL\' WHERE id=1");',
    '<?php $pdo->exec("UPDATE " . $table . " SET status=1 WHERE id=1");',
    '<?php $pdo->exec("UPDATE $table SET status=1 WHERE id=1");',
    '<?php $sql="UPDATE "; $sql.="jobs SET status=1 WHERE id=1"; $pdo->exec($sql);',
    '<?php $pdo->exec("UPDATE things SET x=1; UPDATE jobs SET status=1");',
] as $source) $reject(static fn() => sr_scan_verify(sr_scan_source($source, 'portal/extra.php'), []), 'unsafe SQL variant');
$check(count(sr_scan_source('<?php // UPDATE jobs SET x=1
/* UPDATE jobs SET x=2 */ $note="Skip paused update jobs";', 'comment.php')) === 0, 'comments and non-SQL text are ignored');
$check(count(sr_scan_source('<?php $pdo->exec("UPDATE things x JOIN jobs j ON j.id=x.id SET x.value=1 WHERE x.id=1");', 'read.php')) === 0, 'a read-only join is not a jobs writer');
$aliased = sr_scan_source('<?php function f($p) { $p->exec(script_runs_legacy_sql($p, "UPDATE `jobs` AS j SET j.status=1 WHERE j.id=1/*script_run_legacy*/", "j")); }', 'guard.php');
$check(count($aliased) === 1 && $aliased[0]['guarded'] && $aliased[0]['alias'] === 'j', 'correct builder and backtick alias recognized');
$wrong = str_replace('"j"));', '"jobs"));', '<?php $p->exec(script_runs_legacy_sql($p, "UPDATE jobs j SET j.status=1 WHERE j.id=1/*script_run_legacy*/", "j"));');
$check(!sr_scan_source($wrong, 'wrong.php')[0]['guarded'], 'wrong jobs alias is not a guard');
echo "script-run writer scanner: $checks passed; " . count($writers) . " writers in 13 files\n";
