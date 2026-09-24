<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/central_protection.php';
$tmp=sys_get_temp_dir().'/central-protection-'.bin2hex(random_bytes(8));
mkdir($tmp.'/lib',0700,true);mkdir($tmp.'/config',0700);
foreach(['bootstrap.php','tenancy.php'] as $file)copy(__DIR__.'/../lib/'.$file,$tmp.'/lib/'.$file);
file_put_contents($tmp.'/config/config.php',"<?php return [];\n");
register_shutdown_function(static function()use($tmp){foreach(['/lib/bootstrap.php','/lib/tenancy.php','/config/config.php'] as $file)unlink($tmp.$file);rmdir($tmp.'/lib');rmdir($tmp.'/config');rmdir($tmp);});
require_once $tmp.'/lib/tenancy.php';
function pc(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$now=time();$e=['observed_at'=>gmdate('c',$now),'detail_state'=>'complete','license_state'=>'active','policy'=>['state'=>'applied'],
    'security_agent'=>['product_version'=>'test','last_update_at'=>gmdate('c',$now),'signatures_outdated'=>'no'],
    'protection_state'=>'agent_current','online_state'=>'online','last_seen_at'=>gmdate('c',$now),'product_outdated'=>false,
    'modules'=>['antimalware'=>'enabled'],'malware'=>['infected'=>'no','detected_last_24h'=>'no']];
pc(central_protection_project($e,$now)['state']==='current','positive facts');
foreach(['license_state'=>'expired','detail_state'=>'unavailable','online_state'=>'offline','modules'=>['antimalware'=>'disabled'],'last_seen_at'=>null] as $key=>$value)
    pc(central_protection_project(array_replace($e,[$key=>$value]),$now)['state']!=='current','missing/negative '.$key);
pc(central_protection_project(array_replace($e,['observed_at'=>gmdate('c',$now-901)]),$now)['state']==='stale','old evidence');
pc(central_protection_project(['state'=>'succeeded'],$now)['state']==='unavailable','receipt is not evidence');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);tenant_bind(1);
$db->exec('CREATE TABLE bitdefender_deployments(id INTEGER,tenant_id INTEGER,agent_id INTEGER,job_id INTEGER,endpoint_ref TEXT,match_confidence TEXT)');
$db->exec('CREATE TABLE bitdefender_customer_deployments(deployment_id INTEGER,tenant_id INTEGER,job_id INTEGER,client_id INTEGER,tenant_slug TEXT,customer_id TEXT,company_ref TEXT,mapping_revision INTEGER)');
$b=['provider_tenant_id'=>1,'client_id'=>1,'customer_id'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];
$db->prepare('INSERT INTO bitdefender_deployments VALUES(1,1,1,1,?,?)')->execute(['ep_'.str_repeat('a',32),'confirmed']);
$db->prepare('INSERT INTO bitdefender_customer_deployments VALUES(1,1,1,1,?,?,?,1)')->execute(['synthetic',$b['customer_id'],'cmp_'.str_repeat('b',32)]);
pc(count(central_protection_links($db,$b,[1]))===1,'real tenancy predicate guard accepts scoped query');
pc(central_protection_links($db,array_replace($b,['client_id'=>2]),[1])===[],'other customer receipt unavailable');
$db->prepare('INSERT INTO bitdefender_deployments VALUES(3,1,99,3,?,?)')->execute(['ep_'.str_repeat('a',32),'confirmed']);
$db->prepare('INSERT INTO bitdefender_customer_deployments VALUES(3,1,3,2,?,?,?,1)')->execute(['synthetic','bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb','cmp_'.str_repeat('b',32)]);
pc(central_protection_links($db,$b,[1])===[],'rival endpoint outside requested page denies ambiguous identity');
$db->exec('DELETE FROM bitdefender_deployments WHERE id=3');
$db->exec('DELETE FROM bitdefender_customer_deployments WHERE deployment_id=3');
$db->exec("INSERT INTO bitdefender_deployments VALUES(2,1,1,2,NULL,'none')");
pc(central_protection_links($db,$b,[1])===[],'new incomplete deployment prevents old confirmed fallback');
echo "Central protection checks passed\n";
