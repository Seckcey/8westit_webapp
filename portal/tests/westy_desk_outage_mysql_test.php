<?php
/** Time the actual Needs attention page body, including policy and gateway reads, in the disposable queue database. */
declare(strict_types=1);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';

queue_reset();
$p->exec('ALTER TABLE users ADD username VARCHAR(80)');
$p->exec('ALTER TABLE agents ADD rustdesk_id VARCHAR(80)');
$p->exec('CREATE TABLE agent_metrics_latest(agent_id INT PRIMARY KEY,uptime_secs BIGINT,sampled_at DATETIME)');
$p->exec("UPDATE alerts SET status='resolved'");
$agent=$p->prepare("INSERT INTO agents(id,tenant_id,client_id,hostname,os_name,last_seen_at)
    VALUES(?,1,1,?,'Windows 11',UTC_TIMESTAMP()-INTERVAL 1 HOUR)");
$alert=$p->prepare("INSERT INTO alerts(agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
    VALUES(?,'offline','offline','','critical','open',UTC_TIMESTAMP()-INTERVAL 45 MINUTE,'Synthetic offline alert')");
for ($id=1001;$id<=1200;++$id) {
    $agent->execute([$id,'Outage fixture '.$id]);
    $alert->execute([$id]);
}
$GLOBALS['s1_fixture_user']=['id'=>1,'tenant_id'=>1,'role'=>'tech','username'=>'synthetic','full_name'=>'Synthetic technician'];
// Omit only shared site navigation and footer. Keep the page's tenant, readiness and desk data paths intact.
$page=str_replace(["layout_header('Needs attention', \$user);",'layout_footer();'],'',file_get_contents(__DIR__.'/../public/work_queue.php'),$replaced);
check($replaced===2,'the page benchmark replaces only the two layout calls');
if (!is_dir($root.'/public')) mkdir($root.'/public',0700);
file_put_contents($root.'/public/work_queue.php',$page);
$start=hrtime(true);
ob_start();
try { (static function(string $path):void {require $path;})($root.'/public/work_queue.php'); }
finally { $html=ob_get_clean(); }
$elapsed=(hrtime(true)-$start)/1e6;
check(substr_count($html,'Other computers for this client stopped checking in around the same time.')===200,
    'all 200 offline alerts render an evidence note through the real page');
printf("MySQL 200-alert outage: 200 desk notes, %.2f ms server page-body time.\n",$elapsed);
