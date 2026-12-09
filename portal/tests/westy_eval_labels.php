<?php
declare(strict_types=1);
require_once (defined('WESTY_EVAL_LIB') ? WESTY_EVAL_LIB : __DIR__.'/../lib').'/westy_eval_schema.php';

function westy_eval_gold_vocabulary(): array
{
    $recipes = array_values(array_filter(westy_eval_schema()['recipe_key'],static fn($x)=>$x !== null && $x !== 'other'));
    $routes = ['standard','diagnose_only','none'];
    $refusals = ['below_threshold','not_main_cause','not_workstation','nonautomatic','service_unavailable','missing'];
    $static = ['defer:unsupported_rule','defer:unsupported_device','defer:alert_too_old'];
    $retry = ['eligible','waiting','limit_reached','alert_closed','intake_stopped','client_paused','handoff_decision','device_fenced'];
    $prefix = static fn(string $p,array $values): array => array_map(static fn($v)=>$p.$v,$values);
    $points = [
        'admission_static'=>['admit',...$static], 'admit_cap'=>['admit','hold'],
        'device_fence'=>['fenced','idle','n/a'],'intake_admission'=>['admit','hold'],
        'gate'=>['off','propose','auto_notify','auto'],'updates_gate'=>['off','propose','auto_notify','auto'], 'prestate_outcome'=>['acted',...$refusals],
        'recipe'=>['none',...$recipes], 'recipe_enabled'=>['yes','no','n/a'], 'retry'=>$retry, 'route'=>$routes,
        'rollback'=>['n/a','pending:none','not_needed:sustained_monitoring','not_needed:fix_not_run','not_needed:service_running_after',
            'unavailable:lineage_changed','unavailable:prestate_not_recorded','not_applicable:startup_unchanged','not_applicable:service_not_running_before',
            ...$prefix('none_declared:',['deleted_files_not_restorable','deleted_print_jobs_not_restorable','removed_components_not_restorable',
                'helper_restarts_itself','recycled_items_not_restorable','rollback_lowers_protection','restart_not_reversible'])],
        'settle'=>['n/a','settle:reboot_proven','settle:read_only_deadline','hold:proof_missing','hold:execution_changed'],
        'takeback'=>['stop:disabled','stop:ticket_touched','stop:binding_changed','wait:waiting','wait:pending','resend:pending','send_new:eligible',
            ...$prefix('stop:',array_diff($retry,['eligible','waiting'])),...$prefix('wait:',['too_soon','not_needs_human','version_conflict']),
            ...$prefix('send_new:',['too_soon','not_needs_human','version_conflict'])],
        'target'=>['yes','no','n/a'], 'verdict'=>['n/a','repair:disabled','person:unreadable','person:not_workstation','person:policy_managed',
            'person:service_down','continue:unreadable','continue:stale','continue:unlisted','continue:not_workstation',
            'seen_no_action:healthy_idle','seen_no_action:recovered','seen_no_action:deferred'],
    ];
    foreach ($points as &$answers) $answers[] = 'unreplayable';
    return ['route'=>$routes,'action'=>['diagnose_only','handoff','defer:stopped','defer:cap',...$static,...$prefix('recipe:',$recipes),
        ...$prefix('no_action:',[...$refusals,'healthy_idle','recovered','deferred'])],
        'ending'=>['verified','seen','needs_human','deferred'],'decisions'=>$points];
}

function westy_eval_validate_gold(array $gold): void
{
    $v = westy_eval_gold_vocabulary();
    if (array_diff_key($gold,$v)) throw new UnexpectedValueException('Unknown gold field');
    foreach (['route','action','ending'] as $key) {
        if (!in_array($gold[$key] ?? null,$v[$key],true)) throw new UnexpectedValueException('Invalid gold '.$key);
    }
    if (array_key_exists('decisions',$gold) && !is_array($gold['decisions'])) throw new UnexpectedValueException('Invalid gold decisions');
    foreach ($gold['decisions'] ?? [] as $key=>$answer) {
        if (!in_array($answer,$v['decisions'][$key] ?? [],true)) throw new UnexpectedValueException('Invalid gold decision '.$key);
    }
}

