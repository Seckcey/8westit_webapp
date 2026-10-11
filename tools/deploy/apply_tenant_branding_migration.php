<?php
/** Fixed additive DDL. The protected runner owns backup, confirmation, intent and receipts. */
declare(strict_types=1);
const TBM_ID = 'tenant_branding';
const TBM_PATH = 'portal/db/migrations/2026-10-11_tenant_branding.sql';
const TBM_FULL = 'd1500199cb7b66e5fcff5f23efb64a5bfacf89eb3391fae22c456e8a53ed5d1a';
const TBM_EXEC = '02b5fed4c62121dc8b851ca52b2e61a361ac3833fdf828d450afb8fef556d6bb';
const TBM_SIZE = 642;

function tbm_columns(): array
{
    return ['brand_revision' => ['bigint unsigned', 'NO', '0', '', null],
        'brand_logo' => ['mediumblob', 'YES', null, '', null],
        'brand_logo_mime' => ['varchar(32)', 'YES', null, '', 'utf8mb4_general_ci'],
        'brand_logo_sha256' => ['char(64)', 'YES', null, '', 'ascii_bin'],
        'brand_logo_width' => ['int unsigned', 'YES', null, '', null],
        'brand_logo_height' => ['int unsigned', 'YES', null, '', null]];
}

function tbm_snapshot(PDO $pdo, string $schema): array
{
    $q = $pdo->prepare("SELECT engine,table_collation FROM information_schema.tables WHERE table_schema=? AND table_name='tenant_settings'");
    $q->execute([$schema]); $table = $q->fetch(PDO::FETCH_ASSOC);
    $exists = is_array($table); $errors = []; $prerequisites = $exists && $table['engine'] === 'InnoDB';
    $q = $pdo->prepare("SELECT column_name,column_type,is_nullable,column_default,extra,collation_name FROM information_schema.columns WHERE table_schema=? AND table_name='tenant_settings' ORDER BY ordinal_position");
    $q->execute([$schema]); $columns = []; $base = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $default = $c['column_default'];
        if (is_string($default) && in_array(strtolower($default), ['current_timestamp', 'current_timestamp()'], true)) $default = 'current_timestamp';
        $extra = str_replace('current_timestamp()', 'current_timestamp', strtolower($c['extra']));
        $value = [strtolower($c['column_type']), $c['is_nullable'], $default, $extra, $c['collation_name']];
        if (str_starts_with($c['column_name'], 'brand_')) $columns[$c['column_name']] = $value;
        elseif (in_array($c['column_name'], ['tenant_id','alert_email_to','created_at','updated_at'], true)) $base[$c['column_name']] = $value;
    }
    $collation = $exists ? $table['table_collation'] : null;
    $expectedBase = ['tenant_id' => ['int unsigned','NO',null,'',null],
        'alert_email_to' => ['text','YES',null,'',$collation],
        'created_at' => ['datetime','NO','current_timestamp','default_generated',null],
        'updated_at' => ['datetime','NO','current_timestamp','default_generated on update current_timestamp',null]];
    if ($base !== $expectedBase) $prerequisites = false;
    $q = $pdo->prepare("SELECT column_name FROM information_schema.statistics WHERE table_schema=? AND table_name='tenant_settings' AND index_name='PRIMARY' ORDER BY seq_in_index");
    $q->execute([$schema]); if ($q->fetchAll(PDO::FETCH_COLUMN) !== ['tenant_id']) $prerequisites = false;
    $q = $pdo->prepare("SELECT k.column_name,k.referenced_table_name,k.referenced_column_name,r.delete_rule,r.update_rule FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema=k.constraint_schema AND r.constraint_name=k.constraint_name WHERE k.table_schema=? AND k.table_name='tenant_settings' AND k.constraint_name='fk_tenant_settings_tenant'");
    $q->execute([$schema]);
    if ($q->fetchAll(PDO::FETCH_ASSOC) !== [['column_name'=>'tenant_id','referenced_table_name'=>'tenants','referenced_column_name'=>'id','delete_rule'=>'RESTRICT','update_rule'=>'NO ACTION']]) $prerequisites = false;
    $expected = tbm_columns();
    // VARCHAR inherits the installed T-6 text collation; the digest must be ASCII binary.
    $expected['brand_logo_mime'][4] = $collation;
    if ($columns !== [] && $columns !== $expected) $errors[] = 'branding columns';
    if (!$prerequisites) $errors[] = 'T-6 prerequisites';
    $state = $errors !== [] ? 'DRIFT' : ($columns === [] ? 'S0' : 'S1');
    return ['table'=>'tenant_settings', 'table_exists'=>$exists,
        'row_count'=>$exists ? (int)$pdo->query('SELECT COUNT(*) FROM tenant_settings')->fetchColumn() : 0,
        'schema_ok'=>$state==='S1', 'prerequisites_ok'=>$prerequisites, 'partial_create_ok'=>false,
        'drift'=>$state==='DRIFT', 'recovery_state'=>$state, 'mismatches'=>$errors];
}

