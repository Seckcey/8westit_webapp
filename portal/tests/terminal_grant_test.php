<?php
/**
 * Phase 6.4 — real-time terminal grant/ticket: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/terminal_grant_test.php
 *
 * Builds a unique private tree beneath the OS temp dir, copies the ACTUAL current bootstrap.php and
 * terminal_grant.php into it, writes a test-only config.php INSIDE that private tree (unreachable DB,
 * a KNOWN service_secret + realtime block), and requires the COPIES. It never touches the checkout's
 * real portal/config/config.php. The whole tree is torn down on shutdown.
 *
 * Load-bearing proofs:
 *   (a) KNOWN VECTORS — the ticket derived key, the digest-rooted golden grant (shared with the
 *       RT backend JS suite and the agent C# harness), and the ticket string match the reference
 *       constants byte-for-byte (the ticket constants were produced by an independent Node crypto
 *       implementation — this is the cross-stack interop pin);
 *   (b) EXPIRY — valid one second before exp, invalid AT exp (exclusive boundary), invalid after;
 *       grant absurd-future window (exp - now ≤ 150 s) and ticket lifetime caps rejected;
 *   (c) TAMPER REJECTION — wrong digest/secret, flipped payload/signature characters, format
 *       confusion (grant ≠ ticket), wrong part counts/versions, malformed snonce, non-decimal ids;
 *   (d) SECRET HYGIENE — unusable digests/secrets (empty, malformed, placeholder) can never mint;
 *   (e) NO-CONTENT AUDIT — the audit helpers cannot receive terminal content (reflection proof)
 *       and normalize every close reason against the closed vocabulary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p64-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true)
    || !@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'terminal_grant.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

// Private fixture config: unreachable DB; a KNOWN service_secret; a realtime block with the
// explicit term_ws_url ABSENT so the /agent → /term derivation is exercised through the live cfg() path.
// The secret is ASSEMBLED, never a literal: the repo hygiene guard (tests/repo/repo_hygiene.test.js)
// flags long hex literals near a secret keyword, and a test fixture must never look like a credential.
$FIXTURE_SECRET = str_repeat('0123456789abcdef', 4);
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p64_unreachable', 'user' => 'mp_p64_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
    'service_secret' => $FIXTURE_SECRET,
    'realtime' => [
        'enabled'      => true,
        'backend_url'  => 'https://rt.example.test',
        'agent_ws_url' => 'wss://rt.example.test/agent',
    ],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';        // the COPY (cfg(); the DB is never reached)
require_once $root . '/portal/lib/terminal_grant.php';   // the COPY (standalone-loadable by design)

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* Reference constants — produced by an INDEPENDENT Node crypto implementation of the pinned
   construction (the RT backend's stack), and confirmed byte-identical to this lib's output.
   If either side ever drifts, these vectors go red. The GRANT is rooted in the agent's token
   digest (assembled credential → sha256), never in service_secret; the same golden grant is
   pinned by the RT backend's JS suite and the agent's C# harness. */
$V_SECRET = $FIXTURE_SECRET;
$V_AGENT_CRED = str_repeat('0123456789abcdef', 4);      // the sample agent bearer (assembled)
$V_DIGEST = hash('sha256', $V_AGENT_CRED);              // = agents.auth_token_hash (hex)
$V_SNONCE = 'AAECAwQFBgcICQoLDA0ODw';   // b64url of bytes 0x00..0x0f
$V_IAT    = 1757000000;
$V_DERIVATION = 'aef582bd2948de897ba8e222f7aa347acc66529a4c2d1cf7ec7b5fb7ec3ba252';
$V_GRANT_EXP = 1767225600;
$V_GRANT  = 'v1.42.7.3.AAECAwQFBgcICQoLDA0ODw.1767225600.d024f9bcb85a62a2827ca2fc697dbbbddb96d9763b668d31dbf9e0b24fb4bff7';
$V_TICKET = 'eyJ2IjoxLCJwdXJwb3NlIjoidGVybV90aWNrZXQiLCJhZ2VudF9pZCI6NDIsInRlbmFudF9pZCI6Mywic25vbmNlIjoiQUFFQ0F3UUZCZ2NJQ1FvTERBME9EdyIsImlhdCI6MTc1NzAwMDAwMCwiZXhwIjoxNzU3MDAwMDYwfQ.mjGkSWtqfGQMwVjwqLTs5rWNj1rcMSRtGuZGHGR4f_0';

