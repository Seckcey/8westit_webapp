<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/self_healing.php';
require_once __DIR__.'/../lib/script_catalog.php';
function form_check(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); }
$pdo=new class('sqlite::memory:') extends PDO {
    public function getAttribute(int $attribute):mixed {
        return $attribute===PDO::ATTR_DRIVER_NAME?'mysql':parent::getAttribute($attribute);
    }
};
$pdo->sqliteCreateFunction('DATABASE',static fn()=>'fixture');
$pdo->exec("ATTACH DATABASE ':memory:' AS information_schema;
    CREATE TABLE information_schema.CHECK_CONSTRAINTS(CONSTRAINT_SCHEMA,CONSTRAINT_NAME);
    CREATE TABLE information_schema.TABLE_CONSTRAINTS(CONSTRAINT_SCHEMA,CONSTRAINT_NAME,TABLE_NAME,CONSTRAINT_TYPE,ENFORCED);
    INSERT INTO information_schema.TABLE_CONSTRAINTS VALUES('fixture','ck_autov2policy_trigger_v3','automation_v2_policies','CHECK','YES'),
        ('fixture','ck_autorunoutcome_snapshot_v3','automation_run_outcomes','CHECK','YES');
    INSERT INTO information_schema.CHECK_CONSTRAINTS SELECT CONSTRAINT_SCHEMA,CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS");
$limits=['cooldown_min'=>60,'max_per_day'=>1,'verification_timeout_min'=>15,'circuit_failure_limit'=>2,
    'circuit_window_min'=>1440,'tenant_hourly_cap'=>5,'eligible_seen_within_min'=>5];
foreach (MP_SELF_HEAL_EMPTY_INSTANCE_FORMS as [$rule,$metric,$version]) {
    $trigger=['rule_key'=>$rule,'metric_key'=>$metric,'instance'=>''];
    $profile=['triggers'=>[$trigger]]+$limits;
    $bound=self_healing_v2_profile_bind(1,$profile,$rule,$pdo);
    form_check(mp_catalog_self_heal_profile_validate($profile)===[] && $bound['ok'] && $bound['policy']['match_instance']==='',$rule);
    form_check(self_healing_v2_empty_instance_form($rule,$metric)===$version && self_healing_v2_snapshot_instances_match($rule,$metric,'',null),$rule);
    $profile['triggers'][0]['instance']=null;
    form_check(!self_healing_v2_profile_bind(1,$profile,$rule,$pdo)['ok'] && mp_catalog_self_heal_profile_validate($profile)!==[],'literal empty storage form');
}
foreach ([['baseline:disk','disk',''],['baseline:mem','cpu',''],['Baseline:mem','mem',''],['baseline:mem','mem','x'],
    ['baseline:','mem',''],['win_patch_install_failed','mem','']] as [$rule,$metric,$instance]) {
    $profile=['triggers'=>[['rule_key'=>$rule,'metric_key'=>$metric,'instance'=>$instance]]]+$limits;
    form_check(!self_healing_v2_profile_bind(7,$profile,$rule,$pdo)['ok'] && mp_catalog_self_heal_profile_validate($profile)!==[],json_encode($profile));
}
echo "Versioned empty-instance bindings passed.\n";
