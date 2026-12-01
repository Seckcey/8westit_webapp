<?php
/**
 * Immutable-install ARTIFACT endpoint (Phase 1D).
 *   GET /installer_artifact.php    Authorization: Milepost-Install <ticket>
 *
 * Ticket-authenticated. Streams the EXACT, UNMODIFIED installer MSI verbatim (readfile) — no
 * byte-patching, wrapping, recompression, or transformation. Repeats full ticket + deployment
 * validation, resolves the SAME artifact the manifest endpoint described (variant from the row,
 * never from the request), rejects missing / non-regular / outside-root / traversal artifacts, and
 * uses generic errors that never disclose server paths or signing detail. Never redirects an
 * authenticated request.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/installer_funnel.php';
require_once __DIR__ . '/../lib/windows_package.php';
require_once __DIR__ . '/../lib/customer_portal.php';
enforce_https();

$ticket = id_extract_install_ticket($_SERVER);
$secret = cfg('app_secret','');
$subkey = id_app_secret_ok($secret) ? id_derive_subkey($secret) : null;
$attempt = $subkey === null ? null : mp_if_attempt($subkey,$ticket);
$module = in_array($_GET['module'] ?? null,['execution','remote'],true) ? $_GET['module'] : 'core';

/** Generic failure; no body detail, no path/signing disclosure, no ticket/key leakage. */
$fail = static function (int $code = 401) use ($attempt, &$module): void {
    mp_if_after_response($attempt,'installer_artifact',['result'=>'refused','module'=>$module,'bytes'=>0,'sent'=>0,'aborted'=>0]);
    foreach (id_no_store_headers() as $h) { header($h); }
    http_response_code($code);
    exit('');
};

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));
if ($deliveryCfg['mode'] !== 'immutable') { $fail(); }
if ($subkey === null) { $fail(); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { $fail(405); }

// Same Authorization contract as the manifest endpoint — header only.
if ($ticket === null) { $fail(); }

$rowId  = id_verify_install_ticket($subkey, $ticket, time());
if ($rowId === null) { $fail(); }

$stmt = db()->prepare('SELECT * FROM enrollment_keys WHERE id = ?');
$stmt->execute([$rowId]);
$row = $stmt->fetch() ?: null;
if (!id_row_is_valid($row, time())) { $fail(); }
if (!mp_cp_enrollment_guard(db(), $row, time())) { $fail(); }

// Variant authority comes from enrollment. The request may select only a module in that exact
// pinned catalog/variant; the legacy path retains its signing-manifest classification.
$variant  = id_variant_for_row($row);
$handle = null;
try {
    $raw = cfg('installer_delivery', []);
    $catalog = mp_wp_load(APP_ROOT, is_array($raw) ? $raw : []);
    if ($catalog !== null) {
        $layout = isset($_GET['catalog']) ? 'modular' : 'embedded';
        $package = mp_wp_package($catalog, $layout, $variant);
        if ($layout === 'modular') mp_wp_require(mp_wp_request_matches($_GET, $package));
        else mp_wp_require($_GET === []); // legacy bootstrap is intentionally the full-size bridge
        $module = $layout === 'modular' ? $_GET['module'] : 'core';
        $artifact = mp_wp_artifact($package, $module);
        $handle = mp_wp_open(APP_ROOT . '/installers/packages', mp_wp_relative($package, $artifact), $artifact);
        // Recheck enrollment after hashing large media and before returning a single byte.
        $stmt->execute([$rowId]); $fresh = $stmt->fetch() ?: null;
        mp_wp_require(id_verify_install_ticket($subkey, $ticket, time()) === $rowId
            && id_row_is_valid($fresh, time()) && id_variant_for_row($fresh) === $variant
            && $fresh['key_value'] === $row['key_value'] && ($fresh['client_id'] ?? null) === ($row['client_id'] ?? null)
            && mp_cp_enrollment_guard(db(), $fresh, time()));
        foreach (id_no_store_headers() as $h) header($h);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $artifact['filename'] . '"');
        header('Content-Length: ' . $artifact['bytes']);
        ignore_user_abort(true);
        $sent = fpassthru($handle);
        $aborted = connection_aborted();
        fclose($handle);
        mp_if_after_response($attempt,'installer_artifact',['result'=>$sent === false ? 'refused' : 'ok',
            'module'=>$module,'bytes'=>(int)$artifact['bytes'],'sent'=>(int)$sent,'aborted'=>$aborted]);
        exit;
    }
    mp_wp_require($_GET === []);
} catch (Throwable $e) {
    if (is_resource($handle)) fclose($handle);
    $fail();
}
$manifest = id_read_signing_manifest(id_signing_manifest_candidates(APP_ROOT));
if ($manifest === null || id_manifest_installer_record($manifest, $variant) === null) { $fail(); }

// The SAME release evidence record the manifest endpoint used. Fail closed if absent / not exactly one.
$evidence = id_read_artifact_evidence(id_artifact_evidence_candidates(APP_ROOT));
if ($evidence === null) { $fail(); }
$record = id_evidence_record_for_variant($evidence, $variant);
if ($record === null) { $fail(); }

$path = id_resolve_installer_path(APP_ROOT . '/installers', $variant);   // rejects traversal / outside-root / non-file
if ($path === null) { $fail(404); }
$meta = id_artifact_meta($path);                                         // rejects unreadable / empty
if ($meta === null) { $fail(404); }
// The bytes we are about to stream MUST match the evidence record (filename + size + SHA-256).
if (!id_evidence_matches_actual($record, basename($path), $meta['bytes'], $meta['sha256'])) { $fail(); }

// Stream the MSI bytes verbatim with the evidence record's exact Content-Length.
foreach (id_no_store_headers() as $h) { header($h); }
header('Content-Type: application/x-msi');
header('Content-Disposition: attachment; filename="' . id_installer_filename($variant) . '"');
header('Content-Length: ' . (int)$record['sizeBytes']);
ignore_user_abort(true);
$sent = readfile($path);
$aborted = connection_aborted();
mp_if_after_response($attempt,'installer_artifact',['result'=>$sent === false ? 'refused' : 'ok',
    'module'=>'core','bytes'=>(int)$record['sizeBytes'],'sent'=>(int)$sent,'aborted'=>$aborted]);
