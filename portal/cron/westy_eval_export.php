<?php
/** On-demand scrubbed JSONL export. All diagnostics are counts. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/westy_eval_schema.php';

if (($argv[1]??null)==='--validate' && $argc===3) {
    $path=realpath($argv[2]);
    $file=$path!==false && is_file($path) ? @fopen($path,'rb') : false;
    if (!$file) {fwrite(STDERR,"records=0 invalid=1\n");exit(2);}
    $records=0;$invalid=0;
    while (($part=fgets($file,8194))!==false) {
        ++$records;
        if (strlen($part)===8193 && !str_ends_with($part,"\n")) {
            ++$invalid;
            while (!str_ends_with($part,"\n") && ($part=fgets($file,8194))!==false) {}
            continue;
        }
        $line=str_ends_with($part,"\n") ? substr($part,0,-1) : $part;
        if (westy_eval_validate_line($line)!==null) ++$invalid;
    }
    if (!feof($file)) ++$invalid;
    fclose($file);
    fwrite(STDERR,"records=$records invalid=$invalid\n");
    exit($invalid===0 ? 0 : 2);
}
$days=90;
if ($argc!==1) {
    if ($argc!==3 || $argv[1]!=='--days' || !preg_match('/^[1-9][0-9]{0,2}$/D',$argv[2]) || (int)$argv[2]>365) {
        fwrite(STDERR,"records=0 invalid=1\n");exit(2);
    }
    $days=(int)$argv[2];
}
$level=ob_get_level();
ob_start();
try {
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG',true);
    require_once __DIR__.'/../lib/bootstrap.php';
    require_once __DIR__.'/../lib/tenancy.php';
    require_once __DIR__.'/../lib/westy_eval_export.php';
    $pdo=db();$key=random_bytes(32);$now=time();$byTenant=[];
    westy_eval_read_only_begin($pdo);
    try {
        $result=mp_run_active_tenants($pdo,static function() use ($pdo,$days,$key,$now,&$byTenant): void {
            $tid=tenant_require();
            $records=westy_eval_export_tenant($pdo,$tid,$days,$now,$key);
            if ($records) $byTenant[$tid]=$records;
        });
    } finally {westy_eval_read_only_end($pdo);}
    if ($result['failed']!==0) throw new RuntimeException('Incomplete cohort');
    $lines=[];
    foreach (westy_eval_ordinals(array_keys($byTenant),$key) as $tid=>$ordinal) {
        // Emit in keyed order too. Neither tenant registration order nor alert sequence travels with the corpus.
        $records=$byTenant[$tid];
        usort($records,static fn($a,$b)=>strcmp($a['case'],$b['case']));
        foreach ($records as $record) {
            $record['tenant']=$ordinal;
            $line=json_encode($record,JSON_THROW_ON_ERROR);
            if (westy_eval_validate($record)!==null || westy_eval_validate_line($line)!==null) throw new RuntimeException('Invalid record');
            $lines[]=$line;
        }
    }
    if (ob_get_contents()!=='') throw new RuntimeException('Unexpected output');
    ob_end_clean();
    foreach ($lines as $line) fwrite(STDOUT,$line."\n");
    fwrite(STDERR,'records='.count($lines)." invalid=0\n");
} catch (Throwable $e) {
    while (ob_get_level()>$level) ob_end_clean();
    fwrite(STDERR,"records=0 invalid=1\n");exit(2);
}
