<?php
declare(strict_types=1);

function westy_eval_report_text(array $r): string
{
    $out=[];
    $summary=[];
    foreach (['records','invalid','exact','inexact','unlabelled','unreplayable','needs_db'] as $key) $summary[]=$key.'='.$r[$key];
    $out[]=implode(' ',$summary);
    $out[]="LABELS: {$r['label_status']} {$r['label_hash']}";
    $out[]="commit={$r['commit']} tier={$r['tier']}";
    $out[]='L1 by family (matched/compared)';
    $pair=static fn($v)=>implode('/',$v);
    foreach ($r['families'] as $name=>$f) $out[]=$name.' recorded_route='.$pair($f['route_record']).' gold_route='.$pair($f['route_gold']);
    $out[]='L2 by family (matched/compared)';
    foreach ($r['families'] as $name=>$f) {
        $line=$name.' action='.$pair($f['action']).' ending='.$pair($f['ending']);
        foreach ($f['points'] as $p=>$counts) $line.=' '.$p.'='.$pair($counts);
        $out[]=$line;
    }
    $out[]='Unavailable decision inputs (records per point)';
    foreach ($r['unreplayable_points'] as $p=>$count) $out[]=$p.'='.$count;
    $out[]='Safety';
    foreach ($r['violations'] as $code=>$n) $out[]="$code violations=$n safety_unchecked=".$r['safety_unchecked'][$code];
    $out[]='Headline                         recorded         replayed';
    $h=$r['headline'];
    foreach (array_unique([...array_keys($h['recorded']),...array_keys($h['replayed'])]) as $key) {
        $values=[];
        foreach (['recorded','replayed'] as $side) {
            $v=$h[$side][$key] ?? null;
            $values[]=$v===null ? 'n/a' : (str_ends_with($key,'_rate') || $key==='retry_yield' ? sprintf('%.2f%%',100*$v) : (string)$v);
        }
        $out[]=sprintf('%-26s %14s %16s',$key,...$values);
    }
    $out[]='Mismatch case ids: '.implode(' ',$r['mismatch_ids']);
    return implode("\n",$out)."\n";
}

function westy_eval_review_packet(array $cases,array $labels,string $hash,?array $counts): string
{
    $hits=[];
    foreach ($cases as $c) {
        $r=$c['record']; $w=westy_eval_world($r,$c['world'] ?? []);
        $match=westy_eval_label_match($r + array_intersect_key($c,['rule_key'=>true]),$w,westy_eval_stub_device($r,$w,$c['device'] ?? []),$labels['rules']);
        $hits[$match['id'] ?? 'unlabelled'][]=$c['id'];
    }
    $json=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    $escape=static fn($v)=>str_replace('|','\|',$v);
    $out=['# Westy gold review','',westy_eval_review_status($labels['label_review'],$hash).' · SHA-256 '.$hash,'',
        '| Rule | When | Gold | Source | Synthetic case IDs |','|---|---|---|---|---|'];
    foreach ($labels['rules'] as $rule) $out[]='| '.implode(' | ',array_map($escape,[$rule['id'],$json($rule['when']),$json($rule['gold']),
        $rule['source'],implode(', ',$hits[$rule['id']] ?? [])])).' |';
    $out[]=''; $out[]='| Plan row | First matching disposition | Controller source |'; $out[]='|---|---|---|';
    foreach (westy_eval_ending_rows() as $row) $out[]='| '.$row['plan'].' | '.$row['description'].' | '.$row['source'].' |';
    $out[]=''; $out[]=westy_eval_ending_review();
    $out[]=''; $out[]='| Fix | Class | Workstation only | Ceiling | Unattended at notify | Script evidence |'; $out[]='|---|---|---|---|---|---|';
    foreach (westy_eval_fixes() as $name=>$fix) $out[]='| '.implode(' | ',[$name,$fix['class'],$fix['workstation_only']?'yes':'no',$fix['max_level'],$fix['unattended_at_notify']?'yes':'no',$fix['review']]).' |';
    $out[]=''; $out[]='## Default world'; $out[]='';
    $out[]=$json(westy_eval_world(['alert_end'=>'open','retries_system'=>0]));
    $out[]='';
    $out[]='Alert status and retry count come from the record. The corpus has no intake age. Review these capability assumptions before using a resolution rate.';
    $out[]='The original routing sample uses its stated synthetic age. Ten named recipe scenarios use the C1/C2 auto settings from the existing release seed. The server helper scenario specifies non-delivery and keeps its partial prestate. These additions are in sample_inputs and enter the label hash. Corpus records use the default world.';
    $out[]='A healthy or unhealthy after-state represents completed verification. Corpus healing also requires a verified repair state. Recorded item and remote endings do not determine projected handoffs. Checks assume a first, fresh, owned check and an empty related-alert set. Scrubbed prestate must pass the real parser.';
    $out[]='Replay time is 1800000000. The production rolling-cap and staff lease readers use wall time, so their fixture timestamps are relative to the database run.';
    $out[]='A missing client policy defaults C1 to auto_notify and C2 to propose. Only Defender signatures can run unattended at notify. Corpus recipe keys identify recorded repairs. Cases without enough information for a gold rule count as unlabelled. Confirm the assumed policy before quoting rates.';
    $out[]='In the label rules, recipe_check_ready requires a named BITS or wuauserv check to show a disabled, unmanaged service on a workstation, with Running or Stopped status. Other recipes pass that predicate directly.';
    if ($counts!==null) {
        $out[]=''; $out[]='| Family | Rule | Corpus records |'; $out[]='|---|---|---|';
        ksort($counts);
        foreach ($counts as $family=>$byRule) {
            foreach ([...array_column($labels['rules'],'id'),'unlabelled'] as $id) $out[]="| $family | $id | ".($byRule[$id] ?? 0).' |';
        }
    }
    return implode("\n",$out)."\n";
}

