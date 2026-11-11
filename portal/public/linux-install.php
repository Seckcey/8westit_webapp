<?php
/**
 * Public, default-off Linux L1 installer delivery.
 *
 * The share URL contains only a signed enrollment-row id. It emits a bootstrap carrying a fresh,
 * short-lived HMAC ticket; package and key reads accept that ticket only in the Authorization header.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/linux_installer.php';
require_once __DIR__ . '/../lib/customer_portal.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/setup_link_page.php';
enforce_https();

/**
 * The one sentence every setup link gives when it cannot be used. A server that is not set up to
 * deliver gives the other sentence, further down, and why goes to the server's log, never to the person.
 */
function linux_install_fail(int $status = 404): never
{
    mp_setup_link_fail_text($status, false);
}

// DEFAULT OFF: disabled, malformed, and unknown requests are indistinguishable.
$linuxCfg = cfg('linux_agent');
if (!mp_linux_delivery_enabled($linuxCfg)) linux_install_fail();

$shaAMD64 = mp_linux_package_sha256($linuxCfg, 'amd64');
$shaArm64 = mp_linux_package_sha256($linuxCfg, 'arm64');
$packageVersion = mp_linux_package_version($linuxCfg);
$sourceCommit = mp_linux_source_commit($linuxCfg);
$releaseReady = $shaAMD64 !== null && $shaArm64 !== null && $packageVersion !== null && $sourceCommit !== null;

if (!id_app_secret_ok(cfg('app_secret', ''))) linux_install_fail();
$subkey = id_derive_subkey((string)cfg('app_secret', ''));
$baseUrl = rtrim((string)cfg('base_url', ''), '/');
if (!id_portal_url_is_cmd_safe($baseUrl)) {
    mp_setup_link_fail_text(500, true, 'linux-install.php: base_url is not a supported HTTPS origin and path');
}
$deliveryCfg = id_delivery_config(cfg('installer_delivery'));
$nativeManagementCfg = cfg('native_agent_management', []);
$updatePublicKey = is_array($nativeManagementCfg) && is_string($nativeManagementCfg['update_public_key'] ?? null)
    ? trim((string)$nativeManagementCfg['update_public_key'])
    : '';

$wantPackage = isset($_GET['package']);
$wantKey = isset($_GET['key']);
if ($wantPackage || $wantKey) {
    if ($wantPackage && $wantKey) linux_install_fail();
    $ticket = id_extract_install_ticket($_SERVER);
    if ($ticket === null) linux_install_fail();
    $rowId = id_verify_install_ticket($subkey, $ticket, time());
    if ($rowId === null) linux_install_fail();

    $deployment = tenant_resolve_by('enrollment_key_id', $rowId);
    if (!id_row_is_valid($deployment, time())) linux_install_fail();
    if (!mp_cp_enrollment_guard(db(), $deployment, time(), null, 'linux')) linux_install_fail();
    if (!$releaseReady) {
        mp_setup_link_fail_text(503, true, 'linux-install.php: linux_agent has no reviewed package evidence');
    }

    if ($wantPackage) {
        $architecture = (string)$_GET['package'];
        if (!in_array($architecture, ['amd64', 'arm64'], true)) linux_install_fail();
        $path = APP_ROOT . '/installers/linux/milepost-agent-' . $architecture . '.deb';
        $real = realpath($path);
        $baseDir = realpath(APP_ROOT . '/installers/linux');
        $basePrefix = $baseDir === false ? '' : rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($real === false || $basePrefix === '' || strpos($real, $basePrefix) !== 0 || !is_file($real)) {
            // $architecture is one of two fixed words by now, so it is safe in a log line.
            mp_setup_link_fail_text(503, true, 'linux-install.php: installers/linux/milepost-agent-' . $architecture . '.deb is missing');
        }

        // Hash and stream the same opened inode. A path swap between separate hash/read calls cannot
        // turn reviewed evidence into different served bytes.
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            mp_setup_link_fail_text(503, true, 'linux-install.php: installers/linux/milepost-agent-' . $architecture . '.deb is not readable');
        }
        $stat = fstat($handle);
        $hash = hash_init('sha256');
        $hashed = hash_update_stream($hash, $handle);
        $actual = hash_final($hash);
        $expected = $architecture === 'amd64' ? $shaAMD64 : $shaArm64;
        if ($hashed === false || !is_array($stat) || (int)($stat['size'] ?? 0) <= 0
            || !hash_equals((string)$expected, $actual) || rewind($handle) === false) {
            fclose($handle);
            mp_setup_link_fail_text(503, true, 'linux-install.php: installers/linux/milepost-agent-' . $architecture . '.deb does not match its reviewed digest');
        }

        foreach (id_no_store_headers() as $header) header($header);
        header('Content-Type: application/vnd.debian.binary-package');
        header('Content-Disposition: attachment; filename="milepost-agent-' . $packageVersion . '-' . $architecture . '.deb"');
        header('Content-Length: ' . (string)$stat['size']);
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    $key = (string)($deployment['key_value'] ?? '');
    if (preg_match('/^[a-f0-9]{64}$/D', $key) !== 1) linux_install_fail();
    foreach (id_no_store_headers() as $header) header($header);
    header('Content-Type: text/plain; charset=utf-8');
    echo $key;
    exit;
}

$rowId = id_verify_share_token($subkey, (string)($_GET['t'] ?? ''));
if ($rowId === null) linux_install_fail();
$deployment = tenant_resolve_by('enrollment_key_id', $rowId);
if (!id_row_is_valid($deployment, time())) linux_install_fail();
if (!mp_cp_enrollment_guard(db(), $deployment, time(), null, 'linux')) linux_install_fail();
if (!$releaseReady) {
    mp_setup_link_fail_text(503, true, 'linux-install.php: linux_agent has no reviewed package evidence');
}

$ticket = id_make_install_ticket(
    $subkey,
    (int)$deployment['id'],
    $deliveryCfg['install_ticket_ttl_seconds'],
    time()
);
audit(null, null, 'linux_agent_download', 'client=' . (string)($deployment['client_name'] ?? ''));

try {
    $script = mp_linux_installer_script(
        $baseUrl,
        $ticket,
        (string)$packageVersion,
        (string)$shaAMD64,
        (string)$shaArm64,
        $updatePublicKey,
        (string)$sourceCommit
    );
} catch (Throwable $e) {
    mp_setup_link_fail_text(500, true, 'linux-install.php: the installer script could not be rendered safely');
}

foreach (id_no_store_headers() as $header) header($header);
header('Content-Type: text/plain; charset=utf-8');
header('Content-Length: ' . (string)strlen($script));
echo $script;
