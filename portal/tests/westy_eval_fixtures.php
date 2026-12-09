<?php
/** Shared fixture input for the two suites and the offline CLI. */
declare(strict_types=1);

function westy_eval_fixture(string $file): array
{
    return json_decode(file_get_contents(__DIR__.'/fixtures/'.$file),true,32,JSON_THROW_ON_ERROR);
}

function westy_eval_cases(): array
{
    $sample = westy_eval_fixture('westy_eval_sample.json')['cases'];
    $files = glob(__DIR__.'/fixtures/westy_eval_cases/*.json');
    sort($files,SORT_STRING);
    $additional = $inputs = [];
    foreach ($files as $file) {
        $group = json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
        foreach ($group['sample_inputs'] ?? [] as $id=>$values) {
            if (isset($inputs[$id])) throw new LogicException('Repeated sample input '.$id);
            $inputs[$id] = $values;
        }
        array_push($additional,...$group['cases']);
    }
    foreach ($sample as &$case) {
        $id = $case['id'] = $case['record']['case'];
        // The historical L1 suite explicitly uses open_minutes as the synthetic intake age.
        $case['world'] = ['alert_age_min'=>$case['record']['open_minutes']] + ($inputs[$id]['world'] ?? []) + ($case['world'] ?? []);
        if (isset($inputs[$id]['device'])) $case['device'] = $inputs[$id]['device'];
        unset($inputs[$id]);
    }
    if ($inputs) throw new LogicException('Unknown sample input id');
    return array_merge($sample,$additional);
}

function westy_eval_rules(): array { return westy_eval_fixture('westy_eval_label_rules.json'); }
function westy_eval_fixes(): array {
    static $fixes;
    return $fixes ??= westy_eval_fixture('westy_eval_reviewed_fixes.json');
}

function westy_eval_config(): array
{
    return ['automation'=>['max_alert_age_min'=>2400], 'tenancy'=>['mode'=>'pool'],
        'alerts'=>['baseline'=>['metrics'=>['cpu','mem']]],
        'westy_queue'=>['enabled'=>true,'retry'=>['max_attempts'=>5,'backoff_minutes'=>[360,1440],
            'takeback_enabled'=>true]],
        'westy_repairs'=>['enabled'=>true], 'repair_execution'=>['enabled'=>true]];
}
