<?php
/**
 * Milepost — compatibility redirect for the RETIRED root-level metrics_history.php.
 *
 * WHY THIS FILE EXISTS. A Milepost telemetry endpoint was mistakenly extracted to the 8westit.com MARKETING
 * root on 2026-06-30. It never worked there: its line 23 did `require_once __DIR__ . '/../lib/render.php'`,
 * which from the marketing root resolves to `public_html/lib/render.php` — a directory that has never
 * existed — so every request fataled and returned HTTP 500 with an empty body. It was therefore never an
 * active database-backed endpoint, and it never depended on the root `lib/` or `config/` trees.
 *
 * The canonical endpoint is https://support.8westit.com/metrics_history.php (session-authed, 401 to
 * anonymous callers). This file preserves the old URL rather than leaving a 500 behind, in case anything
 * ever bookmarked it.
 *
 * DELIBERATELY INERT. It loads NO bootstrap, NO config.php, NO lib, opens NO database connection, starts NO
 * session, reads no secret, and logs nothing. It is pure input validation plus one Location header — so it
 * cannot leak data even though it sits on the public marketing domain.
 *
 * NOT AN OPEN REDIRECT. The target host is a hardcoded constant; no part of it ever comes from input. Only
 * a positive integer `id` and a whitelisted `range` survive; every other parameter is discarded. No input
 * is ever echoed, so nothing is reflected.
 */
declare(strict_types=1);

/** The sole redirect target. A constant — never built from, or influenced by, request input. */
const MP_CANONICAL_METRICS_HISTORY = 'https://support.8westit.com/metrics_history.php';

/** The canonical endpoint's whitelisted ranges (portal/public/metrics_history.php). */
const MP_ALLOWED_RANGES = ['6h', '24h', '7d'];

/**
 * Build the canonical URL from a request's GET array, keeping ONLY what the canonical endpoint accepts.
 * Pure: no I/O, no globals, no side effects — which is what makes it hermetically testable.
 */
function mp_metrics_history_target(array $get): string
{
    $q = [];

    // `id` — positive integers only. Rejects 0, negatives, floats, "1abc", arrays, and anything non-scalar.
    $rawId = $get['id'] ?? null;
    if (is_int($rawId) || is_string($rawId)) {
        $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $q['id'] = $id;
        }
    }

    // `range` — exact whitelist match only. An unknown value is dropped, not passed through: the canonical
    // endpoint already defaults to 24h, so silently forwarding junk would only invite reflection.
    $rawRange = $get['range'] ?? null;
    if (is_string($rawRange) && in_array($rawRange, MP_ALLOWED_RANGES, true)) {
        $q['range'] = $rawRange;
    }

    // Every other parameter is discarded by construction — $q only ever holds the two keys above.
    return MP_CANONICAL_METRICS_HISTORY . ($q === [] ? '' : '?' . http_build_query($q));
}

// CLI seam: under the CLI SAPI this file only DEFINES the function, so the hermetic test can require it
// without emitting headers. Inert on the web — the web path below always runs.
if (PHP_SAPI === 'cli') {
    return;
}

header('Location: ' . mp_metrics_history_target($_GET), true, 301);
header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=utf-8');
exit;
