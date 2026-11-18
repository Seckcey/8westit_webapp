<?php
/** Reviewed symptoms and evidence only. Neither an AI response nor policy input can add a recipe. */
declare(strict_types=1);

function westy_repair_recipes(): array
{
    return [
        'svc_running:Spooler' => ['catalog_key' => 'fix_restart_spooler', 'title' => 'Print Spooler recovery',
            'action_class'=>'C1', 'max_level'=>'auto', 'prestate_probe'=>'services', 'rollback'=>null, 'service_code'=>'print_spooler_recovery',
            'max_gap_seconds' => 120, 'restart' => true, 'value_kind' => 'service'],
        'disk_pct:C:' => ['catalog_key' => 'maint_clear_temp', 'title' => 'System temporary-file cleanup',
            'action_class'=>'C1', 'max_level'=>'auto', 'prestate_probe'=>'storage', 'rollback'=>null, 'service_code'=>'system_temp_cleanup',
            'max_gap_seconds' => 120, 'restart' => false, 'value_kind' => 'disk_pct'],
        'disk_free_gb:C:' => ['catalog_key' => 'maint_clear_temp', 'title' => 'System temporary-file cleanup',
            'action_class'=>'C1', 'max_level'=>'auto', 'prestate_probe'=>'storage', 'rollback'=>null, 'service_code'=>'system_temp_cleanup',
            'max_gap_seconds' => 120, 'restart' => false, 'value_kind' => 'disk_free_gb'],
        'av_signature_age_days:Microsoft Defender Antivirus' => ['catalog_key' => 'sec_defender_update_sigs',
            'action_class'=>'C1', 'max_level'=>'auto', 'prestate_probe'=>null, 'rollback'=>null, 'service_code'=>'defender_signatures',
            'title' => 'Defender signature update', 'max_gap_seconds' => 1860, 'restart' => false, 'value_kind' => 'signature_age'],
    ];
}

function westy_repair_recipe(string $rule): ?array { return westy_repair_recipes()[$rule] ?? null; }

/** Installed defaults enable supported recipes while preserving explicit restrictions. */
function westy_repair_recipe_enabled(array $recipe,?PDO $pdo=null): bool
{
    if($pdo!==null&&westy_policy_read($pdo)!==null){
        $configured=cfg('westy_repairs',[])['recipes']??[];
        if(!is_array($configured))return false;
        if(array_key_exists($recipe['catalog_key'],$configured)&&$configured[$recipe['catalog_key']]!==true)return false;
        return match($recipe['catalog_key']){
            'fix_restart_spooler'=>westy_policy_allows($pdo,'print_repair'),
            'maint_clear_temp'=>westy_policy_allows($pdo,'temporary_cleanup'),
            'sec_defender_update_sigs'=>westy_policy_allows($pdo,'low_risk_actions'),
            default=>false,
        };
    }
    return $recipe['catalog_key'] === 'fix_restart_spooler'
        || (cfg('westy_repairs', [])['recipes'][$recipe['catalog_key']] ?? false) === true;
}

/** Cleanup admission names the current catalog material and its exact bounded v2 profile. */
function westy_repair_cleanup_material(array $automation,array $script): bool
{
    if (($script['catalog_key']??null)!=='maint_clear_temp') return false;
    $profile=mp_catalog_self_heal_profile_for_script($script);
    $contract=mp_catalog_self_heal_contract($automation,$script);
    return $profile!==null && ($profile['catalog_key']??null)==='maint_clear_temp'
        && ($contract['ok']??false)===true && ($contract['mode']??null)==='v2';
}

/** A clear alert alone is insufficient when a value is missing or physically invalid. */
function westy_repair_sample_healthy(array $recipe, string $level, mixed $value): bool
{
    if ($level !== 'none' || !is_numeric($value) || !is_finite((float)$value)) return false;
    $v = (float)$value;
    return match ($recipe['value_kind']) {
        'service' => $v === 1.0,
        'disk_pct' => $v >= 0 && $v <= 100,
        'disk_free_gb' => $v >= 0,
        // This ceiling remains even if someone relaxes the alert threshold during observation.
        'signature_age' => $v >= 0 && $v <= 7,
        default => false,
    };
}

/** Relaxing a policy during recovery cannot erase the original incident's numeric boundary. */
function westy_repair_original_threshold_clear(array $recipe, mixed $value, mixed $op, mixed $threshold): bool
{
    if ($recipe['value_kind'] === 'service') return true; // exact running=1 is checked independently
    if (!is_numeric($value) || !is_numeric($threshold) || !is_finite((float)$threshold)) return false;
    return match ($op) {
        'gt' => (float)$value <= (float)$threshold,
        'gte' => (float)$value < (float)$threshold,
        'lt' => (float)$value >= (float)$threshold,
        'lte' => (float)$value > (float)$threshold,
        default => false,
    };
}
