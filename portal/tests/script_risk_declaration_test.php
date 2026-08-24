<?php
/** Hermetic SQLite proof that a human risk declaration is stored, version-bound, and fail-closed. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!extension_loaded('pdo_sqlite')) { echo "SKIP: pdo_sqlite unavailable\n"; exit(0); }

$parent = realpath(sys_get_temp_dir());
if ($parent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $parent . DIRECTORY_SEPARATOR . 'mp-script-risk-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/portal/lib', 0700, true)) { fwrite(STDERR, "fixture create failed\n"); exit(2); }
register_shutdown_function(static function () use ($root, $parent): void {
    $real = realpath($root);
    if ($real === false
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $parent) . '/')) return;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($real);
});

$source = dirname(__DIR__) . '/lib/scripts.php';
if (!copy($source, $root . '/portal/lib/scripts.php')) { fwrite(STDERR, "fixture copy failed\n"); exit(2); }
$bootstrap = <<<'PHP'
<?php
declare(strict_types=1);
final class TenantScopeMissing extends RuntimeException {}
final class TenantNotScoped extends RuntimeException {}
$GLOBALS['mp_risk_pdo'] = new PDO('sqlite::memory:');
$GLOBALS['mp_risk_pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
function db(): PDO { return $GLOBALS['mp_risk_pdo']; }
function tenant_require(): int { return 7; }
function tenant_query(PDO $pdo, string $sql, array $params = []): PDOStatement {
    $statement = $pdo->prepare($sql); $statement->execute($params); return $statement;
}
function tenant_prepare(PDO $pdo, string $sql): PDOStatement { return $pdo->prepare($sql); }
function cfg(string $key, $default = null) { return $default; }
PHP;
if (file_put_contents($root . '/portal/lib/bootstrap.php', $bootstrap) === false) {
    fwrite(STDERR, "fixture bootstrap failed\n"); exit(2);
}
require $root . '/portal/lib/scripts.php';

$pdo = db();
$pdo->exec('CREATE TABLE scripts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tenant_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    description TEXT NOT NULL,
    language TEXT NOT NULL,
    platform TEXT NOT NULL,
    body TEXT NOT NULL,
    risk_level TEXT NULL,
    generated_by_ai INTEGER NOT NULL DEFAULT 0,
    ai_review_status TEXT NOT NULL DEFAULT "none",
    review_required INTEGER NOT NULL DEFAULT 0,
    version INTEGER NOT NULL DEFAULT 1,
    created_by INTEGER NOT NULL,
    UNIQUE (tenant_id, name)
)');

$pass = 0; $fail = 0;
function srd(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "  ok  $name\n"; } else { $fail++; echo "FAIL  $name\n"; } }
function srd_row(int $id): array {
    $statement = db()->prepare('SELECT * FROM scripts WHERE id=?'); $statement->execute([$id]);
    $row = $statement->fetch(PDO::FETCH_ASSOC); return is_array($row) ? $row : [];
}

$created = script_save(0, 'Human fix', 'Fixture', 'powershell', 'Write-Output 1', 19, ['risk_level' => 'medium']);
$id = (int)($created['id'] ?? 0); $row = srd_row($id);
srd('a human medium-risk declaration is stored and marked for review', !empty($created['ok'])
    && $row['risk_level'] === 'medium' && (int)$row['review_required'] === 1 && (int)$row['version'] === 1);

$low = script_save($id, 'Human fix', 'Fixture', 'powershell', 'Write-Output 2', 19, ['risk_level' => 'low']);
$row = srd_row($id);
srd('editing declared risk stores it on the new exact version and derives the review flag', !empty($low['ok'])
    && $row['risk_level'] === 'low' && (int)$row['review_required'] === 0 && (int)$row['version'] === 2);

$preserved = script_save($id, 'Human fix', 'Fixture changed', 'powershell', 'Write-Output 3', 19);
$row = srd_row($id);
srd('legacy callers that omit risk cannot silently erase an existing declaration', !empty($preserved['ok'])
    && $row['risk_level'] === 'low' && (int)$row['review_required'] === 0 && (int)$row['version'] === 3);

$before = $row;
$invalid = script_save($id, 'Human fix', 'Fixture', 'powershell', 'Write-Output 4', 19, ['risk_level' => 'critical']);
$after = srd_row($id);
srd('an explicit unsupported risk fails before any script change', empty($invalid['ok'])
    && ($invalid['error'] ?? '') === 'Choose a valid script risk level.' && $after === $before);

$ai = script_save(0, 'AI fixture', 'Fixture', 'powershell', 'Write-Output 5', 19, [
    'risk_level' => 'low', 'generated_by_ai' => true, 'ai_review_status' => 'pending', 'review_required' => true,
]);
$aiRow = srd_row((int)($ai['id'] ?? 0));
srd('explicit AI review metadata still overrides the risk-derived default', !empty($ai['ok'])
    && $aiRow['risk_level'] === 'low' && (int)$aiRow['generated_by_ai'] === 1
    && $aiRow['ai_review_status'] === 'pending' && (int)$aiRow['review_required'] === 1);

$aiEdit = script_save((int)$aiRow['id'], 'AI fixture', 'Edited', 'powershell', 'Write-Output 6', 19, [
    'risk_level' => 'low',
]);
$aiEditedRow = srd_row((int)$aiRow['id']);
srd('a human editor cannot lower mandatory review on an AI-created script', !empty($aiEdit['ok'])
    && (int)$aiEditedRow['generated_by_ai'] === 1 && (int)$aiEditedRow['review_required'] === 1
    && (int)$aiEditedRow['version'] === 2);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
