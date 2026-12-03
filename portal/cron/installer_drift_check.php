<?php
/**
 * Milepost — pre-flight installer drift check (CLI-only).
 *
 * Asks one question: do the installer files on this server still match the evidence that vouches for
 * them, and the release pin in config.php?
 *
 * THE INCIDENT THIS EXISTS FOR. On 2026-08-06 the MSIs in the trusted installers directory were
 * replaced and immutable-artifact-evidence.json was not regenerated. installer_manifest.php then
 * refused EVERY agent installation for about 37 hours with a bare "unauthorized" — which reads like
 * a broken endpoint PC — and it was found only when an install failed in front of a client. Nothing
 * was watching, because the installers directory sits OUTSIDE the deploy workflow (the deploy ships
 * portal/{lib,public,resources,cron} only), so those files are placed by hand and can fall out of
 * step silently. Separately, config.php stayed pinned to a version the served templates no longer
 * matched, so agent self-update failed its hash check on every opt-in.
 *
 * READ-ONLY BY CONSTRUCTION. It compares and reports. It never regenerates evidence, never touches
 * an installer, and never edits config: regenerating evidence to match whatever is sitting on disk
 * would bless an unverified artifact and defeat the check entirely.
 *
 * Exit 0 = healthy (or dormant). Exit 1 = drift found, with the detail on stdout and in the PHP
 * error log. Failure is deliberately loud rather than silent — the whole point is that 37 hours of
 * silence should have been minutes of noise.
 *
 * Suggested cron (hourly) in /etc/cron.d/milepost:
 *   17 * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/installer_drift_check.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('installer_drift_check', 3600);
}

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/agent_modules.php';

$stamp = gmdate('Y-m-d H:i:s') . 'Z';

// Published Westy tools are independent of the MSI delivery mode.
$moduleRoot = APP_ROOT . '/installers/modules';
$moduleFindings = mp_agent_module_drift($moduleRoot);
$rawDelivery = cfg('installer_delivery', []);
$cfg = id_delivery_config($rawDelivery);
$au = cfg('agent_update', []);
$okMessage = 'OK — every selected installer and module matches its pinned release evidence and required signing policy.';
if (($cfg['mode'] ?? '') !== 'immutable') {
    $findings = [];
    $okMessage = is_dir($moduleRoot) ? 'OK — published Westy tools match their SHA-256 folders.'
        : "delivery mode is not 'immutable' — nothing to check.";
} elseif (is_array($rawDelivery) && array_key_exists('package_catalog_sha256', $rawDelivery)) {
    require_once __DIR__ . '/../lib/windows_package.php';
    $findings = mp_wp_drift_findings(APP_ROOT, $rawDelivery, is_array($au) ? $au : []);
} else {
$evidence = id_read_artifact_evidence(id_artifact_evidence_candidates(APP_ROOT)) ?? [];

// The release pins, if any. A variant with no pin is not drift.
$pins = (is_array($au) && isset($au['expected_sha256']) && is_array($au['expected_sha256']))
    ? $au['expected_sha256'] : [];

// What is actually on disk, measured now.
$actual = [];
foreach (['full', 'lite'] as $variant) {
    $path = id_resolve_installer_path(APP_ROOT . '/installers', $variant);
    if ($path === null) continue;                       // absence is reported by id_drift_findings()
    $meta = id_artifact_meta($path);
    if ($meta === null) continue;
    $actual[$variant] = [
        'filename' => basename($path),
        'bytes'    => (int)$meta['bytes'],
        'sha256'   => (string)$meta['sha256'],
    ];
}

$findings = array_merge(
    id_drift_findings($evidence, $pins, $actual),
    id_signing_policy_findings($evidence, $cfg)
);
}

if (is_array($rawDelivery) && array_key_exists('core_catalog_sha256', $rawDelivery)) {
    require_once __DIR__ . '/../lib/windows_package.php';
    $findings = array_merge($findings, mp_wp_core_drift_findings(APP_ROOT, $rawDelivery, is_array($au) ? $au : []));
    $okMessage = 'OK — the selected publications and core module files match their pinned release evidence.';
}

if ($findings === [] && $moduleFindings === []) {
    echo "[$stamp] installer drift: $okMessage\n";
    $mpHeartbeat?->finish(0); exit(0);
}

$lines = [];
foreach (array_merge($findings, $moduleFindings) as $f) {
    $lines[] = '  [' . $f['kind'] . '] ' . $f['variant'] . ': ' . $f['detail'];
}
$msg = "installer drift DETECTED (" . count($lines) . "):\n" . implode("\n", $lines);

echo "[$stamp] $msg\n";
if ($findings !== []) {
    echo "[$stamp] Agent installation may fail during manifest retrieval or Windows artifact verification.\n";
    echo "[$stamp] Do NOT regenerate the evidence against whatever is on disk — that blesses an\n";
    echo "[$stamp] unverified artifact. Re-run the signing pipeline so the MSIs and the evidence are\n";
    echo "[$stamp] produced together, or restore the matching .bak-<version> artifacts.\n";
    echo "[$stamp] For signing-policy drift, verify the signed release and update its publisher/certificate pins together with the artifacts.\n";
}
if ($moduleFindings !== []) {
    echo "[$stamp] Restore the affected Westy tool from the signed release artifact in its matching SHA-256 folder.\n";
}
error_log('[milepost] ' . str_replace("\n", ' | ', $msg));
$mpHeartbeat?->finish(1); exit(1);