/* ── A. Known vectors + the pinned construction. ─────────────────────────────────────────────── */
t('A: derived ticket key matches the Node reference vector', bin2hex(mp_term_derive_key($V_SECRET)) === $V_DERIVATION);
t('A: ticket key context is milepost-terminal-v1', MP_TERM_KEY_CONTEXT === 'milepost-terminal-v1');
t('A: grant key context is milepost-terminal-grant-v1', MP_TERM_GRANT_KEY_CONTEXT === 'milepost-terminal-grant-v1');
t('A: grant token matches the cross-language golden vector',
    mp_term_mint_grant($V_DIGEST, 42, 7, 3, $V_SNONCE, $V_GRANT_EXP - 120) === $V_GRANT);
t('A: ticket token matches the Node reference vector',
    mp_term_mint_ticket($V_SECRET, 42, 3, $V_SNONCE, $V_IAT) === $V_TICKET);
t('A: grant TTL is exactly 120 s (spec §3)', MP_TERM_GRANT_TTL === 120);
t('A: ticket TTL is exactly 60 s (spec §3)', MP_TERM_TICKET_TTL === 60);
t('A: grant is the exact pinned dot format',
    explode('.', $V_GRANT) === ['v1', '42', '7', '3', 'AAECAwQFBgcICQoLDA0ODw', '1767225600',
        'd024f9bcb85a62a2827ca2fc697dbbbddb96d9763b668d31dbf9e0b24fb4bff7']);
t('A: ticket embeds the exact pinned payload + field order',
    mp_term_b64url_decode(explode('.', $V_TICKET)[0]) ===
    '{"v":1,"purpose":"term_ticket","agent_id":42,"tenant_id":3,"snonce":"AAECAwQFBgcICQoLDA0ODw","iat":1757000000,"exp":1757000060}');

/* ── B. Round-trip: mint → verify returns the exact claims. ──────────────────────────────────── */
$now = 1760000000;
$snonce = mp_term_new_snonce();
t('B: fresh snonce is 22 URL-safe chars', preg_match('/^[A-Za-z0-9_-]{22}$/D', $snonce) === 1);
t('B: fresh snonce decodes to 16 bytes', strlen((string)mp_term_b64url_decode($snonce)) === 16);
t('B: two snonces never collide', mp_term_new_snonce() !== mp_term_new_snonce());
$g = mp_term_verify_grant($V_DIGEST, mp_term_mint_grant($V_DIGEST, 42, 7, 3, $snonce, $now), $now + 1);
t('B: grant round-trips every claim', is_array($g)
    && $g['agent_id'] === 42 && $g['user_id'] === 7 && $g['tenant_id'] === 3
    && $g['snonce'] === $snonce && $g['exp'] === $now + 120);
$tk = mp_term_verify_ticket($V_SECRET, mp_term_mint_ticket($V_SECRET, 42, 3, $snonce, $now), $now + 1);
t('B: ticket round-trips every claim', is_array($tk)
    && $tk['agent_id'] === 42 && $tk['tenant_id'] === 3 && $tk['snonce'] === $snonce
    && $tk['iat'] === $now && $tk['exp'] === $now + 60 && !array_key_exists('user_id', $tk));

/* ── C. Expiry + lifetime discipline. ────────────────────────────────────────────────────────── */
t('C: grant valid one second before exp', mp_term_verify_grant($V_DIGEST, $V_GRANT, $V_GRANT_EXP - 1) !== null);
t('C: grant invalid AT exp (exclusive boundary)', mp_term_verify_grant($V_DIGEST, $V_GRANT, $V_GRANT_EXP) === null);
t('C: grant invalid after exp', mp_term_verify_grant($V_DIGEST, $V_GRANT, $V_GRANT_EXP + 1) === null);
t('C: the future ceiling is 150 s, above the 120 s the portal mints', MP_TERM_GRANT_MAX_FUTURE === 150 && MP_TERM_GRANT_TTL <= 120
    && MP_TERM_GRANT_TTL < MP_TERM_GRANT_MAX_FUTURE);
