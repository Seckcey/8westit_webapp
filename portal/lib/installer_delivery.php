<?php
/**
 * Immutable enrollment delivery — central library (Phase 1D).
 *
 * SINGLE SOURCE OF TRUTH for the immutable installation path:
 *   - delivery configuration normalization
 *   - purpose-separated HMACs for deployment shares, install tickets and named MSI enrollment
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
 *   - Share links, install tickets and MSI enrollment tokens are non-interchangeable.
 *   - Verification is constant-time (hash_equals) and strict about version, purpose, fields,
 *     integers, timestamps, nonce shape, and maximum lifetime.
 */
declare(strict_types=1);

/** Domain-separation context for the immutable-enrollment subkey. Bump the vN on a key-format change. */
const ID_SUBKEY_CONTEXT   = 'milepost:immutable-enrollment:v1';
const ID_TOKEN_VERSION    = 1;
const ID_PURPOSE_SHARE    = 'deployment-share';
const ID_PURPOSE_INSTALL  = 'immutable-install';
const ID_TTL_DEFAULT      = 14400;  // 4 hours: allows download, transfer, UAC, and endpoint setup
const ID_TTL_MIN          = 60;     // 1 minute floor
const ID_TTL_MAX          = 14400;  // 4 hour HARD ceiling
const ID_CLOCK_SKEW       = 120;    // seconds of tolerated future-issuance skew
const ID_NONCE_BYTES      = 16;     // 128-bit ticket nonce

/** Direct-MSI enrollment tokens use a separate subkey from share links and install tickets. */
const MP_ET_FORM = 'k([1-9a-z][0-9a-z]{0,6})-([0-9a-hjkmnp-tv-z]{26})';
const MP_ET_MAX_ID = 4294967295;

function mp_et_subkey(string $appSecret): ?string
{
    return id_app_secret_ok($appSecret) ? hash_hmac('sha256', 'milepost:msi-enroll-token:subkey:v1', $appSecret, true) : null;
}

function mp_et_form_id(string $token): ?int
{
    if (strlen($token) > 35 || !preg_match('/\A'.MP_ET_FORM.'\z/', strtolower($token), $parts)) return null;
    $id = intval($parts[1], 36);
    return $id <= MP_ET_MAX_ID ? $id : null;
}

function mp_et_make(string $appSecret, int $id): ?string
{
    $key = mp_et_subkey($appSecret);
    if ($key === null || $id < 1 || $id > MP_ET_MAX_ID) return null;
    $digest = hash_hmac('sha256', 'milepost:msi-enroll-token:v1:'.$id, $key, true);
    $alphabet = '0123456789abcdefghjkmnpqrstvwxyz';
    $mac = '';
    $bits = $buffer = $byte = 0;
    for ($i = 0; $i < 26; ++$i) {
        if ($bits < 5) {
            $buffer = ($buffer << 8) | ord($digest[$byte++]);
            $bits += 8;
        }
        $bits -= 5;
        $mac .= $alphabet[$buffer >> $bits];
        $buffer &= (1 << $bits) - 1;
    }
    return 'k'.base_convert((string)$id, 10, 36).'-'.$mac;
}

function mp_et_verify(string $appSecret, string $token): ?int
{
    $id = mp_et_form_id($token);
    if ($id === null) return null;
    $expected = mp_et_make($appSecret, $id);
    return $expected !== null && hash_equals($expected, strtolower($token)) ? $id : null;
}

function mp_et_filename(string $appSecret, int $id, string $client): ?string
{
    $token = mp_et_make($appSecret, $id);
    $slug = trim(substr(id_slug($client), 0, 40), '-');
    return $token === null ? null : 'Milepost-'.($slug === '' ? 'Client' : $slug).'-'.$token.'.msi';
}

function mp_et_from_authorization(array $server): ?string
{
    $header = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($header) || !preg_match('/\AMilepost-Enroll-Token[ \t]+([^ \t]{29,35})\z/i', $header, $parts)) return null;
    return mp_et_form_id($parts[1]) === null ? null : strtolower($parts[1]);
}

function mp_et_redact(string $value, ?string $presentedToken = null): string
{
    if ($presentedToken !== null) $value = str_ireplace($presentedToken, '[redacted]', $value);
    return preg_replace('/'.MP_ET_FORM.'/i', '[redacted]', $value);
}

