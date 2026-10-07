<?php
/**
 * GET /api/agent_update.php?variant=lite|full   (Authorization: Bearer <token>)
 *
 * The agent self-update pull: streams the upgrade MSI to an already-enrolled agent. No
 * enrollment key is needed — the agent authenticates with its existing bearer token (the same
 * token heartbeat.php uses), and its state.json identity/token survives the MSI MajorUpgrade.
 *
 * CRITICAL: this streams the template VERBATIM (readfile). Unlike download.php it does NOT
 * byte-patch the enrollment key in — any mutation would change the bytes and break the agent's
 * SHA-256 check against the RELEASE-PINNED hash (config 'agent_update.expected_sha256').
 *
 * TRUST ANCHOR: bytes are served ONLY while they match that config pin (config.php lives
 * outside the docroot and is never app-writable). This endpoint never self-computes a digest
 * and trusts it — missing/invalid pin or a byte mismatch is a generic 404, audited. So a
 * tampered installers/ tree alone can no longer push code to the fleet.
 *
 * EnrollKey across auto-update: the unpatched template carries the build placeholder key, but
 * the MSI (1.1.6+) preserves an existing real registry EnrollKey (RegistrySearch/SetProperty —
 * full story in config.sample.php 'agent_update'). It is therefore SAFE to reset/revoke an
 * auto-updated agent's token: on the next HTTP 401 the agent re-enrolls with its preserved
 * registry EnrollKey — no manual reinstall via download.php needed.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/update_policy.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') json_err('GET required', 405);

$agent = require_agent();

// Variant: from ?variant=, validated against the known templates; default from config.
$au = cfg('agent_update', []);
$default = in_array(($au['variant'] ?? 'lite'), ['lite', 'full'], true) ? $au['variant'] : 'lite';
$variant = (string)($_GET['variant'] ?? $default);
if (!in_array($variant, ['lite', 'full'], true)) json_err('Invalid variant');

// Recheck current holds, kill switch, release selection, ownership and busy work:
// an earlier heartbeat is not continuing authorization for a later download.
$directive = agent_update_resolve_current(db(), $agent);
if ($directive === null || $directive['variant'] !== $variant) json_err('Update unavailable', 404);

$tpl = APP_ROOT . '/installers/agent-template-' . $variant . '.msi';
if (!is_file($tpl)) {
    http_response_code(404);
    exit('Update template not available.');
}

// Trust anchor: stream ONLY bytes matching the release-pinned hash from config. Missing/invalid
// pin or a byte mismatch = the SAME generic 404 as above (no oracle about which check failed).
$pin    = agent_update_pin($variant);
$actual = $pin !== '' ? hash_file('sha256', $tpl) : false;
if ($pin === '' || $actual === false || !hash_equals($pin, strtolower((string)$actual))) {
    agent_update_pin_audit($variant, $pin === '' ? 'missing' : 'mismatch');
    http_response_code(404);
    exit('Update template not available.');
}

audit(null, (int)$agent['id'], 'agent_update', 'variant=' . $variant);
if (agent_update_resolve_current(db(), $agent) === null) json_err('Update unavailable', 404);

// Stream the exact bytes the resolver hashed. readfile() avoids loading the (up to 24 MB) MSI
// into memory.
//
// Phase 1D note (COMMENT ONLY — no behavior change): this self-update path already streams the MSI
// VERBATIM (readfile, no byte-patching), exactly as the new immutable enrollment-delivery artifact
// endpoint does. It is unaffected by the delivery mode and must stay verbatim so the agent's SHA-256
// check against the resolver's hash keeps matching.
header('Content-Type: application/x-msi');
header('Content-Length: ' . filesize($tpl));
header('X-Content-Type-Options: nosniff');
readfile($tpl);
