<?php
/**
 * Immutable enrollment delivery — central library (Phase 1D).
 *
 * SINGLE SOURCE OF TRUTH for the immutable installation path:
 *   - delivery configuration normalization
 *   - two purpose-separated HMAC token types (deployment-share, immutable-install ticket)
 *   - URL-safe base64 helpers + domain-separated HMAC key derivation
 *   - deployment-row validity checks and installer-variant selection
 *   - installer path resolution + SHA-256/size metadata against the signing manifest
 *   - approved portal/base URL validation
 *   - Authorization-header extraction, safe filenames, no-store response headers
 *   - bootstrap CMD rendering
 *
 * DESIGN: this file is PURE. It does NOT require bootstrap.php, open a database, read config,
 * or emit output at include time. Every function takes explicit inputs (the app secret, a config
 * array, a deployment row, a file path) so the whole library is testable without a DB or web
 * server. Endpoints pass cfg()/db() values in; the token logic exists ONLY here (no second copy
 * in the public endpoints).
 *
 * SECURITY INVARIANTS:
 *   - The raw enrollment key never appears in a token, a generated URL, or a generated CMD.
 *   - Tokens are HMAC-SHA256 over a domain-separated subkey (never the raw app_secret).
 *   - The two token purposes are non-interchangeable; there is no generic "decode any token".
 *   - Verification is constant-time (hash_equals) and strict about version, purpose, fields,
 *     integers, timestamps, nonce shape, and maximum lifetime.
 */
declare(strict_types=1);

/** Domain-separation context for the immutable-enrollment subkey. Bump the vN on a key-format change. */
const ID_SUBKEY_CONTEXT   = 'milepost:immutable-enrollment:v1';
const ID_TOKEN_VERSION    = 1;
const ID_PURPOSE_SHARE    = 'deployment-share';
const ID_PURPOSE_INSTALL  = 'immutable-install';
const ID_TTL_DEFAULT      = 1800;   // 30 minutes
const ID_TTL_MIN          = 60;     // 1 minute floor
const ID_TTL_MAX          = 3600;   // 60 minute HARD ceiling
const ID_CLOCK_SKEW       = 120;    // seconds of tolerated future-issuance skew
const ID_NONCE_BYTES      = 16;     // 128-bit ticket nonce

/* ── URL-safe base64 (no padding) ─────────────────────────────────────────────────────────────── */

function id_b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/** Strict decode: rejects any character outside the URL-safe alphabet. Returns null on malformed input. */
function id_b64url_decode(string $s): ?string
{
    if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) return null;
    $pad = strlen($s) % 4;
    if ($pad === 1) return null; // never a valid base64 length
    $b64 = strtr($s, '-_', '+/') . str_repeat('=', $pad ? 4 - $pad : 0);
    $bin = base64_decode($b64, true);
    return $bin === false ? null : $bin;
}

/* ── Domain-separated subkey ──────────────────────────────────────────────────────────────────── */

/**
 * Derive the binary immutable-enrollment subkey from the server app secret. The raw app secret is
 * NEVER used directly for payload signing — only this HMAC-derived subkey is.
 */
function id_derive_subkey(string $appSecret): string
{
    return hash_hmac('sha256', ID_SUBKEY_CONTEXT, $appSecret, true);
}

/* ── Generic sign / open (INTERNAL — not purpose-aware) ───────────────────────────────────────── */

/** Sign a payload array. Returns `<b64url(json)>.<b64url(hmac)>`. Internal; callers use the typed makers. */
function id_sign_payload(string $subkey, array $payload): string
{
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $sig  = hash_hmac('sha256', $json, $subkey, true);
    return id_b64url_encode($json) . '.' . id_b64url_encode($sig);
}

/**
 * Verify and decode a token's envelope. INTERNAL: it deliberately does NOT inspect or return the
 * purpose, so it cannot be used as a "decode any token" primitive that enables purpose confusion.
 * The HMAC is recomputed over the exact received payload bytes; returns the decoded array or null.
 */