function mp_et_attempt(string $appSecret, int $id, string $uid): ?string
{
    $key = mp_et_subkey($appSecret);
    if ($key === null || $id < 1 || $id > MP_ET_MAX_ID) return null;
    return substr(hash_hmac('sha256', 'funnel:key:v1:'.$id, $key), 0, 6)
        .substr(hash_hmac('sha256', 'funnel:device:v1:'.$id.':'.strtolower($uid), $key), 0, 10);
}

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
 * nonce — no raw key. TTL is clamped to [60, 14400] seconds.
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
 * non-positive kid/iat/exp, malformed nonce, exp<=iat, lifetime > 4 hours, expired tickets, and
 * tickets issued in the future beyond a small clock skew.
 */
function id_verify_install_ticket(string $subkey, string $token, int $now): ?int
{
    $d = id_install_ticket_claims($subkey, $token);
    if ($d === null) return null;
    if ($now >= $d['exp']) return null;                         // expiry is exclusive
    if ($d['iat'] > $now + ID_CLOCK_SKEW) return null;
    return $d['kid'];
}

/** Authentic install claims without the clock checks. Does not authorize delivery or enrollment. */
function id_install_ticket_claims(string $subkey, string $token): ?array
{
    $d = id_open_payload($subkey, $token);
    if ($d === null) return null;
    if (!id_keys_exact($d, ['v', 'purpose', 'kid', 'iat', 'exp', 'nonce'])) return null;
    if ($d['v'] !== ID_TOKEN_VERSION) return null;
    if ($d['purpose'] !== ID_PURPOSE_INSTALL) return null;
    if (!id_is_pos_int($d['kid']) || !id_is_pos_int($d['iat']) || !id_is_pos_int($d['exp'])) return null;
    // Nonce must be the exact shape the maker emits: URL-safe base64 of exactly ID_NONCE_BYTES bytes.
    if (!is_string($d['nonce']) || !preg_match('/^[A-Za-z0-9_-]+$/', $d['nonce'])) return null;
    $nb = id_b64url_decode($d['nonce']);
    if ($nb === null || strlen($nb) !== ID_NONCE_BYTES) return null;
    $life = $d['exp'] - $d['iat'];
    if ($life <= 0 || $life > ID_TTL_MAX) return null;         // excessive or non-positive lifetime
    return ['kid'=>$d['kid'], 'iat'=>$d['iat'], 'exp'=>$d['exp'], 'nonce'=>$nb];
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
        'expected_publisher'         => (string)($raw['expected_publisher'] ?? '8 West Ventures, LLC'),
        'allowed_thumbprints'        => array_values(array_unique($thumbs)),
    ];
}

/**
 * A downloaded Windows bootstrap is commonly moved to a different laptop before it runs. Preserve
 * that four-hour transfer window when an existing production config still carries the former
 * 30-minute sample value. The normal hard ceiling remains authoritative.
 */
function id_windows_transfer_ticket_ttl($raw): int
{
    $configured = id_delivery_config($raw)['install_ticket_ttl_seconds'];
    return min(ID_TTL_MAX, max(ID_TTL_DEFAULT, $configured));
}

function id_mode_is_immutable($raw): bool
{
    return id_delivery_config($raw)['mode'] === 'immutable';
}

/**
 * Immutable mode must fail closed on an empty, too-short, or still-sample `app_secret` — token security
 * depends entirely on it. Callers must NEVER print or log the secret; this returns a bool only.
 */
