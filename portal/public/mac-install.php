<?php
/**
 * Public macOS agent installer endpoint (Phase 7, Mac M1 delivery).
 *
 * The shareable URL contains only a signed deployment-share token. After validating that token and
 * re-checking the deployment row, this endpoint emits a root-run installer containing a fresh,
 * short-lived install ticket. The binary and enrollment key are separate ticket-authenticated reads;
 * neither the raw key nor ticket enters audit output.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/mac_installer.php';
require_once __DIR__ . '/../lib/customer_portal.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/setup_link_page.php';
enforce_https();

/**
 * Generic existence-hiding failure for disabled, unknown, or expired delivery: the one sentence every
 * setup link gives when it cannot be used. A server that is not set up to deliver gives the other
 * sentence, further down, and why goes to the server's log, never to the person.
 */
function mac_fail(int $code = 404): void
{
    mp_setup_link_fail_text($code, false);
}

// DEFAULT OFF. While disabled, every mode behaves as if this endpoint does not exist.
$macCfg = cfg('mac_agent');
if (!is_array($macCfg) || empty($macCfg['enabled'])) { mac_fail(404); }

$pinArm64 = mp_mac_binary_sha256($macCfg, 'arm64');
$pinAMD64 = mp_mac_binary_sha256($macCfg, 'amd64');
$pinsReady = $pinArm64 !== null && $pinAMD64 !== null;
// Optional: Westy Companion is bundled only when its reviewed zip digest is pinned.
$pinCompanion = mp_mac_companion_sha256($macCfg);
$nativeManagement = cfg('native_agent_management');
$updatePublicKey = is_array($nativeManagement) && is_string($nativeManagement['update_public_key'] ?? null)
    ? trim((string)$nativeManagement['update_public_key']) : '';

// Token security relies on app_secret; weak, empty, and sample values fail closed.
if (!id_app_secret_ok(cfg('app_secret', ''))) { mac_fail(404); }
$subkey = id_derive_subkey((string)cfg('app_secret', ''));

$baseUrl = rtrim((string)cfg('base_url', ''), '/');
// The URL is embedded in root-run shell and JSON. This grammar rejects quotes, shell metacharacters,
// credentials, controls, query strings, and fragments.
if (!id_portal_url_is_cmd_safe($baseUrl)) {
    mp_setup_link_fail_text(500, true, 'mac-install.php: base_url is not a supported HTTPS origin and path');
}

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));

