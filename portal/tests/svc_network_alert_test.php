<?php
/** Hermetic wire, namespace and signed-outbox retry tests. */
declare(strict_types=1);
require __DIR__.'/svc_network_alert_fixture.php';
require_once dirname(__DIR__).'/lib/westy_routes.php';
$vectors = json_decode(file_get_contents(__DIR__.'/fixtures/svc_network_alert_vectors.json'), true, flags: JSON_THROW_ON_ERROR)['vectors'];
foreach ($vectors as $v) {
    $payload = svc_build_network_payload($v['source'], $v['row'], $v['event']);
    network_ticket_check($payload === $v['payload'], $v['name']);
    network_ticket_check(westy_route_mode($payload['alert']['rule_key']) === null
        && westy_route_mode($payload['external_key']) === null, 'No Westy route for '.$v['name']);
}
$row = $vectors[1]['row'];
foreach (['link_down','utilization','error_rate','discard_rate'] as $kind) {
    $planted = array_replace($row, ['rule_kind'=>$kind, 'direction'=>'any',
        'sys_name'=>"\x01".str_repeat('界', 129)."\n", 'suite_customer_id'=>'INVALID', 'ip_address'=>'reported text',
        'if_name'=>'reported text', 'if_descr'=>'reported text', 'if_alias'=>'reported text',
        'message'=>'reported text', 'display_name'=>'reported text', 'triage'=>[['code'=>'never_checked_in']]]);
    $p = svc_build_network_payload('network_rule_alert', $planted, 'opened');
    network_ticket_check($p['endpoint'] === ['hostname'=>str_repeat('界',128),'display_name'=>'']
        && $p['client']['customer_id'] === null && $p['alert']['rule_key'] === 'snmp_rule:'.$kind
        && $p['alert']['instance'] === '7' && !isset($p['alert']['triage'])
        && !str_contains(json_encode($p), 'reported text'), 'Only bounded device name and typed rule facts for '.$kind);
}
// The polled address rides beside the name, and stands in for a blank one. Anything that does not
// parse as an IP address is dropped, so this field cannot carry text either.
foreach ([
    ['core-sw', '192.0.2.7', 'core-sw', '192.0.2.7'],
    ['core-sw', '2001:db8::7', 'core-sw', '2001:db8::7'],
    [" \x7f\u{200B} ", '192.0.2.7', '192.0.2.7', ''],
    ['', '2001:db8::7', '2001:db8::7', ''],
    ['core-sw', null, 'core-sw', ''],
    ['core-sw', '', 'core-sw', ''],
    ['core-sw', '192.0.2.999', 'core-sw', ''],
    ['core-sw', '192.0.2.7 <b>', 'core-sw', ''],
    ['core-sw', "192.0.2.7\n", 'core-sw', ''],
    ['core-sw', ['192.0.2.7'], 'core-sw', ''],
    ['', 'not an address', '', ''],
] as $i => [$name, $address, $hostname, $displayName]) {
    $p = svc_build_network_payload('network_rule_alert', array_replace($row, ['sys_name'=>$name, 'ip_address'=>$address]), 'opened');
    network_ticket_check($p['endpoint'] === ['hostname'=>$hostname, 'display_name'=>$displayName], 'Device name and address case '.$i);
}
foreach ([['if_index'=>0],['if_index'=>2147483648],['if_index'=>'7-port'],['rule_kind'=>'custom'],
    ['direction'=>'custom'],['severity'=>'custom'],['opened_value'=>'raw'],['threshold_snapshot'=>'raw'],
    ['opened_at'=>'2026-02-31 00:00:00'],['opened_at'=>"2026-11-18\0 10:00:00"],['id'=>0]] as $bad) {
    network_ticket_check(svc_build_network_payload('network_rule_alert',array_replace($row,$bad),'opened') === null,
        'Reject invalid '.array_key_first($bad));
}
network_ticket_check(svc_build_network_payload('alert',$row,'opened') === null
    && svc_build_network_payload('network_rule_alert',$row,'update') === null
    && svc_build_network_payload('network_rule_alert',$row,'resolved') === null, 'Valid source, event and event time required');
