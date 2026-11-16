<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../lib/script_runs.php';
$config = null;
function cfg(string $key, mixed $default = null): mixed { global $config; return $config; }
$checks = 0;
function src_check(bool $ok, string $why): void { global $checks; if (!$ok) throw new RuntimeException($why); $checks++; }
foreach ([null, false, true, '', 'enabled', 1, [], ['enabled' => 1], ['enabled' => 'true'], ['enabled' => false]] as $config) {
    src_check(!script_runs_enabled(), 'only a strict boolean inside an array enables runs');
}
$config = ['enabled' => true]; src_check(script_runs_enabled(), 'explicit true');
$config = ['enabled' => false];
final class SrProbeStatement extends PDOStatement { public function __construct() {} public function closeCursor(): bool { return true; } }
final class SrProbePdo extends PDO
{
    public int $queries = 0;
    public function __construct(private int $error = 0) {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries++;
        src_check($query === 'SELECT script_run_id FROM jobs LIMIT 0', 'bounded link-only probe');
        if ($this->error) { $e = new PDOException('synthetic database error'); $e->errorInfo = ['HY000', $this->error, 'synthetic']; throw $e; }
        return new SrProbeStatement();
    }
}
foreach ([1146, 1054] as $error) {
    $pdo = new SrProbePdo($error);
    src_check(!script_runs_job_column($pdo) && !script_runs_storage_available($pdo), 'absent schema has no full-storage probe');
    src_check(!script_runs_job_column($pdo) && $pdo->queries === 1, 'absence cached per connection');
}
foreach ([1045, 1205, 1213, 2006] as $error) {
    try { script_runs_job_column(new SrProbePdo($error)); throw new LogicException('database error hidden'); }
    catch (PDOException $e) { src_check((int)$e->errorInfo[1] === $error, 'unrelated database errors propagate'); }
}
$old = new SrProbePdo(1054); $installed = new SrProbePdo();
src_check(script_runs_history_filter($old) === ['sql'=>'1=1','params'=>[]], 'pre-migration history has no new SQL or binding');
try { script_runs_history_filter($old, 'jobs; DROP TABLE jobs'); throw new LogicException('Invalid history alias accepted'); }
catch (InvalidArgumentException) { src_check(true, 'history alias is a closed vocabulary'); }
$missingId = new SrProbePdo();
src_check(!script_runs_job_is_linked($missingId, 0, 1) && $missingId->queries === 0, 'missing job id performs no schema or linkage lookup');
$manifest = json_decode(file_get_contents(__DIR__ . '/script_run_writers.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($manifest as $writer) {
    if ($writer['handling'] !== 'exclude') continue; // Canonical transactions have their own seeded tests.
    $sql = $writer['sql'];
    src_check(script_runs_legacy_sql($old, $sql, $writer['alias']) === str_replace('/*script_run_legacy*/', '', $sql), 'absent-column SQL unchanged at ' . $writer['context']);
    src_check(str_ends_with(script_runs_legacy_sql($installed, $sql, $writer['alias']), ' AND ' . $writer['alias'] . '.script_run_id IS NULL'), 'installed-schema alias exclusion at ' . $writer['context']);
}
src_check($old->queries === 1 && $installed->queries === 1, 'request caches do not cross connections');
foreach (['bad alias', 'jobs; DROP TABLE jobs'] as $alias) {
    try { script_runs_legacy_sql($installed, 'SELECT 1/*script_run_legacy*/', $alias); throw new LogicException('invalid alias accepted'); }
    catch (InvalidArgumentException) { src_check(true, 'source alias validated'); }
}
foreach (['SELECT 1', 'SELECT 1/*script_run_legacy*//*script_run_legacy*/'] as $sql) {
    try { script_runs_legacy_sql($installed, $sql); throw new LogicException('invalid slot accepted'); }
    catch (InvalidArgumentException) { src_check(true, 'one explicit SQL slot required'); }
}
echo "script-run compatibility helpers: $checks passed\n";
