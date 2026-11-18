<?php
/** Real InnoDB lifecycle, admission, migration, rollback and source isolation. No external sender. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || !$host || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD',$base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
require __DIR__.'/svc_network_alert_fixture.php';
require_once __DIR__.'/sql_file.php';
require_once $networkTestLib.'/snmp_health_pilot.php';
define('MP_ALERTS_DISPATCH_SEAM_ONLY', true);
require_once dirname(__DIR__).'/cron/alerts_dispatch.php';

$schema = substr($base,0,36).'_snmp_ticket_'.bin2hex(random_bytes(5));
$dsn = 'mysql:host='.$host.';port='.(int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';charset=utf8mb4';
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$connect = static fn(string $dsn): PDO => new PDO($dsn,(string)getenv('MILEPOST_TEST_DB_USER'),(string)getenv('MILEPOST_TEST_DB_PASS'),$options);
$admin = $connect($dsn);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
try {
    $p = $connect($dsn.';dbname='.$schema);
    $p->exec("SET time_zone='+00:00'");
    mp_test_execute_sql($p, <<<'SQL'
CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,status VARCHAR(16)) ENGINE=InnoDB;
CREATE TABLE users(id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,name VARCHAR(128),suite_customer_id CHAR(36)) ENGINE=InnoDB;
CREATE TABLE network_devices(id BIGINT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED,
    discovery_profile_id INT UNSIGNED,sys_name VARCHAR(255),device_status VARCHAR(16),UNIQUE(tenant_id,id)) ENGINE=InnoDB;
CREATE TABLE network_device_addresses(id BIGINT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,device_id BIGINT UNSIGNED,
    ip_address VARCHAR(45),is_primary TINYINT(1)) ENGINE=InnoDB;
CREATE TABLE network_scan_profiles(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED) ENGINE=InnoDB;
CREATE TABLE network_interfaces(tenant_id INT UNSIGNED,device_id BIGINT UNSIGNED,if_index INT UNSIGNED,
    if_name VARCHAR(255),admin_status VARCHAR(16),oper_status VARCHAR(16),is_present INT,PRIMARY KEY(tenant_id,device_id,if_index)) ENGINE=InnoDB;
CREATE TABLE network_interface_runs(id BIGINT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,device_id BIGINT UNSIGNED,
    profile_id INT UNSIGNED,collector_agent_id INT UNSIGNED,started_at DATETIME,run_status VARCHAR(20)) ENGINE=InnoDB;
CREATE TABLE network_poll_runs(id BIGINT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,
    profile_id INT UNSIGNED,collector_agent_id INT UNSIGNED,started_at DATETIME) ENGINE=InnoDB;
CREATE TABLE network_interface_metric_samples(tenant_id INT UNSIGNED,device_id BIGINT UNSIGNED,if_index INT UNSIGNED,
    interface_run_id BIGINT UNSIGNED,reliability_state VARCHAR(16),in_discards_per_sec INT,in_errors_per_sec INT,
    out_discards_per_sec INT,out_errors_per_sec INT) ENGINE=InnoDB;
CREATE TABLE tenant_settings(tenant_id INT PRIMARY KEY,alert_email_to TEXT);
CREATE TABLE alert_ignores(id INT PRIMARY KEY,scope VARCHAR(12),tenant_id INT,agent_id INT,client_id INT,
    alert_id BIGINT,rule_key VARCHAR(64),restored_at DATETIME);
CREATE TABLE alert_workflows(tenant_id INT,source_type VARCHAR(24),source_id BIGINT,muted_until DATETIME);
INSERT INTO tenants VALUES(1,'active'),(2,'active');
INSERT INTO clients VALUES(11,1,'Example Client','11111111-1111-4111-8111-111111111111'),(22,2,'Other Client',NULL);
INSERT INTO network_scan_profiles VALUES(2,1,11);
INSERT INTO network_devices VALUES(10,1,11,2,'closet-switch','reachable');
INSERT INTO network_device_addresses VALUES(1,2,10,'198.51.100.9',1),(2,1,10,'192.0.2.41',0),(3,1,10,'192.0.2.40',1);
INSERT INTO network_interfaces VALUES(1,10,7,'Device-supplied interface text','up','up',1);
SQL);
    foreach (['2026-08-14_phase7_3_snmp_network_alerts.sql','2026-08-16_phase7_3_snmp_network_rules.sql',
        '2026-07-28_svc_outbox.sql'] as $file) mp_test_execute_sql_file($p,mp_test_migration($file));
    $p->exec('ALTER TABLE svc_outbox ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1');
    $p->exec('INSERT INTO network_alert_policies(id,tenant_id,device_id,is_enabled,notifications_enabled) VALUES(1,1,10,1,1)');
    $p->exec("INSERT INTO network_rule_policies(id,tenant_id,device_id,if_index,rule_kind,sustain_count,clear_count,is_enabled,notifications_enabled)
        VALUES(1,1,10,7,'link_down',1,1,1,1)");
    $networkTestSettings['alerts'] = ['email_to'=>['one@example.test','two@example.test'],
        'webhooks'=>[['url'=>'https://one.example.test/'],['url'=>'https://two.example.test/'],['url'=>'https://two.example.test/']]];

    // Drive both real incident producers in an exact, bounded pilot. Exercise ongoing per-device
    // opt-in decisions separately at delivery, without ever loading or publishing an admission file.
    $start = new DateTimeImmutable('-1 hour',new DateTimeZone('UTC'));
    $iso = static fn(DateTimeImmutable $at): string => $at->format('Y-m-d\TH:i:s\Z');
    $pilot = ['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>8,
        'duration_hours'=>24,'started_at'=>$iso($start),'expires_at'=>$iso($start->modify('+24 hours')),
        'targets'=>[['profile_id'=>2,'collector_id'=>3,'device_id'=>10,'ip'=>'10.20.30.40','credential_id'=>1,
            'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha1','privacy_protocol'=>'aes128','polling_interval_sec'=>300]]];
    $off = array_replace($pilot,['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'duration_hours'=>null,'expires_at'=>null,'admission_id'=>str_repeat('a',32)]);
    $optIn = static function (DateTimeImmutable $at) use ($off): array {
        $window = $off;
        foreach (['interfaces_enabled','alerts_enabled','rules_enabled'] as $switch)
            $window = snmp_health_admission_with_opt_in($window,$switch,[10],$at);
        return $window;
    };
    $on = $optIn($start);
    $run = 0;
    $edge = static function (bool $rule, bool $open, ?array $window=null) use ($p,$pilot,$start,&$run): int {
        $run++;
        $window ??= $pilot;
        $at = $start->modify("+$run minutes");
        $stamp = $at->format('Y-m-d H:i:s');
        return mp_active_tenant_write($p,1,static function (PDO $tx) use ($rule,$open,$at,$stamp,$window,$run): int {
            $expected = $open ? 'opened' : 'resolved';
            if ($rule) {
                $tx->prepare('UPDATE network_interfaces SET oper_status=? WHERE tenant_id=1 AND device_id=10 AND if_index=7')->execute([$open?'down':'up']);
                $tx->prepare("INSERT INTO network_interface_runs VALUES(?,1,10,2,8,?,'completed')")->execute([$run,$stamp]);
                $result = snmp_network_rules_evaluate_device($tx,1,10,$run,$stamp,true,$window,$at,['interfaces_enabled'=>true]);
                network_ticket_check($result[$expected] === 1,'Interface rule '.$expected);
                return (int)$tx->query('SELECT MAX(id) FROM network_rule_alerts')->fetchColumn();
            }
            $tx->prepare('INSERT INTO network_poll_runs VALUES(?,1,2,8,?)')->execute([$run,$stamp]);
            $result = snmp_network_alert_transition($tx,1,2,10,$run,$open?'reachable':'unreachable',
                $open?'unreachable':'reachable',$open?3:0,$open?'timeout':'',$stamp,true,$window,$at);
            network_ticket_check($result === $expected,'Availability '.$expected);
            return (int)$tx->query('SELECT MAX(id) FROM network_alerts')->fetchColumn();
        });
    };
    $dispatchAt = $start->modify('+3 hours')->format('Y-m-d H:i:s');
    $families = [
        ['rule'=>false,'table'=>'network_alert_deliveries','fk'=>'network_alert_id','source'=>'network_alert','prefix'=>'netalert:','switch'=>'alerts_enabled'],
        ['rule'=>true,'table'=>'network_rule_deliveries','fk'=>'network_rule_alert_id','source'=>'network_rule_alert','prefix'=>'netrule:','switch'=>'rules_enabled'],
    ];
    $dispatch = static function (array $family,int $id,string $event,array $window,string $channel='svc') use ($p,$dispatchAt): ?string {
        $q = $p->prepare("SELECT id FROM {$family['table']} WHERE tenant_id=1 AND {$family['fk']}=? AND event=? AND channel=? ORDER BY id LIMIT 1");
        $q->execute([$id,$event,$channel]);
        $deliveryId = $q->fetchColumn();
        if (!$deliveryId) throw new RuntimeException('Expected delivery missing');
        $unexpected = static fn() => throw new LogicException('Unexpected external transport');
        $fn = $family['rule'] ? 'mp_network_rule_dispatch_candidate' : 'mp_network_alert_dispatch_candidate';
        // Only the id identifies the candidate. Deliberately stale fields must never become authority.
        return $fn($p,1,['id'=>$deliveryId,'channel'=>'email','event'=>'resolve',$family['fk']=>999],
            $dispatchAt,3,'',$unexpected,$unexpected,$window);
    };
    $outboxCount = static function (string $source,int $id) use ($p): int {
        $q = $p->prepare('SELECT COUNT(*) FROM svc_outbox WHERE tenant_id=1 AND source=? AND alert_id=?');
        $q->execute([$source,$id]);
        return (int)$q->fetchColumn();
    };

    // Code may arrive before the schema, even while ordinary endpoint ticketing is enabled.
    foreach ($families as $f) {
        $id = $edge($f['rule'],true);
        $p->exec("UPDATE {$f['table']} SET status='sent',sent_at=UTC_TIMESTAMP() WHERE event='open' AND channel='email'");
        network_ticket_check((int)$p->query("SELECT COUNT(*) FROM {$f['table']}")->fetchColumn() === 3,'Legacy recipients before migration');
    }
    $p->exec("INSERT INTO svc_outbox(alert_id,event,payload_json,next_attempt_at,delivered_at) VALUES(1,'opened','{}',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $legacyResetRow = $p->query('SELECT * FROM svc_outbox WHERE id=1')->fetch();
    $migration = mp_test_migration('2026-11-22_snmp_ticket_delivery.sql');
    mp_test_execute_sql_file($p,$migration);
    mp_test_execute_sql_file($p,$migration);
    network_ticket_check($outboxCount('alert',1) === 1 && $p->query('SELECT * FROM svc_outbox WHERE id=1')->fetch() === $legacyResetRow,
        'Existing endpoint source and archived reset row survive two migration passes');
    svc_require_endpoint_reset_rows($p,[1]);
    foreach ($families as $f) {
        network_ticket_check((int)$p->query("SELECT COUNT(*) FROM {$f['table']} WHERE channel='svc'")->fetchColumn() === 0,'No backfill');
        $id = $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$on) === 'skipped' && $outboxCount($f['source'],$id) === 0,
            'A pre-deploy opening sent by email cannot emit a ticket recovery');
    }

    $expectedPosts = [];
    foreach ($families as $f) {
        $id = $edge($f['rule'],true);
        $table = $f['table']; $fk = $f['fk'];
        network_ticket_check((int)$p->query("SELECT COUNT(*) FROM $table WHERE $fk=$id AND event='open'")->fetchColumn() === 4
            && (int)$p->query("SELECT COUNT(*) FROM $table WHERE $fk=$id AND channel='svc' AND target=''")->fetchColumn() === 1,
            'Multiple recipients produce exactly one ticket delivery');
        network_ticket_check($dispatch($f,$id,'open',[]) === 'held'
            && (int)$p->query("SELECT attempts FROM $table WHERE $fk=$id AND channel='svc'")->fetchColumn() === 0
            && $outboxCount($f['source'],$id) === 0,'Unreadable admission holds without spending an attempt');
        $p->exec("UPDATE $table SET next_try_at=NULL WHERE $fk=$id AND channel='svc'");
        $p->exec("CREATE TRIGGER s11_interrupt BEFORE UPDATE ON $table FOR EACH ROW
            BEGIN IF NEW.status='sent' AND NEW.channel='svc' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test mark interrupted'; END IF; END");
        $interrupted = false;
        try { $dispatch($f,$id,'open',$on); }
        catch (PDOException $e) { $interrupted = ($e->errorInfo[0] ?? '') === '45000'; }
        $p->exec('DROP TRIGGER s11_interrupt');
        network_ticket_check($interrupted && !$p->inTransaction() && $outboxCount($f['source'],$id) === 0
            && $p->query("SELECT status FROM $table WHERE $fk=$id AND channel='svc'")->fetchColumn() === 'pending',
            'Failure after insert rolls back both changes');
        network_ticket_check($dispatch($f,$id,'open',$on) === 'sent' && $dispatch($f,$id,'open',$on) === null
            && $outboxCount($f['source'],$id) === 1,'Retry and stale candidate emit one opening');
        $settled = $p->query("SELECT attempts,last_error,sent_at IS NOT NULL AS stamped FROM $table WHERE $fk=$id AND channel='svc' AND event='open'")->fetch();
        network_ticket_check((int)$settled['attempts'] === 1 && $settled['last_error'] === '' && (int)$settled['stamped'] === 1,
            'The emitted ticket delivery records one attempt and its time');
        $freshWindow = $optIn($start->modify("+$run minutes")); // The opening is exactly at the new boundary.
        $edge($f['rule'],false,$freshWindow);
        network_ticket_check($p->query("SELECT status FROM $table WHERE $fk=$id AND channel='email' AND event='resolve'")->fetchColumn() === 'skipped'
            && $dispatch($f,$id,'resolve',$freshWindow,'email') === null
            && $dispatch($f,$id,'resolve',$freshWindow) === 'sent' && $dispatch($f,$id,'resolve',$freshWindow) === null,
            'Across opt-in the ticket opening admits only its ticket recovery');
        network_ticket_check($outboxCount($f['source'],$id) === 2,'One opening and one recovery');
        $expectedPosts[] = [$f['prefix'].$id,'opened'];
        $expectedPosts[] = [$f['prefix'].$id,'resolved'];
    }
    $posted = [];
    $sender = static function (string $raw) use (&$posted): bool {
        $body = json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
        if (!str_starts_with($body['external_key'],'alert:'))
            network_ticket_check($body['client'] === ['name'=>'Example Client','customer_id'=>'11111111-1111-4111-8111-111111111111']
                && $body['endpoint'] === ['hostname'=>'closet-switch','display_name'=>'192.0.2.40'] && !isset($body['alert']['triage'])
                && !str_contains($raw,'Device-supplied'), 'Wire data comes from the saved device and its client');
        $posted[] = [$body['external_key'],$body['event']];
        return true;
    };
    network_ticket_check(svc_dispatch_due($p,20,$sender)['sent'] === 4 && $posted === $expectedPosts,
        'Both network sources post without an endpoint alerts table');
    foreach ($families as $f) {
        $networkRow = $p->prepare('SELECT MIN(id) FROM svc_outbox WHERE source=?');
        $networkRow->execute([$f['source']]);
        $refused = false;
        try { svc_require_endpoint_reset_rows($p,[(int)$networkRow->fetchColumn()]); }
        catch (RuntimeException $e) { $refused = $e->getMessage() === 'reset_svc_ineligible'; }
        network_ticket_check($refused,'Historical reset excludes '.$f['source']);
    }

    mp_test_execute_sql($p,"CREATE TABLE agents(id INT PRIMARY KEY,tenant_id INT,client_id INT,hostname VARCHAR(64),display_name VARCHAR(64));
        CREATE TABLE alerts(id INT PRIMARY KEY,agent_id INT,rule_key VARCHAR(64),metric_key VARCHAR(64),instance VARCHAR(64),
            severity VARCHAR(16),message VARCHAR(255),opened_at DATETIME,resolved_at DATETIME);
        INSERT INTO agents VALUES(101,1,11,'computer','');");
    $ordinary = $p->prepare("INSERT INTO alerts VALUES(?,101,'cpu','cpu','','warning','CPU high',UTC_TIMESTAMP(),NULL)");
    foreach ($families as $f) {
        $id = $edge($f['rule'],true);
        network_ticket_check($dispatch($f,$id,'open',$on) === 'sent','Network opening queued before collision test');
    }
    $ordinary->execute([$id]);
    svc_notify_alert_event($p,$id,'opened');
    $p->prepare("INSERT INTO alert_ignores VALUES(1,'once',1,101,11,?,'cpu',NULL)")->execute([$id]);
    $posted = [];
    network_ticket_check(svc_dispatch_due($p,20,$sender)['sent'] === 2
        && $posted === [['netalert:'.$id,'opened'],['netrule:'.$id,'opened']]
        && $p->query("SELECT last_error FROM svc_outbox WHERE source='alert' AND alert_id=$id")->fetchColumn() === 'Ignored by operator',
        'Ignored endpoint id cannot suppress either matching network id');
    foreach ($families as $f) {
        $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$off) === 'skipped','An opted-out recovery cannot emit despite a sent opening');
    }
    foreach ($families as $f) {
        $id = $edge($f['rule'],true);
        network_ticket_check($dispatch($f,$id,'open',$off) === 'skipped','A valid window without the device opt-in skips opening');
        $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$on) === 'skipped' && $outboxCount($f['source'],$id) === 0,
            'A skipped ticket opening cannot authorize recovery');
    }
    $ordinary->execute([$id]);
    svc_notify_alert_event($p,$id,'opened');
    $posted = [];
    network_ticket_check(svc_dispatch_due($p,20,$sender)['sent'] === 1 && $posted === [['alert:'.$id,'opened']],
        'Network exclusion leaves an ordinary opening with the same id deliverable');

    foreach ($families as $f) {
        $id = $edge($f['rule'],true);
        $paused = snmp_network_notification_quiesce($p,$on,$f['switch']);
        network_ticket_check($paused['deliveries_skipped'] >= 1 && $dispatch($f,$id,'open',$on) === null,
            'Quiesce terminalizes a pending ticket with its other notifications');
        $newWindow = $optIn($start->modify("+$run minutes"));
        snmp_network_notification_quiesce($p,$on,$f['switch']); // The resume boundary also drains before publishing.
        $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$newWindow) === 'skipped' && $outboxCount($f['source'],$id) === 0,
            'Resume cannot ticket a paused incident');

        $networkTestSettings['svc']['enabled'] = false;
        $id = $edge($f['rule'],true);
        $edge($f['rule'],false);
        network_ticket_check((int)$p->query("SELECT COUNT(*) FROM {$f['table']} WHERE {$f['fk']}=$id AND channel='svc'")->fetchColumn() === 0,
            'Disabled service creates no ticket delivery for either edge');
        $networkTestSettings['svc']['enabled'] = true;
        $policy = $f['rule'] ? 'network_rule_policies' : 'network_alert_policies';
        $p->exec("UPDATE $policy SET notifications_enabled=0 WHERE id=1");
        $id = $edge($f['rule'],true);
        $edge($f['rule'],false);
        network_ticket_check((int)$p->query("SELECT COUNT(*) FROM {$f['table']} WHERE {$f['fk']}=$id")->fetchColumn() === 0,
            'An incident with notifications off creates no delivery');
        $p->exec("UPDATE $policy SET notifications_enabled=1 WHERE id=1");

        $id = $edge($f['rule'],true);
        $mute = $p->prepare("INSERT INTO alert_workflows VALUES(1,?,?,'2999-01-01 00:00:00')");
        $mute->execute([$f['rule']?'network_rule':'network',$id]);
        network_ticket_check($dispatch($f,$id,'open',$on) === 'skipped','A technician mute skips the ticket opening');
        $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$on) === 'skipped' && $outboxCount($f['source'],$id) === 0,
            'A muted incident cannot produce a ticket recovery');

        $id = $edge($f['rule'],true);
        $networkTestSettings['svc']['enabled'] = false;
        network_ticket_check($dispatch($f,$id,'open',$on) === 'skipped','Service disabled after enqueue skips the opening');
        $networkTestSettings['svc']['enabled'] = true;
        $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$on) === 'skipped' && $outboxCount($f['source'],$id) === 0,
            'Re-enabling service cannot release a ticket with no opening');

        $id = $edge($f['rule'],true);
        $swept = $f['rule'] ? mp_network_rule_dispatch_disabled_sweep($p,1) : mp_network_alert_dispatch_disabled_sweep($p,1);
        network_ticket_check($swept >= 1 && $dispatch($f,$id,'open',$on) === null,'Global disable skips the pending ticket');
        $edge($f['rule'],false);
        network_ticket_check($dispatch($f,$id,'resolve',$on) === 'skipped' && $outboxCount($f['source'],$id) === 0,
            'A swept opening cannot release a ticket recovery');
    }
    // Recovery before dispatch has different existing semantics in the two families.
    $networkTestSettings['alerts'] = ['email_to'=>[],'webhooks'=>[]];
    foreach ($families as $f) {
        $id = $edge($f['rule'],true);
        $edge($f['rule'],false);
        if ($f['rule']) {
            network_ticket_check($dispatch($f,$id,'open',$on) === null && $dispatch($f,$id,'resolve',$on) === 'skipped'
                && $outboxCount($f['source'],$id) === 0,'Interface recovery supersedes an unsent opening');
        } else {
            network_ticket_check($dispatch($f,$id,'resolve',$on) === 'held' && $dispatch($f,$id,'open',$on) === 'sent',
                'Availability holds recovery behind the still-pending opening');
            $p->exec("UPDATE network_alert_deliveries SET next_try_at=NULL WHERE network_alert_id=$id AND event='resolve'");
            network_ticket_check($dispatch($f,$id,'resolve',$on) === 'sent' && $outboxCount($f['source'],$id) === 2,
                'Availability can deliver both events with the ticket as its only recipient');
        }
    }
} finally {
    $admin->exec("DROP DATABASE `$schema`");
}