function id_app_secret_ok($secret): bool
{
    if (!is_string($secret)) return false;
    $s = trim($secret);
    if (strlen($s) < 32) return false;
    // Reject the shipped placeholder(s) from config.sample.php.
    $placeholders = ['CHANGE_ME_64_HEX_CHARS', 'CHANGE_ME_64_HEX', 'CHANGE_ME_STRONG_PASSWORD'];
    foreach ($placeholders as $p) { if (stripos($s, $p) !== false) return false; }
    return true;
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

/* ── Release-specific artifact EVIDENCE (the runtime trust anchor) ─────────────────────────────────
 *
 * The signing manifest is policy/classification only — it has filenames and signing policy but NO
 * release-specific size/SHA. Immutable delivery must consume a RELEASE evidence record generated by
 * the signing/release process, and verify the actual installer against it. The endpoints never
 * self-compute a digest and advertise that same digest as the sole trust check.
 */
const ID_EVIDENCE_KIND = 'milepost-immutable-artifact-evidence';

/** Where the release evidence file is placed (in the trusted installers dir) at activation time. */
function id_artifact_evidence_candidates(string $appRoot): array
{
    return [$appRoot . '/installers/immutable-artifact-evidence.json'];
}

/** True only when the release evidence envelope has the same strict shape the live manifest accepts. */
function id_validate_artifact_evidence($evidence): bool
{
    return is_array($evidence)
        && ($evidence['kind'] ?? '') === ID_EVIDENCE_KIND
        && is_string($evidence['schemaVersion'] ?? null)
        && ($evidence['schemaVersion'] ?? '') !== ''
        && isset($evidence['artifacts'])
        && is_array($evidence['artifacts']);
}

/** Read the release evidence file. Returns the parsed structure only if it is well-formed; else null. */
function id_read_artifact_evidence(array $candidates): ?array
{
    foreach ($candidates as $p) {
        if (is_string($p) && is_file($p)) {
            $j = json_decode((string)file_get_contents($p), true);
            if (id_validate_artifact_evidence($j)) return $j;
            return null; // present but malformed → fail closed (do not fall through to a weaker source)
        }
    }
    return null;
}

/** True only if a single evidence RECORD is internally well-formed (strict types). */
function id_validate_evidence_record($r): bool
{
    if (!is_array($r)) return false;
    $variant = $r['variant'] ?? null;
    if (!in_array($variant, ['lite', 'full'], true)) return false;
    if (($r['filename'] ?? null) !== id_installer_filename($variant)) return false;
    if (!isset($r['sizeBytes']) || !is_int($r['sizeBytes']) || $r['sizeBytes'] <= 0) return false;
    if (!is_string($r['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $r['sha256'])) return false;
    $sig = $r['signature'] ?? null;
    if (!is_array($sig)) return false;
    foreach (['status', 'signerSubject', 'thumbprint', 'digestAlgorithm'] as $k) {
        if (!array_key_exists($k, $sig) || !is_string($sig[$k])) return false;
    }
    if (!array_key_exists('timestamp', $sig)) return false; // may be null
    return true;
}

/** Return the single evidence record for a variant, or null on missing / duplicate / malformed. */
function id_evidence_record_for_variant(array $evidence, string $variant): ?array
{
    $found = [];
    foreach (($evidence['artifacts'] ?? []) as $r) {
        if (is_array($r) && ($r['variant'] ?? null) === $variant) $found[] = $r;
    }
    if (count($found) !== 1) return null;          // missing or duplicate
    if (!id_validate_evidence_record($found[0])) return null;
    return $found[0];
}

/** The actual installer must match the evidence record's filename, size, and SHA-256 exactly. */
/**
 * Compare what is ON DISK against what vouches for it. PURE. Returns findings; [] means healthy.
 *
 * WHY THIS EXISTS. On 2026-08-06 the MSIs in the trusted installers directory were replaced and
 * `immutable-artifact-evidence.json` was not regenerated. `installer_manifest.php` then refused
 * EVERY agent installation for about 37 hours with a bare "unauthorized", and it was found only when
 * an install failed in front of a client. Nothing was watching, because the installers directory
 * sits outside the deploy workflow: those files are placed by hand and can fall out of step
 * silently. Separately, `config.php` stayed pinned to a version the served templates no longer
 * matched, so agent self-update failed its hash check on every opt-in — the same class of drift, a
 * different pair of things disagreeing.
 *
 * So this checks BOTH pairs: artifact vs evidence, and artifact vs the config release pin. It
 * decides nothing and repairs nothing — regenerating evidence to match whatever is sitting there
 * would bless an unverified artifact and defeat the entire check.
 *
 * @param array $evidence decoded immutable-artifact-evidence.json (empty/garbage is itself a finding)
 * @param array $pins     variant => expected sha256, from agent_update.expected_sha256 (absent is fine)
 * @param array $actual   variant => ['filename' =>, 'bytes' =>, 'sha256' =>] measured on disk
 */
function id_drift_findings(array $evidence, array $pins, array $actual): array
{
    $findings = [];
    // Use the exact same envelope validation as installer_manifest.php. A file that the live installer
    // refuses must never be described as healthy by the drift monitor.
    if (!id_validate_artifact_evidence($evidence)) {
        return [['variant' => '*', 'kind' => 'evidence_unreadable',
                 'detail' => 'the artifact evidence file is missing or its envelope is malformed']];
    }
    $records = $evidence['artifacts'];

    foreach (['full', 'lite'] as $variant) {
        // Collect ALL records for the variant. Taking the first silently blesses whichever happens to
        // be first in an ambiguous evidence file; refusing to interpret it is the honest answer.
        $matches = [];
        foreach ($records as $r) {
            if (is_array($r) && (string)($r['variant'] ?? '') === $variant) $matches[] = $r;
        }
        if (count($matches) > 1) {
            $findings[] = ['variant' => $variant, 'kind' => 'evidence_ambiguous',
                'detail' => 'the evidence file describes this variant ' . count($matches) . ' times — '
                    . 'refusing to choose between them'];
            continue;
        }
        $rec = $matches[0] ?? null;
        $act = $actual[$variant] ?? null;

        if ($rec === null) {
            $findings[] = ['variant' => $variant, 'kind' => 'evidence_missing',
                           'detail' => 'no evidence record describes this variant'];
            continue;
        }
        // installer_manifest.php accepts a record only through this strict validator (exact filename,
        // integer positive size, lowercase SHA-256, and complete signature evidence). Reuse it here so
        // a type-coerced or signature-less record cannot match the bytes and produce a false healthy.
        if (!id_validate_evidence_record($rec)) {
            $findings[] = ['variant' => $variant, 'kind' => 'evidence_malformed',
                'detail' => 'the evidence record is malformed and would be refused by installer_manifest'];
            continue;
        }
        if (!is_array($act)) {
            $findings[] = ['variant' => $variant, 'kind' => 'artifact_missing',
                           'detail' => 'evidence describes this variant but no installer is on disk'];
            continue;
        }

        if (!id_evidence_matches_actual($rec, (string)$act['filename'], (int)$act['bytes'], (string)$act['sha256'])) {
            $findings[] = ['variant' => $variant, 'kind' => 'evidence_mismatch',
                'detail' => 'installer on disk does not match its evidence record — expected '
                    . (int)($rec['sizeBytes'] ?? 0) . ' bytes / ' . substr((string)($rec['sha256'] ?? '(none)'), 0, 16)
                    . '…, found ' . (int)$act['bytes'] . ' bytes / ' . substr((string)$act['sha256'], 0, 16) . '…'];
            continue;   // one finding per variant: the pin comparison below would just restate it
        }

        // A variant with NO pin is not drift — agent_update need not pin every variant. But a pin that
        // EXISTS and is blank is a BROKEN pin, and silently skipping it is how this reported healthy
        // while self-update failed its hash check on every opt-in. A half-edited config during a
        // release is exactly when the check should be loudest.
        if (array_key_exists($variant, $pins) && trim((string)$pins[$variant]) === '') {
            $findings[] = ['variant' => $variant, 'kind' => 'pin_blank',
                'detail' => 'agent_update.expected_sha256 exists for this variant but is empty — '
                    . 'self-update cannot verify the artifact it downloads'];
            continue;
        }
        $pin = isset($pins[$variant]) ? strtolower(trim((string)$pins[$variant])) : '';
        if ($pin !== '' && $pin !== strtolower((string)$act['sha256'])) {
            $findings[] = ['variant' => $variant, 'kind' => 'pin_mismatch',
                'detail' => 'agent_update.expected_sha256 does not match the installer on disk — '
                    . 'self-update will fail its hash check for every device that opts in'];
        }
    }
    return $findings;
}

function id_evidence_matches_actual(array $record, string $actualFilename, int $actualBytes, string $actualSha): bool
{
    // Null-coalesced on purpose: a MALFORMED evidence record (a missing filename/size/sha) used to
    // raise PHP warnings from here, and this function is on the live enrollment path, so those
    // warnings would land in the production log during a real install. Every default is the
    // fail-closed one — an absent field can never match, so the verdict is unchanged.
    if (($record['filename'] ?? null) !== $actualFilename) return false;
    if ((int)($record['sizeBytes'] ?? 0) !== $actualBytes) return false;
    return hash_equals(strtolower((string)($record['sha256'] ?? '')), strtolower($actualSha));
}

/** Compare release signing evidence with the policy sent to Windows. This does not replace Windows
 * cryptographic verification: the drift check also binds this evidence to the actual MSI bytes. */
function id_signing_policy_findings(array $evidence, array $deliveryCfg): array
{
    $cfg = id_delivery_config($deliveryCfg);
    if (!$cfg['require_authenticode']) return [];
    $publisher = $cfg['expected_publisher'];
    if (trim($publisher) === '' || $cfg['allowed_thumbprints'] === []) {
        return [['variant' => '*', 'kind' => 'signing_policy_incomplete',
            'detail' => 'required installer signing policy lacks a publisher or valid certificate pin']];
    }
    $findings = [];
    foreach (['full', 'lite'] as $variant) {
        $record = id_evidence_record_for_variant($evidence, $variant);
        // The artifact/evidence drift check already reports absent, ambiguous or malformed records.
        if ($record === null) continue;
        $signature = $record['signature'];
        if ($signature['status'] !== 'Valid') {
            $kind = 'signature_not_valid';
            $detail = 'release evidence does not attest a valid installer signature';
        } elseif (stripos($signature['signerSubject'], $publisher) === false) {
            $kind = 'publisher_mismatch';
            $detail = 'release signer does not match installer_delivery.expected_publisher';
        } elseif (!in_array(strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $signature['thumbprint'])), $cfg['allowed_thumbprints'], true)) {
            $kind = 'signer_pin_mismatch';
            $detail = 'installer_delivery.allowed_thumbprints rejects this release certificate; fresh Windows installation will fail';
        } else {
            continue;
        }
        $findings[] = ['variant' => $variant, 'kind' => $kind, 'detail' => $detail];
    }
    return $findings;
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
    // The artifact URL must be EXACTLY the immutable artifact endpoint on the trusted portal base.
    if ($artifactUrl !== rtrim($portalUrl, '/') . '/installer_artifact.php') return null;
    if (!preg_match('/^[a-f0-9]{64}$/', $sha256)) return null;
    if ($bytes <= 0) return null;
    if (!in_array($variant, ['lite', 'full'], true)) return null;
    // When Authenticode is required, the policy must be COMPLETE, or the manifest is refused (fail closed):
    // a non-blank publisher AND at least one valid 40-hex thumbprint.
    if (!empty($deliveryCfg['require_authenticode'])) {
        if (trim((string)$deliveryCfg['expected_publisher']) === '') return null;
        $thumbs = array_filter((array)$deliveryCfg['allowed_thumbprints'], static function ($t) {
            return is_string($t) && preg_match('/^[0-9A-F]{40}$/', $t);
        });
        if (count($thumbs) < 1) return null;
    }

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

/** A portal base URL is safe to place in a generated .cmd only if it is https AND uses no CMD
 *  metacharacters. Anything else is refused (fail closed) rather than escaped ad hoc. */
function id_portal_url_is_cmd_safe(string $url): bool
{
    if (!id_is_https_url($url)) return false;
    // https://host[:port][/path] with only unreserved URL characters — no % & < > | ^ " ( ) ! space etc.
    return (bool)preg_match('#^https://[A-Za-z0-9.\-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~/\-]*)?$#', $url);
}

/** Per-chunk length of the embedded base64. Kept well under CMD's ~8191 expanded-line limit. */
const ID_CMD_CHUNK = 4000;

/**
 * PowerShell 5.1 source executed only by the trusted elevated PowerShell process.
 *
 * The unelevated trusted PowerShell caller replaces the fixed placeholders with the base64 path,
 * SHA-256 of one locked snapshot of the complete downloaded CMD, and the renderer-pinned SHA-256 of
 * its exact inert payload suffix. The elevated process then opens that path once with sharing that
 * denies write/delete, verifies both bindings, and parses the portal, ticket, and bootstrap from those
 * exact in-memory payload bytes. It never asks elevated cmd.exe to reopen or execute the user-writable
 * batch file.
 */
function id_elevated_handoff_source(): string
{
    return <<<'MP_ELEVATED_POWERSHELL'
$ErrorActionPreference='Stop'
$handoffStage='binding'
$handoffCode=201
$self=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('__MP_SELF_B64__'))
$expectFile='__MP_EXPECT_FILE_SHA__'
$expectPayload='__MP_EXPECT_PAYLOAD_SHA__'
try {
    if ([string]::IsNullOrWhiteSpace($self) -or
        $expectFile -notmatch '^[0-9a-f]{64}$' -or
        $expectPayload -notmatch '^[0-9a-f]{64}$') {
        throw 'invalid handoff binding'
    }
    $handoffStage='source_read'
    $handoffCode=202
    $stream=[IO.File]::Open($self,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
    try {
        if ($stream.Length -lt 1 -or $stream.Length -gt 1048576) { throw 'invalid handoff size' }
        $bytes=New-Object byte[] ([int]$stream.Length)
        $offset=0
        while ($offset -lt $bytes.Length) {
            $read=$stream.Read($bytes,$offset,$bytes.Length-$offset)
            if ($read -le 0) { throw 'short handoff read' }
            $offset += $read
        }
    } finally {
        $stream.Dispose()
    }
    $lineEnd=[Array]::IndexOf($bytes,[byte]10)
    if ($lineEnd -lt 1 -or $bytes[$lineEnd-1] -ne 13 -or $lineEnd+1 -ge $bytes.Length) {
        throw 'invalid handoff layout'
    }
    $payloadOffset=$lineEnd+1
    $payloadLength=$bytes.Length-$payloadOffset
    $handoffStage='source_digest'
    $handoffCode=203
    $hasher=[Security.Cryptography.SHA256]::Create()
    try {
        $actualFile=([BitConverter]::ToString($hasher.ComputeHash($bytes))).Replace('-','').ToLowerInvariant()
    } finally {
        $hasher.Dispose()
    }
    $hasher=[Security.Cryptography.SHA256]::Create()
    try {
        $actualPayload=([BitConverter]::ToString(
            $hasher.ComputeHash($bytes,$payloadOffset,$payloadLength))).Replace('-','').ToLowerInvariant()
    } finally {
        $hasher.Dispose()
    }
    if (-not [string]::Equals($actualFile,$expectFile,[StringComparison]::Ordinal) -or
        -not [string]::Equals($actualPayload,$expectPayload,[StringComparison]::Ordinal)) {
        throw 'handoff digest mismatch'
    }

    $handoffStage='payload_records'
    $handoffCode=204
    $payloadText=[Text.Encoding]::UTF8.GetString($bytes,$payloadOffset,$payloadLength)
    $lines=$payloadText -split '\r?\n'
    $portalPrefix='::MP_PORTAL_B64:'
    $ticketPrefix='::MP_TICKET_B64:'
    $scriptPrefix='::MP_SCRIPT_B64:'
    $portalRows=@($lines | Where-Object { $_.StartsWith($portalPrefix,[StringComparison]::Ordinal) })
    $ticketRows=@($lines | Where-Object { $_.StartsWith($ticketPrefix,[StringComparison]::Ordinal) })
    $scriptRows=@($lines | Where-Object { $_.StartsWith($scriptPrefix,[StringComparison]::Ordinal) })
    if ($portalRows.Count -ne 1 -or $ticketRows.Count -ne 1 -or $scriptRows.Count -lt 1) {
        throw 'invalid handoff records'
    }
    $portal64=$portalRows[0].Substring($portalPrefix.Length)
    $ticket64=$ticketRows[0].Substring($ticketPrefix.Length)
    if ($portal64 -notmatch '^[A-Za-z0-9+/]+={0,2}$' -or
        $ticket64 -notmatch '^[A-Za-z0-9+/]+={0,2}$') {
        throw 'invalid handoff data'
    }
    $builder=New-Object Text.StringBuilder
    foreach ($row in $scriptRows) {
        $part=$row.Substring($scriptPrefix.Length)
        if ($part.Length -lt 1 -or $part.Length -gt 4000 -or $part -notmatch '^[A-Za-z0-9+/]+={0,2}$') {
            throw 'invalid handoff script record'
        }
        [void]$builder.Append($part)
    }
    $handoffStage='bootstrap_decode'
    $handoffCode=205
    $portal=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($portal64))
    $ticket=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($ticket64))
    $scriptText=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($builder.ToString()))
    $block=[ScriptBlock]::Create($scriptText)
    $handoffStage='bootstrap_start'
    $handoffCode=206
    & $block -PortalBaseUrl $portal -Ticket $ticket
    exit 0
} catch {
    Write-Host ('Milepost: secure administrator handoff failed; stage=' + $handoffStage +
        ' exit code=' + $handoffCode + '.') -ForegroundColor Red
    exit $handoffCode
}
MP_ELEVATED_POWERSHELL;
}

