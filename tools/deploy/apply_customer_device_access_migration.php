<?php
/** Separate protected operator. Exact reviewed plan + durable receipt, CLI only. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/customer_device_access_migration_contract.php';
function cda_cli_connect(string $root):PDO {
    $config=require $root.'/config/config.php';$db=$config['db']??[];
    if(!is_string($db['name']??null)||preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$db['name'])!==1)throw new RuntimeException('Invalid configured database');
    return new PDO('mysql:host='.$db['host'].';port='.(int)($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
}
$receipt=null;
try{
    $options=[];
    foreach(array_slice($argv,1) as $arg){
        if(!preg_match('/\A--(portal-root|mode|plan|receipt|runtime-portal-root)=(.+)\z/D',$arg,$m)||isset($options[$m[1]]))throw new RuntimeException('Use unique --portal-root=PATH --mode=plan|verify|apply; apply needs --plan=SHA256 --receipt=NEW_PRIVATE_ABSOLUTE_PATH; verify optionally accepts --runtime-portal-root=PATH');
        $options[$m[1]]=$m[2];
    }
    $mode=$options['mode']??'plan';$root=realpath($options['portal-root']??'');
    if(!$root||!is_file($root.'/config/config.php')||!in_array($mode,['plan','verify','apply'],true))throw new RuntimeException('Exact portal root and supported mode required');
    if(isset($options['runtime-portal-root'])&&$mode!=='verify')throw new RuntimeException('Runtime readiness requires verify mode');
    $pdo=cda_cli_connect($root);
    if($mode==='apply'){
        $path=$options['receipt']??'';
        if(!str_starts_with($path,'/')||!is_dir(dirname($path))||realpath(dirname($path))!==dirname($path)
            ||(fileperms(dirname($path))&0077)!==0)throw new RuntimeException('Existing private absolute receipt directory required');
        $old=umask(0077);$receipt=@fopen($path,'x');umask($old);
        if($receipt===false)throw new RuntimeException('Receipt must be a new file');
        $record=static function(array $event)use($receipt):void{
            $line=json_encode($event+['at'=>gmdate('c')],JSON_THROW_ON_ERROR)."\n";
            if(fwrite($receipt,$line)!==strlen($line)||!fflush($receipt)||!fsync($receipt))throw new RuntimeException('Migration receipt could not be persisted');
        };
        $result=cda_apply($pdo,$options['plan']??'',$record);
    }else{
        if(isset($options['plan'])||isset($options['receipt']))throw new RuntimeException('Read-only modes do not accept apply options');
        $result=cda_plan($pdo);
        if($mode==='verify'&&!$result['complete'])throw new RuntimeException('Employee access schema is incomplete');
    }
    $runtime=null;
    if(isset($options['runtime-portal-root'])){
        $runtimeRoot=realpath($options['runtime-portal-root']);
        if(!$runtimeRoot||!is_file($runtimeRoot.'/config/config.php'))throw new RuntimeException('Exact runtime portal root required');
        $runtime=cda_runtime_readiness(cda_cli_connect($runtimeRoot),$result);
    }
    echo json_encode(['ok'=>true,'mode'=>$mode,'portal_root'=>$root,'result'=>$result,'runtime_readiness'=>$runtime],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $error){
    fwrite(STDERR,json_encode(['ok'=>false,'reason'=>$error instanceof PDOException?'Database operation failed; retain receipt and review a fresh plan':$error->getMessage()],JSON_THROW_ON_ERROR)."\n");exit(1);
}finally{if(is_resource($receipt))fclose($receipt);}