$availability = $vectors[0]['row'];
foreach ([['last_consecutive_failures'=>2],['last_consecutive_failures'=>65536],['last_failure_code'=>null]] as $bad) {
    network_ticket_check(svc_build_network_payload('network_alert',array_replace($availability,$bad),'opened') === null,
        'Availability requires a saved failure count and reason');
}

// No endpoint alerts table exists. The real ignore helper would try to read it if called.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,status TEXT);
    INSERT INTO tenants VALUES(1,'active');
    CREATE TABLE alert_ignores(id INTEGER);
    CREATE TABLE svc_outbox(id INTEGER PRIMARY KEY,tenant_id INTEGER,source TEXT,alert_id INTEGER,event TEXT,
        payload_json TEXT,attempts INTEGER DEFAULT 0,max_attempts INTEGER DEFAULT 3,last_error TEXT DEFAULT '',
        next_attempt_at TEXT DEFAULT '2000-01-01 00:00:00',delivered_at TEXT)");
$add = $pdo->prepare('INSERT INTO svc_outbox(tenant_id,source,alert_id,event,payload_json) VALUES(1,?,501,?,?)');
foreach ($vectors as $v) $add->execute([$v['source'],$v['event'],json_encode($v['payload'])]);
$posted = [];
$sender = static function (string $raw, ?string &$error) use (&$posted): bool {
    $p = json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
    $entry = [$p['external_key'],$p['event']];
    $fail = $entry === ['netrule:501','opened'] && !in_array($entry,$posted,true);
    $posted[] = $entry;
    if ($fail) $error = 'Temporary test failure';
    return !$fail;
};
$r = svc_dispatch_due($pdo,10,$sender);
network_ticket_check($r === ['due'=>2,'sent'=>1,'failed'=>1,'dead'=>0]
    && $posted === [['netalert:501','opened'],['netrule:501','opened']], 'A different source opening cannot release a recovery');
$pdo->exec("UPDATE svc_outbox SET next_attempt_at='2000-01-01 00:00:00'");
$r = svc_dispatch_due($pdo,10,$sender);
network_ticket_check($r['sent'] === 2 && array_slice($posted,-2) === [['netrule:501','opened'],['netrule:501','resolved']],
    'Retry delivers the opening before its recovery');
