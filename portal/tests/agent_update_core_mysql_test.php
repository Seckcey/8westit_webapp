<?php
/** Real HTTP, real resolver, CLI report and drift cron against the existing private two-tenant fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP', true);
require __DIR__ . '/customer_portal_mysql_test.php';
require __DIR__ . '/agent_update_core_fixture.php';
require_once $root . '/lib/update_policy.php';
require_once $root . '/lib/jobs.php';

$p->exec("ALTER TABLE agents ADD last_user VARCHAR(128), ADD public_ip VARCHAR(45), ADD local_ip VARCHAR(45),
    ADD rustdesk_id VARCHAR(32), ADD rustdesk_pass VARCHAR(128), ADD rustdesk_version VARCHAR(32), ADD isolated TINYINT DEFAULT 0");
foreach (mp_test_sql_statements(file_get_contents(mp_test_migration('2026-10-07_agent_update_policy.sql'))) as $sql) {
    if (preg_match('/\bALTER TABLE agents\b/i', $sql)) $p->exec($sql);
}
$p->exec('CREATE TABLE jobs(id INT AUTO_INCREMENT PRIMARY KEY, agent_id INT, created_by INT, job_type VARCHAR(32),
    payload TEXT, status VARCHAR(20), queued_at DATETIME, picked_at DATETIME) ENGINE=InnoDB');
$p->exec('CREATE TABLE users(id INT PRIMARY KEY, tenant_id INT, role VARCHAR(20), is_active TINYINT) ENGINE=InnoDB');
$p->exec("INSERT INTO users VALUES (71,1,'admin',1)");
$insert = $p->prepare('INSERT INTO agents (id,tenant_id,client_id,agent_uid,auth_token_hash,hostname,os_name,agent_version,is_archived)
    VALUES (?,?,?,?,?,?,?,?,?)');
$tokens = [];
foreach ([[1,1,10,'Windows 11',0], [2,2,20,'Windows 11',0], [3,2,20,'Windows 11',0],
          [4,1,10,'Windows 11',1], [5,1,10,'macOS',0]] as [$id,$tenant,$client,$os,$archived]) {
    $tokens[$id] = bin2hex(random_bytes(32));
    $insert->execute([$id,$tenant,$client,$uuid(100 + $id),hash('sha256', $tokens[$id]),"Computer-$id",$os,'1.27.0',$archived]);
}
$catalog = core_test_catalog($root);
$corePin = core_test_pin($root, $catalog);
$v1Pin = core_test_publish_v1($root);
$config['base_url'] = 'https://fixture.invalid';
$config['installer_delivery'] = core_test_policy() + ['mode' => 'immutable','package_catalog_sha256' => $v1Pin,'core_catalog_sha256' => $corePin];
$config['agent_update'] = ['enabled' => true, 'target_version' => '1.28.1', 'core_target_version' => '1.30.0'];
$save = static function () use (&$config, &$CONFIG, $root): void {
    $CONFIG = $config;
    core_test_put($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
};
$save();
mkdir($root . '/cron', 0700);
foreach (['agent_update_report','installer_drift_check'] as $script) copy(__DIR__ . '/../cron/' . $script . '.php', "$root/cron/$script.php");
foreach (['agent_update','heartbeat'] as $script) copy(__DIR__ . '/../public/api/' . $script . '.php', "$root/public/api/$script.php");
core_test_put($root . '/public/report.php', '<?php require dirname(__DIR__) . "/cron/agent_update_report.php";');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false); fclose($listener);
$server = proc_open([PHP_BINARY,'-d','opcache.enable_cli=0','-S',$address,'-t',$root . '/public'],
    [0=>['pipe','r'],1=>['file',$root . '/http.log','a'],2=>['file',$root . '/http.log','a']], $pipes);
if (!is_resource($server)) throw new RuntimeException('Could not start fixture server');
fclose($pipes[0]);

function core_http(string $address, string $url, string $token, ?array $payload = null): array
{
    $options = ['method' => $payload === null ? 'GET' : 'POST', 'header' => ['Authorization: Bearer ' . $token,'Content-Type: application/json'],
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 12];
    if ($payload !== null) $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
    $body = file_get_contents('http://' . $address . $url, false, stream_context_create(['http' => $options]));
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
    if ($body === false || !preg_match('~^HTTP/\S+ (\d+)~', $headers[0] ?? '', $m)) throw new RuntimeException('Missing HTTP response');
    return [(int)$m[1], $body];
}
function core_cron(string $root, string $script, array $args = []): array
{
    $process = proc_open(array_merge([PHP_BINARY, $root . '/cron/' . $script . '.php'], $args),
        [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$root . '/cron.log','a']], $pipes);
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    return [proc_close($process), $out];
}
try {
    for ($i = 0; $i < 150; $i++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($socket) { fclose($socket); break; }
        usleep(20000);
    }
    $module = ['name' => 'execution', 'version' => '3.2.1', 'state' => 'ready', 'error' => '', 'pct' => 100];
    $modern = ['agent_version' => '1.28.0', 'capabilities' => ['modules_v1','powershell_jobs'], 'modules' => [$module]];
    $beat = static function (int $id, array $body) use ($address,$tokens): ?array {
        [$status,$response] = core_http($address, '/api/heartbeat.php', $tokens[$id], $body);
        $data = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
        cp_check($status === 200 && ($data['ok'] ?? null) === true, "heartbeat $id HTTP $status");
        return $data['update'] ?? null;
    };
    cp_check($beat(1, $modern) === null, 'missing modules column withholds core and v1 while heartbeat succeeds');
    mp_test_execute_sql_file($p, mp_test_migration('2026-12-01_agent_modules.sql'));
    $directive = $beat(1, $modern);
    cp_check(($directive['package']['catalog_sha256'] ?? null) === $corePin && $directive['variant'] === 'core', 'B2 first capable heartbeat uses fresh row');
    $url = substr($directive['url'], strlen($config['base_url']));
    $get = static fn(string $url, string $token) => core_http($address, $url, $token);
    $audits = static fn() => $p->query("SELECT tenant_id,agent_id,detail FROM audit_log WHERE action='agent_update' ORDER BY id")->fetchAll();
    cp_check($get($url,$tokens[1]) === [200,"core\0MSI\xff"], 'B7 byte-exact binary download');
    $rows = $audits();
    cp_check(count($rows) === 1 && (int)$rows[0]['tenant_id'] === 1 && (int)$rows[0]['agent_id'] === 1
        && $rows[0]['detail'] === 'variant=core version=1.30.0', 'one accurately attributed serviced download');
    [$status,$generic] = $get($url,bin2hex(random_bytes(32)));
    cp_check($status === 404 && json_decode($generic, true) === ['ok'=>false,'error'=>'Update unavailable'], 'unknown bearer generic JSON 404');
    $deny = static function (string $path, string $token, string $label) use ($get, $generic): void {
        [$status,$body] = $get($path,$token);
        cp_check($status === 404 && $body === $generic, "$label: expected generic 404; observed $status and " . strlen($body) . ' bytes');
    };
    $parts = ['catalog='.$corePin, 'layout=core','variant=core','module=core'];
    $prefix = '/api/agent_update.php?';
    foreach ($parts as $i => $part) {
        $missing = $parts; unset($missing[$i]);
        $deny($prefix . implode('&',$missing),$tokens[1],'missing ' . strtok($part,'='));
        $wrong = $parts; $wrong[$i] = strtok($part,'=') . '=wrong';
        $deny($prefix . implode('&',$wrong),$tokens[1],'wrong ' . $part);
        $deny($url . '&' . $part,$tokens[1],'duplicate query field');
    }
    foreach ([$url.'&extra=1', str_replace('module=core','module[]=core',$url), $prefix.'variant=lite', $prefix.'variant=full',
        $url.'&layout=wrong&variant=wrong', $prefix.'catalog='.$corePin.'&module=core&variant=wrong'] as $path) {
        $deny($path,$tokens[1],'stale v1 or invalid core selector');
    }
    $older = $beat(2,['agent_version'=>'1.27.9','capabilities'=>['modules_v1'],'modules'=>[$module]]);
    cp_check(($older['package']['schema'] ?? null) === 'milepost.windows-packages.v1' && $older['target_version'] === '1.28.1', 'B4 older device gets v1');
    $oldUrl = substr($older['url'], strlen($config['base_url']));
    $deny($oldUrl,$tokens[1],'core computer requesting the actual v1 catalog URL');
    cp_check($get($oldUrl,$tokens[2]) === [200,'v1-modular-lite'], 'old computer can still download the exact v1 media');
    $config['installer_delivery']['core_catalog_sha256'] = $v1Pin; $save();
    cp_check($get($oldUrl,$tokens[2]) === [200,'v1-modular-lite'], 'accidentally pointing the core pin at v1 preserves the v1 download');
    $config['installer_delivery']['core_catalog_sha256'] = $corePin; $save();
    $deny($url,$tokens[2],'another tenant device on v1');
    $deny($url,$tokens[4],'archived token');
    $change = static function (string $action, int $revision) use ($p): void {
        tenant_scope(1, static fn() => agent_update_change($p,1,71,(string)$revision,$action));
    };
    $change('hold',0);
    cp_check($beat(1,$modern) === null, 'B8 held heartbeat'); $deny($url,$tokens[1],'held');
    $change('resume',1);
    $config['agent_update']['enabled'] = false; $save();
    cp_check($beat(1,$modern) === null, 'disabled heartbeat'); $deny($url,$tokens[1],'kill switch');
    $config['agent_update']['enabled'] = true; $config['agent_update']['fleet_wide'] = false; $save();
    cp_check($beat(1,$modern) === null, 'canary unselected heartbeat'); $deny($url,$tokens[1],'not selected');
    $change('target',2);
    $selection = static fn() => $p->query('SELECT target_version FROM agents WHERE tenant_id=1 AND id=1')->fetchColumn();
    cp_check($selection() === '1.30.0' && $beat(1,$modern) === $directive, 'target action stores the applicable core release');
    $jobId = tenant_scope(1, static fn() => mp_job_insert($p, 1, 71, 'message', 'Synthetic fixture', ['status' => 'running']));
    $setJobStatus = $p->prepare('UPDATE jobs SET status=? WHERE id=? AND agent_id=1');
    cp_check($beat(1,$modern) === null, 'running work defers heartbeat'); $deny($url,$tokens[1],'running work');
    $config['installer_delivery']['core_catalog_sha256'] = str_repeat('0',64); $save();
    $setJobStatus->execute(['done', $jobId]);
    $deny($url,$tokens[1],'publication pin changed since heartbeat');
    cp_check($audits() === $rows, 'refused downloads add no served-download audit');
    $config['installer_delivery']['core_catalog_sha256'] = $corePin; $save();
    $setJobStatus->execute(['running', $jobId]);
    $badModules = [array_replace($module,['state'=>'blocked','error'=>'store_acl']),
        array_replace($module,['name'=>'computer_use','state'=>'failed','error'=>'hash_mismatch'])];
    $beat(3,array_replace($modern,['modules'=>$badModules]));
    $report = static function () use ($root): array {
        [$exit,$json] = core_cron($root,'agent_update_report',['--json']);
        cp_check($exit === 0, 'report CLI exit ' . $exit);
        return json_decode($json,true,32,JSON_THROW_ON_ERROR);
    };
    $priorAudit = $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $result = $report();
    cp_check($result['settings']['core_pin_prefix'] === substr($corePin,0,12) && $result['settings']['v1_pin_prefix'] === substr($v1Pin,0,12)
        && $result['settings']['mode'] === 'canary', 'both truncated pins, effective mode');
    cp_check(array_column($result['offers'],'agent_id') === [1,2,3] && array_column($result['offers'],'tenant_id') === [1,2,2]
        && $result['offers'][0]['target'] === '1.30.0' && $result['offers'][0]['reason'] === 'offer'
        && str_contains($result['note'],'Running jobs are not checked'), 'report spans tenants, filters Windows/archive, ignores running job');
    cp_check($result['totals']['track'] === ['v1'=>1,'core'=>2] && $result['totals']['target']['none'] === 2
        && $result['totals']['reason']['not_selected'] === 1, 'report groups offers and reasons');
    cp_check(array_column($result['modules']['computers'],'state') === ['blocked','failed']
        && array_column($result['modules']['computers'],'computer') === ['Computer-3','Computer-3']
        && $result['modules']['totals']['execution']['blocked'] === 1 && $result['modules']['totals']['computer_use']['failed'] === 1,
        'B10 blocked and failed module detail and totals');
    [$exit,$plain] = core_cron($root,'agent_update_report');
    cp_check($exit === 0 && substr_count($plain,'Computer-3') === 2 && !str_contains($plain,'Computer-1')
        && !str_contains($plain,$corePin) && !str_contains($plain,$v1Pin) && !str_contains($plain,$tokens[1])
        && !str_contains(json_encode($result['offers']),'Computer-'), 'plain and JSON disclose names only in module exceptions');
    cp_check($get('/report.php',$tokens[1]) === [404,''], 'HTTP refused before bootstrap');
    $p->exec("UPDATE agents SET agent_version='1.30.0' WHERE tenant_id=1 AND id=1");
    $report();
    cp_check($selection() === '1.30.0' && $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $priorAudit, 'report takes no selection and writes no audit');
    cp_check($beat(1,['agent_version'=>'1.30.0'] + $modern) === null && $selection() === '', 'heartbeat consumes reached core target');

    $config['agent_update']['fleet_wide'] = true; $save();
    $result = $report();
    cp_check($result['offers'][2]['reason'] === 'modules_blocked', 'operator sees blocked on automatic core track');
    $drift = static function (?string $kind) use ($root): string {
        [$exit,$out] = core_cron($root,'installer_drift_check');
        cp_check($exit === ($kind === null ? 0 : 1) && ($kind === null || str_contains($out,'['.$kind.']')), 'drift ' . ($kind ?? 'healthy') . ', observed ' . $out);
        return $out;
    };
    $drift(null);
    $config['agent_update']['core_target_version'] = '1.31.0'; $save(); $drift('core_target');
    $config['agent_update']['core_target_version'] = '1.30.0';
    $config['installer_delivery']['core_catalog_sha256'] = str_repeat('0',64); $save(); $drift('core_catalog');
    $config['installer_delivery']['core_catalog_sha256'] = $corePin; $save();
    $msi = "$root/installers/packages/{$catalog['source_commit']}/core/agent-template-core.msi";
    $original = file_get_contents($msi); unlink($msi); $drift('core_media');
    core_test_put($msi,str_repeat('x',strlen($original))); $drift('core_media'); core_test_put($msi,$original);
    $path = "$root/installers/modules/computer_use/{$catalog['modules'][1]['sha256']}/cua-driver.exe";
    $original = file_get_contents($path); unlink($path); $drift('core_module');
    core_test_put($path,$original.'x'); $drift('core_module');
    core_test_put($path,str_repeat('x',strlen($original))); $drift('core_module'); core_test_put($path,$original);
    // Even a byte-identical target behind a symlink cannot become a package publication.
    $setJobStatus->execute(['done', $jobId]);
    cp_check($beat(1,$modern) === $directive, 'restored publication is eligible before link tests');
    foreach ([$msi, dirname($msi), dirname(dirname($msi)), $root.'/installers/packages', $path, dirname($path),
        $root.'/installers/modules', $root.'/installers/windows-package-catalog-v2.json', $root.'/installers'] as $entry) {
        $saved = $entry . '-fixture-original';
        if (!rename($entry,$saved)) throw new RuntimeException('Could not stage symlink fixture');
        try {
            if (!symlink($saved,$entry)) throw new RuntimeException('Could not create symlink for ' . basename($entry));
            cp_check($beat(1,$modern) === null, 'linked publication refused: ' . basename($entry));
            $deny($url,$tokens[1],'linked publication');
        } finally { if (is_link($entry)) unlink($entry); rename($saved,$entry); }
        cp_check($beat(1,$modern) === $directive, 'restoring the regular entry restores the offer');
    }
    unset($config['installer_delivery']['core_catalog_sha256'], $config['agent_update']['core_target_version']); $save();
    unlink($msi); unlink($path);
    cp_check(!str_contains($drift(null),'core_'), 'B9 absent core pin ignores missing core publication');
    unset($config['installer_delivery']['package_catalog_sha256']);
    core_test_put($root . '/installers/agent-template-lite.msi','known template');
    $config['agent_update']['expected_sha256']['lite'] = str_repeat('a',64); $save();
    $count = $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    cp_check($report()['offers'][1]['target'] === null && $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $count,
        'legacy missing/mismatched template pin cannot cause a report audit');
    $config['agent_update']['expected_sha256']['lite'] = hash('sha256','known template'); $save();
    cp_check($report()['offers'][1]['target'] === $beat(2,['agent_version'=>'1.27.9'])['target_version'], 'read-only template projection agrees with heartbeat');
} finally { proc_terminate($server); proc_close($server); }
echo "PASS core offer, download, report and drift ($checks checks)\n";