t('C: grant valid at the 150 s future edge', mp_term_verify_grant($V_DIGEST, $V_GRANT, $V_GRANT_EXP - MP_TERM_GRANT_MAX_FUTURE) !== null);
t('C: grant beyond the 150 s future window rejected', mp_term_verify_grant($V_DIGEST, $V_GRANT, $V_GRANT_EXP - MP_TERM_GRANT_MAX_FUTURE - 1) === null);
t('C: a grant 300 s ahead (the old ceiling) is rejected', mp_term_verify_grant($V_DIGEST, $V_GRANT, $V_GRANT_EXP - 300) === null);
t('C: ticket valid one second before exp', mp_term_verify_ticket($V_SECRET, $V_TICKET, $V_IAT + 59) !== null);
t('C: ticket invalid AT exp', mp_term_verify_ticket($V_SECRET, $V_TICKET, $V_IAT + 60) === null);

$key = mp_term_derive_key($V_SECRET);
t('C: over-cap ticket lifetime (61 s) rejected', mp_term_verify_ticket($V_SECRET,
    mp_term_sign($key, ['v' => 1, 'purpose' => 'term_ticket', 'agent_id' => 42, 'tenant_id' => 3,
        'snonce' => $V_SNONCE, 'iat' => $V_IAT, 'exp' => $V_IAT + 61]), $V_IAT + 1) === null);

/* ── D. Tamper rejection (grant: dot format, digest-rooted; the craft helper signs properly). ── */
$gkey = mp_term_grant_key($V_DIGEST);
$gsign = static function (string $payload) use ($gkey): string {
    return $payload . '.' . hash_hmac('sha256', $payload, $gkey);
};
$gpayload = 'v1.42.7.3.' . $V_SNONCE . '.' . $V_GRANT_EXP;
t('D: wrong digest rejects', mp_term_verify_grant(hash('sha256', 'a-different-credential'), $V_GRANT, $V_GRANT_EXP - 1) === null);
$tamperedPayload = 'v1.43.7.3.' . $V_SNONCE . '.' . $V_GRANT_EXP . '.' . explode('.', $V_GRANT)[6];
t('D: flipped payload field with the original signature rejects', mp_term_verify_grant($V_DIGEST, $tamperedPayload, $V_GRANT_EXP - 1) === null);
$tamperedSnonce = 'v1.42.7.3.BBECAwQFBgcICQoLDA0ODw.' . $V_GRANT_EXP . '.' . explode('.', $V_GRANT)[6];
t('D: flipped snonce with the original signature rejects', mp_term_verify_grant($V_DIGEST, $tamperedSnonce, $V_GRANT_EXP - 1) === null);
$tamperedSig = $gpayload . '.' . ($V_GRANT[strlen($gpayload) + 1] === 'e' ? 'd' : 'e') . substr($V_GRANT, strlen($gpayload) + 2);
t('D: flipped signature character (still hex-shaped) rejects', mp_term_verify_grant($V_DIGEST, $tamperedSig, $V_GRANT_EXP - 1) === null);
t('D: grant is NEVER a ticket (format lock)', mp_term_verify_ticket($V_SECRET, $V_GRANT, $V_IAT + 1) === null);
t('D: ticket is NEVER a grant (format lock)', mp_term_verify_grant($V_DIGEST, $V_TICKET, $V_GRANT_EXP - 1) === null);
t('D: old 6-part grant format (no snonce) rejects',
    mp_term_verify_grant($V_DIGEST, 'v1.42.7.3.' . $V_GRANT_EXP . '.' . explode('.', $V_GRANT)[6], $V_GRANT_EXP - 1) === null);
t('D: eight-part token rejects', mp_term_verify_grant($V_DIGEST, $V_GRANT . '.extra', $V_GRANT_EXP - 1) === null);
t('D: wrong version rejects', mp_term_verify_grant($V_DIGEST, $gsign('v2.42.7.3.' . $V_SNONCE . '.' . $V_GRANT_EXP), $V_GRANT_EXP - 1) === null);
t('D: malformed snonce (21 chars) rejects', mp_term_verify_grant($V_DIGEST,
    $gsign('v1.42.7.3.' . substr($V_SNONCE, 0, 21) . '.' . $V_GRANT_EXP), $V_GRANT_EXP - 1) === null);