/** Object paths distinguish an absent measurement from an explicitly recorded null. */
function westy_eval_label_match(array $record,array $world,array $device,array $rules): ?array
{
    $fields = ['world'=>$world,'device'=>$device,'prestate'=>(array)($device['prestate'] ?? $record['prestate'])] + $record;
    $fields['mac_service_list']=($record['platform']??null)==='macos' && ($record['family']??null)==='native_failed_services'
        && ($world['native_services_pilot']??false)===true;
    // These two repairs need the named service's first check before an approval can be relevant.
    $service=['fix_update_service_bits'=>'BITS','fix_update_service_wuauserv'=>'wuauserv'][$record['recipe_key']] ?? null;
    $check=$device['check'] ?? [];
    $fields['recipe_check_ready']=$service===null || (($check['name'] ?? null)===$service && ($check['workstation'] ?? null)===true
        && ($check['policy_managed'] ?? null)===false && ($check['start_type'] ?? null)==='Disabled'
        && in_array($check['status'] ?? null,['Stopped','Running'],true));
    foreach ($rules as $rule) {
        foreach ($rule['when'] as $path=>$condition) {
            $value = $fields;
            foreach (explode('.',$path) as $key) {
                if (!is_array($value) || !array_key_exists($key,$value)) continue 3;
                $value = $value[$key];
            }
            $match = match (true) {
                !is_array($condition) => $value === $condition,
                array_is_list($condition) => in_array($value,$condition,true),
                array_keys($condition) === ['gte'] => is_numeric($value) && $value >= $condition['gte'],
                array_keys($condition) === ['lt'] => is_numeric($value) && $value < $condition['lt'],
                default => throw new UnexpectedValueException('Unknown label predicate'),
            };
            if (!$match) continue 2;
        }
        $gold = $rule['gold'];
        // These three closed record fields are the only substitutions in a rule.
        $tokens = ['{route}'=>$record['route'],'{recipe_key}'=>$record['recipe_key'] ?? '',
            '{reason}'=>$fields['prestate']['reason'] ?? ''];
        foreach (['route','action','ending'] as $field) $gold[$field] = strtr($gold[$field],$tokens);
        westy_eval_validate_gold($gold);
        return ['id'=>$rule['id'],'gold'=>$gold];
    }
    return null;
}

function westy_eval_label(array $record,array $world,array $device,array $rules): ?array
{
    return westy_eval_label_match($record,$world,$device,$rules)['gold'] ?? null;
}

function westy_eval_canonical(mixed $value): mixed
{
    if ($value instanceof stdClass) $value=get_object_vars($value);
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value,SORT_STRING);
    return array_map('westy_eval_canonical',$value);
}

function westy_eval_label_hash(array $rules,array $cases,?array $fixes=null): string
{
    $fixes ??= json_decode(file_get_contents(__DIR__.'/fixtures/westy_eval_reviewed_fixes.json'),true,32,JSON_THROW_ON_ERROR);
    $inputs = [];
    foreach ($cases as $case) {
        $inputs[] = ['id'=>$case['id'] ?? $case['record']['case'],'gold'=>$case['gold'],'record'=>$case['record'],
            'rule_key'=>$case['rule_key'] ?? null,'os_name'=>$case['os_name'] ?? null,
            'world'=>$case['world'] ?? [],'device'=>$case['device'] ?? []];
    }
    usort($inputs,static fn($a,$b)=>strcmp($a['id'],$b['id']));
    return hash('sha256',json_encode(westy_eval_canonical(['rules'=>$rules,'cases'=>$inputs,'reviewed_fixes'=>$fixes]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}

function westy_eval_review_status(array $review,string $hash): string
{
    if ($review['status'] === 'draft') return 'DRAFT';
    if ($review['status'] !== 'approved' || ($review['reviewer'] ?? null) !== 'claude-family'
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string)($review['date'] ?? ''))) throw new UnexpectedValueException('Invalid label review');
    if (!hash_equals($hash,(string)($review['sha256'] ?? ''))) {
        throw new UnexpectedValueException('labels changed since approval: set label_review.status to draft');
    }
    return 'APPROVED';
}