function id_open_payload(string $subkey, string $token): ?array
{
    if (!is_string($token) || $token === '' || substr_count($token, '.') !== 1) return null;
    [$p, $s] = explode('.', $token, 2);
    $json = id_b64url_decode($p);
    $sig  = id_b64url_decode($s);
    if ($json === null || $sig === null || strlen($sig) !== 32) return null;
    $expect = hash_hmac('sha256', $json, $subkey, true);
    if (!hash_equals($expect, $sig)) return null;
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

/** True only when $arr's keys are EXACTLY $keys (no missing, no unknown/extra fields). */
function id_keys_exact(array $arr, array $keys): bool
{
    if (count($arr) !== count($keys)) return false;
    foreach ($keys as $k) { if (!array_key_exists($k, $arr)) return false; }
    return true;
}

function id_is_pos_int($v): bool
{
    return is_int($v) && $v > 0;
}

/* ── A. Deployment-share token ────────────────────────────────────────────────────────────────── */

/**
 * Long-lived share token embedded in deployment links/QRs. Carries only version, purpose, and the
 * enrollment-key ROW ID — no raw key. It needs no expiry field because the authoritative row's
 * is_active/expires_at are rechecked on every use; it dies when the row is disabled, expires,
 * disappears, or when app_secret rotates.
 */
function id_make_share_token(string $subkey, int $rowId): string
{
    return id_sign_payload($subkey, ['v' => ID_TOKEN_VERSION, 'purpose' => ID_PURPOSE_SHARE, 'kid' => $rowId]);
}

/** Verify a share token. Returns the enrollment-key row id on success, or null. Strict, purpose-locked. */
function id_verify_share_token(string $subkey, string $token): ?int
{
    $d = id_open_payload($subkey, $token);
    if ($d === null) return null;
    if (!id_keys_exact($d, ['v', 'purpose', 'kid'])) return null;
    if ($d['v'] !== ID_TOKEN_VERSION) return null;
    if ($d['purpose'] !== ID_PURPOSE_SHARE) return null;
    if (!id_is_pos_int($d['kid'])) return null;
    return $d['kid'];
}

/* ── B. Short-lived install ticket ────────────────────────────────────────────────────────────── */

/**
 * Ticket issued (after a valid share token + passing deployment checks) for the bootstrap to fetch
 * the manifest and artifact. Carries version, purpose, row id, issued-at, expiry, and a random
 * nonce — no raw key. TTL is clamped to [60, 3600] seconds.
 */
function id_make_install_ticket(string $subkey, int $rowId, int $ttl, int $now, ?string $nonceBin = null): string
{
    $ttl   = max(ID_TTL_MIN, min(ID_TTL_MAX, $ttl));
    $nonce = id_b64url_encode($nonceBin ?? random_bytes(ID_NONCE_BYTES));
    return id_sign_payload($subkey, [
        'v'       => ID_TOKEN_VERSION,
        'purpose' => ID_PURPOSE_INSTALL,
        'kid'     => $rowId,
        'iat'     => $now,
        'exp'     => $now + $ttl,
        'nonce'   => $nonce,
    ]);
}

/**
 * Verify an install ticket at time $now. Returns the enrollment-key row id on success, or null.
 * Rejects: bad HMAC/encoding/JSON, unknown/missing fields, wrong version/purpose, non-int or
 * non-positive kid/iat/exp, malformed nonce, exp<=iat, lifetime > 60 min, expired tickets, and
 * tickets issued in the future beyond a small clock skew.
 */
function id_verify_install_ticket(string $subkey, string $token, int $now): ?int
{
    $d = id_open_payload($subkey, $token);
    if ($d === null) return null;
    if (!id_keys_exact($d, ['v', 'purpose', 'kid', 'iat', 'exp', 'nonce'])) return null;
    if ($d['v'] !== ID_TOKEN_VERSION) return null;
    if ($d['purpose'] !== ID_PURPOSE_INSTALL) return null;
    if (!id_is_pos_int($d['kid']) || !id_is_pos_int($d['iat']) || !id_is_pos_int($d['exp'])) return null;
    if (!is_string($d['nonce']) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $d['nonce'])) return null;
    $life = $d['exp'] - $d['iat'];
    if ($life <= 0 || $life > ID_TTL_MAX) return null;         // excessive or non-positive lifetime
    if ($now > $d['exp']) return null;                          // expired
    if ($d['iat'] > $now + ID_CLOCK_SKEW) return null;          // future-issued beyond skew
    return $d['kid'];
}

