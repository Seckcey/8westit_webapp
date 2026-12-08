<?php
/** Render the actual settings page with synthetic SQLite state; never loads portal configuration. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
if(!in_array('sqlite',PDO::getAvailableDrivers(),true))exit(2);
require_once __DIR__.'/page_head_standin.php';
$root=sys_get_temp_dir().'/milepost-s3-settings-'.bin2hex(random_bytes(6));
mkdir($root.'/lib',0700,true);mkdir($root.'/public',0700,true);
$checks=0;
function s3page_check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAIL '.$name);$GLOBALS['checks']++;echo 'PASS '.$name.PHP_EOL;}
try{
    copy(__DIR__.'/../public/westy_settings.php',$root.'/public/westy_settings.php');
    install_page_help_fixture($root);
    foreach(['ai_staff.php','westy_stop.php'] as $file)copy(__DIR__.'/../lib/'.$file,$root.'/lib/'.$file);
    // Use the real escaping function, without running the application's bootstrap.
    $bootstrap=file_get_contents(__DIR__.'/../lib/bootstrap.php');
    if(!preg_match('/function e\(string \$s\): string\s*\{[^}]+\}/',$bootstrap,$escape))throw new RuntimeException('Escaping function changed; refresh this fixture.');
    file_put_contents($root.'/lib/render.php',"<?php\n".$escape[0]."\n".page_head_source());
    foreach(['westy_capability_policy.php','westy_diag_driver.php','westy_sponsor.php'] as $file)file_put_contents($root.'/lib/'.$file,"<?php\n");
    function enforce_https():void{}
    function require_login():array{return ['id'=>1,'tenant_id'=>1,'role'=>$GLOBALS['role']];}
    function tenant_require():int{return 1;}
    function db():PDO{return $GLOBALS['p'];}
    function tenant_query(PDO $pdo,string $sql,array $args=[]):PDOStatement{$q=$pdo->prepare($sql);$q->execute($args);return $q;}
    function cfg(string $key,mixed $default=null):mixed{return $default;}
    function ai_config():array{return ['rate_limit'=>20];}
    function westy_policy_read(PDO $pdo):?array{return null;}
    function westy_sponsor_active(PDO $pdo):?array{return ['user_id'=>1,'accepted_at'=>'2026-11-18 00:00:00'];}
    function csrf_token():string{return 'synthetic-csrf';}
    function layout_header(string $title,array $user):void{}
    function layout_footer():void{}
    $p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $p->exec("CREATE TABLE users(id INT,tenant_id INT,username TEXT,full_name TEXT);
        CREATE TABLE clients(id INT,tenant_id INT,name TEXT);
        CREATE TABLE ai_staff_members(id INT,tenant_id INT,role_key TEXT,display_name TEXT,status TEXT,stopped_by INT,stopped_at TEXT);
        CREATE TABLE ai_staff_caps(tenant_id INT,case_micro_usd INT,client_month_micro_usd INT,tenant_day_micro_usd INT,device_day_actions INT,client_day_actions INT,tenant_day_actions INT);
        CREATE TABLE ai_spend_ledger(tenant_id INT,session_id INT,case_key TEXT,client_id INT,created_at TEXT,cost_micro_usd INT,reserve_micro_usd INT);
        INSERT INTO users VALUES(1,1,'<b>Synthetic sponsor</b>',NULL);
        INSERT INTO ai_staff_members VALUES(1,1,'l1_tech','<img src=x onerror=synthetic>','stopped',1,'2026-11-18 00:00:00');
        INSERT INTO ai_staff_caps VALUES(1,1000000,20000000,10000000,3,10,30);");
    $_SERVER['REQUEST_METHOD']='GET';$_POST=[];
    $render=static function(string $role)use($root):string{$GLOBALS['role']=$role;ob_start();try{require $root.'/public/westy_settings.php';return (string)ob_get_contents();}finally{ob_end_clean();}};
    $admin=$render('admin');
    s3page_check(str_contains($admin,'&lt;img src=x onerror=synthetic&gt;')&&!str_contains($admin,'<img src=x'),'T23 actual page escapes the member display name');
    s3page_check(str_contains($admin,'&lt;b&gt;Synthetic sponsor&lt;/b&gt;')&&!str_contains($admin,'<b>Synthetic sponsor'),'T23 actual page escapes stopper and sponsor names');
    s3page_check(str_contains($admin,'value="ai_staff_stop"')&&str_contains($admin,'value="ai_staff_resume"')&&str_contains($admin,'value="ai_staff_caps"'),'T23 admin controls positive control');
    preg_match_all('/<form\b[^>]*>(.*?)<\/form>/s',$admin,$forms);
    foreach($forms[1] as $form)s3page_check(str_contains($form,'name="csrf" value="synthetic-csrf"'),'T23 each rendered form carries CSRF');
    s3page_check(str_contains($admin,'name="case_usd" min="0" max="1000" step="0.01" required value="1.00"')&&str_contains($admin,'name="tenant_day_usd"')&&str_contains($admin,'name="client_month_usd"')
        &&str_contains($admin,'name="device_day_actions"')&&!str_contains($admin,'micro'),'T22 spend caps are shown and posted in dollars');
    s3page_check(str_contains($admin,'AI provider and model'),'T23 administrator positive control for the provider section');
    $tech=$render('tech');
    s3page_check(!str_contains($tech,'AI provider and model'),'T23 technician is not shown the provider section');
    s3page_check(str_contains($admin,'href="https://id.8westit.com/ai-settings.php"') && !str_contains($tech,'ai-settings.php'),
        'Only the administrator sees the link to the workspace AI settings in 8 West ID');
    s3page_check(str_contains($admin,'href="help.php#mp-westy-settings"') && !str_contains($tech,'href="help.php#mp-westy-settings"'),
        'The Westy settings guide appears for administrators and stays hidden for technicians');
    s3page_check(str_contains($tech,'value="ai_staff_stop"')&&!str_contains($tech,'value="ai_staff_resume"')&&!str_contains($tech,'value="ai_staff_caps"'),'T23 technician sees Stop without administrator controls');
    $p->exec('DELETE FROM ai_staff_members');
    s3page_check(str_contains($render('admin'),'value="ai_staff_setup"'),'T23 administrator setup control');
    s3page_check(!str_contains($render('tech'),'value="ai_staff_setup"'),'T23 technician has no setup control');
    $member=$p->prepare('INSERT INTO ai_staff_members(id,tenant_id,role_key,display_name,status) VALUES (?,1,?,?,?)');
    $idSeed=0;
    foreach(ai_staff_roles($p) as $role=>$label)$member->execute([++$idSeed,$role,$label,'active']);
    s3page_check(!str_contains($render('admin'),'value="ai_staff_setup"'),'a complete pre-runbook roster needs no setup');
    $p->exec('CREATE TABLE westy_runbooks(tenant_id INT)');
    s3page_check(str_contains($render('admin'),'value="ai_staff_setup"'),'an administrator can add the missing reviewer to an existing roster');
    $member->execute([++$idSeed,'reviewer','Runbook Reviewer','stopped']);
    $p->exec("INSERT INTO ai_spend_ledger VALUES(1,NULL,'runbook:7',NULL,CURRENT_TIMESTAMP,1250000,2000000),
        (1,17,'session:17',NULL,CURRENT_TIMESTAMP,250000,300000)");
    $complete=$render('admin');
    s3page_check(!str_contains($complete,'value="ai_staff_setup"') && str_contains($complete,'Runbook Reviewer</td><td>stopped'),
        'a stopped reviewer stays on the roster and does not prompt for setup');
    s3page_check(str_contains($complete,'$1.500000 / $10.00') && str_contains($complete,'$0.250000 / $20.00'),
        'runbook review spending appears in the MSP total while the unassigned client total includes only its case');
}finally{
    foreach(glob($root.'/lib/*')?:[] as $file)unlink($file);
    @unlink($root.'/public/westy_settings.php');@rmdir($root.'/public');@rmdir($root.'/lib');@rmdir($root);
}
echo 'PASS '.$checks.' S3 settings render checks'.PHP_EOL;
