<?php
/** Hermetic approval-material regression: actual prompts, no database or provider calls. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$root=sys_get_temp_dir().'/mp-terminal-material-'.bin2hex(random_bytes(8));
mkdir($root.'/portal/lib/tenant_ai',0700,true);mkdir($root.'/portal/config',0700,true);mkdir($root.'/portal/resources',0700,true);
register_shutdown_function(static function()use($root):void{
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as $item){if($item->isDir()&&!$item->isLink())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($root);
});
foreach(['bootstrap.php','tenancy.php','automation_approval.php','ai.php','westy_credentials.php','westy_workflow_policy.php',
    'endpoint_shell_policy.php','endpoint_terminal_policy.php','westy_adaptive.php','tenant_ai/tenant_ai_client.php','tenant_ai/tenant_ai_provider.php','tenant_ai/tenant_ai_contract.php'] as $file)
    if(!copy(__DIR__.'/../lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException('Fixture copy failed');
copy(__DIR__.'/../resources/endpoint-shell-policy.json',$root.'/portal/resources/endpoint-shell-policy.json');
file_put_contents($root.'/portal/config/config.php','<?php return '.var_export(['db'=>['host'=>'127.0.0.1','port'=>1,'name'=>'synthetic_unreachable','user'=>'synthetic_unreachable','pass'=>'','charset'=>'utf8mb4']],true).';');
define('WESTY_DIAG_SYSTEM_PROMPT','Synthetic unchanged base diagnostics material.');
require $root.'/portal/lib/ai.php';
$checks=0;$check=static function(bool $value,string $name)use(&$checks):void{if(!$value)throw new RuntimeException('FAIL '.$name);$checks++;};
$CONFIG['westy_workflow']=['enabled'=>false];$disabled=ai_assistant_material();$base=ai_assistant_fingerprint($disabled);
$check(ai_assistant_fingerprint(ai_assistant_material())===$base,'disabled material is deterministic');
$check($disabled['diag_prompt']===WESTY_DIAG_SYSTEM_PROMPT."\n".WESTY_TERMINAL_ALERT_PROMPT."\n".ENDPOINT_TERMINAL_REVIEW_PROMPT."\n".ENDPOINT_TERMINAL_ALERT_SCOPE."\n".ENDPOINT_TERMINAL_ATTENDED_SCOPE."\n".ENDPOINT_TERMINAL_AUTOMATIC_UPDATES_SCOPE."\n".westy_adaptive_material(),
    'standalone sessions bind native proposer and reviewer material even with ticket workflows off');
$unbound=$disabled;$unbound['diag_prompt']=WESTY_DIAG_SYSTEM_PROMPT;
$check(ai_assistant_fingerprint($unbound)!==$base,'old standalone approval does not silently cover previously unbound native prompts');
$CONFIG['westy_workflow']['enabled']=true;$enabled=ai_assistant_material();$current=ai_assistant_fingerprint($enabled);
foreach([WESTY_TERMINAL_ALERT_PROMPT,ENDPOINT_TERMINAL_REVIEW_PROMPT,ENDPOINT_TERMINAL_ALERT_SCOPE,ENDPOINT_TERMINAL_ATTENDED_SCOPE,
    ENDPOINT_TERMINAL_AUTOMATIC_UPDATES_SCOPE,westy_adaptive_material()] as $prompt){
    $check(str_contains($enabled['diag_prompt'],$prompt),'actual terminal proposer and reviewer prompts are both bound');
    $changed=$enabled;$changed['diag_prompt']=str_replace($prompt,$prompt.' Synthetic change.',$changed['diag_prompt']);
    $check(ai_assistant_fingerprint($changed)!==$current,'either terminal authority prompt change invalidates old fingerprint');
    $changed=$disabled;$changed['diag_prompt']=str_replace($prompt,$prompt.' Synthetic change.',$changed['diag_prompt']);
    $check(ai_assistant_fingerprint($changed)!==$base,'native instruction changes invalidate standalone approval as well');
}
$old=$enabled;$old['diag_prompt']=str_replace("\n".WESTY_TERMINAL_ALERT_PROMPT."\n".ENDPOINT_TERMINAL_REVIEW_PROMPT,'',$old['diag_prompt']);
$oldFingerprint=ai_assistant_fingerprint($old);
$check($oldFingerprint!==$current,'pre-terminal workflow approval cannot cover new general execution');
$check(automation_approval_resolve([['id'=>1,'fingerprint'=>$oldFingerprint,'decision'=>'approved']],$current)===MP_APPROVAL_STALE,'existing old approval resolves stale without fabricating a replacement');
$check(ai_assistant_gate(MP_APPROVAL_STALE)['ok']===false,'stale approval cannot activate automation');
$unboundScope=$enabled;$unboundScope['diag_prompt']=str_replace("\n".ENDPOINT_TERMINAL_ALERT_SCOPE,'',$unboundScope['diag_prompt']);
$check(automation_approval_resolve([['id'=>2,'fingerprint'=>ai_assistant_fingerprint($unboundScope),'decision'=>'approved']],$current)===MP_APPROVAL_STALE,
    'previous approval without the trusted alert scope cannot silently authorize changed review material');
$CONFIG['westy_workflow']['enabled']=false;
$check(ai_assistant_fingerprint(ai_assistant_material())===$base,'returning to standalone mode retains the same exact native material');
echo "PASS $checks terminal approval material assertions\n";