function tbm_payload(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $exec = strstr($sql, 'SET NAMES utf8mb4;');
    if (strlen($sql) !== TBM_SIZE || !hash_equals(TBM_FULL, hash('sha256', $sql))
        || !is_string($exec) || !hash_equals(TBM_EXEC, hash('sha256', $exec))) throw new RuntimeException('Pinned payload mismatch.');
    $parts = array_values(array_filter(array_map('trim', preg_split('/;\s*(?:\n|$)/', $exec) ?: [])));
    if (count($parts) !== 2) throw new RuntimeException('Statement count mismatch.');
    return $parts;
}

function tbm_main(array $argv): void
{
    $arg = static function (string $name) use ($argv): ?string { $i = array_search($name, $argv, true); return $i === false ? null : ($argv[$i+1] ?? null); };
    $command = $argv[1] ?? '';
    if ($command === 'validate-manifest') {
        $path = $arg('--manifest');
        if (!$path || !is_file($path) || is_link($path)) throw new RuntimeException('Manifest unavailable.');
        $m = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $expected = ['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>TBM_ID,'repoPath'=>TBM_PATH,
            'fileName'=>basename(TBM_PATH),'fullSha256'=>TBM_FULL,'execSha256'=>TBM_EXEC,'mode'=>'100644','sizeBytes'=>TBM_SIZE];
        foreach ($expected as $k=>$v) if (($m[$k] ?? null) !== $v) throw new RuntimeException('Manifest mismatch.');
        if (count($m) !== 10 || preg_match('/\A[a-f0-9]{40}\z/D', (string)($m['targetSha'] ?? '')) !== 1) throw new RuntimeException('Manifest target mismatch.');
        echo $m['targetSha'], "\n"; return;
    }
    $root = $arg('--portal-root');
    if (!$root || !is_file($root.'/config/config.php')) throw new RuntimeException('Configuration unavailable.');
    $config = require $root.'/config/config.php'; $db = $config['db'] ?? null;
    if (!is_array($db) || preg_match('/\A[A-Za-z0-9_]{1,64}\z/D', (string)($db['name'] ?? '')) !== 1) throw new RuntimeException('Database unavailable.');
    $port = (int)($db['port'] ?? 0) ?: 3306;
    if ($command === 'backup-defaults') {
        $out = $arg('--out');
        if (!$out || file_exists($out) || is_link($out)) throw new RuntimeException('Backup path refused.');
        $quote = static fn($v) => '"'.str_replace(['\\','"'], ['\\\\','\\"'], (string)$v).'"';
        $text = "[client]\nhost=".$quote($db['host'])."\nuser=".$quote($db['user'])."\n".'pass'.'word='.$quote($db['pass'])."\nport=".$port."\n";
        $old = umask(0077);
        try { $h = fopen($out, 'x'); if (!$h) throw new RuntimeException('Backup defaults unavailable.');
            if (fwrite($h, $text) !== strlen($text)) throw new RuntimeException('Backup defaults incomplete.');
            fclose($h); if (!chmod($out, 0600)) throw new RuntimeException('Backup defaults mode unavailable.');
        } finally { umask($old); }
        echo $db['name'], "\n"; return;
    }
    $pdo = new PDO('mysql:host='.$db['host'].';port='.$port.';dbname='.$db['name'].';charset=utf8mb4', $db['user'], $db['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_CASE=>PDO::CASE_LOWER, PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec('SET SESSION lock_wait_timeout=10'); $pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
    if (in_array($command, ['plan','introspect','verify'], true)) {
        $snapshot = tbm_snapshot($pdo, $db['name']);
        if ($command === 'verify' && !$snapshot['schema_ok']) throw new RuntimeException('Schema not exact.');
        echo json_encode(['action'=>$command]+$snapshot, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n"; return;
    }
    if ($command !== 'apply') throw new RuntimeException('Unknown command.');
    $path = $arg('--migration-file');
    if (!$path || !is_file($path) || is_link($path)) throw new RuntimeException('Migration unavailable.');
    $parts = tbm_payload((string)file_get_contents($path));
    if ((int)$pdo->query("SELECT GET_LOCK('milepost:migration:tenant_branding',10)")->fetchColumn() !== 1) throw new RuntimeException('Migration lock unavailable.');
    try {
        $before = tbm_snapshot($pdo, $db['name']);
        if ($before['recovery_state'] !== 'S0') throw new RuntimeException('Requires pristine S0; reviewed recovery for all other states.');
        foreach ($parts as $sql) $pdo->exec($sql);
        $after = tbm_snapshot($pdo, $db['name']);
        if (!$after['schema_ok'] || $before['row_count'] !== $after['row_count']) throw new RuntimeException('Postflight failed.');
        echo json_encode(['action'=>'apply','ok'=>true]+$after, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n";
    } finally { $pdo->query("SELECT RELEASE_LOCK('milepost:migration:tenant_branding')"); }
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    try { tbm_main($_SERVER['argv'] ?? []); }
    catch (Throwable $error) { fwrite(STDERR, "Tenant branding migration refused; retain backup and inspect exact schema.\n"); exit(1); }
}
