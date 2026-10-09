<?php
declare(strict_types=1);
// Load the real projection in a disposable copy; never touch a configured checkout or database.
$root=sys_get_temp_dir().'/mp-clock-'.bin2hex(random_bytes(8));
mkdir($root,0700);mkdir($root.'/lib');mkdir($root.'/config');mkdir($root.'/resources');
function clock_copy(string $from,string $to):void {
    foreach(new DirectoryIterator($from) as $entry){
        if($entry->isDot()||$entry->isLink())continue;
        $dest=$to.'/'.$entry->getFilename();
        if($entry->isDir()){mkdir($dest);clock_copy($entry->getPathname(),$dest);}
        else copy($entry->getPathname(),$dest);
    }
}
register_shutdown_function(static function()use($root):void {
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){
        $entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());
    }
    rmdir($root);
});
clock_copy(__DIR__.'/../lib',$root.'/lib');
copy(__DIR__.'/../resources/windows-timezones.json',$root.'/resources/windows-timezones.json');
file_put_contents($root.'/config/config.php','<?php return [];');
require $root.'/lib/customer_portal.php';
$raw=['schema'=>'milepost.computer_clock.v1','timezone_kind'=>'windows','timezone_id'=>'Pacific Standard Time',
    'utc_offset_seconds'=>-25200,'supports_dst'=>true,'observed_at'=>'2026-07-01T12:00:00Z'];
$row=['id'=>1,'display_name'=>'Test computer','hostname'=>'test','os_name'=>'Windows','enrolled_at'=>'2026-07-01 11:00:00',
    'last_seen_at'=>'2026-07-01 12:00:00','heartbeat_secs'=>60,'inventory_at'=>'2026-07-01 12:00:00',
    'inventory_computer_clock'=>json_encode($raw)];
$scope=['tenant_id'=>1,'customer_id'=>'test'];$now=strtotime('2026-07-01T12:00:00Z');
$device=mp_cp_device_projection($row,$scope,'synthetic-only',$now);
if($device['computer_time']['timezone']!=='America/Los_Angeles')throw new RuntimeException('Device clock missing');
$second=mp_cp_device_projection(array_replace($row,['id'=>2,'inventory_computer_clock'=>null]),$scope,'synthetic-only',$now);
if($second['computer_time']!==null||$second['reference']===$device['reference'])throw new RuntimeException('Second computer inherited clock');
$stale=mp_cp_device_projection($row,$scope,'synthetic-only',$now+28801);
if($stale['computer_time']!==null)throw new RuntimeException('Stale clock exposed');
echo "3 actual device projection clock checks passed\n";
require $root.'/lib/westy_diag_driver.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INTEGER,is_archived INTEGER,hostname TEXT,display_name TEXT,os_name TEXT,os_version TEXT,agent_version TEXT,last_user TEXT,capabilities_json TEXT)');
$pdo->exec("INSERT INTO agents VALUES(1,1,0,'fixture','Fixture','Windows','','','','[]')");
// No inventory table exists yet: a different tenant must exit before any inventory read.
if(diag_load_agent($pdo,2,1)!==null)throw new RuntimeException('Wrong tenant reached inventory');
$pdo->exec('CREATE TABLE inventory(agent_id INTEGER PRIMARY KEY,data_json TEXT,updated_at TEXT)');
if(diag_load_agent($pdo,1,1)['computer_time']!==null)throw new RuntimeException('Missing inventory inherited a zone');
$current=time();$raw['observed_at']=gmdate('Y-m-d\TH:i:s\Z',$current);
$raw['utc_offset_seconds']=(new DateTimeZone('America/Los_Angeles'))->getOffset(new DateTimeImmutable('@'.$current));
$pdo->prepare('INSERT INTO inventory VALUES(?,?,?)')->execute([1,json_encode(['computer_clock'=>$raw]),gmdate('Y-m-d H:i:s',$current)]);
$agent=diag_load_agent($pdo,1,1);
if($agent['computer_time']['timezone']!=='America/Los_Angeles')throw new RuntimeException('Scoped diagnostic zone missing');
$context=westy_diag_device_context($agent,[['severity'=>'warning','status'=>'open','message'=>'Synthetic alert','opened_at'=>'2026-11-01 09:30:00']]);
if(!str_contains($context,'2026-11-01 01:30:00 -08:00 (America/Los_Angeles)'))throw new RuntimeException('Alert time not localized');
$unknown=westy_diag_device_context(['id'=>2],[]);
if(!str_contains($unknown,'computer timezone unavailable'))throw new RuntimeException('Diagnostic UTC fallback missing');
echo "5 actual diagnostic time and tenant-isolation checks passed\n";