t('D: non-URL-safe snonce rejects', mp_term_verify_grant($V_DIGEST,
    $gsign('v1.42.7.3.AAECAwQFBgcICQoLDA0OD+.' . $V_GRANT_EXP), $V_GRANT_EXP - 1) === null);
t('D: non-decimal agent_id rejects', mp_term_verify_grant($V_DIGEST,
    $gsign('v1.4a.7.3.' . $V_SNONCE . '.' . $V_GRANT_EXP), $V_GRANT_EXP - 1) === null);
t('D: non-positive agent_id rejects', mp_term_verify_grant($V_DIGEST,
    $gsign('v1.0.7.3.' . $V_SNONCE . '.' . $V_GRANT_EXP), $V_GRANT_EXP - 1) === null);
t('D: non-hex signature shape rejects', mp_term_verify_grant($V_DIGEST,
    $gpayload . '.g' . substr(explode('.', $V_GRANT)[6], 1), $V_GRANT_EXP - 1) === null);
t('D: uppercase signature shape rejects', mp_term_verify_grant($V_DIGEST,
    $gpayload . '.' . strtoupper(explode('.', $V_GRANT)[6]), $V_GRANT_EXP - 1) === null);
t('D: empty token rejects', mp_term_verify_grant($V_DIGEST, '', $V_GRANT_EXP - 1) === null);
t('D: garbage token rejects', mp_term_verify_grant($V_DIGEST, 'not-a-token', $V_GRANT_EXP - 1) === null);

/* ── E. Secret hygiene: unusable inputs can never mint. ──────────────────────────────────────── */
t('E: empty digest and empty secret mint nothing', mp_term_mint_grant('', 42, 7, 3, $V_SNONCE, $V_IAT) === ''
    && mp_term_mint_ticket('', 42, 3, $V_SNONCE, $V_IAT) === '');
t('E: malformed digests yield no grant key', mp_term_grant_key('') === ''
    && mp_term_grant_key(strtoupper($V_DIGEST)) === ''
    && mp_term_grant_key(substr($V_DIGEST, 0, 63)) === ''
    && mp_term_grant_key('g' . substr($V_DIGEST, 1)) === '');
t('E: derive_key of empty secret is empty', mp_term_derive_key('') === '');
t('E: live fixture secret loads', mp_term_service_secret() === $V_SECRET);
t('E: verify with empty digest rejects everything', mp_term_verify_grant('', $V_GRANT, $V_GRANT_EXP - 1) === null);
t('E: invalid ids mint nothing', mp_term_mint_grant($V_DIGEST, 0, 7, 3, $V_SNONCE, $V_IAT) === ''
    && mp_term_mint_grant($V_DIGEST, 42, 0, 3, $V_SNONCE, $V_IAT) === ''
    && mp_term_mint_grant($V_DIGEST, 42, 7, 0, $V_SNONCE, $V_IAT) === '');
t('E: malformed snonce mints no grant', mp_term_mint_grant($V_DIGEST, 42, 7, 3, substr($V_SNONCE, 0, 21), $V_IAT) === '');

/* ── F. No-content audit helpers. ────────────────────────────────────────────────────────────── */
t('F: open detail is mode + geometry + session reference only',
    mp_term_audit_open_detail('system', 120, 30, '0123456789abcdef') === 'mode=system cols=120 rows=30 ref=0123456789abcdef');
t('F: a malformed reference is never echoed', mp_term_audit_open_detail('system', 120, 30, 'FAKE_CONTENT_MUST_NOT_LEAK') === 'mode=system cols=120 rows=30 ref=none');
t('F: session reference is a 16-hex one-way label of the nonce', mp_term_session_ref($V_SNONCE) === substr(hash('sha256', 'milepost-term-ref|' . $V_SNONCE), 0, 16)
    && mp_term_session_ref_ok(mp_term_session_ref($V_SNONCE)) && mp_term_session_ref('not a nonce') === ''
    && !mp_term_session_ref_ok('0123456789ABCDEF') && !mp_term_session_ref_ok('%'));
