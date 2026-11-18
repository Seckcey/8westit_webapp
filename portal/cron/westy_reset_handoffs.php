<?php
/** Explicit administrator reset only. Never schedule or serve this CLI over HTTP. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');
define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG',true);
$pdo=null;$applyOutcome=['state'=>'not_started'];$level=ob_get_level();ob_start();
try{
    require_once __DIR__.'/../lib/westy_diag_driver.php';
    require_once __DIR__.'/../lib/svc_notify.php';
    $o=getopt('',['tenant:','user:','sessions:','failures:','svc-ids:','svc-cutoff:','authorization:','manifest:','manifest-sha256:','receipt:','receipt-sha256:','confirm:']);
    $tid=filter_var($o['tenant']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $uid=filter_var($o['user']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!$tid||!$uid)throw new RuntimeException('reset_identity_required');
    tenant_bind($tid);$pdo=db();
    $load=static function(string $path):string{
        if(!is_file($path)||filesize($path)>1048576)throw new RuntimeException('reset_file_invalid');
        $s=file_get_contents($path);if(!is_string($s))throw new RuntimeException('reset_file_invalid');return $s;
    };
    if(isset($o['confirm'])){
        if($o['confirm']!=='RESET EXACT WESTY HANDOFFS')throw new RuntimeException('reset_confirmation_invalid');
        $m=json_decode($load((string)($o['manifest']??'')),true,64,JSON_THROW_ON_ERROR);
        if(($m['tenant_id']??null)!==$tid||($m['administrator_id']??null)!==$uid||($m['authorization']??null)!==($o['authorization']??null))throw new RuntimeException('reset_identity_mismatch');
        svc_require_endpoint_reset_rows($pdo,array_column($m['svc_outbox']??[],'id'));
        $r=westy_reset_apply($pdo,$m,(string)($o['manifest-sha256']??''),$load((string)($o['receipt']??'')),(string)($o['receipt-sha256']??''),$applyOutcome);
    }else{
        $ids=static function(string $value):array{
            if($value==='')return [];
            if(!preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D',$value))throw new RuntimeException('reset_selection_invalid');
            return array_map('intval',explode(',',$value));
        };
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');$pdo->beginTransaction();
        $svcIds=$ids((string)($o['svc-ids']??''));svc_require_endpoint_reset_rows($pdo,$svcIds);
        $m=westy_reset_plan($pdo,$uid,$ids((string)($o['sessions']??'')),$ids((string)($o['failures']??'')),(string)($o['authorization']??''),false,$svcIds,(int)($o['svc-cutoff']??0));
        $pdo->rollBack();$r=['applied'=>false,'manifest'=>$m,'manifest_sha256'=>westy_reset_hash($m)];
    }
    while(ob_get_level()>$level)ob_end_clean();
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
}catch(Throwable $error){
    while(ob_get_level()>$level)ob_end_clean();
    try{if($pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();}catch(Throwable $ignored){}
    $state=$applyOutcome['state'];
    if($state==='unknown'){
        fwrite(STDERR,"Westy reset outcome UNKNOWN. Keep intake held and reconcile the exact same manifest on a fresh connection; do not submit a new manifest or replay old requests.\n");exit(2);
    }
    if(in_array($state,['committed','already_applied'],true)){
        fwrite(STDERR,"Westy reset committed or was already applied; receipt output failed. Reconcile the exact same manifest before restoring intake.\n");exit(3);
    }
    fwrite(STDERR,$state==='rolled_back'?"Westy reset failed before commit; rollback acknowledged.\n":"Westy reset refused before its apply transaction started.\n");exit(1);
}finally{if(function_exists('tenant_unbind'))tenant_unbind();}
