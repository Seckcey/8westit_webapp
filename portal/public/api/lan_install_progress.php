<?php
/** Record progress for one target of an authenticated sending computer's job. */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';
require_once __DIR__ . '/../../lib/lan_install.php';
// A Bearer API must answer a cleartext request without redirecting the credential.
if (cfg('force_https') && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')
    && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') json_out(['ok'=>false], 403);
enforce_https();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('Method not allowed', 405);
$agent = require_agent();
tenant_bind(tenant_of_agent($agent));

$raw = file_get_contents('php://input', false, null, 0, 8193);
if (!is_string($raw) || strlen($raw) > 8192) json_out(['ok'=>false], 400);
$post = json_decode($raw);
if (!$post instanceof stdClass) json_out(['ok'=>false], 400);
try {
    $result = li_progress_apply(db(), (int)$agent['id'], (array)$post);
} catch (Throwable) { json_out(['ok'=>false], 503); }
json_out(['ok'=>$result['ok']], $result['http']);
