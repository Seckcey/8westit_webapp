<?php
/**
 * Immutable-install MANIFEST endpoint (Phase 1D).
 *   GET /installer_manifest.php     Authorization: Milepost-Install <ticket>
 *
 * Ticket-authenticated. Returns the minimal machine-readable record the bootstrap needs: the real
 * enrollment key, the exact HTTPS artifact URL, SHA-256, byte size, variant, portal URL, and the
 * configured Authenticode policy. The artifact is resolved ONLY from trusted config + the signing
 * manifest — never from the request. Failures are generic (they never distinguish malformed /
 * expired / revoked / unknown / unauthorized, and never reveal whether a deployment exists), and
 * the ticket and enrollment key are never logged, audited, or echoed in an error.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
enforce_https();

/** One generic failure for every rejection. No detail, no distinction, no leakage. */
$fail = static function (): void {
    foreach (id_no_store_headers() as $h) { header($h); }
    json_out(['ok' => false, 'error' => 'unauthorized'], 401);
};

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));
if ($deliveryCfg['mode'] !== 'immutable') { $fail(); }        // dormant unless immutable mode is enabled
if (!id_app_secret_ok(cfg('app_secret', ''))) { $fail(); }    // fail closed on an empty/weak/sample secret

// ── HARD GATE (2026-07-22): immutable enrollment delivery is deliberately INOPERATIVE ─────────
// Enrollment keys are now stored HASHED at rest (migration 2026-07-22_enrollment_key_hashing.sql),
// so the raw key this endpoint exists to return is no longer recoverable from the database.
// Serving the stored hash as the enrollment key would produce installers that can never enroll —
// a silent break. The flow therefore fails closed here, BEFORE any ticket is honored, regardless
// of config mode. Re-enabling requires the follow-up redesign of the enrollment handoff (a
// purpose-locked, per-install enrollment capability instead of the static row key). The
// verification code below is retained intact: it remains the reference implementation the
// redesign builds on, and the repo guards continue to pin it.
$fail();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    foreach (id_no_store_headers() as $h) { header($h); }
    json_out(['ok' => false, 'error' => 'method not allowed'], 405);
}

// Ticket ONLY from the Authorization header — never query/form/cookie/alternate header.
$ticket = id_extract_install_ticket($_SERVER);
if ($ticket === null) { $fail(); }

$subkey = id_derive_subkey((string)cfg('app_secret', ''));
$rowId  = id_verify_install_ticket($subkey, $ticket, time());
if ($rowId === null) { $fail(); }

$stmt = db()->prepare('SELECT * FROM enrollment_keys WHERE id = ?');
$stmt->execute([$rowId]);
$row = $stmt->fetch() ?: null;
if (!id_row_is_valid($row, time())) { $fail(); }              // recheck active + expiry EVERY request

$variant = id_variant_for_row($row);

// Classification: the signing manifest authorizes this variant's filename as a first-party installer.
$manifest = id_read_signing_manifest(id_signing_manifest_candidates(APP_ROOT));
if ($manifest === null || id_manifest_installer_record($manifest, $variant) === null) { $fail(); }

// Trust anchor: the RELEASE evidence record (size + SHA-256 + signature). Fail closed if absent.
$evidence = id_read_artifact_evidence(id_artifact_evidence_candidates(APP_ROOT));
if ($evidence === null) { $fail(); }
$record = id_evidence_record_for_variant($evidence, $variant);   // exactly one, well-formed
if ($record === null) { $fail(); }

// Resolve the actual installer inside the trusted root and verify it MATCHES the evidence record.
$path = id_resolve_installer_path(APP_ROOT . '/installers', $variant);
if ($path === null) { $fail(); }
$meta = id_artifact_meta($path);
if ($meta === null) { $fail(); }
if (!id_evidence_matches_actual($record, basename($path), $meta['bytes'], $meta['sha256'])) { $fail(); }

// Advertise the evidence RECORD's size/SHA (the trust anchor the file was verified against) — never a
// runtime self-computed digest as the sole trust.
$baseUrl = rtrim((string)cfg('base_url', ''), '/');
$resp = id_manifest_response(
    (string)$row['key_value'],
    $baseUrl . '/installer_artifact.php',
    (string)$record['sha256'],
    (int)$record['sizeBytes'],
    $variant,
    $baseUrl,
    $deliveryCfg
);
if ($resp === null) { $fail(); }                              // validate every field (+ policy completeness)

foreach (id_no_store_headers() as $h) { header($h); }
json_out($resp, 200);
