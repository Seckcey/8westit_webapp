<?php
/**
 * Local-only verified signup adapter. Input on stdin; never accepts public HTTP.
 * Invoked by ID's protected 8west-customer-signups service, not an independent cron:
 * php /srv/8west/apps/milepost/current/cron/customer_signup.php create
 */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
try {
    if ($argc!==2 || $argv[1]!=='create') throw new RuntimeException('signup_operation_invalid');
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG',true);
    require_once __DIR__.'/../lib/customer_signup.php';
    $raw=stream_get_contents(STDIN,4097);
    if (!is_string($raw) || strlen($raw)>4096) throw new RuntimeException('signup_input_invalid');
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($input)) throw new RuntimeException('signup_input_invalid');
    $settings=cfg('customer_signup',[]);
    $path=$settings['database_config_path'] ?? null;
    if (!is_string($path) || !str_starts_with($path,'/') || !is_file($path)
        || (fileperms($path)&0077)!==0 || fileowner($path)!==0
        || str_starts_with((string)realpath($path),(string)realpath(APP_ROOT).'/')) throw new RuntimeException('signup_database_config_invalid');
    $d=require $path;
    if (!is_array($d) || array_keys($d)!==['host','port','name','charset','user','pass'] || ($d['user'] ?? null)!=='milepost_signup_worker'
        || ($d['name'] ?? null)!==cfg('db',[])['name'] || ($d['host'] ?? null)!==cfg('db',[])['host']
        || ($d['port'] ?? null)!==(cfg('db',[])['port']??3306) || !is_int($d['port']) || $d['port']<1 || $d['port']>65535
        || !is_string($d['host']) || preg_match('/\A[A-Za-z0-9.:-]{1,255}\z/D',$d['host'])!==1
        || !is_string($d['name']) || preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$d['name'])!==1
        || !is_string($d['pass']) || $d['pass']==='' || ($d['charset'] ?? null)!=='utf8mb4') throw new RuntimeException('signup_database_config_invalid');
    $pdo=new PDO('mysql:host='.$d['host'].';port='.($d['port']??3306).';dbname='.$d['name'].';charset=utf8mb4',$d['user'],$d['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::MYSQL_ATTR_INIT_COMMAND=>"SET time_zone='+00:00'"]);
    echo json_encode(['ok'=>true,'result'=>mp_customer_signup_create($pdo,$input)],JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    $reason=$error instanceof RuntimeException && preg_match('/\Asignup_[a-z_]+\z/D',$error->getMessage())===1 ? $error->getMessage() : 'signup_unavailable';
    fwrite(STDERR,json_encode(['ok'=>false,'error'=>$reason],JSON_THROW_ON_ERROR)."\n"); exit(1);
}
