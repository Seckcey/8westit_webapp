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
 *     from config, or the operator-pinned package catalog when configured — never merely
 *     the hash of whatever file currently sits in installers/.
 *     No valid pin (or a mismatch) => advertise nothing (fail closed), so a tampered or
 *     accidentally-swapped template can never produce a matching advertised hash.
 *
 * AUTOMATIC DEFAULT: when enabled with a published pinned release, unheld Windows
 * devices follow the current target. Explicit fleet_wide=false retains administrator
 * canary selection. target_version is still one release, never a persistent hold.
 * Persisted update_held wins over either rollout mode; missing policy fails closed.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/capabilities.php';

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

/** Track membership is independent of today's hold, job, canary and publication health. */
function agent_update_core_target(array $agent, array $au): ?string
{
    $target = $au['core_target_version'] ?? '';
    if (is_string($target) && trim($target) === '') return null;
    require_once __DIR__ . '/windows_package.php';
    if (mp_agent_platform($agent) !== 'windows'
        || !version_compare((string)($agent['agent_version'] ?? ''), MP_WP_CORE_PREDECESSOR, '>=')
        || !mp_agent_has_capability($agent, 'modules_v1')) return null;
    return is_string($target) ? trim($target) : ''; // A malformed configured target cannot authorize fallback.
}

/** Null takes the established track. A core result, even an empty offer, is final. Read-only. */
function agent_update_core_decision(array $agent, array $au): ?array
{
    try {
        $target = agent_update_core_target($agent, $au);
        if ($target === null) return null;
        if ($target === '') return ['directive' => null, 'reason' => 'package_unavailable'];
        if (($au['fleet_wide'] ?? true) !== true && trim((string)($agent['target_version'] ?? '')) !== $target) {
            return ['directive' => null, 'reason' => 'not_selected'];
        }
        $current = (string)$agent['agent_version'];
        if (!version_compare($target, $current, '>')) return ['directive' => null, 'reason' => 'no_newer'];
        $stored = $agent['modules_json'] ?? null;
        $report = is_string($stored) ? json_decode($stored) : null;
        if (!is_array($report) || $report === []) return ['directive' => null, 'reason' => 'modules_unreported'];
        foreach ($report as $m) {
            if (!is_object($m) || !is_string($m->state ?? null)) return ['directive' => null, 'reason' => 'modules_unreported'];
            if ($m->state === 'blocked') return ['directive' => null, 'reason' => 'modules_blocked'];
        }
        $raw = cfg('installer_delivery', []);
        $c = mp_wp_core_load(APP_ROOT, $raw);
        mp_wp_require($c['versions']['agent'] === $target);
        $p = $c['packages']['core'];
        $limit = version_compare($current, MP_WP_CORE_CLIENT, '<') ? MP_WP_CORE_PREDECESSOR_LIMIT : MP_WP_CORE_LIMIT;
        if ($p['bytes'] >= $limit) return ['directive' => null, 'reason' => 'too_large'];
        fclose(mp_wp_core_open(APP_ROOT, $c['source_commit'], $p['bytes'], $p['sha256']));
        foreach ($c['modules'] as $module) mp_wp_core_module_check(APP_ROOT, $module, false);
        return ['directive' => mp_wp_core_directive($c, $raw, (string)cfg('base_url', '')), 'reason' => 'offer'];
    } catch (Throwable $e) { return ['directive' => null, 'reason' => 'package_unavailable']; }
}

/**
 * Resolve the auto-update directive for one agent row.
 * Eligible Windows computers with a configured core target use that track exclusively. Its
 * separate catalog, stored capabilities and module report govern the v2 package and signing policy.
 * The global target and template requirements above describe the v1 and single-MSI tracks.
 *
 * @param array $agentRow Needs 'os_name', 'update_held', 'agent_version' and 'target_version' (the per-device
 *                        override). On heartbeat the caller passes the freshly-reported version
 *                        as 'agent_version' (NOT the possibly-stale DB value).
 * @return array|null ['target_version','url','sha256','variant'] or null to advertise nothing.
 */
function resolve_agent_update(array $agentRow): ?array
{
    // Both the persisted policy and platform must be known. Legacy schema fails closed
    // for updates without preventing enrollment, heartbeat or unrelated work.
    if (!in_array($agentRow['update_held'] ?? null, [0, '0'], true)
        || mp_agent_platform($agentRow) !== 'windows') return null;
    $au = cfg('agent_update', []);
    if (!is_array($au) || empty($au['enabled'])) return null;   // master kill-switch

    $core = agent_update_core_decision($agentRow, $au);
    if ($core !== null) return $core['directive'];

    // The version of the currently-uploaded template (the latest available). Required: it is
    // what we advertise, and it matches the served MSI + its sha256.
    $target = trim((string)($au['target_version'] ?? ''));
    if ($target === '') return null;

    // Automatic unless the administrator explicitly selects canary mode. A code merge
    // does not publish a release: enabled, target, existing bytes and pin are still required.
    $fleetWide = ($au['fleet_wide'] ?? true) === true;
    $optInTarget = trim((string)($agentRow['target_version'] ?? ''));
    if (!$fleetWide && $optInTarget !== $target) return null;

    // Version-INCREASE-ONLY: advertise only when the target is newer than the agent's current.
    $current = (string)($agentRow['agent_version'] ?? '');
    if (!version_compare($target, $current === '' ? '0' : $current, '>')) return null;

    // Variant from config, validated against the known templates.
    $variant = (string)($au['variant'] ?? 'lite');
    if (!in_array($variant, ['lite', 'full'], true)) $variant = 'lite';

    // One published identity feeds both enrollment and updates. Old clients retain a single-MSI
    // bridge; only clients that implement prefetch receive detached media. A broken pinned catalog
    // does not silently fall back to whatever template happens to be on disk.
    try {
        $raw = cfg('installer_delivery', []);
        $catalog = null;
        if (is_array($raw) && array_key_exists('package_catalog_sha256', $raw)) {
            require_once __DIR__ . '/windows_package.php';
            $catalog = mp_wp_load(APP_ROOT, $raw);
        }
        if ($catalog !== null) {
            if ($catalog['versions']['agent'] !== $target) return null;
            $layout = version_compare($current, MP_WP_CLIENT_VERSION, '>=') ? 'modular' : 'embedded';
            $p = mp_wp_package($catalog, $layout, $variant);
            mp_wp_verify_files(APP_ROOT, $p);
            $base = rtrim((string)cfg('base_url', ''), '/');
            return ['target_version' => $target, 'url' => mp_wp_url($base, '/api/agent_update.php', $p, 'core'),
                'sha256' => $p['sha256'], 'variant' => $variant,
                'package' => mp_wp_wire($p, $base, '/api/agent_update.php'),
                'authenticode' => ['required' => true, 'expected_publisher' => $raw['expected_publisher'] ?? '8 West Ventures, LLC',
                    'allowed_thumbprints' => id_delivery_config($raw)['allowed_thumbprints']]];
        }
    } catch (Throwable $e) { return null; }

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