/**
 * PowerShell 5.1 source executed by the trusted inbox PowerShell named on the CMD's already-parsed
 * first line. The payload digest placeholder is replaced by PHP before download; unlike the complete
 * file digest calculated later for cross-UAC coherence, this digest is a renderer-owned trust anchor.
 * The elevated helper is passed as a quote-checked plain -Command argument. It contains only code,
 * the base64 file path, and digests (never the ticket/key), and avoids endpoint policies that block
 * encoded PowerShell before the bootstrap can establish its protected result log.
 */
function id_outer_handoff_source(): string
{
    $source = <<<'MP_OUTER_POWERSHELL'
$ErrorActionPreference='Stop';$rc=1;$cancelled=$false;$launcherFailed=$false;$outerStage='binding';try{
$self=$env:MP_SELF;$payloadExpect='__MP_RENDERED_PAYLOAD_SHA__';if([string]::IsNullOrWhiteSpace($self)-or $payloadExpect -notmatch '^[0-9a-f]{64}$'){throw 'binding'};$outerStage='source_read';
$stream=[IO.File]::Open($self,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read);try{if($stream.Length -lt 1 -or $stream.Length -gt 1048576){throw 'size'};$bytes=New-Object byte[] ([int]$stream.Length);$offset=0;while($offset -lt $bytes.Length){$read=$stream.Read($bytes,$offset,$bytes.Length-$offset);if($read -le 0){throw 'read'};$offset+=$read}}finally{$stream.Dispose()};$outerStage='source_layout';
$lineEnd=[Array]::IndexOf($bytes,[byte]10);if($lineEnd -lt 1 -or $bytes[$lineEnd-1] -ne 13 -or $lineEnd+1 -ge $bytes.Length){throw 'layout'};$payloadOffset=$lineEnd+1;$payloadLength=$bytes.Length-$payloadOffset;
$outerStage='source_digest';$hasher=[Security.Cryptography.SHA256]::Create();try{$fileExpect=([BitConverter]::ToString($hasher.ComputeHash($bytes))).Replace('-','').ToLowerInvariant()}finally{$hasher.Dispose()};$hasher=[Security.Cryptography.SHA256]::Create();try{$payloadActual=([BitConverter]::ToString($hasher.ComputeHash($bytes,$payloadOffset,$payloadLength))).Replace('-','').ToLowerInvariant()}finally{$hasher.Dispose()};if(-not [string]::Equals($payloadActual,$payloadExpect,[StringComparison]::Ordinal)){throw 'payload'};
$outerStage='payload_records';$payloadText=[Text.Encoding]::UTF8.GetString($bytes,$payloadOffset,$payloadLength);$lines=$payloadText -split '\r?\n';$prefix='::MP_HANDOFF_B64:';$rows=@($lines|Where-Object{$_.StartsWith($prefix,[StringComparison]::Ordinal)});if($rows.Count -lt 1){throw 'records'};$builder=New-Object Text.StringBuilder;foreach($row in $rows){$part=$row.Substring($prefix.Length);if($part.Length -lt 1 -or $part.Length -gt 4000 -or $part -notmatch '^[A-Za-z0-9+/]+={0,2}$'){throw 'record'};[void]$builder.Append($part)};$template=[Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($builder.ToString()));
$outerStage='child_build';$path64=[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($self));$child=$template.Replace('__MP_SELF_B64__',$path64).Replace('__MP_EXPECT_FILE_SHA__',$fileExpect).Replace('__MP_EXPECT_PAYLOAD_SHA__',$payloadExpect);if($child.Contains('__MP_')-or $child.IndexOf([char]34) -ge 0){throw 'child'};$trustedPs=Join-Path $PSHOME 'powershell.exe';if(-not [IO.File]::Exists($trustedPs)){throw 'runtime'};$q=[char]34;$arguments='-NoProfile -Command '+$q+$child+$q;$identity=[Security.Principal.WindowsIdentity]::GetCurrent();$principal=New-Object Security.Principal.WindowsPrincipal($identity);$outerStage='child_launch';
if($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){$process=Start-Process -FilePath $trustedPs -ArgumentList $arguments -NoNewWindow -Wait -PassThru -ErrorAction Stop}else{Write-Host 'Milepost needs Windows administrator approval before it downloads or writes anything.';$process=Start-Process -FilePath $trustedPs -ArgumentList $arguments -Verb RunAs -Wait -PassThru -ErrorAction Stop};$rc=[int]$process.ExitCode
}catch [ComponentModel.Win32Exception]{$launcherFailed=$true;if($_.Exception.NativeErrorCode -eq 1223){$cancelled=$true;$rc=1223}else{$rc=1}}catch{$launcherFailed=$true;$rc=1};if($rc -eq 3010){Write-Host 'Milepost installation completed; restart Windows to finish.'}elseif($rc -ne 0){if($cancelled){Write-Host 'Milepost installation was canceled. Nothing was downloaded or written.' -ForegroundColor Red}elseif($launcherFailed){Write-Host ('Milepost could not start the secure administrator handoff; stage='+$outerStage+'. Nothing was changed.') -ForegroundColor Red}elseif($rc -ge 201 -and $rc -le 206){$handoffStage=@('binding','source_read','source_digest','payload_records','bootstrap_decode','bootstrap_start')[$rc-201];Write-Host ('Milepost secure handoff failed before installation; stage='+$handoffStage+' exit code='+$rc+'.') -ForegroundColor Red}elseif($rc -ge 211 -and $rc -le 213){$bootstrapStage=@('administrator_check','input_validation','protected_cache')[$rc-211];Write-Host ('Milepost bootstrap failed before protected logging; stage='+$bootstrapStage+' exit code='+$rc+'.') -ForegroundColor Red;Write-Host 'No installer was downloaded.' -ForegroundColor Yellow}elseif($rc -ge 221 -and $rc -le 239){$cacheStep=@('paths_resolution','programdata_path','programdata_owner','programdata_acl','residue_inspection','residue_evidence','residue_removal','vendor_validation','vendor_security','vendor_creation','vendor_verification','cache_validation','cache_security','cache_creation','cache_verification','result_log_validation','result_log_create','result_log_security','result_log_verification')[$rc-221];Write-Host ('Milepost protected storage failed; cache_step='+$cacheStep+' exit code='+$rc+'.') -ForegroundColor Red;Write-Host 'No installer was downloaded. Existing Milepost data was left untouched.' -ForegroundColor Yellow}elseif($rc -eq 1){Write-Host 'Milepost installation failed with exit code 1.' -ForegroundColor Red;Write-Host 'If InstallerCache is absent: stage=bootstrap_process; Windows or endpoint security stopped stage reporting.' -ForegroundColor Yellow;Write-Host 'If InstallerCache exists: use C:\ProgramData\8WestIT\InstallerCache\MilepostInstallerResult.log' -ForegroundColor Yellow}else{Write-Host ('Milepost installation failed with exit code '+$rc+'.') -ForegroundColor Red;Write-Host 'Safe result log: C:\ProgramData\8WestIT\InstallerCache\MilepostInstallerResult.log' -ForegroundColor Yellow};[void](Read-Host 'Press Enter to close')};exit $rc
MP_OUTER_POWERSHELL;

    $lines = preg_split('/\r\n|\r|\n/', trim($source));
    if (!is_array($lines)) {
        throw new RuntimeException('could not compact secure handoff source');
    }
    return implode('', array_map(static fn(string $line): string => trim($line), $lines));
}

