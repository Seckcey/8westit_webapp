<?php
/**
 * RustDesk reliability helpers (server-side gates for the credential-repair and
 * controlled-update actions). Pulls in bootstrap via the including page.
 */
declare(strict_types=1);
require_once __DIR__ . '/capabilities.php';

/** Minimum Milepost agent version for the original controlled RustDesk update surface.
 *  Verified readiness repair has a stricter 1.21.3 floor below because it must prove
 *  relay, service, credential, and current ID together. */
function rustdesk_agent_min_version(): string
{
    return '1.6.0';
}

/**
 * True only when the reported agent version is well-formed (digits and dots,
 * 2–4 components) AND >= the minimum. Missing, empty, or malformed versions are
 * REJECTED — "unknown" must never pass a safety gate. This is the server-side
 * enforcement for controlled updates; UI button visibility is a courtesy, not the control.
 */
function rustdesk_agent_supported(?string $version): bool
{
    $v = trim((string)$version);
    if (!preg_match('/^\d+(\.\d+){1,3}$/', $v)) return false;
    return version_compare($v, rustdesk_agent_min_version(), '>=');
}

/** First Windows agent whose readiness "ok" proves private relay + running service +
 *  verified credential + current device ID, including bounded ID self-recovery. */
function rustdesk_readiness_repair_min_version(): string
{
    return (string)(mp_job_requirements()['rustdesk_refresh']['min_agent_version'] ?? '');
}

/** The destructive repair action must be able to satisfy the portal's current v3 contract. */
function rustdesk_readiness_repair_supported(?string $version): bool
{
    $v = trim((string)$version);
    $minimum = rustdesk_readiness_repair_min_version();
    if (!preg_match('/^\d+(\.\d+){1,3}$/D', $v)
        || !preg_match('/^\d+(\.\d+){1,3}$/D', $minimum)) return false;
    return version_compare($v, $minimum, '>=');
}