t('F: unknown mode normalizes (never echoed raw)',
    mp_term_audit_open_detail('FAKE_CONTENT_MUST_NOT_LEAK', 80, 24, '') === 'mode=unknown cols=80 rows=24 ref=none');
t('F: close detail shape', mp_term_audit_close_detail('system', 'idle', 812) === 'mode=system reason=idle duration=812');
t('F: close detail normalizes an unknown mode', mp_term_audit_close_detail('FAKE_CONTENT_MUST_NOT_LEAK', 'idle', 1) === 'mode=unknown reason=idle duration=1');
t('F: unknown close reason normalizes (never echoed raw)',
    mp_term_audit_close_detail('user', 'FAKE_CONTENT_MUST_NOT_LEAK', 1) === 'mode=user reason=error duration=1');
t('F: duration clamps to the 2 h hard cap', mp_term_audit_close_detail('system', 'max_age', 999999) === 'mode=system reason=max_age duration=7200');
t('F: negative duration clamps to 0', mp_term_audit_close_detail('system', 'user_close', -5) === 'mode=system reason=user_close duration=0');
foreach (['shell_exited', 'socket_lost', 'idle', 'max_age', 'busy', 'unsupported', 'grant_invalid', 'conpty_failed'] as $r) {
    if (!in_array($r, mp_term_close_reasons(), true)) { t("F: close vocabulary covers $r", false); break; }
}
t('F: close vocabulary covers every spec §1/§2/§6 reason', true);
$ref = new ReflectionFunction('mp_term_audit_close_detail');
t('F: close-detail signature cannot receive content', $ref->getNumberOfParameters() === 3
    && array_map(static fn($p) => $p->getName(), $ref->getParameters()) === ['mode', 'reason', 'durationSecs']);
$ref = new ReflectionFunction('mp_term_audit_open_detail');
t('F: open-detail signature cannot receive content', $ref->getNumberOfParameters() === 4
    && array_map(static fn($p) => $p->getName(), $ref->getParameters()) === ['mode', 'cols', 'rows', 'ref']);

/* ── H. Who may open which shell (Frank, 2026-11-15), and the typed confirmation. ────────────── */
t('H: an admin may open the SYSTEM shell', mp_term_role_may_open('admin', 'system') === true);
t('H: a technician may NOT open the SYSTEM shell', mp_term_role_may_open('tech', 'system') === false);
t('H: a customer/unknown role may not open it', mp_term_role_may_open('customer', 'system') === false
    && mp_term_role_may_open('', 'system') === false);
t('H: an unknown mode is refused for everyone', mp_term_role_may_open('admin', 'root') === false
    && mp_term_role_may_open('admin', '') === false);
t('H: role match is exact (no case folding)', mp_term_role_may_open('Admin', 'system') === false);
t('H: allowed modes: admin => [system]', mp_term_allowed_modes('admin') === ['system']);
t('H: allowed modes: tech => [] until the user shell ships', mp_term_allowed_modes('tech') === []);
$AG = ['hostname' => 'FRONT-DESK-01', 'display_name' => 'Front desk'];
t('H: confirm matches the hostname, ignoring case and spaces', mp_term_confirm_matches($AG, '  front-desk-01 ') === true);
t('H: confirm matches the display name', mp_term_confirm_matches($AG, 'FRONT DESK') === true);
t('H: confirm refuses another name', mp_term_confirm_matches($AG, 'FRONT-DESK-02') === false);
t('H: confirm refuses a prefix', mp_term_confirm_matches($AG, 'front') === false);
t('H: confirm refuses empty input', mp_term_confirm_matches($AG, '   ') === false);
t('H: an empty display name never matches empty input',
    mp_term_confirm_matches(['hostname' => 'PC1', 'display_name' => ''], '') === false);

/* ── G. Browser endpoint configuration. ──────────────────────────────────────────────────────── */
t('G: ws url derives /term from agent_ws_url when term_ws_url is absent',
    mp_term_ws_url() === 'wss://rt.example.test/term');