/**
 * Render the downloadable .cmd that bootstraps the install. The CMD carries ONLY the short-lived
 * ticket and the non-secret HTTPS portal URL — never the enrollment key, an artifact filesystem
 * path, a signer secret, or a URL-embedded authorization token.
 *
 * Reconstruction is NON-CUMULATIVE: the bootstrap PowerShell ($ps1Content) is base64-encoded and
 * emitted as independent inert data records after the CMD's exit. Each line's expanded length is
 * bounded, so it never approaches CMD's command-length limit.
 *
 * The CMD derives cmd.exe and Windows PowerShell 5.1 from cmd.exe's own `__APPDIR__` dynamic path.
 * The first line embeds a renderer-computed SHA-256 of the exact inert payload suffix. Trusted
 * unelevated PowerShell verifies that pinned digest against one locked snapshot before elevation,
 * extracts the digest-bound elevated helper, and passes a complete-file digest only as an additional
 * coherence binding. Elevated PowerShell revalidates both digests before parsing/executing the same
 * payload bytes in memory. Elevated cmd.exe never reopens the batch, and no executable temp file is
 * staged. Failure and UAC-cancellation paths remain visible, and the child result code is propagated.
 */
function id_render_bootstrap_cmd(string $ps1Content, string $portalBaseUrl, string $ticket): string
{
    if (!id_portal_url_is_cmd_safe($portalBaseUrl)) {
        throw new InvalidArgumentException('portal base URL must be https and contain no CMD metacharacters');
    }
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $ticket)) {
        throw new InvalidArgumentException('ticket has an unexpected shape');
    }
    $b64 = base64_encode($ps1Content);
    $chunks = str_split($b64, ID_CMD_CHUNK);
    $portalB64 = base64_encode($portalBaseUrl);
    $ticketB64 = base64_encode($ticket);
    $elevatedChunks = str_split(base64_encode(id_elevated_handoff_source()), ID_CMD_CHUNK);

    $records = [];
    foreach ($elevatedChunks as $c) {
        $records[] = '::MP_HANDOFF_B64:' . $c;
    }
    $records[] = '::MP_PORTAL_B64:' . $portalB64;
    $records[] = '::MP_TICKET_B64:' . $ticketB64;
    foreach ($chunks as $c) {
        $records[] = '::MP_SCRIPT_B64:' . $c;
    }
    $payload = implode("\r\n", $records) . "\r\n";
    $payloadSha256 = hash('sha256', $payload);

    // The one-shot loader below is the first and only executable batch line. CMD parses that complete
    // line before executing any part of it, so a same-user process cannot replace a later elevation
    // line while an already-elevated cmd.exe consumes this user-writable file line by line. Clearing
    // __APPDIR__ and CALL's second expansion derive Windows PowerShell beside the already-running
    // inbox cmd.exe atomically on that same parsed line. Every following nonempty line is inert data.
    $handoff = str_replace('__MP_RENDERED_PAYLOAD_SHA__', $payloadSha256, id_outer_handoff_source());
    if (str_contains($handoff, '__MP_RENDERED_PAYLOAD_SHA__') || str_contains($handoff, '"') || str_contains($handoff, '%')) {
        throw new RuntimeException('secure handoff source contains an unsafe or unresolved token');
    }

    $firstLine = '@setlocal EnableExtensions DisableDelayedExpansion'
        . ' & set "MP_SELF=%~f0"'
        . ' & set "__APPDIR__="'
        . ' & call "%%__APPDIR__%%WindowsPowerShell\v1.0\powershell.exe" -NoProfile -Command "' . $handoff . '"'
        . ' & call exit /b %%ERRORLEVEL%%';
    return $firstLine . "\r\n" . $payload;
}