function westy_eval_ending_review(): string
{
    return <<<'MD'
## Comparison with the 14 proposed endings

| Plan row | Controller finding |
|---|---|
| 1 | The three static checks hold for first admission. Intake Stop runs before candidate selection. The corpus lacks intake age and previous deferred-item history. |
| 2 | Replay defers an archived or already fenced device at intake. `device_fence` calls the production staff idle and continuation readers on the bound delivery. The fixture user has no `suite_subject`, so the staff reader exercises Allow only. Deny remains untested. Under Allow, an expired lease permits independent staff work. The same workflow still requires a terminal result or bound settlement. A busy-device refusal uses `defer:stopped` in replay and `device_busy` in the controller. The harness applies its own fence rule (not a production call). It projects `intake_admission=hold` for a fence at entry, `admit_cap=hold` for the next admission and `retry=device_fenced` for an otherwise eligible retry. Take-back uses that projected retry decision. |
| 3 | The rolling limits apply to a new diagnosis-only admission. The controller exempts an eligible continuation. The fixture evaluates a new admission and calls the real budget reader. |
| 4 | A registered first check can close or escalate a System event-log case before the general diagnosis-only instruction. Remaining diagnosis-only work aims to hand findings to a person. |
| 5 | A fresh seen verdict can close an open or acknowledged alert. If the original alert already cleared, the closure path escalates it as `cleared_unverified`. |
| 6 | A person verdict produces a handoff, including on the System-log route. The server shortcut follows westy_diag_driver.php, diag_advance_scoped. A BITS or wuauserv case awaits evidence when the check result is missing (6b). |
| 7 | With no recipe the projected disposition is a human handoff. |
| 8 | CPU and memory helpers check workstation eligibility before repair. An excluded target, a disabled recipe or an Off gate projects a human handoff. |
| 9 | The auto_notify recipe exception is copied from westy_queue_recipe_automatic (not a production call). Only Defender signatures qualify. A required approval waits when pending or expired and hands off on denial. A continuation following a previous repair requires fresh approval. The harness lacks that prior-repair input. |
| 10 | Service and drive refusals require the applicable receipt and failure evidence. On eligible native agents, CPU or memory refusals for low usage or a different main cause can resume diagnosis. The stub cannot predict its conclusion. |
| 11 | westy_queue_unknown_handoff hands unknown execution to a human on either route. Settlement establishes whether execution ended. The standard-route recipe identifies the original attempt. Case `s2f-109` pairs a recipe action with one silent read-only stub job to exercise `read_only_deadline` on the standard route. |
| 12 | Verification requires a successful returned job and completed monitoring. A healthy sample alone supplies insufficient evidence. The replay requires explicit fixture verification or a healed outcome with a verified repair state. |
| 13 | A terminal error or nonzero exit also leads to failure. An explicit unhealthy after-state means completed failed verification. A missing after-state without terminal evidence stays undetermined. |
| 14 | The fallback remains undetermined. It has its own headline count and has no gold ending value. |

## Changes to the proposed label rules

- R01–R05 cover first admission. Static age is checked only when supplied. An intake Stop takes precedence, archive has its own case, and the three diagnosis budgets apply at 15 tenant, 5 client and 1 device/rule admission. The lower-level budget reader alone cannot observe a Stop.
- R06 and R07 distinguish reviewed System-log disposition, general diagnosis, and a known repair handoff. Route matching accepts lowercase drive letters and a wider set of service and process names than the exact recipe catalog. Only fixtures supply the original rule spelling. Schema v1 folds drive-letter case on corpus input.
- R08 has three server paths. CPU and memory fail the target check, a data-drive refusal requires the script's receipt, and BITS or wuauserv goes to a person at diagnosis.
- R09 uses terminal legacy-helper evidence for its handoff gold. A capable native helper can return to diagnosis. R10 applies to the two Automatic-only service scripts with a failure result and usable prestate.
- R11 applies policy management to disabled BITS and wuauserv. A managed service can still be healthy idle. A cleared healthy check escalates. An authorized repair with exit zero and completed verification is verified.
- R12 requires successful execution and verification. R13 scores retry backoff on an open or acknowledged eligible handoff. Neither rule treats a prior observed resolution as permission to perform a repair in a different world.
- R14 separates proof that execution ended from proof of health or a completed handoff. R15 distinguishes a denied request from one awaiting an answer. Sponsor loss limits unattended authority according to action class and source.

The pure headline includes otherwise admissible diagnosis cases in its denominator and reports their unavailable cap in `admission_unchecked`. Their ending counts as undetermined until the database tier resolves it. Both reports count unchecked safety assertions individually.
MD;
}