/* ── Authorization header extraction ──────────────────────────────────────────────────────────── */

/**
 * Extract the ticket from `Authorization: Milepost-Install <ticket>` ONLY. Never from query
 * parameters, form data, cookies, or an alternate header. Returns the raw ticket string or null.
 */
function id_extract_install_ticket(array $server): ?string
{
    $hdr = $server['HTTP_AUTHORIZATION'] ?? ($server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!is_string($hdr) || $hdr === '') return null;
    if (!preg_match('/^Milepost-Install\s+([A-Za-z0-9_.-]+)$/', trim($hdr), $m)) return null;
    return $m[1];
}

/* ── Delivery configuration ───────────────────────────────────────────────────────────────────── */

/** Normalize the installer_delivery config with safe defaults and the hard TTL ceiling. */
function id_delivery_config($raw): array
{
    $raw = is_array($raw) ? $raw : [];
    $mode = (($raw['mode'] ?? 'legacy') === 'immutable') ? 'immutable' : 'legacy'; // default legacy
    $ttl  = (int)($raw['install_ticket_ttl_seconds'] ?? ID_TTL_DEFAULT);
    if ($ttl <= 0) $ttl = ID_TTL_DEFAULT;
    $ttl  = max(ID_TTL_MIN, min(ID_TTL_MAX, $ttl));
    $thumbs = [];
    foreach ((array)($raw['allowed_thumbprints'] ?? []) as $t) {
        $n = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string)$t));
        if (strlen($n) === 40) $thumbs[] = $n;
    }
    return [
        'mode'                       => $mode,
        'install_ticket_ttl_seconds' => $ttl,
        'require_authenticode'       => (bool)($raw['require_authenticode'] ?? false),
        'expected_publisher'         => (string)($raw['expected_publisher'] ?? '8 West IT, LLC'),
        'allowed_thumbprints'        => array_values(array_unique($thumbs)),
    ];
}

function id_mode_is_immutable($raw): bool
{
    return id_delivery_config($raw)['mode'] === 'immutable';
}

/* ── Deployment row + variant ─────────────────────────────────────────────────────────────────── */

/** A deployment row is usable only when active and not past its (UTC) expiry. */
function id_row_is_valid(?array $row, int $now): bool
{
    if (!$row) return false;
    if ((int)($row['is_active'] ?? 0) !== 1) return false;
    $exp = $row['expires_at'] ?? null;
    if (!empty($exp)) {
        $t = strtotime((string)$exp . ' UTC');
        if ($t === false || $t < $now) return false;
    }
    return true;
}

/** Installer variant from the row's bundle_rustdesk flag (mirrors download.php / agent_update.php). */
function id_variant_for_row(array $row): string
{
    return ((int)($row['bundle_rustdesk'] ?? 1) === 1) ? 'full' : 'lite';
}

function id_installer_filename(string $variant): string
{
    return 'agent-template-' . $variant . '.msi';
}

/* ── Signing-manifest–anchored artifact resolution ────────────────────────────────────────────── */

/**
 * Find the signing-manifest record for a variant's installer, matched by FILENAME against a
 * first-party installer MSI (installer-lite-msi / installer-full-msi). Returns the manifest entry
 * or null. This is the authoritative check that the file we are about to serve is a known,
 * first-party, signable installer — not an arbitrary path.
 */
function id_manifest_installer_record(array $manifest, string $variant): ?array
{
    $want = id_installer_filename($variant);
    foreach (($manifest['artifacts'] ?? []) as $a) {
        if (($a['party'] ?? '') !== 'first-party') continue;
        if (($a['type'] ?? '') !== 'msi') continue;             // installers only, not versioned copies
        if (empty($a['signAfterPackaging'])) continue;          // must be a signable installer
        $base = basename((string)($a['pathTemplate'] ?? ''));
        if ($base === $want) return $a;
    }
    return null;
}

