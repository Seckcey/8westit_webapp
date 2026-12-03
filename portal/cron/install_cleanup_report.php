<?php
/** Fleet counts for the Windows installer cleanup, including downloads with no recorded owner. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function cleanup_version(mixed $value): bool
{
    // Match the fleet inventory's two to four numeric components and agents.agent_version's width.
    return is_string($value) && strlen($value) <= 32 && preg_match('/\A[0-9]+(?:\.[0-9]+){1,3}\z/', $value) === 1;
}

function cleanup_target(mixed $value): string
{
    if (is_string($value)) $value = trim($value);
    if ($value === null || $value === '') return 'none';
    if (!cleanup_version($value)) throw new UnexpectedValueException();
    return $value;
}

$appRoot = $next = null;
$json = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--json' && !$json) {
        $json = true;
    } elseif ($appRoot === null && str_starts_with($arg, '--app-root=') && $arg !== '--app-root=') {
        $appRoot = substr($arg, strlen('--app-root='));
    } elseif ($next === null && preg_match('/\A--next=([0-9]+\.[0-9]+\.[0-9]+)\z/', $arg, $match)) {
        $next = $match[1];
    } else {
        fwrite(STDERR, "Usage: install_cleanup_report.php [--app-root=<portal-directory>] [--next=<x.y.z>] [--json]\n");
        exit(2);
    }
}

function cleanup_count_device(array &$report, array $row, string $core, ?string $next): void
{
    $platform = mp_agent_platform($row);
    if ($platform !== 'windows') {
        if ($platform === 'unknown') ++$report['unknown_platform'];
        return;
    }
    ++$report['windows_total'];
    $version = trim((string)$row['agent_version']);
    if (!cleanup_version($version)) {
        ++$report['unknown_version'];
        return;
    }
    if (version_compare($version, MP_WP_CLIENT_VERSION, '<')) ++$report['below_bridge'];
    if (version_compare($version, MP_WP_CORE_PREDECESSOR, '<')) ++$report['below_n'];
    ++$report[version_compare($version, $core, '<') ? 'below_core' : 'at_core_or_later'];
    if ($next !== null && version_compare($version, $next, '<')) ++$report['below_next'];
}

function cleanup_count_download(array &$report, ?string $detail): void
{
    // mp_if_detail writes the variant AFTER the entire free-text client. Only full/lite can carry dl.
    $detail ??= '';
    if (preg_match('/\Aclient=.* variant=core\z/s', $detail)) {
        ++$report['msi_downloads_30d'];
    } elseif (preg_match('/\Aclient=.* variant=(?:full|lite)(?: dl=[0-9a-f]{16})?\z/s', $detail)) {
        ++$report['cmd_downloads_30d'];
    } else {
        ++$report['unreadable_downloads_30d'];
    }
}

define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
// Catch missing libraries, malformed configuration and driver warnings before they expose detail.
set_error_handler(static function (int $severity): bool {
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) return true;
    throw new RuntimeException();
});
try {
    $portal = realpath($appRoot ?? dirname(__DIR__));
    if ($portal === false) throw new RuntimeException();
    require_once $portal.'/lib/lan_deploy.php';
    require_once $portal.'/lib/windows_package.php';
    require_once $portal.'/lib/capabilities.php';
    $raw = cfg('installer_delivery', []);
    $raw = is_array($raw) ? $raw : [];
    $delivery = id_delivery_config($raw);
    $update = cfg('agent_update', []);
    $yesNo = static fn(bool $value): string => $value ? 'yes' : 'no';
    $report = [
        'mode_immutable'=>$yesNo($delivery['mode'] === 'immutable'),
        'v1_catalog_pinned'=>$yesNo(array_key_exists('package_catalog_sha256', $raw)),
        'core_catalog_pinned'=>$yesNo(array_key_exists('core_catalog_sha256', $raw)),
        'lan_deploy_enabled'=>$yesNo(lan_deploy_enabled()),
        'target_version'=>cleanup_target($update['target_version'] ?? null),
        'core_target_version'=>cleanup_target($update['core_target_version'] ?? null),
        'thumbprints'=>count($delivery['allowed_thumbprints']),
        'windows_total'=>0, 'below_bridge'=>0, 'below_n'=>0, 'below_core'=>0, 'at_core_or_later'=>0, 'unknown_version'=>0,
        'unknown_platform'=>0,
    ];
    if ($next !== null) $report['below_next'] = 0;
    $report['cmd_downloads_30d'] = 0;
    $report['msi_downloads_30d'] = 0;
    $report['unreadable_downloads_30d'] = 0;
    $coreTarget = $report['core_target_version'];
    $core = $coreTarget !== 'none' && version_compare($coreTarget, MP_WP_CORE_CLIENT, '>') ? $coreTarget : MP_WP_CORE_CLIENT;

    // A device can change tenants during the report. Keep all owners, including suspended
    // tenants, in one transaction for InnoDB's default repeatable read.
    $d = cfg('db');
    $port = empty($d['port']) ? '' : ';port='.(int)$d['port'];
    $pdo = new PDO("mysql:host={$d['host']}$port;dbname={$d['name']};charset={$d['charset']}", $d['user'], $d['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->beginTransaction();
    $hasPlatform = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='agents' AND COLUMN_NAME='platform'")->fetchColumn();
    $fields = $hasPlatform ? 'os_name, agent_version, platform' : 'os_name, agent_version';
    $devices = $pdo->prepare("SELECT $fields FROM agents WHERE tenant_id=? AND is_archived=0");
    $downloadWindow = "action='agent_download_immutable' AND created_at >= ? AND created_at <= ?";
    $downloads = $pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND $downloadWindow");
    $now = time();
    $start = gmdate('Y-m-d H:i:s', $now - 30 * 86400);
    $end = gmdate('Y-m-d H:i:s', $now);
    $owners = $pdo->query('SELECT id FROM tenants ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($owners as $owner) {
        tenant_scope((int)$owner, static function () use ($devices,$downloads,$core,$next,$start,$end,&$report): void {
            $devices->execute([tenant_require()]);
            foreach ($devices as $row) cleanup_count_device($report, $row, $core, $next);
            $downloads->execute([tenant_require(), $start, $end]);
            foreach ($downloads as $row) cleanup_count_download($report, $row['detail']);
        });
    }
    $unownedDownloads = $pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id IS NULL AND $downloadWindow");
    $unownedDownloads->execute([$start, $end]);
    foreach ($unownedDownloads as $row) cleanup_count_download($report, $row['detail']);
    $pdo->commit();
    $knownFleet = $report['unknown_version'] === 0 && $report['unknown_platform'] === 0;
    $cmd = $knownFleet && $report['core_catalog_pinned'] === 'yes' && $coreTarget !== 'none' && $report['below_core'] === 0;
    $report['cmd_removable'] = $yesNo($cmd);
    $report['modular_removable'] = $yesNo($cmd && $report['below_n'] === 0);
    if ($next !== null) {
        $fleetAtNext = $knownFleet && $report['below_next'] === 0;
        $report['thumbprints_removable'] = $yesNo($fleetAtNext);
        $report['v1_removable'] = $yesNo($fleetAtNext && $report['lan_deploy_enabled'] === 'no');
    }
    if ($json) echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
    else foreach ($report as $name=>$value) echo $name, '=', $value, "\n";
} catch (Throwable) {
    fwrite(STDERR, "The install cleanup report could not be read.\n");
    exit(1);
}
