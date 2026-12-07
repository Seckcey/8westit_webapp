<?php
declare(strict_types=1);

/** Exercise the public CLI with two synthetic records and private temporary output. */
(static function (array $cases,string $hash,string $status): void {
    $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'westy-cli-'.bin2hex(random_bytes(10));
    if (!mkdir($root,0700)) throw new RuntimeException('Synthetic CLI directory unavailable');
    $corpus=$root.DIRECTORY_SEPARATOR.'sample.ndjson';
    $out=$root.DIRECTORY_SEPARATOR.'report';
    $environment=null;
    $run=static function(string ...$args) use (&$environment): array {
        $process=proc_open([PHP_BINARY,__DIR__.'/westy_eval_run.php',...$args],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes,null,$environment);
        if (!$process) throw new RuntimeException('CLI process unavailable');
        fclose($pipes[0]);
        $output=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process),$output];
    };
    try {
        $sample=null;
        foreach ($cases as $case) if ($case['record']['family']==='offline') { $sample=$case['record']; break; }
        replay_check($sample!==null,'Missing offline input');
        $sample['prestate']=(object)$sample['prestate'];
        $line=static fn($record)=>json_encode($record,JSON_THROW_ON_ERROR)."\n";
        file_put_contents($corpus,$line($sample));
        [$code,$text]=$run('--label-hash');
        replay_check($code===0 && trim($text)===$hash,'CLI label hash');
        [$code,$text]=$run('--review-packet','--corpus',$corpus);
        replay_check($code===0 && str_contains($text,$status) && str_contains($text,'| offline | R01 | 1 |'),'Review corpus counts');
        [$code,$text]=$run('--corpus',$corpus,'--out',$out,'--expect-records','1');
        replay_check($code===0 && str_contains($text,'records=1 invalid=0'),'CLI successful report');
        $json=$out.DIRECTORY_SEPARATOR.'report.json';
        $txt=$out.DIRECTORY_SEPARATOR.'report.txt';
        $saved=file_get_contents($json);
        $report=json_decode($saved,true,32,JSON_THROW_ON_ERROR);
        replay_check($report['label_hash']===$hash && $report['label_status']===$status && $report['mismatch_ids']===[]
            && $report['families']['offline']['route_record']===[1,1] && isset($report['headline']['recorded'],$report['headline']['replayed'])
            && !str_contains($saved,$sample['case']) && !str_contains(file_get_contents($txt),$sample['device']),'CLI aggregate privacy');
        foreach ([['PATH'=>$root],['GIT_DIR'=>$root.DIRECTORY_SEPARATOR.'absent.git']] as $environment) {
            [$code,$text]=$run('--corpus',$corpus,'--out',$out);
            $saved=file_get_contents($json);
            replay_check($code===0 && json_decode($saved,true,32,JSON_THROW_ON_ERROR)['commit']==='unknown'
                && str_contains(file_get_contents($txt),'commit=unknown'),'CLI reports without readable Git metadata');
        }
        $environment=null;
        [$code,$text]=$run('--corpus',$corpus,'--out',$out,'--expect-records','2');
        replay_check($code===2 && str_contains($text,'records=1 invalid=0 expected=2'),'CLI record count');
        file_put_contents($corpus,$line($sample)."{}\n");
        [$code,$text]=$run('--corpus',$corpus,'--out',$out);
        replay_check($code===2 && str_contains($text,'records=2 invalid=1') && file_get_contents($json)===$saved,'Invalid line replaced a report');
        $sample['route']='standard';
        file_put_contents($corpus,$line($sample));
        [$code,$text]=$run('--corpus',$corpus,'--out',$out);
        $report=json_decode(file_get_contents($json),true,32,JSON_THROW_ON_ERROR);
        replay_check($code===1 && $report['mismatch_ids']===[$sample['case']] && $report['unlabelled']===1,'CLI exact mismatch status and pseudonym');
        foreach ([['--corpus',__FILE__,'--out',$out],['--corpus',$corpus,'--out',__DIR__]] as $args) {
            [$code,$text]=$run(...$args);
            replay_check($code===2 && str_contains($text,'outside the repository'),'CLI checkout boundary');
        }
    } finally {
        foreach ([$out.DIRECTORY_SEPARATOR.'report.txt',$out.DIRECTORY_SEPARATOR.'report.json',$corpus] as $file) {
            if (is_file($file)) unlink($file);
        }
        if (is_dir($out)) rmdir($out);
        rmdir($root);
    }
})($cases,$hash,strtoupper($labels['label_review']['status']));
