<?php
/** Real HTTP, real resolver, CLI report and drift cron against the existing private two-tenant fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP', true);
require __DIR__ . '/customer_portal_mysql_test.php';
require __DIR__ . '/agent_update_core_fixture.php';
require_once $root . '/lib/update_policy.php';
require_once $root . '/lib/windows_package.php';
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
          [4,1,10,'Windows 11',0], [5,1,10,'macOS',0]] as [$id,$tenant,$client,$os,$archived]) {
    $tokens[$id] = bin2hex(random_bytes(32));
    $insert->execute([$id,$tenant,$client,$uuid(100 + $id),hash('sha256', $tokens[$id]),"Computer-$id",$os,'1.27.0',$archived]);
}
$catalog = core_test_catalog($root);
$corePin = core_test_pin($root, $catalog);
$v1Pin = core_test_publish_v1($root);
$config['base_url'] = 'https://fixture.invalid';
$config['installer_delivery'] = core_test_policy() + ['mode' => 'immutable','package_catalog_sha256' => $v1Pin,'core_catalog_sha256' => $corePin];
$config['agent_update'] = ['enabled' => true, 'variant' => 'lite', 'target_version' => '1.28.1', 'core_target_version' => '1.30.0'];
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

function core_short_pins(string $text): string
{
    return preg_replace('/([a-f0-9]{12})[a-f0-9]{52}/i', '$1...', $text);
}

function core_http_observed(string $path, ?int $status, int $length): string
{
    return sprintf('path=%s HTTP %s, %d bytes', core_short_pins($path), $status ?? 'unavailable', $length);
}

function core_http(string $address, string $url, string $token, ?array $payload = null): array
{
    $options = ['method' => $payload === null ? 'GET' : 'POST', 'header' => ['Authorization: Bearer ' . $token,'Content-Type: application/json'],
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 12];
    if ($payload !== null) $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
    $body = @file_get_contents('http://' . $address . $url, false, stream_context_create(['http' => $options]));
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
    $status = preg_match('~^HTTP/\S+ (\d+)~', $headers[0] ?? '', $m) ? (int)$m[1] : null;
    if ($body === false || $status === null) {
        throw new RuntimeException('Expected an HTTP response, observed ' . core_http_observed($url, $status, strlen((string)$body)));
    }
    return [$status, $body];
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
        $data = json_decode($response, true, 32);
        cp_check($status === 200 && ($data['ok'] ?? null) === true,
            "agent $id heartbeat expected HTTP 200 and ok=true, observed " . core_http_observed('/api/heartbeat.php', $status, strlen($response))
            . ', JSON ' . json_last_error_msg() . ', ok=' . json_encode($data['ok'] ?? null));
        return $data['update'] ?? null;
    };
    cp_check($beat(1, $modern) === null, 'missing modules column withholds core and v1 while heartbeat succeeds');
    mp_test_execute_sql_file($p, mp_test_migration('2026-12-01_agent_modules.sql'));
    $directive = $beat(1, $modern);
    cp_check(($directive['package']['catalog_sha256'] ?? null) === $corePin && $directive['variant'] === 'core', 'B2 first capable heartbeat uses fresh row');
    $url = substr($directive['url'], strlen($config['base_url']));
    $get = static fn(string $url, string $token) => core_http($address, $url, $token);
    $expectResponse = static function (string $path, string $token, int $expectedStatus, string $expectedBody, string $fact) use ($get): void {
        [$status, $body] = $get($path, $token);
        $matches = $body === $expectedBody;
        cp_check($status === $expectedStatus && $matches,
            "$fact expected HTTP $expectedStatus and " . strlen($expectedBody) . ' exact bytes, observed ' . core_http_observed($path, $status, strlen($body))
            . ', body match=' . ($matches ? 'yes' : 'no'));
    };
    $audits = static fn() => $p->query("SELECT tenant_id,agent_id,detail FROM audit_log WHERE action='agent_update' ORDER BY id")->fetchAll();
    $expectResponse($url, $tokens[1], 200, "core\0MSI\xff", 'B7 core MSI download');
    $rows = $audits();
    cp_check(count($rows) === 1 && (int)$rows[0]['tenant_id'] === 1 && (int)$rows[0]['agent_id'] === 1
        && $rows[0]['detail'] === 'variant=core version=1.30.0', 'one accurately attributed serviced download');
    [$status,$generic] = $get($url,bin2hex(random_bytes(32)));
    $genericError = json_decode($generic, true) === ['ok'=>false,'error'=>'Update unavailable'];
    cp_check($status === 404 && $genericError, 'unknown bearer expected generic JSON 404, observed '
        . core_http_observed($url, $status, strlen($generic)) . ', generic error match=' . ($genericError ? 'yes' : 'no'));
    $deny = static fn(string $path, string $token, string $label) => $expectResponse($path, $token, 404, $generic, $label);
    $parts = ['catalog='.$corePin, 'layout=core','variant=core','module=core'];
    $prefix = '/api/agent_update.php?';
    foreach ($parts as $i => $part) {
        $key = strtok($part, '=');
        $missing = $parts; unset($missing[$i]);
        $deny($prefix . implode('&',$missing),$tokens[1],'missing ' . $key);
        $wrong = $parts; $wrong[$i] = $key . '=wrong';
        $deny($prefix . implode('&',$wrong),$tokens[1],'wrong ' . $key);
        $deny($url . '&' . $part,$tokens[1],'duplicate query field');
    }
    foreach ([$url.'&extra=1', str_replace('module=core','module[]=core',$url), $prefix.'variant=lite', $prefix.'variant=full',
        $url.'&layout=wrong&variant=wrong', $prefix.'catalog='.$corePin.'&module=core&variant=wrong'] as $path) {
        $deny($path,$tokens[1],'stale v1 or invalid core selector');
    }
    $v1Devices = [2 => ['agent_version' => '1.27.9'] + $modern, 4 => ['capabilities' => ['powershell_jobs']] + $modern];
    unset($config['installer_delivery']['core_catalog_sha256'], $config['agent_update']['core_target_version']); $save();
    $v1Offers = [];
    foreach ($v1Devices as $id => $payload) {
        $offer = $beat($id, $payload);
        cp_check(($offer['package']['schema'] ?? null) === 'milepost.windows-packages.v1' && $offer['target_version'] === '1.28.1',
            "B4 agent $id without core keys expected pinned v1 1.28.1, observed " . core_short_pins(json_encode($offer)));
        $v1Offers[$id] = $offer;
    }
    $config['installer_delivery']['core_catalog_sha256'] = $corePin;
    $config['agent_update']['core_target_version'] = '1.30.0'; $save();
    foreach ($v1Devices as $id => $payload) {
        $offer = $beat($id, $payload);
        cp_check($offer === $v1Offers[$id], "B4 agent $id with core keys expected " . core_short_pins(json_encode($v1Offers[$id]))
            . ', observed ' . core_short_pins(json_encode($offer)));
    }
    $oldUrl = substr($v1Offers[2]['url'], strlen($config['base_url']));
    $deny($oldUrl,$tokens[1],'core computer requesting the actual v1 catalog URL');
    $expectResponse($oldUrl, $tokens[2], 200, 'v1-modular-lite', 'older computer downloading v1');
    $config['installer_delivery']['core_catalog_sha256'] = $v1Pin; $save();
    $expectResponse($oldUrl, $tokens[2], 200, 'v1-modular-lite', 'v1 download when the core pin points at v1');
    $config['installer_delivery']['core_catalog_sha256'] = $corePin; $save();
    $deny($url,$tokens[2],'another tenant device on v1');
    $active = $beat(4, $modern);
    cp_check($active === $directive, 'agent 4 before archive expected the working core offer, observed ' . core_short_pins(json_encode($active)));
    $expectResponse($url, $tokens[4], 200, "core\0MSI\xff", 'agent 4 core download before archive');
    $served = $audits();
    cp_check(array_slice($served, 0, -1) === $rows && (int)($served[count($rows)]['agent_id'] ?? 0) === 4,
        'expected only the additional agent 4 download audit, observed ' . json_encode($served));
    $rows = $served;
    $p->exec('UPDATE agents SET is_archived=1 WHERE tenant_id=1 AND id=4');
    $deny($url,$tokens[4],'same core download after agent 4 archive');
    [$status, $body] = core_http($address, '/api/heartbeat.php', $tokens[4], $modern);
    $archived = json_decode($body, true);
    cp_check($status === 401 && $archived === ['ok' => false, 'error' => 'Unauthorized'],
        'archived agent 4 heartbeat expected HTTP 401 Unauthorized without a directive, observed '
        . core_http_observed('/api/heartbeat.php', $status, strlen($body)) . ', error=' . json_encode($archived['error'] ?? null)
        . ', update present=' . (is_array($archived) && array_key_exists('update', $archived) ? 'yes' : 'no'));
    $change = static function (string $action, int $revision) use ($p): void {
        tenant_scope(1, static fn() => agent_update_change($p,1,71,(string)$revision,$action));
    };
    $report = static function () use ($root): array {
        [$exit,$json] = core_cron($root,'agent_update_report',['--json']);
        $data = json_decode($json, true);
        cp_check($exit === 0 && is_array($data), "report --json expected exit 0 and JSON, observed exit $exit, "
            . strlen($json) . ' bytes, ' . json_last_error_msg());
        return $data;
    };
    $checkCommonGate = static function (string $gate) use ($report): void {
        $offer = $report()['offers'][0] ?? [];
        $expected = ['track' => 'core', 'target' => null, 'reason' => null, 'gate' => $gate];
        $observed = array_intersect_key($offer, $expected);
        cp_check($observed === $expected, "core offer stopped by $gate expected " . json_encode($expected) . ', observed ' . json_encode($observed));
    };
    $change('hold',0);
    cp_check($beat(1,$modern) === null, 'B8 held heartbeat'); $deny($url,$tokens[1],'held');
    $checkCommonGate('held');
    $change('resume',1);
    $config['agent_update']['enabled'] = false; $save();
    cp_check($beat(1,$modern) === null, 'disabled heartbeat'); $deny($url,$tokens[1],'kill switch');
    $checkCommonGate('disabled');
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
    $tableDigests = static function () use ($p): array {
        $sums = [];
        foreach (['agents', 'audit_log', 'jobs'] as $table) {
            $records = $p->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            $sums[$table] = hash('sha256', serialize($records));
        }
        return $sums;
    };
    $checkUnchanged = static function (array $before, string $fact) use ($tableDigests): void {
        $after = $tableDigests();
        cp_check($before === $after, "$fact expected table SHA-256s " . json_encode($before) . ', observed ' . json_encode($after));
    };
    $beforeReport = $tableDigests();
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
    $expectResponse('/report.php', $tokens[1], 404, '', 'report web request refused before bootstrap');
    $checkUnchanged($beforeReport, 'report with an active selection and a running job');
    $p->exec("UPDATE agents SET agent_version='1.30.0' WHERE tenant_id=1 AND id=1");
    $selected = $selection();
    cp_check($selected === '1.30.0', 'expected a reached selection before the report, observed ' . json_encode($selected));
    $beforeReport = $tableDigests();
    $reached = $report()['offers'][0] ?? [];
    cp_check(($reached['agent_id'] ?? null) === 1 && ($reached['reason'] ?? null) === 'no_newer',
        'report expected no_newer for agent 1 at its selected release, observed ' . json_encode($reached));
    $checkUnchanged($beforeReport, 'report with a reached selection');
    cp_check($beat(1,['agent_version'=>'1.30.0'] + $modern) === null && $selection() === '', 'heartbeat consumes reached core target');

    $config['agent_update']['fleet_wide'] = true; $save();
    $result = $report();
    cp_check($result['offers'][2]['reason'] === 'modules_blocked', 'operator sees blocked on automatic core track');
    $drift = static function (?string $kind, string $fact = 'drift') use ($root): string {
        [$exit,$out] = core_cron($root,'installer_drift_check');
        $expectedExit = $kind === null ? 0 : 1;
        cp_check($exit === $expectedExit && ($kind === null || str_contains($out,'['.$kind.']')),
            "$fact expected exit $expectedExit and " . ($kind ?? 'healthy publication') . ", observed exit $exit, output " . $out);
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
    try {
        foreach ([29999999 => null, 30000000 => 'core_size'] as $size => $kind) {
            $handle = fopen($msi, 'wb');
            if ($handle === false) throw new RuntimeException("Opening the $size-byte drift fixture returned false");
            try {
                if (!ftruncate($handle, $size)) throw new RuntimeException("Resizing the drift fixture to $size bytes returned false");
            } finally { fclose($handle); }
            $sizedCatalog = $catalog;
            $sizedCatalog['packages']['core']['bytes'] = $size;
            $sizedCatalog['packages']['core']['sha256'] = hash_file('sha256', $msi);
            $config['installer_delivery']['core_catalog_sha256'] = core_test_pin($root, $sizedCatalog); $save();
            $out = $drift($kind, "drift cron at $size bytes");
            preg_match_all('/^  \[([a-z_]+)\]/m', $out, $matches);
            $expectedKinds = $kind === null ? [] : [$kind];
            cp_check($matches[1] === $expectedKinds, "drift cron at $size bytes expected " . json_encode($expectedKinds)
                . ', observed ' . json_encode($matches[1]));
        }
    } finally {
        core_test_put($msi, $original);
        $config['installer_delivery']['core_catalog_sha256'] = core_test_pin($root, $catalog); $save();
    }
    $path = "$root/installers/modules/computer_use/{$catalog['modules'][1]['sha256']}/cua-driver.exe";
    $original = file_get_contents($path); unlink($path); $drift('core_module');
    core_test_put($path,$original.'x'); $drift('core_module');
    core_test_put($path,str_repeat('x',strlen($original))); $drift('core_module'); core_test_put($path,$original);
    // The operator can link the publication root. Every file and directory below it must be a regular entry.
    $setJobStatus->execute(['done', $jobId]);
    cp_check($beat(1,$modern) === $directive, 'restored publication is eligible before link tests');
    $installers = $root . '/installers';
    $catalogFile = $installers . '/windows-package-catalog-v2.json';
    $delivery = $config['installer_delivery'];
    $pinnedCatalog = mp_wp2_load($root, $delivery);
    $links = [];
    foreach ([$msi, dirname($msi), dirname(dirname($msi)), $installers.'/packages', $path, dirname($path),
        dirname(dirname($path)), $installers.'/modules', $catalogFile, $installers] as $entry) {
        $links[] = [$entry, null];
    }
    // Use the same known-good bytes in a separate tree inside the private test directory.
    $outside = $root . '/outside-publication';
    foreach ([$msi, $path, $catalogFile] as $entry) {
        $copy = $outside . substr($entry, strlen($installers));
        core_test_put($copy, file_get_contents($entry));
        $links[] = [$entry, $copy];
    }
    $links[] = [dirname($msi), $outside . substr(dirname($msi), strlen($installers))];
    foreach ($links as [$entry, $externalTarget]) {
        $saved = $entry . '-fixture-original';
        $part = $entry === $installers ? 'installers root' : core_short_pins(substr($entry, strlen($installers) + 1));
        $fact = ($externalTarget === null ? 'sibling link ' : 'outside link ') . $part;
        if (!rename($entry,$saved)) throw new RuntimeException('Staging ' . basename($entry) . ' for a link test returned false');
        try {
            if (!symlink($externalTarget ?? $saved, $entry)) throw new RuntimeException("Creating $fact returned false");
            if ($externalTarget !== null) {
                clearstatcache(true);
                $suffix = is_dir($saved) ? '/agent-template-core.msi' : '';
                $resolved = realpath($entry . $suffix);
                $expectedHash = hash_file('sha256', $saved . $suffix);
                $actualHash = $resolved === false ? false : hash_file('sha256', $resolved);
                cp_check($resolved !== false && str_starts_with($resolved, realpath($outside) . DIRECTORY_SEPARATOR)
                    && is_string($expectedHash) && $actualHash === $expectedHash,
                    "$fact fixture expected the original SHA-256 outside installers, observed path=" . core_short_pins(json_encode($resolved))
                    . ', digest match=' . ($actualHash === $expectedHash ? 'yes' : 'no'));
            }
            $offer = $beat(1,$modern);
            if ($entry === $installers) {
                cp_check($offer === $directive, 'linked installers root expected the original core directive, observed ' . core_short_pins(json_encode($offer)));
                $expectResponse($url, $tokens[1], 200, "core\0MSI\xff", 'download through linked installers root');
            } else {
                cp_check($offer === null, "$fact expected no directive, observed " . core_short_pins(json_encode($offer)));
                $deny($url,$tokens[1],$fact);
                if ($entry === $msi || $entry === dirname($msi)) {
                    core_test_expect_unavailable($fact, static fn() => mp_wp2_open_core($root, $pinnedCatalog));
                } elseif ($entry === $catalogFile) {
                    core_test_expect_unavailable($fact, static fn() => mp_wp2_load($root, $delivery));
                } elseif ($entry === $path) {
                    core_test_expect_unavailable($fact, static fn() => mp_wp_core_module_check($root, $pinnedCatalog['modules'][1], false));
                }
            }
        } finally { if (is_link($entry)) unlink($entry); rename($saved,$entry); }
        $restored = $beat(1,$modern);
        cp_check($restored === $directive, "restored $fact expected original core directive, observed " . core_short_pins(json_encode($restored)));
    }
    unset($config['installer_delivery']['core_catalog_sha256'], $config['agent_update']['core_target_version']); $save();
    // A single staged script must see the same live offers even when this portal predates module reporting.
    $staged = $root . '/staged';
    mkdir($staged . '/cron', 0700, true);
    copy($root . '/cron/agent_update_report.php', $staged . '/cron/agent_update_report.php');
    [$exit, $text] = core_cron($staged, 'agent_update_report');
    cp_check($exit === 1 && $text === '', "standalone report without a portal root expected exit 1 and empty stdout, observed exit $exit and " . strlen($text) . ' bytes');
    $offerLines = static fn(string $text): array => array_values(preg_grep('/^offer /', explode("\n", $text)));
    [$exit, $plain] = core_cron($root, 'agent_update_report');
    $expectedOffers = $offerLines($plain);
    cp_check($exit === 0 && count($expectedOffers) === 3, "live comparison expected exit 0 and three offer lines, observed exit $exit and " . count($expectedOffers));
    $expectedRows = $report()['offers'];
    $moduleLib = $root . '/lib/agent_modules.php';
    $savedLib = $moduleLib . '.saved';
    if (!rename($moduleLib, $savedLib)) throw new RuntimeException('Staging the old module library fixture returned false');
    try {
        foreach (['missing library', 'missing sanitizer'] as $version) {
            if ($version === 'missing sanitizer') core_test_put($moduleLib, "<?php\n");
            $notice = 'Module section is not available on this version.';
            [$exit, $text] = core_cron($staged, 'agent_update_report', ['--app-root=' . $root]);
            $observedOffers = $offerLines($text);
            cp_check($exit === 0 && $observedOffers === $expectedOffers,
                "staged report ($version) expected the live offer lines, observed exit $exit and " . json_encode($observedOffers));
            $noticeCount = count(array_keys(explode("\n", $text), $notice, true));
            cp_check($noticeCount === 1, "staged report ($version) expected one module notice, observed $noticeCount");
            [$exit, $json] = core_cron($staged, 'agent_update_report', ['--json', '--app-root=' . $root]);
            $result = json_decode($json, true);
            $observedNotice = $result['modules']['unavailable'] ?? null;
            $observedRows = $result['offers'] ?? null;
            cp_check($exit === 0 && $observedNotice === $notice && $observedRows === $expectedRows,
                "staged JSON ($version) expected the module notice and live rows, observed exit $exit, notice " . json_encode($observedNotice)
                . ' and offers ' . json_encode($observedRows));
        }
    } finally {
        if (is_file($moduleLib)) unlink($moduleLib);
        rename($savedLib, $moduleLib);
    }
    unlink($msi); unlink($path);
    cp_check(!str_contains($drift(null),'core_'), 'B9 absent core pin ignores missing core publication');
    unset($config['installer_delivery']['package_catalog_sha256']);
    core_test_put($root . '/installers/agent-template-lite.msi','known template');
    $config['agent_update']['expected_sha256']['lite'] = str_repeat('a',64); $save();
    $beforeReport = $tableDigests();
    $mismatched = $report()['offers'][1] ?? [];
    cp_check(($mismatched['agent_id'] ?? null) === 2 && array_key_exists('target', $mismatched) && $mismatched['target'] === null,
        'legacy pin mismatch expected no target for agent 2, observed ' . json_encode($mismatched));
    $checkUnchanged($beforeReport, 'report with a mismatched single-MSI pin');
    $config['agent_update']['expected_sha256']['lite'] = hash('sha256','known template'); $save();
    $projected = $report()['offers'][1]['target'] ?? null;
    $advertised = $beat(2, ['agent_version' => '1.27.9'])['target_version'] ?? null;
    $observed = 'report=' . json_encode($projected) . ', heartbeat=' . json_encode($advertised);
    cp_check($projected !== null && $advertised !== null, 'pinned single MSI expected two non-null targets, observed ' . $observed);
    cp_check($projected === '1.28.1' && $projected === $advertised, 'pinned single MSI expected matching 1.28.1 targets, observed ' . $observed);
} finally { proc_terminate($server); proc_close($server); }
echo "PASS core offer, download, report and drift ($checks checks)\n";
