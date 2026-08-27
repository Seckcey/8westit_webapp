<?php
/** Protected applier/verifier for the Westy health and failure-only outbox tables. CLI only. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/westy_failure_outbox_migration_contract.php';

function wfo_applier_fail(string $reason): never
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function wfo_applier_emit(array $value): never
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function wfo_applier_arg(array $argv, string $name): ?string
{
    $index=array_search($name,$argv,true);
    return $index===false || !isset($argv[$index+1]) ? null : (string)$argv[$index+1];
}

/** @return array<string,mixed> */
function wfo_applier_db_config(string $portalRoot): array
{
    $path=rtrim($portalRoot,'/\\') . '/config/config.php';
    if (!is_file($path)) wfo_applier_fail('config.php not found under the portal root');
    try { $config=require $path; }
    catch (Throwable $e) { wfo_applier_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        wfo_applier_fail('config.php has no db section');
    }
    foreach (['host','name','user','pass'] as $key) {
        if (!array_key_exists($key,$config['db'])) wfo_applier_fail('config.php db section is incomplete');
    }
    if (!is_string($config['db']['name'])
        || preg_match('/^[A-Za-z0-9_]{1,64}$/D',$config['db']['name'])!==1) {
        wfo_applier_fail('config.php database name is invalid');
    }
    return $config['db'];
}

function wfo_applier_connect(array $db): PDO
{
    $port=!empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset=$db['charset'] ?? 'utf8mb4';
    try {
        $pdo=new PDO(
            "mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}",
            (string)$db['user'],(string)$db['pass'],[
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES=>false,
            ]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (Throwable $e) { wfo_applier_fail('database connection failed'); }
}

function wfo_applier_validate_manifest(string $path): string
{
    if (!is_file($path) || is_link($path)) wfo_applier_fail('--manifest is required');
    try { $manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { wfo_applier_fail('manifest is not valid JSON'); }
    if (!is_array($manifest) || wfo_manifest_errors($manifest)!==[]) {
        wfo_applier_fail('manifest values mismatch');
    }
    return $manifest['targetSha'];
}

function wfo_applier_write_backup_config(array $db,string $out): string
{
    if ($out==='' || file_exists($out) || is_link($out)) {
        wfo_applier_fail('backup defaults arguments are invalid');
    }
    $quote=static fn(string $value): string => '"' . str_replace(['\\','"'],['\\\\','\\"'],$value) . '"';
    $passwordKey='pass' . 'word=';
    $lines=['[client]','host='.$quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']);
    $lines[]=$passwordKey.$quote((string)$db['pass']);
    $lines[]='[mysqldump]';
    $lines[]='host='.$quote((string)$db['host']);
    if (!empty($db['port'])) $lines[]='port='.(int)$db['port'];
    $lines[]='user='.$quote((string)$db['user']);
    $lines[]=$passwordKey.$quote((string)$db['pass']);
    $old=umask(0077);
    $ok=@file_put_contents($out,implode("\n",$lines)."\n");
    umask($old);
    if ($ok===false) wfo_applier_fail('could not write backup options file');
    @chmod($out,0600);
    return (string)$db['name'];
}

if (defined('MP_WFO_APPLIER_LIBRARY_ONLY')) return;

$argv=$_SERVER['argv'] ?? [];
$sub=(string)($argv[1] ?? '');

if ($sub==='validate-manifest') {
    $path=wfo_applier_arg($argv,'--manifest');
    if ($path===null) wfo_applier_fail('--manifest is required');
    echo wfo_applier_validate_manifest($path),"\n";
    exit(0);
}

if ($sub==='introspect' || $sub==='plan') {
    $portal=wfo_applier_arg($argv,'--portal-root');
    if ($portal===null || $portal==='') wfo_applier_fail('--portal-root is required');
    $db=wfo_applier_db_config($portal);
    $pdo=wfo_applier_connect($db);
    try { $snapshot=wfo_migration_snapshot($pdo,(string)$db['name']); }
    catch (Throwable $e) { wfo_applier_fail('database introspection failed'); }
    wfo_applier_emit(['action'=>$sub==='plan'?'plan':'introspect']+$snapshot);
}

if ($sub==='backup-defaults' || $sub==='backup-config') {
    $portal=wfo_applier_arg($argv,'--portal-root');
    $out=wfo_applier_arg($argv,'--out');
    if ($portal===null || $portal==='' || $out===null) {
        wfo_applier_fail('backup defaults arguments are invalid');
    }
    $db=wfo_applier_db_config($portal);
    echo wfo_applier_write_backup_config($db,$out),"\n";
    exit(0);
}

if ($sub==='apply') {
    $portal=wfo_applier_arg($argv,'--portal-root');
    $file=wfo_applier_arg($argv,'--migration-file');
    if ($portal===null || $portal==='' || $file===null || !is_file($file) || is_link($file)) {
        wfo_applier_fail('apply arguments are invalid');
    }
    $sql=file_get_contents($file);
    if (!is_string($sql) || wfo_payload_errors($sql,true)!==[]) {
        wfo_applier_fail('migration payload checksum, size, or statement shape mismatch: refused');
    }
    $statements=wfo_split_statements(wfo_exec_section($sql));
    $db=wfo_applier_db_config($portal);
    $pdo=wfo_applier_connect($db);
    try { $locked=wfo_migration_lock($pdo); }
    catch (Throwable $e) { wfo_applier_fail('migration advisory lock could not be acquired'); }
    if (!$locked) wfo_applier_fail('migration advisory lock is already held: refused');
    try {
        $result=wfo_apply_statements($pdo,(string)$db['name'],$statements);
        wfo_migration_unlock($pdo);
        wfo_applier_emit(['action'=>'apply','ok'=>true,'resumed_from'=>$result['resumed_from']]+$result['post']);
    } catch (Throwable $e) {
        wfo_migration_unlock($pdo);
        if ($e->getMessage()==='existing final schema') {
            wfo_applier_fail('Westy failure S2 is already exact; protected receipt verification is required');
        }
        if ($e->getMessage()==='existing object drift') {
            wfo_applier_fail('Westy failure objects are not exact pristine S0 or empty resumable S1');
        }
        if (str_contains($e->getMessage(),'checkpoint') || str_contains($e->getMessage(),'post-apply')) {
            wfo_applier_fail($e->getMessage() . '; verified backup must be retained');
        }
        wfo_applier_fail('migration execution failed');
    }
}

wfo_applier_fail('unknown subcommand');
