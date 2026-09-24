<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/bootstrap.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
require_once __DIR__ . '/../../../lib/central_devices.php';
require_once __DIR__ . '/../../../lib/central_protection.php';
header('Cache-Control: no-store');
header('Content-Type: application/json');
try {
    enforce_https();
    $config = central_devices_config(cfg('central_devices'));
    $body = file_get_contents('php://input', false, null, 0, 4097);
    if (!is_string($body)) throw new CentralDevicesRefused(400);
    central_devices_auth(db(), $config, $body, $_SERVER, time());
    $request = central_devices_request($body);
    tenant_bind($config['tenant_id']);
    $response = central_devices_read(db(), $config, $request, time(),
        static fn(PDO $db,array $binding,array $rows,int $now):array =>
            central_protection_read($db,$binding,$rows,(array)cfg('security_gateway',[]),$now));
    echo json_encode($response, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (CentralDevicesRefused $e) {
    http_response_code($e->status);
    echo '{"error":"device_read_refused"}';
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"error":"device_read_unavailable"}';
}
