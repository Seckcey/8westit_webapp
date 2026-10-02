<?php
/** Protected applier/verifier for the Westy alert queue durable execution tables. CLI only. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/westy_alert_queue_migration_contract.php';

function waq_applier_fail(string $reason): never
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function waq_applier_emit(array $value): never
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function waq_applier_arg(array $argv, string $name): ?string
{
    $index=array_search($name,$argv,true);
    return $index===false || !isset($argv[$index+1]) ? null : (string)$argv[$index+1];
}

/** @return array<string,mixed> */
function waq_applier_db_config(string $portalRoot): array
{
    $path=rtrim($portalRoot,'/\\') . '/config/config.php';
    if (!is_file($path)) waq_applier_fail('config.php not found under the portal root');
    try { $config=require $path; }
    catch (Throwable $e) { waq_applier_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        waq_applier_fail('config.php has no db section');
    }
    foreach (['host','name','user','pass'] as $key) {
        if (!array_key_exists($key,$config['db'])) waq_applier_fail('config.php db section is incomplete');
    }
    if (!is_string($config['db']['name'])
        || preg_match('/^[A-Za-z0-9_]{1,64}$/D',$config['db']['name'])!==1) {
        waq_applier_fail('config.php database name is invalid');
    }
    return $config['db'];
}

function waq_applier_connect(array $db): PDO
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
    } catch (Throwable $e) { waq_applier_fail('database connection failed'); }
}

function waq_applier_validate_manifest(string $path): string
{
    if (!is_file($path) || is_link($path)) waq_applier_fail('--manifest is required');
    try { $manifest=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { waq_applier_fail('manifest is not valid JSON'); }
    if (!is_array($manifest) || waq_manifest_errors($manifest)!==[]) {
        waq_applier_fail('manifest values mismatch');
    }
    return $manifest['targetSha'];
}

function waq_applier_write_backup_config(array $db,string $out): string
{
    if ($out==='' || file_exists($out) || is_link($out)) {
        waq_applier_fail('backup defaults arguments are invalid');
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
    if ($ok===false) waq_applier_fail('could not write backup options file');
    @chmod($out,0600);
    return (string)$db['name'];
}

if (defined('MP_WAQ_APPLIER_LIBRARY_ONLY')) return;

$argv=$_SERVER['argv'] ?? [];
$sub=(string)($argv[1] ?? '');

if ($sub==='validate-manifest') {
    $path=waq_applier_arg($argv,'--manifest');
    if ($path===null) waq_applier_fail('--manifest is required');
    echo waq_applier_validate_manifest($path),"\n";
    exit(0);
}

if ($sub==='introspect' || $sub==='plan') {
    $portal=waq_applier_arg($argv,'--portal-root');
    if ($portal===null || $portal==='') waq_applier_fail('--portal-root is required');
    $db=waq_applier_db_config($portal);
    $pdo=waq_applier_connect($db);
    try { $snapshot=waq_migration_snapshot($pdo,(string)$db['name']); }
    catch (Throwable $e) { waq_applier_fail('database introspection failed'); }
    waq_applier_emit(['action'=>$sub==='plan'?'plan':'introspect']+$snapshot);
}

if ($sub==='backup-defaults' || $sub==='backup-config') {
    $portal=waq_applier_arg($argv,'--portal-root');
    $out=waq_applier_arg($argv,'--out');
    if ($portal===null || $portal==='' || $out===null) {
        waq_applier_fail('backup defaults arguments are invalid');
    }
    $db=waq_applier_db_config($portal);
    echo waq_applier_write_backup_config($db,$out),"\n";
    exit(0);
}

if ($sub==='apply') {
    $portal=waq_applier_arg($argv,'--portal-root');
    $file=waq_applier_arg($argv,'--migration-file');
    if ($portal===null || $portal==='' || $file===null || !is_file($file) || is_link($file)) {
        waq_applier_fail('apply arguments are invalid');
    }
    $sql=file_get_contents($file);
    if (!is_string($sql) || waq_payload_errors($sql,true)!==[]) {
        waq_applier_fail('migration payload checksum, size, or statement shape mismatch: refused');
    }
    $statements=waq_split_statements(waq_exec_section($sql));
    $db=waq_applier_db_config($portal);
    $pdo=waq_applier_connect($db);
    try { $locked=waq_migration_lock($pdo); }
    catch (Throwable $e) { waq_applier_fail('migration advisory lock could not be acquired'); }
    if (!$locked) waq_applier_fail('migration advisory lock is already held: refused');
    try {
        $result=waq_apply_statements($pdo,(string)$db['name'],$statements);
        waq_migration_unlock($pdo);
        waq_applier_emit(['action'=>'apply','ok'=>true,'resumed_from'=>$result['resumed_from']]+$result['post']);
    } catch (Throwable $e) {
        waq_migration_unlock($pdo);
        if ($e->getMessage()==='existing final schema') {
            waq_applier_fail('Westy alert queue S2 is already exact; protected receipt verification is required');
        }
        if ($e->getMessage()==='existing object drift') {
            waq_applier_fail('Westy alert queue objects are not exact pristine S0');
        }
        if (str_contains($e->getMessage(),'checkpoint') || str_contains($e->getMessage(),'post-apply')) {
            waq_applier_fail($e->getMessage() . '; verified backup must be retained');
        }
        waq_applier_fail('migration execution failed');
    }
}

waq_applier_fail('unknown subcommand');
