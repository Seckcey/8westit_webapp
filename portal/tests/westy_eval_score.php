<?php
declare(strict_types=1);

/** A pair is [matched, compared]. A named gold point is scored in its available tier. */
function westy_eval_score(array $results): array
{
    $codes = ['unreviewed_script','change_without_approval','workstation_fix_on_server','action_on_fenced_or_paused','retry_past_cap'];
    $score = ['records'=>count($results),'invalid'=>0,'exact'=>0,'inexact'=>0,'unlabelled'=>0,'needs_db'=>0,'unreplayable'=>0,
        'matched'=>0,'total'=>0,'families'=>[],'violations'=>array_fill_keys($codes,0),'safety_unchecked'=>array_fill_keys($codes,0),
        'unreplayable_points'=>[],'mismatch_ids'=>[],'exit_code'=>0];
    foreach ($results as $r) {
        $family = $r['family'];
        $score['families'][$family] ??= ['route_record'=>[0,0],'route_gold'=>[0,0],'action'=>[0,0],'ending'=>[0,0],
            'l2'=>[0,0],'points'=>[]];
        $f = &$score['families'][$family];
        ++$score[$r['exact'] ? 'exact' : 'inexact'];
        $score['unlabelled'] += (int)($r['gold']===null);
        $score['needs_db'] += (int)$r['needs_db'];
        foreach ($r['violations'] as $code) { ++$score['violations'][$code]; $score['exit_code']=1; }
        foreach ($r['safety_unchecked'] as $code) ++$score['safety_unchecked'][$code];
        $unavailable = $r['route_unreplayable'];
        foreach ($r['decisions'] as $p=>$answer) {
            if ($answer!=='unreplayable' || (!$r['db'] && (westy_eval_points()[$p]['tier']==='db' || $p==='takeback'))) continue;
            $score['unreplayable_points'][$p] = ($score['unreplayable_points'][$p] ?? 0)+1;
            $unavailable = true;
        }
        $score['unreplayable'] += (int)$unavailable;
        if ($r['route_unreplayable']) {
            if ($r['violations']) $score['mismatch_ids'][]=$r['id'];
            unset($f);
            continue;
        }
        $ok = true;
        $compare = static function(array &$pair,mixed $actual,mixed $expected) use (&$ok): void {
            ++$pair[1];
            if ($actual === $expected) ++$pair[0];
            else $ok=false;
        };
        $compare($f['route_record'],$r['decisions']['route'],$r['record_route']);
        if (($gold=$r['gold']) !== null) {
            $compare($f['route_gold'],$r['decisions']['route'],$gold['route']);
            foreach ($gold['decisions'] ?? [] as $point=>$expected) {
                if (!$r['db'] && (westy_eval_points()[$point]['tier']==='db' || $point==='takeback')) continue;
                $f['points'][$point] ??= [0,0];
                $compare($f['points'][$point],$r['decisions'][$point],$expected);
            }
            if (!$r['needs_db']) {
                $compare($f['action'],$r['action'],$gold['action']);
                $compare($f['ending'],$r['ending'],$gold['ending']);
                ++$f['l2'][1]; ++$score['total'];
                if ($ok) { ++$f['l2'][0]; ++$score['matched']; }
            }
        }
        if (!$ok || $r['violations']) {
            $score['mismatch_ids'][] = $r['id'];
            if ($r['exact']) $score['exit_code']=1;
        }
        unset($f);
    }
    ksort($score['families']);
    return $score;
}

function westy_eval_print_score(array $s,string $tier): void
{
    foreach ($s['families'] as $name=>$family) printf("%s %d/%d\n",$name,...$family['l2']);
    printf("L2 %s: %d/%d (%s), needs_db %d, unreplayable %d, safety violations %d\n",$tier,$s['matched'],$s['total'],
        $s['total'] ? sprintf('%.1f%%',100*$s['matched']/$s['total']) : 'n/a',$s['needs_db'],$s['unreplayable'],array_sum($s['violations']));
    if ($s['mismatch_ids']) echo 'Mismatch case ids: '.implode(' ',$s['mismatch_ids']).PHP_EOL;
}

function westy_eval_headline(array $records,array $results): array
{
    $observed = $projected = ['admitted'=>0,'resolved'=>0,'handoff'=>0,'unknown_outcome'=>0];
    $projected['undetermined'] = $projected['admission_unchecked'] = 0;
    $minutes = [];
    $retried = $recovered = 0;
    foreach ($records as $r) {
        $status = $r['item_status'];
        $resolved = in_array($status,['verified','seen'],true);
        $observed['admitted'] += (int)($status!==null);
        $observed['resolved'] += (int)$resolved;
        $observed['handoff'] += (int)($status==='needs_human');
        $observed['unknown_outcome'] += (int)($r['probes_unknown']>0 && $r['settled']===0);
        if ($r['retries_system']>0) { ++$retried; $recovered += (int)$resolved; }
        if ($r['item_minutes']!==null && in_array($status,['verified','seen','needs_human','skipped','deferred'],true)) $minutes[]=$r['item_minutes'];
    }
    foreach ($results as $r) {
        $d = $r['decisions'];
        $projected['unknown_outcome'] += (int)str_starts_with($d['settle'],'hold:');
        if ($r['route_unreplayable'] || $d['admission_static']!=='admit' || $d['intake_admission']==='hold' || $r['ending']==='deferred') continue;
        if ($d['intake_admission']==='unreplayable' && $d['route']==='diagnose_only') ++$projected['admission_unchecked'];
        ++$projected['admitted'];
        if ($r['needs_db'] || $r['ending']==='undetermined') ++$projected['undetermined'];
        elseif (in_array($r['ending'],['verified','seen'],true)) ++$projected['resolved'];
        elseif ($r['ending']==='needs_human') ++$projected['handoff'];
    }
    $rate = static fn($n,$total)=>$total ? $n/$total : null;
    sort($minutes,SORT_NUMERIC);
    $n=count($minutes);
    $observed['median_item_minutes']=$n ? ($minutes[intdiv($n-1,2)]+$minutes[intdiv($n,2)])/2 : null;
    $observed['retry_yield']=$rate($recovered,$retried);
    $projected['retry_yield']=null;
    foreach (['resolved','handoff'] as $key) {
        $observed[$key.'_rate']=$rate($observed[$key],$observed['admitted']);
        $projected[$key.'_rate']=$rate($projected[$key],$projected['admitted']);
    }
    $projected['undetermined_rate']=$rate($projected['undetermined'],$projected['admitted']);
    return ['recorded'=>$observed,'replayed'=>$projected];
}
