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
enforce_https();

/** Generic failure; no body detail, no path/signing disclosure, no ticket/key leakage. */
$fail = static function (int $code = 401): void {
    foreach (id_no_store_headers() as $h) { header($h); }
    http_response_code($code);
    exit('');
};

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));
if ($deliveryCfg['mode'] !== 'immutable') { $fail(); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { $fail(405); }

// Same Authorization contract as the manifest endpoint — header only.
$ticket = id_extract_install_ticket($_SERVER);
if ($ticket === null) { $fail(); }

$subkey = id_derive_subkey((string)cfg('app_secret', ''));
$rowId  = id_verify_install_ticket($subkey, $ticket, time());
if ($rowId === null) { $fail(); }

$stmt = db()->prepare('SELECT * FROM enrollment_keys WHERE id = ?');
$stmt->execute([$rowId]);
$row = $stmt->fetch() ?: null;
if (!id_row_is_valid($row, time())) { $fail(); }

// Artifact selection comes ONLY from the row's variant + the signing manifest, never the request.
$variant  = id_variant_for_row($row);
$manifest = id_read_signing_manifest(id_signing_manifest_candidates(APP_ROOT));
if ($manifest === null || id_manifest_installer_record($manifest, $variant) === null) { $fail(); }

$path = id_resolve_installer_path(APP_ROOT . '/installers', $variant);   // rejects traversal / outside-root / non-file
if ($path === null) { $fail(404); }
$meta = id_artifact_meta($path);                                         // rejects unreadable / empty
if ($meta === null) { $fail(404); }

// Stream the MSI bytes verbatim with an exact Content-Length.
foreach (id_no_store_headers() as $h) { header($h); }
header('Content-Type: application/x-msi');
header('Content-Disposition: attachment; filename="' . id_installer_filename($variant) . '"');
header('Content-Length: ' . $meta['bytes']);
readfile($path);
