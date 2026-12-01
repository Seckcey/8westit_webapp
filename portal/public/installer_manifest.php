<?php
/**
 * Immutable-install MANIFEST endpoint (Phase 1D).
 *   GET /installer_manifest.php     Authorization: Milepost-Install <ticket>
 *
 * Ticket-authenticated. Returns the minimal machine-readable record the bootstrap needs: the real
 * enrollment key, the exact HTTPS artifact URL, SHA-256, byte size, variant, portal URL, and the
 * configured Authenticode policy. The artifact is resolved ONLY from trusted config + release
 * evidence (the pinned package catalog when configured). The query selects only the supported
 * media layout, never an arbitrary artifact. Failures are generic (they never distinguish malformed /
 * expired / revoked / unknown / unauthorized, and never reveal whether a deployment exists), and
 * the ticket and enrollment key are never logged, audited, or echoed in an error.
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
$reasonClass = 'other';
$layout = ($_GET['packages'] ?? '') === '1' ? 'modular' : 'embedded';

/**
 * One generic failure for every rejection. No detail, no distinction, no leakage — the RESPONSE is
 * byte-identical whatever went wrong, so it still never distinguishes malformed / expired / revoked /
 * unknown / unauthorized, and never reveals whether a deployment exists.
 *
 * The reason is written to the SERVER log only. Twelve call sites shared one silent generic 401, so an
 * install dying here looked identical whether the ticket was bad or the release evidence on the server
 * was stale — and the endpoint recorded nothing either way. $reason is always a fixed literal from the
 * call site below: never the ticket, never the enrollment key, never request-controlled text.
 */
$fail = static function (string $reason) use ($attempt, &$reasonClass, &$layout): void {
    error_log('[milepost] installer_manifest refused: ' . $reason);
    mp_if_after_response($attempt,'installer_manifest',['result'=>'refused','reason'=>$reasonClass,'layout'=>$layout]);
    foreach (id_no_store_headers() as $h) { header($h); }
    json_out(['ok' => false, 'error' => 'unauthorized'], 401);
};

$deliveryCfg = id_delivery_config(cfg('installer_delivery'));
if ($deliveryCfg['mode'] !== 'immutable') { $fail('delivery mode is not immutable (endpoint dormant)'); }        // dormant unless immutable mode is enabled
if ($subkey === null) { $fail('app_secret missing, weak, or still the sample value'); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    mp_if_after_response($attempt,'installer_manifest',['result'=>'refused','reason'=>'other','layout'=>$layout]);
    foreach (id_no_store_headers() as $h) { header($h); }
    json_out(['ok' => false, 'error' => 'method not allowed'], 405);
}

// Ticket ONLY from the Authorization header — never query/form/cookie/alternate header.
if ($ticket === null) { $fail('no install ticket in the Authorization header'); }

$now = time();
$rowId  = id_verify_install_ticket($subkey, $ticket, $now);
$reasonClass = $attempt !== null && $now >= $attempt['exp'] ? 'ticket_expired' : 'other';
if ($rowId === null) { $fail('install ticket failed verification (bad signature, malformed, or expired)'); }

$stmt = db()->prepare('SELECT * FROM enrollment_keys WHERE id = ?');
$stmt->execute([$rowId]);
$row = $stmt->fetch() ?: null;
$reasonClass = 'key_inactive';
if (!id_row_is_valid($row, time())) { $fail('enrollment key row missing, inactive, or expired'); }              // recheck active + expiry EVERY request

$reasonClass = 'customer_guard';
if (!mp_cp_enrollment_guard(db(), $row, time())) { $fail('customer enrollment authority unavailable'); }
$variant = id_variant_for_row($row);

