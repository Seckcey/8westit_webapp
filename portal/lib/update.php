<?php
/**
 * Agent auto-update resolver (spec: targeted/canary self-update).
 *
 * resolve_agent_update() is the SINGLE source of truth that both enroll.php and
 * heartbeat.php call. It returns the "update" directive (a small assoc array) to embed
 * in the API response, or null when no update should be advertised.
 *
 * It is OFF BY DEFAULT and fails safe at every step:
 *   - returns null unless cfg('agent_update')['enabled'] is truthy AND a non-empty global
 *     target_version is set (the hard kill-switch);
 *   - advertises only when the effective target is STRICTLY GREATER than the agent's current
 *     version (version_compare) — version-increase-only, never equal, never downgrade;
 *   - returns null if the variant's template MSI is missing on disk (never advertise an
 *     update we cannot serve);
 *   - TRUST ANCHOR: the advertised sha256 must equal the release-pinned 'expected_sha256'
 *     from config — never merely the hash of whatever file currently sits in installers/.
 *     No valid pin (or a mismatch) => advertise nothing (fail closed), so a tampered or
 *     accidentally-swapped template can never produce a matching advertised hash.
 *
 * CANARY SEMANTICS: with fleet_wide=false, only devices whose per-device target_version flag
 * exactly matches the currently published target receive the directive. The flag is an OPT-IN
 * FOR ONE SPECIFIC UPDATE, not a ring membership:
 * heartbeat clears it the moment the device reports a version that reaches it
 * (update_optin_consumed). Without that consumption, every device ever clicked "Update to
 * latest" would silently auto-receive every future global target — exactly the 2026-07-22
 * production incident this comment now records.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/**
 * Return the release-pinned expected SHA-256 for a variant's template MSI, or '' when no
 * usable pin is configured. The pin is the self-update trust anchor: config.php lives outside
 * the docroot and is never written by the app, so bytes sitting in installers/ are trusted
 * only while they match it.
 */
function agent_update_pin(string $variant): string
{
    $au = cfg('agent_update', []);
    $pin = is_array($au) ? strtolower(trim((string)($au['expected_sha256'][$variant] ?? ''))) : '';
    return preg_match('/^[a-f0-9]{64}$/', $pin) ? $pin : '';
}

/**
 * True when a per-device canary opt-in (agents.target_version flag) is spent: the device's
 * freshly-reported version has reached the flag it was opted into. heartbeat.php clears the
 * flag on true — an opt-in is ONE update, never a permanent ring membership (see the resolver
 * docblock). PURE for testing.
 */
function update_optin_consumed(string $reportedVersion, ?string $flag): bool
{
    $flag = trim((string)$flag);
    return $flag !== '' && $reportedVersion !== '' && version_compare($reportedVersion, $flag, '>=');
}

/**
 * Best-effort audit for pin failures (one row per variant per request). Wrapped so an audit
 * hiccup can never break the enroll/heartbeat response path that calls the resolver.
 */
function agent_update_pin_audit(string $variant, string $result): void
{
    static $done = [];
    if (isset($done[$variant])) return;
    $done[$variant] = true;
    try {
        audit(null, null, 'agent_update_pin', 'variant=' . $variant . ' result=' . $result);
    } catch (Throwable $e) { /* best-effort */ }
}

/**
 * Resolve the auto-update directive for one agent row.
 *
 * @param array $agentRow Needs at least 'agent_version' and 'target_version' (the per-device
 *                        override). On heartbeat the caller passes the freshly-reported version
 *                        as 'agent_version' (NOT the possibly-stale DB value).
 * @return array|null ['target_version','url','sha256','variant'] or null to advertise nothing.
 */
function resolve_agent_update(array $agentRow): ?array
{
    $au = cfg('agent_update', []);
    if (!is_array($au) || empty($au['enabled'])) return null;   // master kill-switch

    // The version of the currently-uploaded template (the latest available). Required: it is
    // what we advertise, and it matches the served MSI + its sha256.
    $target = trim((string)($au['target_version'] ?? ''));
    if ($target === '') return null;

    // Rollout scope. DEFAULT (fleet_wide=false) = CANARY: only endpoints an admin explicitly
    // opted in (agents.target_version set, via the agent page's "Update to latest" button)
    // receive the directive — so you can update CERTAIN endpoints without touching the fleet.
    // Set fleet_wide=true to roll out to EVERY eligible endpoint.
    $fleetWide = !empty($au['fleet_wide']);
    $optInTarget = trim((string)($agentRow['target_version'] ?? ''));
    if (!$fleetWide && $optInTarget !== $target) return null;

    // Version-INCREASE-ONLY: advertise only when the target is newer than the agent's current.
    $current = (string)($agentRow['agent_version'] ?? '');
    if (!version_compare($target, $current === '' ? '0' : $current, '>')) return null;

    // Variant from config, validated against the known templates.
    $variant = (string)($au['variant'] ?? 'lite');
    if (!in_array($variant, ['lite', 'full'], true)) $variant = 'lite';

    // Never advertise an update we cannot serve.
    $tpl = APP_ROOT . '/installers/agent-template-' . $variant . '.msi';
    if (!is_file($tpl)) return null;

    // SHA-256 of the exact bytes agent_update.php streams. Cache per request per variant so a
    // hot heartbeat path does not re-hash a 24 MB file on every call.
    static $cache = [];
    if (!isset($cache[$variant])) {
        $h = hash_file('sha256', $tpl);
        if ($h === false) return null;
        $cache[$variant] = $h;
    }

    // Trust anchor: the on-disk bytes must match the release-pinned hash from config before we
    // advertise anything. The digest we send is the PIN, not the self-computed hash — so a
    // swapped/tampered template (or an operator who enabled without pinning) fails closed.
    $pin = agent_update_pin($variant);
    if ($pin === '') { agent_update_pin_audit($variant, 'missing'); return null; }
    if (!hash_equals($pin, strtolower($cache[$variant]))) {
        agent_update_pin_audit($variant, 'mismatch');
        return null;
    }

    return [
        'target_version' => $target,
        'url'            => rtrim((string)cfg('base_url', ''), '/') . '/api/agent_update.php',
        'sha256'         => $pin,
        'variant'        => $variant,
    ];
}