t('G: ws origin parses for CSP', mp_term_ws_origin('wss://rt.example.test/term') === 'wss://rt.example.test');
t('G: ws origin rejects non-wss', mp_term_ws_origin('https://rt.example.test/term') === '');
t('G: ws origin rejects junk', mp_term_ws_origin('wss://evil host/term') === '');
t('G: session limits match the spec (15 min idle, 2 h cap, 2 sessions)',
    MP_TERM_IDLE_SECS === 900 && MP_TERM_MAX_AGE_SECS === 7200 && MP_TERM_MAX_SESSIONS === 2);

/* ── I. Grant v2 on the per-agent term_key + the agent's signed answer (design §5–§6). Reference
   values were produced by an independent Node crypto script; the RT backend's JS suite and the
   agent's C# harness pin the same strings. ──────────────────────────────────────────────────── */
$TK_SEED   = 'synthetic-terminal-key-secret-0001';
$TK_HEX    = '4626965fce1740b91e2990556e375e666a98f57ba824eed63dcbdc3216d68f42';
$TK_ID     = '20f0a309b2086d4c';
$V2_USER = 'v2.42.7.3.user.tech.AAECAwQFBgcICQoLDA0ODw.1767225600.58c8d1cea434da0fead2063cf05b1e10a924d7b6826f14f7d2f644465dd0683c';
$V2_SYS  = 'v2.42.7.3.system.admin.AAECAwQFBgcICQoLDA0ODw.1767225600.2e45264d709d572a31b8ee73cbf4f590d955b862521a35e3921074421bbfe6e9';
$V2_PROOF_USER = '3f1d6ada085e0075dc438668b0a9d96277ded27633359e8367da63daadefb4b4'; // user, session 2, CONTOSO\bob
$V2_PROOF_SYS  = '0bec032c839517a274a1503fefeb1b01d6b290e113a3dab13a21ca5e5a206fc3'; // system, session 0, ''
$G2_NOW = $V_GRANT_EXP - 120;
t('I: term_key derivation matches the Node reference', mp_term_key_hex($TK_SEED, 42, $V_DIGEST) === $TK_HEX);
t('I: term_key id matches the Node reference and is not the key', mp_term_key_id($TK_HEX) === $TK_ID
    && strpos($TK_HEX, $TK_ID) === false);
t('I: term_key differs per agent and per token', mp_term_key_hex($TK_SEED, 43, $V_DIGEST) !== $TK_HEX
    && mp_term_key_hex($TK_SEED, 42, hash('sha256', 'rotated')) !== $TK_HEX);
t('I: no secret, no key', mp_term_key_hex('', 42, $V_DIGEST) === '' && mp_term_key_secret() === '');
t('I: v2 user/tech grant matches the golden vector',
    mp_term_mint_grant_v2($TK_HEX, 42, 7, 3, 'user', 'tech', $V_SNONCE, $G2_NOW) === $V2_USER);
t('I: v2 system/admin grant matches the golden vector',
    mp_term_mint_grant_v2($TK_HEX, 42, 7, 3, 'system', 'admin', $V_SNONCE, $G2_NOW) === $V2_SYS);
$vg = mp_term_verify_grant_v2($TK_HEX, $V2_USER, $G2_NOW + 1);
t('I: v2 grant verifies with mode and role', $vg !== null && $vg['mode'] === 'user' && $vg['role'] === 'tech'
    && $vg['agent_id'] === 42 && $vg['user_id'] === 7 && $vg['tenant_id'] === 3);
// The RT backend sees the agent token, so it knows sha256(token). Anything built from that alone fails.
$tokenOnly = bin2hex(hash_hmac('sha256', 'milepost-terminal-grant-v2', hex2bin($V_DIGEST), true));
$forged = mp_term_mint_grant_v2($tokenOnly, 42, 7, 3, 'system', 'admin', $V_SNONCE, $G2_NOW);
t('I: a grant built from sha256(token) alone fails verification', $forged !== ''
    && mp_term_verify_grant_v2($TK_HEX, $forged, $G2_NOW + 1) === null);
t('I: a grant signed with the raw token digest fails verification',
    mp_term_verify_grant_v2($TK_HEX, mp_term_mint_grant_v2($V_DIGEST, 42, 7, 3, 'system', 'admin', $V_SNONCE, $G2_NOW), $G2_NOW + 1) === null);
