<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
date_default_timezone_set('UTC');
require_once __DIR__.'/westy_eval_fixtures.php';
require_once __DIR__.'/westy_eval_report.php';

function westy_eval_cli_args(array $args): array
{
    $opts=[];
    for ($i=0;$i<count($args);++$i) {
        $key=$args[$i];
        if (isset($opts[$key])) throw new InvalidArgumentException('Duplicate option');
        if (in_array($key,['--label-hash','--review-packet','--db'],true)) $opts[$key]=true;
        elseif (in_array($key,['--corpus','--out','--expect-records'],true) && isset($args[$i+1])
            && $args[$i+1]!=='' && !str_starts_with($args[$i+1],'--')) $opts[$key]=$args[++$i];
        else throw new InvalidArgumentException('Unknown option or missing argument');
    }
    if (isset($opts['--label-hash']) && count($opts)!==1) throw new InvalidArgumentException('Use --label-hash alone');
    if (isset($opts['--review-packet']) && array_diff(array_keys($opts),['--review-packet','--corpus'])) throw new InvalidArgumentException('Review accepts only --corpus');
    if (!isset($opts['--review-packet']) && !isset($opts['--label-hash']) && !isset($opts['--corpus'],$opts['--out'])) {
        throw new InvalidArgumentException('Expected --corpus PATH --out DIR');
    }
    if (isset($opts['--expect-records']) && filter_var($opts['--expect-records'],FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>0]])===false) throw new InvalidArgumentException('Invalid expected count');
    return $opts;
}

/** Resolve links and existing parents before creating a directory or opening input. */
function westy_eval_external_path(string $path,bool $directory=false): string
{
    if (str_contains($path,"\0") || str_contains($path,'://') || preg_match('~(?:^|[/\\\\])\.\.(?:[/\\\\]|$)~',$path)) {
        throw new InvalidArgumentException('Invalid external path');
    }
    $missing=[];
    $probe=$path;
    while (($base=realpath($probe))===false) {
        if (!$directory || is_link($probe) || file_exists($probe) || dirname($probe)===$probe) throw new InvalidArgumentException('External path is unavailable');
        array_unshift($missing,basename($probe)); $probe=dirname($probe);
    }
    $resolved=implode(DIRECTORY_SEPARATOR,[$base,...$missing]);
    $repo=realpath(dirname(__DIR__,2));
    $normal=static fn($p)=>PHP_OS_FAMILY==='Windows' ? strtolower(str_replace('\\','/',$p)) : $p;
    $root=rtrim($normal($repo),'/');
    if ($normal($resolved)===$root || str_starts_with($normal($resolved),$root.'/')) throw new InvalidArgumentException('Path must be outside the repository');
    if ($directory && $missing && !mkdir($resolved,0700,true)) throw new RuntimeException('Cannot create output directory');
    if ($directory ? !is_dir($resolved) : !is_file($resolved)) throw new InvalidArgumentException('External path has the wrong type');
    return realpath($resolved);
}

try {
    $args=westy_eval_cli_args(array_slice($argv,1));
    $corpus=isset($args['--corpus']) ? westy_eval_external_path($args['--corpus']) : null;
    $out=isset($args['--out']) ? westy_eval_external_path($args['--out'],true) : null;
    $handle=null;
    if (isset($args['--db'])) {
        require_once __DIR__.'/westy_eval_replay_db.php';
        $handle=westy_eval_db_connect();
    } else {
        function cfg(string $key,mixed $default=null): mixed { return westy_eval_config()[$key] ?? $default; }
    }
    require_once __DIR__.'/westy_eval_replay.php';
    $cases=westy_eval_cases(); $labels=westy_eval_rules();
    $hash=westy_eval_label_hash($labels['rules'],$cases,westy_eval_fixes());
    $status=westy_eval_review_status($labels['label_review'],$hash);
    if (isset($args['--label-hash'])) { echo $hash.PHP_EOL; exit(0); }

    $commit=isset($args['--review-packet']) ? null : westy_eval_checkout();
    $records=$results=$counts=[];
    $n=0;
    if ($corpus!==null) {
        $stream=fopen($corpus,'rb');
        if (!$stream) throw new RuntimeException('Corpus unavailable');
        try {
            while (($line=fgets($stream,8195))!==false) {
                ++$n;
                $line=preg_replace('/\r?\n\z/D','',$line);
                if (westy_eval_validate_line($line)!==null) {
                    fwrite(STDERR,"records=$n invalid=1\n"); exit(2);
                }
                $r=json_decode($line,true,16,JSON_THROW_ON_ERROR);
                $w=westy_eval_world($r);
                $v=westy_eval_stub_device($r,$w);
                $match=westy_eval_label_match($r,$w,$v,$labels['rules']);
                if (isset($args['--review-packet'])) {
                    $key=$match['id'] ?? 'unlabelled';
                    $counts[$r['family']][$key]=($counts[$r['family']][$key] ?? 0)+1;
                    continue;
                }
                $results[]=westy_eval_replay_case(['record'=>$r,'gold'=>$match['gold'] ?? null],$handle);
                $records[]=array_intersect_key($r,array_flip(['item_status','item_minutes','retries_system','settled','probes_unknown']));
            }
            if (!feof($stream)) throw new RuntimeException('Corpus read failed');
        } finally { fclose($stream); }
        if (isset($args['--expect-records']) && $n!==(int)$args['--expect-records']) {
            fwrite(STDERR,"records=$n invalid=0 expected=".$args['--expect-records']."\n"); exit(2);
        }
    }
    if (isset($args['--review-packet'])) {
        echo westy_eval_review_packet($cases,$labels,$hash,$corpus===null ? null : $counts);
        exit(0);
    }
    $score=westy_eval_score($results);
    $report=$score+['label_status'=>$status,'label_hash'=>$hash,'commit'=>$commit,'tier'=>$handle===null ? 'pure' : 'db',
        'headline'=>westy_eval_headline($records,$results)];
    westy_eval_write_reports($out,$report,$corpus);
    echo westy_eval_report_text($report);
    exit($score['exit_code']);
} catch (Throwable $error) {
    // Only fixed input diagnostics and counts can leave a run. Driver messages can contain paths.
    $message=$error instanceof InvalidArgumentException || $error instanceof UnexpectedValueException ? $error->getMessage() : 'Replay setup or I/O failed';
    fwrite(STDERR,$message."\n"); exit(2);
}
