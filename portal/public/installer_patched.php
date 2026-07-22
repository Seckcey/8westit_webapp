<?php
/**
 * GET /installer_patched.php   (Authorization: Milepost-Install <ticket>)
 *
 * LAN push-deploy (PR 2) MSI delivery. The portal mints a short-lived install ticket when it
 * queues a lan_deploy job; the deploying agent calls this endpoint ONCE to fetch the per-client
 * MSI. We look up the deployment from the ticket, byte-patch its raw enrollment key into the
 * template's placeholder (the exact download.php legacy mutation), and stream the result.
 *
 * Why this exists instead of reusing download.php: the raw enrollment key then never travels
 * inside the jobs payload/table — only this short-lived, purpose-locked ticket does.
 *
 * Trust anchor: the template is verified against the release-pinned agent_update.expected_sha256
 * for the deployment's variant BEFORE any patching (same anchor as agent_update.php). Missing
 * or mismatched pin = generic 503, never silently serving unanchored bytes.
 *
 * Gated by lan_deploy.enabled (default OFF): while off, every request fails closed with the
 * same generic 404 as a bad ticket — the endpoint does not exist. The key and ticket are never
 * logged, audited, or echoed.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/lan_deploy.php';
require_once __DIR__ . '/../lib/update.php';
enforce_https();

/** 64-char placeholder — MUST stay identical to enroll_placeholder() in download.php and
 *  $placeholder in agent/build-templates.ps1. Canonical home: ld_placeholder() in
 *  lib/lan_deploy.php (this alias keeps the call sites short). */
function patched_placeholder(): string
{
    return ld_placeholder();
}

$fail = static function (int $code = 404): void {
    foreach (id_no_store_headers() as $h) { header($h); }
    http_response_code($code);
    exit('Not available.');
};

if (!lan_deploy_enabled()) { $fail(); }                    // endpoint is inert while PR 2 is off
if (!id_app_secret_ok(cfg('app_secret', ''))) { $fail(); } // ticket crypto needs a real secret

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { $fail(405); }

$ticket = id_extract_install_ticket($_SERVER);
if ($ticket === null) { $fail(); }
$subkey = id_derive_subkey((string)cfg('app_secret', ''));
$rowId  = id_verify_install_ticket($subkey, $ticket, time());
if ($rowId === null) { $fail(); }

$stmt = db()->prepare('SELECT * FROM enrollment_keys WHERE id = ?');
$stmt->execute([$rowId]);
$dep = $stmt->fetch() ?: null;
if (!id_row_is_valid($dep, time())) { $fail(); }

// Variant comes from the deployment row, never the request.
$variant = ((int)($dep['bundle_rustdesk'] ?? 1) === 1) ? 'full' : 'lite';
$tpl = APP_ROOT . '/installers/agent-template-' . $variant . '.msi';
if (!is_file($tpl)) { $fail(503); }

// Trust anchor: bytes we are about to patch must match the release pin (config.php, outside
// the docroot). Missing pin or mismatch = the SAME generic failure — no oracle.
$pin    = agent_update_pin($variant);
$actual = $pin !== '' ? hash_file('sha256', $tpl) : false;
if ($pin === '' || $actual === false || !hash_equals($pin, strtolower((string)$actual))) {
    agent_update_pin_audit($variant, $pin === '' ? 'missing' : 'mismatch');
    $fail(503);
}

$key = strtolower((string)$dep['key_value']);
if (!preg_match('/^[a-f0-9]{64}$/', $key)) { $fail(); }

$bytes = file_get_contents($tpl);
$ph = patched_placeholder();
$pos = strpos($bytes, $ph);
if ($bytes === false || $pos === false) { $fail(503); }
$bytes = substr_replace($bytes, $key, $pos, strlen($ph));

// Audit records the deployment id + variant only — never the key or the ticket.
audit(null, null, 'agent_download_patched', 'dep=' . (int)$dep['id'] . ' variant=' . $variant);

foreach (id_no_store_headers() as $h) { header($h); }
header('Content-Type: application/x-msi');
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
echo $bytes;