t('I: rewriting the mode breaks the signature',
    mp_term_verify_grant_v2($TK_HEX, str_replace('.user.tech.', '.system.tech.', $V2_USER), $G2_NOW + 1) === null);
t('I: rewriting the role breaks the signature',
    mp_term_verify_grant_v2($TK_HEX, str_replace('.user.tech.', '.user.admin.', $V2_USER), $G2_NOW + 1) === null);
t('I: a v2 grant is not a v1 grant', mp_term_verify_grant($V_DIGEST, $V2_USER, $G2_NOW + 1) === null);
t('I: a v1 grant is not a v2 grant', mp_term_verify_grant_v2($TK_HEX, $V_GRANT, $G2_NOW + 1) === null);
t('I: v2 grant expires at exp (exclusive)', mp_term_verify_grant_v2($TK_HEX, $V2_USER, $V_GRANT_EXP) === null);
t('I: v2 grant valid at the 150 s future edge', mp_term_verify_grant_v2($TK_HEX, $V2_USER, $V_GRANT_EXP - MP_TERM_GRANT_MAX_FUTURE) !== null);
t('I: v2 grant beyond the 150 s future window rejected', mp_term_verify_grant_v2($TK_HEX, $V2_USER, $V_GRANT_EXP - MP_TERM_GRANT_MAX_FUTURE - 1) === null);
t('I: unknown mode cannot mint', mp_term_mint_grant_v2($TK_HEX, 42, 7, 3, 'root', 'admin', $V_SNONCE, $G2_NOW) === '');
t('I: unknown role cannot mint', mp_term_mint_grant_v2($TK_HEX, 42, 7, 3, 'user', 'customer', $V_SNONCE, $G2_NOW) === '');
t('I: no key cannot mint', mp_term_mint_grant_v2('', 42, 7, 3, 'user', 'tech', $V_SNONCE, $G2_NOW) === '');
t('I: user proof matches the Node reference',
    mp_term_ack_proof($TK_HEX, $V_SNONCE, 'user', 2, 'CONTOSO\\bob') === $V2_PROOF_USER);
t('I: system proof matches the Node reference',
    mp_term_ack_proof($TK_HEX, $V_SNONCE, 'system', 0, '') === $V2_PROOF_SYS);
$ackU = ['ok' => true, 'sid' => 'x', 'mode' => 'user', 'session' => 2, 'user' => 'CONTOSO\\bob', 'proof' => $V2_PROOF_USER];
$ackS = ['ok' => true, 'sid' => 'x', 'mode' => 'system', 'session' => 0, 'user' => '', 'proof' => $V2_PROOF_SYS];
t('I: a good user answer verifies',
    mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user', $ackU) === ['mode' => 'user', 'session' => 2, 'user' => 'CONTOSO\\bob']);
t('I: a good system answer verifies',
    mp_term_verify_ack($TK_HEX, $V_SNONCE, 'system', $ackS) === ['mode' => 'system', 'session' => 0, 'user' => '']);
t('I: a proof built from sha256(token) alone fails verification', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'system',
    ['proof' => mp_term_ack_proof($tokenOnly, $V_SNONCE, 'system', 0, '')] + $ackS) === null);
t('I: an answer for the other mode is refused', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'system', $ackU) === null
    && mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user', $ackS) === null);