/* Modes 2-4: ticket-authenticated binary, enrollment key, or optional Westy Companion zip. */
$wantBin = isset($_GET['bin']);
$wantKey = isset($_GET['key']);
$wantCompanion = isset($_GET['companion']);
if ($wantBin || $wantKey || $wantCompanion) {
    $ticket = id_extract_install_ticket($_SERVER);
    if ($ticket === null) { mac_fail(404); }
    $rowId = id_verify_install_ticket($subkey, $ticket, time());
    if ($rowId === null) { mac_fail(404); }

    // The registered resolver is tenant-aware; validity remains re-checked after the fetch.
    $dep = tenant_resolve_by('enrollment_key_id', $rowId);
    if (!id_row_is_valid($dep, time())) { mac_fail(404); }
    if (!mp_cp_enrollment_guard(db(), $dep, time(), null, 'mac')) { mac_fail(404); }
    if (!$pinsReady) {
        mp_setup_link_fail_text(503, true, 'mac-install.php: mac_agent has no reviewed binary digests');
    }

    if ($wantCompanion) {
        // One fixed file name and its own pin; an unpinned companion does not exist.
        if ((string)$_GET['companion'] !== '1' || $pinCompanion === null) { mac_fail(404); }
        $path = APP_ROOT . '/installers/mac/westy-companion.zip';
        $real = realpath($path);
        $baseDir = realpath(APP_ROOT . '/installers/mac');
        $basePrefix = $baseDir === false ? '' : rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($real === false || $basePrefix === '' || strpos($real, $basePrefix) !== 0 || !is_file($real)) {
            mp_setup_link_fail_text(503, true, 'mac-install.php: installers/mac/westy-companion.zip is missing (place it in installers/mac)');
        }
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            mp_setup_link_fail_text(503, true, 'mac-install.php: installers/mac/westy-companion.zip is not readable');
        }
        $stat = fstat($handle);
        $hash = hash_init('sha256');
        $hashed = hash_update_stream($hash, $handle);
        $actual = hash_final($hash);
        if ($hashed === false || !is_array($stat) || (int)($stat['size'] ?? 0) <= 0
            || !hash_equals((string)$pinCompanion, $actual) || rewind($handle) === false) {
            fclose($handle);
            mp_setup_link_fail_text(503, true, 'mac-install.php: installers/mac/westy-companion.zip does not match its reviewed digest');
        }
        foreach (id_no_store_headers() as $h) { header($h); }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="westy-companion.zip"');
        header('Content-Length: ' . (string)$stat['size']);
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    if ($wantBin) {
        $arch = (string)$_GET['bin'];
        if ($arch !== 'arm64' && $arch !== 'amd64') { mac_fail(404); }
        $path = APP_ROOT . '/installers/mac/milepost-agent-' . $arch;

        // realpath must remain inside installers/mac. The two-value architecture allowlist is the
        // primary boundary; this containment check is defense in depth.
        $real = realpath($path);
        $baseDir = realpath(APP_ROOT . '/installers/mac');
        $basePrefix = $baseDir === false ? '' : rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($real === false || $basePrefix === '' || strpos($real, $basePrefix) !== 0 || !is_file($real)) {
            // $arch is one of two fixed words by now, so it is safe in a log line.
            mp_setup_link_fail_text(503, true, 'mac-install.php: installers/mac/milepost-agent-' . $arch . ' is missing (place it in installers/mac)');
        }

        $expected = $arch === 'arm64' ? $pinArm64 : $pinAMD64;
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            mp_setup_link_fail_text(503, true, 'mac-install.php: installers/mac/milepost-agent-' . $arch . ' is not readable');
        }
        $stat = fstat($handle);
        $hash = hash_init('sha256');
        $hashed = hash_update_stream($hash, $handle);
        $actual = hash_final($hash);
        if ($hashed === false || !is_array($stat) || (int)($stat['size'] ?? 0) <= 0
            || !hash_equals((string)$expected, $actual) || rewind($handle) === false) {
            fclose($handle);
            mp_setup_link_fail_text(503, true, 'mac-install.php: installers/mac/milepost-agent-' . $arch . ' does not match its reviewed digest');
        }

        foreach (id_no_store_headers() as $h) { header($h); }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="milepost-agent"');
        header('Content-Length: ' . (string)$stat['size']);
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    $key = (string)($dep['key_value'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $key)) { mac_fail(404); }
    foreach (id_no_store_headers() as $h) { header($h); }
    header('Content-Type: text/plain; charset=utf-8');
    echo $key;
    exit;
}

/* Mode 1: share token -> exact, CI-validated Bash containing a fresh ticket, never the key. */
$rowId = id_verify_share_token($subkey, (string)($_GET['t'] ?? ''));
if ($rowId === null) { mac_fail(404); }

$dep = tenant_resolve_by('enrollment_key_id', $rowId);
if (!id_row_is_valid($dep, time())) { mac_fail(404); }
if (!mp_cp_enrollment_guard(db(), $dep, time(), null, 'mac')) { mac_fail(404); }
if (!$pinsReady) {
    mp_setup_link_fail_text(503, true, 'mac-install.php: mac_agent has no reviewed binary digests');
}

$ticket = id_make_install_ticket(
    $subkey,
    (int)$dep['id'],
    $deliveryCfg['install_ticket_ttl_seconds'],
    time()
);

// Audit records the client only, never the key or ticket.
audit(null, null, 'mac_agent_download', 'client=' . (string)($dep['client_name'] ?? ''));

try {
    $script = mp_mac_installer_script(
        $baseUrl,
        $ticket,
        (string)$pinArm64,
        (string)$pinAMD64,
        $updatePublicKey,
        (string)($pinCompanion ?? '')
    );
} catch (Throwable $e) {
    mp_setup_link_fail_text(500, true, 'mac-install.php: the installer script could not be rendered safely');
}

foreach (id_no_store_headers() as $h) { header($h); }
header('Content-Type: text/plain; charset=utf-8');
header('Content-Length: ' . (string)strlen($script));
echo $script;
