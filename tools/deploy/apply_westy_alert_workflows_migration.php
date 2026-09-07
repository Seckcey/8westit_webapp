<?php
/** Protected applier/verifier for the Westy alert workflows workflow marker and alert workflow table. CLI only. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/westy_alert_workflows_migration_contract.php';

function waw_applier_fail(string $reason): never
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function waw_applier_emit(array $value): never
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function waw_applier_arg(array $argv, string $name): ?string
{
    $index=array_search($name,$argv,true);
    return $index===false || !isset($argv[$index+1]) ? null : (string)$argv[$index+1];
}

/** @return array<string,mixed> */
function waw_applier_db_config(string $portalRoot): array
{
    $path=rtrim($portalRoot,'/\\') . '/config/config.php';
    if (!is_file($path)) waw_applier_fail('config.php not found under the portal root');
    try { $config=require $path; }
    catch (Throwable $e) { waw_applier_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        waw_applier_fail('config.php has no db section');
    }
    foreach (['host','name','user','pass'] as $key) {
        if (!array_key_exists($key,$config['db'])) waw_applier_fail('config.php db section is incomplete');
    }
    if (!is_string($config['db']['name'])
        || preg_match('/^[A-Za-z0-9_]{1,64}$/D',$config['db']['name'])!==1) {
        waw_applier_fail('config.php database name is invalid');
    }
    return $config['db'];
}

function waw_applier_connect(array $db): PDO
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
    } catch (Throwable $e) { waw_applier_fail('database connection failed'); }
}

function waw_applier_validate_manifest(string $path): string
{
    if (!is_file($path) || is_link($path)) waw_applier_fail('--manifest is required');
    try { $manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { waw_applier_fail('manifest is not valid JSON'); }
    if (!is_array($manifest) || waw_manifest_errors($manifest)!==[]) {
        waw_applier_fail('manifest values mismatch');
    }
    return $manifest['targetSha'];
}

function waw_applier_write_backup_config(array $db,string $out): string
{
    if ($out==='' || file_exists($out) || is_link($out)) {
        waw_applier_fail('backup defaults arguments are invalid');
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
    if ($ok===false) waw_applier_fail('could not write backup options file');
    @chmod($out,0600);
    return (string)$db['name'];
}

if (defined('MP_WAW_APPLIER_LIBRARY_ONLY')) return;

$argv=$_SERVER['argv'] ?? [];
$sub=(string)($argv[1] ?? '');

if ($sub==='validate-manifest') {
    $path=waw_applier_arg($argv,'--manifest');
    if ($path===null) waw_applier_fail('--manifest is required');
    echo waw_applier_validate_manifest($path),"\n";
    exit(0);
}

if ($sub==='introspect' || $sub==='plan') {
    $portal=waw_applier_arg($argv,'--portal-root');
    if ($portal===null || $portal==='') waw_applier_fail('--portal-root is required');
    $db=waw_applier_db_config($portal);
    $pdo=waw_applier_connect($db);
    try { $snapshot=waw_migration_snapshot($pdo,(string)$db['name']); }
    catch (Throwable $e) { waw_applier_fail('database introspection failed'); }
    waw_applier_emit(['action'=>$sub==='plan'?'plan':'introspect']+$snapshot);
}

if ($sub==='backup-defaults' || $sub==='backup-config') {
    $portal=waw_applier_arg($argv,'--portal-root');
    $out=waw_applier_arg($argv,'--out');
    if ($portal===null || $portal==='' || $out===null) {
        waw_applier_fail('backup defaults arguments are invalid');
    }
    $db=waw_applier_db_config($portal);
    echo waw_applier_write_backup_config($db,$out),"\n";
    exit(0);
}

if ($sub==='apply') {
    $portal=waw_applier_arg($argv,'--portal-root');
    $file=waw_applier_arg($argv,'--migration-file');
    if ($portal===null || $portal==='' || $file===null || !is_file($file) || is_link($file)) {
        waw_applier_fail('apply arguments are invalid');
    }
    $sql=file_get_contents($file);
    if (!is_string($sql) || waw_payload_errors($sql,true)!==[]) {
        waw_applier_fail('migration payload checksum, size, or statement shape mismatch: refused');
    }
    $statements=waw_split_statements(waw_exec_section($sql));
    $db=waw_applier_db_config($portal);
    $pdo=waw_applier_connect($db);
    try { $locked=waw_migration_lock($pdo); }
    catch (Throwable $e) { waw_applier_fail('migration advisory lock could not be acquired'); }
    if (!$locked) waw_applier_fail('migration advisory lock is already held: refused');
    try {
        $result=waw_apply_statements($pdo,(string)$db['name'],$statements);
        waw_migration_unlock($pdo);
        waw_applier_emit(['action'=>'apply','ok'=>true,'resumed_from'=>$result['resumed_from']]+$result['post']);
    } catch (Throwable $e) {
        waw_migration_unlock($pdo);
        if ($e->getMessage()==='existing final schema') {
            waw_applier_fail('Westy alert workflows S2 is already exact; protected receipt verification is required');
        }
        if ($e->getMessage()==='existing object drift') {
            waw_applier_fail('Westy alert workflows objects are not exact pristine S0 or empty resumable S1');
        }
        if (str_contains($e->getMessage(),'checkpoint') || str_contains($e->getMessage(),'post-apply')) {
            waw_applier_fail($e->getMessage() . '; verified backup must be retained');
        }
        waw_applier_fail('migration execution failed');
    }
}

waw_applier_fail('unknown subcommand');
