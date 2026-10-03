<?php
/**
 * Public agent download endpoint.
 *
 * LEGACY mode (default):
 *   GET /download.php?k=<enrollment-key>
 *   Serves a single MSI with this client's enrollment key byte-patched into a fixed-length
 *   placeholder. Simple, but it MUTATES the MSI, so it is incompatible with a signed MSI.
 *
 * IMMUTABLE mode (Phase 1D, config installer_delivery.mode = 'immutable'):
 *   GET /download.php?t=<deployment-share-token>
 *   The link carries a signed SHARE token (never the raw key). We recheck the deployment row,
 *   issue a short-lived install TICKET, and hand out a no-store .cmd bootstrap that fetches the
 *   manifest and the EXACT, UNMODIFIED MSI over ticket-authenticated endpoints. No MSI byte is
 *   changed. The enrollment key never appears in the URL or the generated .cmd.
 *
 * No login required either way: the token/key in the link authorizes the download.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/customer_portal.php';
require_once __DIR__ . '/../lib/tenancy.php';   // T-4: the enrollment-key resolvers
enforce_https();

/** 64-char placeholder — MUST match $placeholder in agent/build-templates.ps1 and
 *  patched_placeholder() in installer_patched.php. (Legacy only.) */
function enroll_placeholder(): string
{
    $base = '8WESTIT-ENROLLKEY-PLACEHOLDER-';
    return $base . str_repeat('0', 64 - strlen($base));
}

function slugify(string $s): string
{
    $s = preg_replace('/[^A-Za-z0-9]+/', '-', $s);
    return trim($s, '-') ?: 'Client';
}

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));

if ($deliveryCfg['mode'] === 'immutable') {
    /* ========================= IMMUTABLE ENROLLMENT DELIVERY (Phase 1D) =========================
     * Accept ONLY the signed deployment-share token. Never byte-patch an MSI on this path. Failures
     * are generic and never reveal whether a given deployment exists. */
    $genericFail = static function (): void {
        http_response_code(404);
        exit('This deployment link is not valid or has been disabled.');
    };

    $baseUrl = rtrim((string)cfg('base_url', ''), '/');
    if (!id_portal_url_is_cmd_safe($baseUrl)) {
        http_response_code(500);
        exit('Portal base URL is not configured for HTTPS.');
    }
    // Immutable delivery relies entirely on app_secret for token security — fail closed if it is
    // empty, too short, or still the shipped sample. (Never echo the secret.)
    if (!id_app_secret_ok(cfg('app_secret', ''))) {
        http_response_code(500);
        exit('Server is not configured for immutable delivery.');
    }

    $subkey = id_derive_subkey((string)cfg('app_secret', ''));
    $rowId  = id_verify_share_token($subkey, (string)($_GET['t'] ?? ''));
    if ($rowId === null) { $genericFail(); }

    // T-4: the registered resolver (key row named by the VERIFIED token). is_active/expiry stay
    // checked by id_row_is_valid() after the fetch, exactly as before.
    $dep = tenant_resolve_by('enrollment_key_id', $rowId);
    if (!id_row_is_valid($dep, time())) { $genericFail(); }
    if (!mp_cp_enrollment_guard(db(), $dep, time())) { $genericFail(); }

    // Issue a fresh bounded install ticket ONLY after all deployment checks pass. The Windows
    // bootstrap may be transferred to another laptop, so retain the four-hour transfer floor even
    // when an existing server config still contains the former 30-minute sample value.
    $ticketTtl = id_windows_transfer_ticket_ttl(cfg('installer_delivery'));
    $ticket  = id_make_install_ticket($subkey, (int)$dep['id'], $ticketTtl, time());
    $ps1Path = APP_ROOT . '/resources/immutable_installer_bootstrap.ps1';
    if (!is_file($ps1Path)) { http_response_code(503); exit('Installer bootstrap is not available.'); }

    // The generated .cmd carries only the ticket + non-secret portal URL (never the key/path/token-in-URL).
    $cmd = id_render_bootstrap_cmd((string)file_get_contents($ps1Path), $baseUrl, $ticket);

    // Audit records the client + variant only — never the key or the ticket.
    audit(null, null, 'agent_download_immutable',
        'client=' . (string)($dep['client_name'] ?? '') . ' variant=' . id_variant_for_row($dep));

    $fname = id_bootstrap_filename((string)($dep['client_name'] ?? 'Client'));
    foreach (id_no_store_headers() as $h) { header($h); }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($cmd));
    echo $cmd;
    exit;
}

/* ============================ LEGACY BYTE-PATCH DELIVERY (default) ============================
 * Byte-patching is confined to THIS explicit legacy branch. It is the unchanged production path and
 * the migration rollback. */
$key = strtolower(trim((string)($_GET['k'] ?? $_GET['key'] ?? '')));
if (!preg_match('/^[a-f0-9]{64}$/', $key)) {
    http_response_code(400);
    exit('Invalid or missing download key.');
}

// T-4: the registered resolver (active keys only, same match as always).
$dep = tenant_resolve_by('enrollment_key', $key);

if (!$dep) { http_response_code(404); exit('This download link is not valid or has been disabled.'); }
if (!empty($dep['expires_at']) && strtotime($dep['expires_at'] . ' UTC') < time()) {
    http_response_code(410);
    exit('This download link has expired. Ask your IT provider for a new one.');
}

if (!mp_cp_enrollment_guard(db(), $dep, time())) { http_response_code(404); exit('This download link is not available.'); }
$variant  = ((int)($dep['bundle_rustdesk'] ?? 1) === 1) ? 'full' : 'lite';
$template  = APP_ROOT . '/installers/agent-template-' . $variant . '.msi';
if (!is_file($template)) {
    http_response_code(503);
    exit("Installer template is not available yet. (Admin: upload agent-template-$variant.msi to /installers.)");
}

$bytes = file_get_contents($template);
$ph = enroll_placeholder();
$pos = strpos($bytes, $ph);
if ($pos === false) {
    http_response_code(500);
    exit('Installer template is missing its key placeholder. Rebuild and re-upload the template.');
}
$bytes = substr_replace($bytes, $key, $pos, strlen($ph));

audit(null, null, 'agent_download', 'client=' . ($dep['client_name'] ?? '') . ' variant=' . $variant);

$fname = '8West-' . slugify((string)($dep['client_name'] ?? 'Client')) . '-Agent.msi';
header('Content-Type: application/x-msi');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
echo $bytes;
