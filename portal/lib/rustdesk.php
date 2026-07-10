<?php
/**
 * RustDesk reliability helpers (server-side gates for the credential-repair and
 * controlled-update actions). Pulls in bootstrap via the including page.
 */
declare(strict_types=1);

/** Minimum Milepost agent version that implements verified RustDesk credential
 *  provisioning (rustdesk_refresh repair) and hash-verified updates (rustdesk_update).
 *  Older agents either ignore these jobs or run the pre-verification code — the
 *  portal must never queue them there. */
function rustdesk_agent_min_version(): string
{
    return '1.6.0';
}

/**
 * True only when the reported agent version is well-formed (digits and dots,
 * 2–4 components) AND >= the minimum. Missing, empty, or malformed versions are
 * REJECTED — "unknown" must never pass a safety gate. This is the server-side
 * enforcement; UI button visibility is a courtesy, not the control.
 */
function rustdesk_agent_supported(?string $version): bool
{
    $v = trim((string)$version);
    if (!preg_match('/^\d+(\.\d+){1,3}$/', $v)) return false;
    return version_compare($v, rustdesk_agent_min_version(), '>=');
}