/**
 * Resolve the concrete installer path inside the trusted installers directory and confirm it is a
 * regular file that stays within that directory (no traversal / symlink escape). Returns the real
 * path or null. $installersDir is a server-trusted absolute directory (APP_ROOT/installers).
 */
function id_resolve_installer_path(string $installersDir, string $variant): ?string
{
    $filename = id_installer_filename($variant);
    if (!preg_match('/^agent-template-(lite|full)\.msi$/', $filename)) return null;
    $baseReal = realpath($installersDir);
    if ($baseReal === false) return null;
    $candidate = $baseReal . DIRECTORY_SEPARATOR . $filename;
    $real = realpath($candidate);
    if ($real === false) return null;
    if (!is_file($real)) return null;
    // Must remain within the trusted installers directory.
    $prefix = $baseReal . DIRECTORY_SEPARATOR;
    if (strncmp($real, $prefix, strlen($prefix)) !== 0) return null;
    return $real;
}

/** SHA-256 (lowercase hex) + byte size for a resolved artifact, or null if unreadable/empty. */
function id_artifact_meta(string $path): ?array
{
    if (!is_file($path)) return null;
    $size = filesize($path);
    if ($size === false || $size <= 0) return null;
    $sha = hash_file('sha256', $path);
    if ($sha === false) return null;
    return ['sha256' => strtolower($sha), 'bytes' => (int)$size];
}

/** Candidate locations for the signing manifest: bundled with the portal (production) or repo layout (dev/CI). */
function id_signing_manifest_candidates(string $appRoot): array
{
    return [
        $appRoot . '/installers/signing-manifest.json',        // bundled with the portal deployment
        $appRoot . '/../agent/signing/signing-manifest.json',  // repository layout (dev / CI)
    ];
}

/** Read the first candidate that exists and parses into a manifest with an artifacts array; else null. */
function id_read_signing_manifest(array $candidates): ?array
{
    foreach ($candidates as $p) {
        if (is_string($p) && is_file($p)) {
            $j = json_decode((string)file_get_contents($p), true);
            if (is_array($j) && isset($j['artifacts']) && is_array($j['artifacts'])) return $j;
        }
    }
    return null;
}

/* ── Manifest response assembly (pure, fully validated) ───────────────────────────────────────── */

/**
 * Build + validate the JSON body the manifest endpoint returns to the bootstrap. Returns the
 * response array, or null if ANY field is invalid (fail closed before emitting JSON). The artifact
 * URL must be https and same-origin as the portal; the key must be 64-hex; sha 64-hex; bytes > 0;
 * variant known.
 */
function id_manifest_response(string $enrollmentKey, string $artifactUrl, string $sha256, int $bytes,
                              string $variant, string $portalUrl, array $deliveryCfg): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $enrollmentKey)) return null;
    if (!id_is_https_url($portalUrl)) return null;
    if (!id_is_https_url($artifactUrl) || !id_same_origin($portalUrl, $artifactUrl)) return null;
    if (!preg_match('/^[a-f0-9]{64}$/', $sha256)) return null;
    if ($bytes <= 0) return null;
    if (!in_array($variant, ['lite', 'full'], true)) return null;

    return [
        'enrollment_key' => $enrollmentKey,
        'artifact_url'   => $artifactUrl,
        'sha256'         => $sha256,
        'bytes'          => $bytes,
        'variant'        => $variant,
        'portal_url'     => $portalUrl,
        'authenticode'   => [
            'required'            => (bool)$deliveryCfg['require_authenticode'],
            'expected_publisher'  => (string)$deliveryCfg['expected_publisher'],
            'allowed_thumbprints' => array_values($deliveryCfg['allowed_thumbprints']),
        ],
    ];
}

/* ── Approved URL validation ──────────────────────────────────────────────────────────────────── */

/** An https:// URL with a host and no credentials/fragment. */
function id_is_https_url(string $url): bool
{
    $p = parse_url($url);
    if (!is_array($p)) return false;
    if (($p['scheme'] ?? '') !== 'https') return false;
    if (empty($p['host'])) return false;
    if (isset($p['user']) || isset($p['pass'])) return false;
    return true;
}