$pdo->exec("UPDATE svc_outbox SET delivered_at=NULL,attempts=max_attempts WHERE id=2;
    UPDATE svc_outbox SET delivered_at=NULL WHERE id=3");
network_ticket_check(svc_dispatch_due($pdo,10,$sender)['dead'] === 1 && count($posted) === 4,
    'A permanently undelivered opening cannot post a recovery');

// The ticket writer itself, with the statements the dispatcher runs after its locked read. The
// locked read, admission and mute checks need InnoDB and are proven in the MySQL suite.
define('MP_ALERTS_DISPATCH_SEAM_ONLY', true);
require_once dirname(__DIR__).'/cron/alerts_dispatch.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,status TEXT);
    INSERT INTO tenants VALUES(1,'active');
    CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT,suite_customer_id TEXT);
    INSERT INTO clients VALUES(11,1,'Example Harbor','3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b');
    CREATE TABLE network_devices(id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,sys_name TEXT);
    INSERT INTO network_devices VALUES(10,1,11,'switch-01'),(20,1,11,'');
    CREATE TABLE network_device_addresses(id INTEGER PRIMARY KEY,tenant_id INTEGER,device_id INTEGER,ip_address TEXT,is_primary INTEGER);
    INSERT INTO network_device_addresses VALUES(1,2,10,'198.51.100.9',1),(2,1,10,'192.0.2.11',0),(3,1,10,'192.0.2.10',1),
        (4,1,20,'192.0.2.20',0);
    CREATE TABLE network_alerts(id INTEGER PRIMARY KEY,tenant_id INTEGER,device_id INTEGER,severity TEXT,opened_at TEXT,
        resolved_at TEXT,last_failure_code TEXT,last_consecutive_failures INTEGER);
    INSERT INTO network_alerts VALUES(501,1,10,'critical','2026-11-18 09:00:00',NULL,'timeout',3),
        (502,1,10,'critical','2026-11-18 09:01:00',NULL,'timeout',2),
        (503,1,20,'critical','2026-11-18 09:02:00',NULL,'timeout',3),
        (504,1,99,'critical','2026-11-18 09:03:00',NULL,'timeout',3);
    CREATE TABLE network_rule_alerts(id INTEGER PRIMARY KEY,tenant_id INTEGER,device_id INTEGER,severity TEXT,opened_at TEXT,
        resolved_at TEXT,rule_kind TEXT,direction TEXT,if_index INTEGER,opened_value TEXT,threshold_snapshot TEXT);
    INSERT INTO network_rule_alerts VALUES(501,1,10,'warning','2026-11-18 10:00:00','2026-11-18 10:20:00','utilization','out',7,'91.200000','85.000000');
    CREATE TABLE network_alert_deliveries(id INTEGER PRIMARY KEY,tenant_id INTEGER,network_alert_id INTEGER,event TEXT,
        channel TEXT DEFAULT 'svc',status TEXT DEFAULT 'pending',attempts INTEGER DEFAULT 0,last_error TEXT DEFAULT '',sent_at TEXT);
    INSERT INTO network_alert_deliveries(id,tenant_id,network_alert_id,event) VALUES(1,1,501,'open'),(2,1,502,'open'),
        (3,1,503,'open'),(4,1,504,'open'),(5,1,501,'resolve'),(6,1,501,'open'),(7,1,501,'open'),(8,1,501,'update');
    CREATE TABLE network_rule_deliveries(id INTEGER PRIMARY KEY,tenant_id INTEGER,network_rule_alert_id INTEGER,event TEXT,
        channel TEXT DEFAULT 'svc',status TEXT DEFAULT 'pending',attempts INTEGER DEFAULT 0,last_error TEXT DEFAULT '',sent_at TEXT);
    INSERT INTO network_rule_deliveries(id,tenant_id,network_rule_alert_id,event) VALUES(1,1,501,'open'),(2,1,501,'resolve');
    CREATE TABLE svc_outbox(id INTEGER PRIMARY KEY,tenant_id INTEGER,source TEXT,alert_id INTEGER,event TEXT,
        payload_json TEXT,attempts INTEGER DEFAULT 0,max_attempts INTEGER,last_error TEXT,next_attempt_at TEXT,delivered_at TEXT)");
$ticket = static fn(int $deliveryId, int $incidentId, string $event, bool $rules = false): string =>
    mp_active_tenant_write($db, 1, static fn(PDO $tx): string =>
        mp_network_dispatch_ticket($tx, 1, $deliveryId, $incidentId, $event, $rules));
$delivery = static function (int $id, bool $rules = false) use ($db): array {
    $table = $rules ? 'network_rule_deliveries' : 'network_alert_deliveries';
    $row = $db->query("SELECT status,attempts,last_error,sent_at FROM $table WHERE id=$id")->fetch();
    return [$row['status'], (int)$row['attempts'], $row['last_error'], $row['sent_at'] !== null];
};
$frozen = static function (string $source, int $incidentId) use ($db): array {
    $q = $db->prepare('SELECT event,payload_json,max_attempts,attempts,delivered_at FROM svc_outbox WHERE tenant_id=1 AND source=? AND alert_id=? ORDER BY id');
    $q->execute([$source, $incidentId]);
    return $q->fetchAll();
};

network_ticket_check($ticket(1, 501, 'open') === 'sent' && $delivery(1) === ['sent', 1, '', true],
    'An admitted ticket delivery is settled as sent');
