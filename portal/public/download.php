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
require_once __DIR__ . '/../lib/installer_funnel.php';
require_once __DIR__ . '/../lib/customer_portal.php';
require_once __DIR__ . '/../lib/tenancy.php';   // T-4: the enrollment-key resolvers
require_once __DIR__ . '/../lib/setup_link_page.php';   // what a person sees when the link cannot be used
enforce_https();

/** 64-char placeholder — MUST match $placeholder in agent/build-templates.ps1. (Legacy only.) */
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
        mp_setup_link_fail_page(404, false);   // one page for unknown, switched off and expired
    };

    $baseUrl = rtrim((string)cfg('base_url', ''), '/');
    if (!id_portal_url_is_cmd_safe($baseUrl)) {
        mp_setup_link_fail_page(500, true, 'download.php: base_url is not an HTTPS address a .cmd can carry');
    }
    // Immutable delivery relies entirely on app_secret for token security — fail closed if it is
    // empty, too short, or still the shipped sample. (Never echo the secret.)
    if (!id_app_secret_ok(cfg('app_secret', ''))) {
        mp_setup_link_fail_page(500, true, 'download.php: app_secret is not usable for immutable delivery');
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
    if (!is_file($ps1Path)) { mp_setup_link_fail_page(503, true, 'download.php: resources/immutable_installer_bootstrap.ps1 is missing'); }

    // The generated .cmd carries only the ticket + non-secret portal URL (never the key/path/token-in-URL).
    $cmd = id_render_bootstrap_cmd((string)file_get_contents($ps1Path), $baseUrl, $ticket);

    try {
        $owner = mp_enroll_tenant_gate($dep);
        $attempt = mp_if_attempt($subkey,$ticket);
        $detail = mp_if_detail('agent_download_immutable',$attempt ?? [],(string)($dep['client_name'] ?? ''),['variant'=>id_variant_for_row($dep)]);
        mp_if_defer(static function () use ($owner,$detail): void {
            $write = static fn() => audit(null, null, 'agent_download_immutable', $detail);
            if ($owner['ok'] && $owner['tenant_id'] > 0 && mp_audit_has_tenant_column()) {
                tenant_scope($owner['tenant_id'], $write);
            } else {
                $write();
            }
        });
    } catch (Throwable) { /* Audit storage is independent of download availability. */ }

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
    mp_setup_link_fail_page(400, false);
}

// T-4: the registered resolver (active keys only, same match as always).
$dep = tenant_resolve_by('enrollment_key', $key);

if (!$dep) { mp_setup_link_fail_page(404, false); }
if (!empty($dep['expires_at']) && strtotime($dep['expires_at'] . ' UTC') < time()) {
    mp_setup_link_fail_page(410, false);
}

if (!mp_cp_enrollment_guard(db(), $dep, time())) { mp_setup_link_fail_page(404, false); }
$variant  = ((int)($dep['bundle_rustdesk'] ?? 1) === 1) ? 'full' : 'lite';
$template  = APP_ROOT . '/installers/agent-template-' . $variant . '.msi';
if (!is_file($template)) {
    mp_setup_link_fail_page(503, true, "download.php: installers/agent-template-$variant.msi is missing (upload it to /installers)");
}

$bytes = file_get_contents($template);
$ph = enroll_placeholder();
$pos = strpos($bytes, $ph);
if ($pos === false) {
    mp_setup_link_fail_page(500, true, "download.php: agent-template-$variant.msi has no key placeholder (rebuild and re-upload it)");
}
$bytes = substr_replace($bytes, $key, $pos, strlen($ph));

audit(null, null, 'agent_download', 'client=' . ($dep['client_name'] ?? '') . ' variant=' . $variant);

$fname = '8West-' . slugify((string)($dep['client_name'] ?? 'Client')) . '-Agent.msi';
header('Content-Type: application/x-msi');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
echo $bytes;