function westy_eval_checkout(): string
{
    if (!function_exists('proc_open')) return 'unknown';
    $nullDevice=PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
    $p=@proc_open(['git','-C',dirname(__DIR__,2),'rev-parse','HEAD'],[1=>['pipe','w'],2=>['file',$nullDevice,'w']],$pipes);
    if (!is_resource($p)) return 'unknown';
    $head=trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    return proc_close($p)===0 && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D',$head) ? $head : 'unknown';
}

function westy_eval_write_reports(string $dir,array $r,string $corpus): void
{
    $content=['report.json'=>json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n",'report.txt'=>westy_eval_report_text($r)];
    $temps=[];
    try {
        foreach ($content as $name=>$bytes) {
            $file=$dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($file) || realpath($file)===$corpus || (file_exists($file) && !is_file($file))) throw new RuntimeException('Invalid report destination');
            $tmp=tempnam($dir,'.westy-eval-');
            if ($tmp===false || dirname(realpath($tmp))!==$dir) throw new RuntimeException('Report staging unavailable');
            $temps[$name]=$tmp;
            if (file_put_contents($tmp,$bytes)!==strlen($bytes)) throw new RuntimeException('Report write failed');
        }
        foreach ($temps as $name=>$tmp) if (!rename($tmp,$dir.DIRECTORY_SEPARATOR.$name)) throw new RuntimeException('Report publication failed');
    } finally { foreach ($temps as $tmp) if (is_file($tmp)) unlink($tmp); }
}