$rows = $frozen('network_alert', 501);
$wire = json_decode($rows[0]['payload_json'] ?? 'null', true);
network_ticket_check(count($rows) === 1 && $rows[0]['event'] === 'opened' && (int)$rows[0]['max_attempts'] === SVC_MAX_ATTEMPTS_DEFAULT
    && (int)$rows[0]['attempts'] === 0 && $rows[0]['delivered_at'] === null && $wire['external_key'] === 'netalert:501'
    && $wire['endpoint'] === ['hostname'=>'switch-01', 'display_name'=>'192.0.2.10']
    && $wire['client'] === ['name'=>'Example Harbor', 'customer_id'=>'3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b'],
    'One frozen opening names the device, its own primary address and its client');

network_ticket_check($ticket(2, 502, 'open') === 'failed' && $delivery(2) === ['failed', 1, 'Ticket data was not valid', false]
    && $frozen('network_alert', 502) === [], 'A ticket that cannot be built is settled as failed and writes nothing');
network_ticket_check($ticket(3, 503, 'open') === 'sent'
    && json_decode($frozen('network_alert', 503)[0]['payload_json'], true)['endpoint'] === ['hostname'=>'192.0.2.20', 'display_name'=>''],
    'The next delivery still runs, and a device with no name is identified by its address');
network_ticket_check($ticket(4, 504, 'open') === 'failed' && $frozen('network_alert', 504) === [],
    'An incident whose device is gone cannot become a ticket');
network_ticket_check($ticket(5, 501, 'resolve') === 'failed' && $ticket(8, 501, 'update') === 'failed'
    && count($frozen('network_alert', 501)) === 1, 'A recovery with no recovery time, or an unknown event, writes nothing');

network_ticket_check($ticket(1, 501, 'open', true) === 'sent' && $ticket(2, 501, 'resolve', true) === 'sent'
    && array_column($frozen('network_rule_alert', 501), 'event') === ['opened', 'resolved']
    && json_decode($frozen('network_rule_alert', 501)[1]['payload_json'], true)['external_key'] === 'netrule:501'
    && $delivery(2, true) === ['sent', 1, '', true] && count($frozen('network_alert', 501)) === 1,
    'An interface incident with the same number is written under its own source');

$networkTestSettings['svc']['enabled'] = false;
network_ticket_check($ticket(6, 501, 'open') === 'skipped' && $delivery(6) === ['skipped', 0, 'Ticket delivery is disabled', false],
    'Ticket delivery turned off after the row was queued skips it without an attempt');
$networkTestSettings['svc']['enabled'] = true;
$db->exec('ALTER TABLE svc_outbox RENAME COLUMN source TO source_before_migration');
network_ticket_check($ticket(7, 501, 'open') === 'skipped', 'A database without the source column skips the ticket');
$db->exec('ALTER TABLE svc_outbox RENAME COLUMN source_before_migration TO source');
network_ticket_check(count($frozen('network_alert', 501)) === 1, 'Neither skip wrote an event');

$refused = [];
try { $ticket(1, 501, 'open'); } catch (RuntimeException $e) { $refused[] = $e->getMessage(); }
try { mp_network_dispatch_ticket($db, 1, 1, 501, 'open', false); } catch (TenantLifecycleInvalid $e) { $refused[] = 'no transaction'; }
$db->beginTransaction();
try { mp_network_dispatch_ticket($db, 2, 1, 501, 'open', false); } catch (TenantLifecycleInvalid $e) { $refused[] = 'other tenant'; }
$db->rollBack();
network_ticket_check($refused === ['Network ticket delivery lost its pending row', 'no transaction', 'other tenant']
    && !$db->inTransaction() && count($frozen('network_alert', 501)) === 1 && $delivery(1) === ['sent', 1, '', true],
    'A settled row, a missing transaction and another tenant are refused, and the refused insert is rolled back');