/** True when $url is https and shares the exact host (same origin) as the approved base URL. */
function id_same_origin(string $base, string $url): bool
{
    if (!id_is_https_url($base) || !id_is_https_url($url)) return false;
    $b = parse_url($base);
    $u = parse_url($url);
    return strcasecmp((string)$b['host'], (string)$u['host']) === 0
        && ((int)($b['port'] ?? 443)) === ((int)($u['port'] ?? 443));
}

/* ── Filenames + response headers ─────────────────────────────────────────────────────────────── */

function id_slug(string $s): string
{
    $s = preg_replace('/[^A-Za-z0-9]+/', '-', $s);
    return trim((string)$s, '-') ?: 'Client';
}

/** Safe download filename for the generated bootstrap CMD. */
function id_bootstrap_filename(string $clientName): string
{
    return '8West-' . id_slug($clientName) . '-Install.cmd';
}

/** No-store, defensive headers shared by the immutable endpoints. */
function id_no_store_headers(): array
{
    return [
        'Cache-Control: no-store, private',
        'Pragma: no-cache',
        'X-Content-Type-Options: nosniff',
        'Referrer-Policy: no-referrer',
    ];
}

/* ── Bootstrap CMD rendering ──────────────────────────────────────────────────────────────────── */

/**
 * Render the downloadable .cmd that bootstraps the install. The CMD carries ONLY the short-lived
 * ticket and the non-secret HTTPS portal URL — never the enrollment key, an artifact filesystem
 * path, a signer secret, or a URL-embedded authorization token. The bootstrap PowerShell
 * ($ps1Content, read from portal/resources/immutable_installer_bootstrap.ps1) is base64-embedded,
 * decoded to a temp file at runtime, and removed after it runs.
 *
 * Ticket and portal are passed to PowerShell via CMD environment variables (read as $env:MP_*),
 * never interpolated into the PowerShell command string, so neither can inject.
 */
function id_render_bootstrap_cmd(string $ps1Content, string $portalBaseUrl, string $ticket): string
{
    // Defensive: refuse to render with a non-https portal or a malformed ticket.
    if (!id_is_https_url($portalBaseUrl)) {
        throw new InvalidArgumentException('portal base URL must be https');
    }
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $ticket)) {
        throw new InvalidArgumentException('ticket has an unexpected shape');
    }
    $b64 = base64_encode($ps1Content); // standard base64 is CMD-safe (A-Za-z0-9+/=)
    $chunks = str_split($b64, 6000);   // stay well under the ~8191 CMD line limit

    $lines = [];
    $lines[] = '@echo off';
    $lines[] = 'setlocal';
    $lines[] = 'set "MP_PORTAL=' . $portalBaseUrl . '"';
    $lines[] = 'set "MP_TICKET=' . $ticket . '"';
    $lines[] = 'set "MP_B64="';
    foreach ($chunks as $c) {
        $lines[] = 'set "MP_B64=%MP_B64%' . $c . '"';
    }
    // Decode the embedded bootstrap to a unique temp .ps1, run it with the ticket/portal from the
    // environment, and always remove it. -ExecutionPolicy Bypass is scoped to this one process.
    $ps = '$ErrorActionPreference=' . "'Stop';"
        . '$p=Join-Path $env:TEMP (\'mp-ib-\'+[guid]::NewGuid().ToString(\'N\')+\'.ps1\');'
        . '[IO.File]::WriteAllBytes($p,[Convert]::FromBase64String($env:MP_B64));'
        . 'try{& $p -PortalBaseUrl $env:MP_PORTAL -Ticket $env:MP_TICKET}'
        . 'finally{Remove-Item $p -Force -ErrorAction SilentlyContinue}';
    $lines[] = 'powershell -NoProfile -ExecutionPolicy Bypass -Command "' . $ps . '"';
    $lines[] = 'set "MP_B64="';
    $lines[] = 'set "MP_TICKET="';
    $lines[] = 'endlocal';
    // CRLF: this is a Windows .cmd.
    return implode("\r\n", $lines) . "\r\n";
}
