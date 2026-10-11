<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/bootstrap.php';
require_once __DIR__ . '/../../../lib/suite_managed_provider.php';
require_once __DIR__ . '/../../../lib/tenant_branding_service.php';
enforce_https();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
try {
    $stream = fopen('php://input', 'rb');
    $raw = $stream ? stream_get_contents($stream, 513) : '';
    if ($stream) fclose($stream);
    $config = cfg('tenant_branding', []);
    $keys = is_array($config) && is_array($config['read_keys'] ?? null) ? $config['read_keys'] : [];
    $result = mp_brand_service(static fn(): PDO => db(), $_SERVER, $raw, $keys, time());
} catch (Throwable $error) {
    $result = ['status' => 503, 'body' => '{"version":1,"error":"unavailable"}', 'signature' => null];
}
http_response_code($result['status']);
if ($result['status'] === 405) header('Allow: POST');
if ($result['signature'] !== null) header('X-8W-Brand-Signature: ' . $result['signature']);
echo $result['body'];