t('I: a missing proof is refused',
    mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user', array_diff_key($ackU, ['proof' => 1])) === null);
t('I: a changed session is refused', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user', ['session' => 3] + $ackU) === null);
t('I: a changed user is refused', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user', ['user' => 'CONTOSO\\eve'] + $ackU) === null);
t('I: another session nonce is refused', mp_term_verify_ack($TK_HEX, 'AAAAAAAAAAAAAAAAAAAAAA', 'user', $ackU) === null);
t('I: a string session is refused', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user', ['session' => '2'] + $ackU) === null);
t('I: a user shell in session 0 is refused', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user',
    ['session' => 0, 'proof' => mp_term_ack_proof($TK_HEX, $V_SNONCE, 'user', 0, 'CONTOSO\\bob')] + $ackU) === null);
t('I: a user name outside the audit charset is refused even when signed', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'user',
    ['user' => "bob\nx", 'proof' => mp_term_ack_proof($TK_HEX, $V_SNONCE, 'user', 2, "bob\nx")] + $ackU) === null);
t('I: user names are limited to 64 characters', mp_term_user_name_ok(str_repeat('a', 65)) === false
    && mp_term_user_name_ok(str_repeat('a', 64)) === true && mp_term_user_name_ok('') === false);
t('I: a system answer naming a user is refused', mp_term_verify_ack($TK_HEX, $V_SNONCE, 'system',
    ['user' => 'bob', 'proof' => mp_term_ack_proof($TK_HEX, $V_SNONCE, 'system', 0, 'bob')] + $ackS) === null);
t('I: opened detail (user, signed) base64url-encodes the user name',
    mp_term_audit_opened_detail('user', 2, 'CONTOSO\\bob smith', true) === 'mode=user session=2 user=Q09OVE9TT1xib2Igc21pdGg proof=signed');
t('I: opened detail (system, v1)', mp_term_audit_opened_detail('system', 0, '', false) === 'mode=system proof=none');
t('I: opened detail never echoes a bad user name',
    mp_term_audit_opened_detail('user', 2, "x\ny", true) === 'mode=user session=2 user=unknown proof=signed');

/* ── J. The heartbeat's terminal-key step. 'terminal_v2_capable' asks for a key; the stored
   'terminal_v2' (kept only with the current key id) is what v2 minting needs. ──────────────────── */
$caps = ['exec', 'terminal', 'terminal_v2_capable', 'terminal_v2'];
$bare = ['exec', 'terminal'];
t('J: matching key id keeps both capabilities and sends nothing', mp_term_heartbeat_key($caps, $TK_ID, $TK_HEX, 'windows') === [$caps, '']);
t('J: bootstrap: a capable agent with no key yet is sent the key, and nothing v2 is stored',
    mp_term_heartbeat_key(['exec', 'terminal', 'terminal_v2_capable'], null, $TK_HEX, 'windows') === [$bare, $TK_HEX]);
t('J: a capable agent reporting the right id keeps what it claimed (capable only: no v2 minting yet)',
    mp_term_heartbeat_key(['exec', 'terminal', 'terminal_v2_capable'], $TK_ID, $TK_HEX, 'windows') === [['exec', 'terminal', 'terminal_v2_capable'], '']);
t('J: a missing key id strips both and sends the key', mp_term_heartbeat_key($caps, null, $TK_HEX, 'windows') === [$bare, $TK_HEX]);
t('J: a stale (rotated) key id strips both and sends the new key',
    mp_term_heartbeat_key($caps, mp_term_key_id(mp_term_key_hex($TK_SEED, 42, hash('sha256', 'old token'))), $TK_HEX, 'windows') === [$bare, $TK_HEX]);
t('J: a non-string key id strips both', mp_term_heartbeat_key($caps, ['x'], $TK_HEX, 'windows')[0] === $bare);
t('J: reporting the key itself instead of its id does not count', mp_term_heartbeat_key($caps, $TK_HEX, $TK_HEX, 'windows')[0] === $bare);
t('J: no key (no secret, or no rotation marker): both stripped, nothing sent', mp_term_heartbeat_key($caps, $TK_ID, '', 'windows') === [$bare, '']);
t('J: terminal_v2_capable alone can never stand in for the key: with no key it is stripped',
    mp_term_heartbeat_key(['terminal_v2_capable'], $TK_ID, '', 'windows') === [[], '']);
t('J: an agent that is not capable is never sent a key', mp_term_heartbeat_key($bare, null, $TK_HEX, 'windows') === [$bare, '']);
t('J: a bare terminal_v2 claim without the right id is stripped', mp_term_heartbeat_key(['exec', 'terminal_v2'], 'wrong', $TK_HEX, 'windows') === [['exec'], $TK_HEX]);
foreach (['no_user_session', 'ambiguous_session', 'user_is_admin', 'user_token_failed', 'mode_unsupported', 'ack_invalid'] as $r) {
    t("I: close vocabulary covers $r", in_array($r, mp_term_close_reasons(), true));
}

echo "\n";
if ($FAIL > 0) { echo "PHASE 6.4 TERMINAL GRANT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 6.4 TERMINAL GRANT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