$reasonClass = 'catalog';
try {
    mp_wp_require($_GET === [] || $_GET === ['packages' => '1']);
    $raw = cfg('installer_delivery', []);
    $catalog = mp_wp_load(APP_ROOT, is_array($raw) ? $raw : []);
} catch (Throwable $e) { $fail('published package catalog unavailable'); }
if ($catalog !== null) {
    try {
        // Previously downloaded bootstrap files understand only embedded MSI media.
        $layout = ($_GET['packages'] ?? '') === '1' ? 'modular' : 'embedded';
        $package = mp_wp_package($catalog, $layout, $variant);
        $reasonClass = 'evidence';
        mp_wp_verify_files(APP_ROOT, $package);
        // Module hashing can outlast enrollment revocation; recheck before releasing the key.
        $stmt->execute([$rowId]); $fresh = $stmt->fetch() ?: null;
        $reasonClass = 'ticket_expired';
        mp_wp_require(id_verify_install_ticket($subkey, $ticket, time()) === $rowId);
        $reasonClass = 'key_inactive';
        mp_wp_require(id_row_is_valid($fresh, time()) && id_variant_for_row($fresh) === $variant
            && $fresh['key_value'] === $row['key_value'] && ($fresh['client_id'] ?? null) === ($row['client_id'] ?? null));
        $reasonClass = 'customer_guard';
        mp_wp_require(mp_cp_enrollment_guard(db(), $fresh, time()));
        $reasonClass = 'other';
        $row = $fresh;
        $baseUrl = rtrim((string)cfg('base_url', ''), '/');
        $resp = id_manifest_response((string)$row['key_value'], $baseUrl . '/installer_artifact.php',
            $package['sha256'], $package['bytes'], $variant, $baseUrl, $deliveryCfg);
        mp_wp_require($resp !== null);
        if ($layout === 'modular') $resp['artifact_url'] = mp_wp_url($baseUrl, '/installer_artifact.php', $package, 'core');
        $resp['package'] = mp_wp_wire($package, $baseUrl, '/installer_artifact.php');
    } catch (Throwable $e) { $fail('published package verification unavailable'); }
} else {

$layout = 'embedded';
$reasonClass = 'evidence';
// Classification: the signing manifest authorizes this variant's filename as a first-party installer.
$manifest = id_read_signing_manifest(id_signing_manifest_candidates(APP_ROOT));
if ($manifest === null || id_manifest_installer_record($manifest, $variant) === null) { $fail('signing manifest missing, or it does not authorize variant ' . $variant); }

// Trust anchor: the RELEASE evidence record (size + SHA-256 + signature). Fail closed if absent.
$evidence = id_read_artifact_evidence(id_artifact_evidence_candidates(APP_ROOT));
if ($evidence === null) { $fail('release artifact evidence file missing or unreadable'); }
$record = id_evidence_record_for_variant($evidence, $variant);   // exactly one, well-formed
if ($record === null) { $fail('no well-formed evidence record for variant ' . $variant); }

// Resolve the actual installer inside the trusted root and verify it MATCHES the evidence record.
$path = id_resolve_installer_path(APP_ROOT . '/installers', $variant);
if ($path === null) { $fail('installer file not found in the trusted installers directory for variant ' . $variant); }
$meta = id_artifact_meta($path);
if ($meta === null) { $fail('installer file unreadable (size/SHA-256 could not be computed)'); }
if (!id_evidence_matches_actual($record, basename($path), $meta['bytes'], $meta['sha256'])) { $fail('installer on disk does NOT match the evidence record (stale or replaced artifact) for variant ' . $variant); }

// Advertise the evidence RECORD's size/SHA (the trust anchor the file was verified against) — never a
// runtime self-computed digest as the sole trust.
$baseUrl = rtrim((string)cfg('base_url', ''), '/');
$reasonClass = 'other';
$resp = id_manifest_response(
    (string)$row['key_value'],
    $baseUrl . '/installer_artifact.php',
    (string)$record['sha256'],
    (int)$record['sizeBytes'],
    $variant,
    $baseUrl,
    $deliveryCfg
);
if ($resp === null) { $fail('manifest response failed field/policy validation'); }                              // validate every field (+ policy completeness)
}

// Customer setup requires an ownership preflight and evidence after MSI completion. Staff links
// retain their established installer behavior; this marker grants no extra enrollment authority.
if (mp_cp_storage_ready(db())) {
    $reasonClass = 'customer_guard';
    $tenant=mp_enroll_tenant_gate(tenant_resolve_by('enrollment_key_id',$rowId,db()));
    if(!$tenant['ok'])$fail('customer enrollment tenant unavailable');
    $isCustomer=tenant_scope($tenant['tenant_id'],static function()use($tenant,$rowId):bool{
        return tenant_query(db(),'SELECT 1 FROM customer_portal_enrollments WHERE tenant_id=? AND enrollment_key_id=?',
            [$tenant['tenant_id'],$rowId])->fetchColumn()!==false;
    });
    if($isCustomer)$resp['customer_enrollment_verification']=true;
}

mp_if_after_response($attempt,'installer_manifest',['result'=>'ok','reason'=>'ok','layout'=>$layout,'variant'=>$variant]);
foreach (id_no_store_headers() as $h) { header($h); }
json_out($resp, 200);
