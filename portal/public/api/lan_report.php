<?php
/**
 * POST /api/lan_report.php   (Authorization: Bearer <token>)
 *
 * Agent uploads a LAN discovery scan (the hosts it found on its own /24 subnet(s)). The report
 * is untrusted input: every field is validated/normalized by lan_sanitize_report() before it
 * reaches the database (lib/lan.php). Upsert identity is (client, mac) else (client, ip);
 * nodes a scanner stops seeing go offline — but only that scanner's own nodes.
 *
 * Mirrors api/patch_report.php: while the lan_discovery gate is off we accept-but-ignore, so an
 * agent that scans anyway (directive cached before the gate flipped) never error-loops.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';     // require_agent() lives here
require_once __DIR__ . '/../../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../../lib/lan.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);

$agent = require_agent();
// The tenant derives from the AUTHENTICATED device — never from anything in the request body.
// Placed before any early return so every scoped read below this line is in scope.
tenant_bind(tenant_of_agent($agent));

// Gate first: accept but ignore while off (see header).
if (!lan_enabled()) json_out(['ok' => true, 'disabled' => true]);

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 1_000_000) json_err('Payload too large', 413);
$data = json_decode($raw, true);

$clean = is_array($data) ? lan_sanitize_report($data) : null;
if ($clean === null) json_err('Invalid report');

try {
    lan_upsert_report(db(), (int)$agent['id'],
        $agent['client_id'] !== null ? (int)$agent['client_id'] : null, $clean);
} catch (Throwable $e) {
    error_log('lan_report: ' . $e->getMessage());
    json_err('Store failed', 500);
}

json_out(['ok' => true, 'nodes' => count($clean['nodes']), 'truncated' => $clean['truncated']]);
