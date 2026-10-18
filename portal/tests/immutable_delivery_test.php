<?php
/**
 * Immutable enrollment delivery — portal unit tests (Phase 1D). CLI only.
 *
 *   php portal/tests/immutable_delivery_test.php
 *
 * These are DB-FREE and web-server-free: they exercise the pure functions in
 * portal/lib/installer_delivery.php directly (tokens, encoding, row/variant checks, artifact
 * resolution, manifest response, bootstrap CMD rendering). Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/mac_installer.php';
require_once __DIR__ . '/../lib/windows_package.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$secret = str_repeat('deadbeef', 8);   // throwaway test secret (computed, not a real credential literal)
$sub    = id_derive_subkey($secret);
$now    = 1_700_000_000;

/* ── Domain separation: subkey != raw secret; context changes the key ─────────────────────────── */
t('subkey is not the raw app secret', $sub !== $secret && strlen($sub) === 32);
t('subkey is deterministic', id_derive_subkey($secret) === $sub);

/* ── URL-safe base64 without padding ──────────────────────────────────────────────────────────── */
$bin = random_bytes(20);
$enc = id_b64url_encode($bin);
t('b64url has no padding', strpos($enc, '=') === false);
t('b64url is url-safe (no +/)', !preg_match('#[+/]#', $enc));
t('b64url round-trips', id_b64url_decode($enc) === $bin);
t('b64url rejects a padded/dirty string', id_b64url_decode('abc=') === null && id_b64url_decode('a b') === null);

/* ── A. Deployment-share token ────────────────────────────────────────────────────────────────── */
$share = id_make_share_token($sub, 42);
t('valid share token verifies to its row id', id_verify_share_token($sub, $share) === 42);
t('share token contains no raw-key-shaped 64-hex', !preg_match('/[a-f0-9]{64}/', $share));
t('tampered share token is rejected', id_verify_share_token($sub, $share . 'x') === null);
t('share token under a different subkey is rejected', id_verify_share_token(id_derive_subkey('other'), $share) === null);

/* ── B. Short-lived install ticket ────────────────────────────────────────────────────────────── */
$ticket = id_make_install_ticket($sub, 42, 1800, $now, str_repeat('a', 16));
t('valid ticket verifies to its row id', id_verify_install_ticket($sub, $ticket, $now) === 42);
t('ticket just before expiry verifies', id_verify_install_ticket($sub, $ticket, $now + 1799) === 42);
t('expired ticket is rejected', id_verify_install_ticket($sub, $ticket, $now + 1801) === null);
t('future-issued ticket within skew is accepted', id_verify_install_ticket($sub, $ticket, $now - 60) === 42);
t('future-issued ticket beyond skew is rejected', id_verify_install_ticket($sub, $ticket, $now - 600) === null);
t('tampered ticket is rejected', id_verify_install_ticket($sub, substr($ticket, 0, -1) . '0', $now) === null);
t('ticket contains no raw-key-shaped 64-hex', !preg_match('/[a-f0-9]{64}/', $ticket));

/* ── Purpose + version + field strictness (forge with the real subkey) ────────────────────────── */
$forge = static function (array $payload) use ($sub): string { return id_sign_payload($sub, $payload); };
$base  = ['v' => 1, 'purpose' => ID_PURPOSE_INSTALL, 'kid' => 5, 'iat' => $now, 'exp' => $now + 600, 'nonce' => id_b64url_encode(str_repeat('a', 16))];

t('purpose confusion: share token is not a valid ticket', id_verify_install_ticket($sub, $share, $now) === null);
t('purpose confusion: ticket is not a valid share token', id_verify_share_token($sub, $ticket) === null);
t('wrong version is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['v' => 2])), $now) === null);
t('wrong purpose is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['purpose' => 'something-else'])), $now) === null);
t('unknown extra field is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['extra' => 1])), $now) === null);
t('missing field is rejected', id_verify_install_ticket($sub, $forge(['v' => 1, 'purpose' => ID_PURPOSE_INSTALL, 'kid' => 5, 'iat' => $now, 'exp' => $now + 600]), $now) === null);
t('non-int kid is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['kid' => '5'])), $now) === null);
t('invalid nonce shape is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['nonce' => 'not/valid+base64=='])), $now) === null);
t('excessive lifetime (> 4 hours) is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['exp' => $now + 14401])), $now) === null);
t('non-positive lifetime is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['iat' => $now, 'exp' => $now])), $now) === null);
t('maker clamps an over-long TTL to the 4-hour ceiling', (static function () use ($sub, $now) {
    $tk = id_make_install_ticket($sub, 7, 99999, $now, str_repeat('a', 16));
    // still valid now, but must be expired shortly after the 14400s ceiling
    return id_verify_install_ticket($sub, $tk, $now) === 7 && id_verify_install_ticket($sub, $tk, $now + 14401) === null;
})());

/* ── Authorization-header parsing ─────────────────────────────────────────────────────────────── */
t('extracts ticket from the Milepost-Install header', id_extract_install_ticket(['HTTP_AUTHORIZATION' => 'Milepost-Install ' . $ticket]) === $ticket);
t('reads the REDIRECT_ fallback header', id_extract_install_ticket(['REDIRECT_HTTP_AUTHORIZATION' => 'Milepost-Install ' . $ticket]) === $ticket);
t('rejects a Bearer scheme', id_extract_install_ticket(['HTTP_AUTHORIZATION' => 'Bearer ' . $ticket]) === null);
t('rejects a missing header', id_extract_install_ticket([]) === null);
t('does NOT read a query-string ticket', (static function () use ($ticket) {
    $_GET['ticket'] = $ticket; $_GET['t'] = $ticket;
    $ok = id_extract_install_ticket([]) === null; // extractor ignores $_GET entirely
    unset($_GET['ticket'], $_GET['t']);
    return $ok;
})());

/* ── Delivery config: legacy by default; transfer-safe TTL with hard ceiling ─────────────────── */
t('mode defaults to legacy when unset', id_delivery_config([])['mode'] === 'legacy');
t('mode defaults to legacy on an unknown value', id_delivery_config(['mode' => 'weird'])['mode'] === 'legacy');
t('immutable mode is honored explicitly', id_delivery_config(['mode' => 'immutable'])['mode'] === 'immutable');
t('ttl defaults to the 4-hour transfer window', id_delivery_config([])['install_ticket_ttl_seconds'] === 14400);
t('ttl is clamped to the 14400s ceiling', id_delivery_config(['install_ticket_ttl_seconds' => 999999])['install_ticket_ttl_seconds'] === 14400);
t('ttl below the floor is raised', id_delivery_config(['install_ticket_ttl_seconds' => 1])['install_ticket_ttl_seconds'] === 60);
t('Windows transfer tickets upgrade the former 30-minute config to four hours',
    id_windows_transfer_ticket_ttl(['install_ticket_ttl_seconds' => 1800]) === 14400);
t('thumbprints are normalized to 40-hex upper', id_delivery_config(['allowed_thumbprints' => ['aa:bb', str_repeat('a', 40)]])['allowed_thumbprints'] === [strtoupper(str_repeat('a', 40))]);

/* ── Deployment-row validity ──────────────────────────────────────────────────────────────────── */
t('active, non-expiring row is valid', id_row_is_valid(['is_active' => 1, 'expires_at' => null], $now));
t('inactive row is invalid', !id_row_is_valid(['is_active' => 0, 'expires_at' => null], $now));
t('missing row is invalid', !id_row_is_valid(null, $now));
t('expired row is invalid', !id_row_is_valid(['is_active' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', $now - 10)], $now));
t('future-expiry row is valid', id_row_is_valid(['is_active' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', $now + 3600)], $now));
t('variant full when bundled', id_variant_for_row(['bundle_rustdesk' => 1]) === 'full');
t('variant lite when not bundled', id_variant_for_row(['bundle_rustdesk' => 0]) === 'lite');

/* ── Trusted artifact selection against the signing manifest ──────────────────────────────────── */
$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../agent/signing/signing-manifest.json'), true);
t('manifest lite installer record resolves', id_manifest_installer_record($manifest, 'lite')['logicalName'] === 'installer-lite-msi');
t('manifest full installer record resolves', id_manifest_installer_record($manifest, 'full')['logicalName'] === 'installer-full-msi');
t('a versioned copy is NOT selectable as an installer', (static function () use ($manifest) {
    // versioned copies have type msi-versioned-copy and must never be chosen by the installer selector
    foreach ($manifest['artifacts'] as $a) {
        if (($a['type'] ?? '') === 'msi-versioned-copy') { return true; } // present in manifest...
    }
    return false;
})() && id_manifest_installer_record($manifest, 'lite')['type'] === 'msi'); // ...but selector returns the msi, not the copy

/* ── Installer path resolution + size/SHA + traversal rejection ───────────────────────────────── */
$tmp = sys_get_temp_dir() . '/mp-id-test-' . bin2hex(random_bytes(6));
@mkdir($tmp, 0700, true);
@mkdir($tmp . '/installers', 0700, true);
file_put_contents($tmp . '/installers/agent-template-lite.msi', 'FAKE-MSI-BYTES-0123456789');
$resolved = id_resolve_installer_path($tmp . '/installers', 'lite');
t('resolves a real installer inside the trusted dir', $resolved !== null && is_file($resolved));
t('rejects a missing variant file', id_resolve_installer_path($tmp . '/installers', 'full') === null);
$meta = $resolved ? id_artifact_meta($resolved) : null;
t('artifact meta returns 64-hex sha + positive size', $meta !== null && preg_match('/^[a-f0-9]{64}$/', $meta['sha256']) && $meta['bytes'] === 25);
t('artifact meta matches hash_file', $meta !== null && $meta['sha256'] === hash('sha256', 'FAKE-MSI-BYTES-0123456789'));
// Path escape: a traversal that resolves outside the installers dir must be refused by realpath containment.
$escapeDir = $tmp . '/installers/../installers';
t('path traversal still resolves within the trusted dir (containment holds)', id_resolve_installer_path($escapeDir, 'lite') === $resolved);
// A wholly different directory must not yield this file.
t('an unrelated dir does not resolve the installer', id_resolve_installer_path($tmp, 'lite') === null);

/* ── Manifest response assembly + field validation ────────────────────────────────────────────── */
$cfg = id_delivery_config(['mode' => 'immutable']);
$key64 = str_repeat('a', 64);
$good = id_manifest_response($key64, 'https://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 1234, 'lite', 'https://support.8westit.com', $cfg);
t('valid manifest response builds', is_array($good) && $good['enrollment_key'] === $key64 && $good['variant'] === 'lite');
t('manifest response includes authenticode policy', isset($good['authenticode']['required'], $good['authenticode']['expected_publisher'], $good['authenticode']['allowed_thumbprints']));
t('manifest response rejects a non-64hex key', id_manifest_response('short', 'https://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 1234, 'lite', 'https://support.8westit.com', $cfg) === null);
t('manifest response rejects a cross-origin artifact url', id_manifest_response($key64, 'https://evil.example/installer_artifact.php', hash('sha256', 'x'), 1234, 'lite', 'https://support.8westit.com', $cfg) === null);
t('manifest response rejects a non-https artifact url', id_manifest_response($key64, 'http://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 1234, 'lite', 'https://support.8westit.com', $cfg) === null);
t('manifest response rejects a bad sha', id_manifest_response($key64, 'https://support.8westit.com/installer_artifact.php', 'nothex', 1234, 'lite', 'https://support.8westit.com', $cfg) === null);
t('manifest response rejects zero bytes', id_manifest_response($key64, 'https://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 0, 'lite', 'https://support.8westit.com', $cfg) === null);
t('manifest response rejects an unknown variant', id_manifest_response($key64, 'https://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 1234, 'server', 'https://support.8westit.com', $cfg) === null);

/* ── No-store headers ─────────────────────────────────────────────────────────────────────────── */
$hdrs = implode("\n", id_no_store_headers());
t('no-store headers include Cache-Control no-store', strpos($hdrs, 'Cache-Control: no-store, private') !== false);
t('no-store headers include nosniff', strpos($hdrs, 'X-Content-Type-Options: nosniff') !== false);

/* ── Bootstrap CMD: contains the ticket, never the key / a path / URL-embedded token ──────────── */
$ps1 = "param([string]\$PortalBaseUrl,[string]\$Ticket)\nWrite-Host 'bootstrap'\n";
$cmd = id_render_bootstrap_cmd($ps1, 'https://support.8westit.com', $ticket);
$markerOne = static function (string $source, string $prefix): ?string {
    if (preg_match('/^' . preg_quote($prefix, '/') . '([A-Za-z0-9+\/]+={0,2})\r?$/m', $source, $m) !== 1) return null;
    $decoded = base64_decode($m[1], true);
    return is_string($decoded) ? $decoded : null;
};
t('CMD carries the ticket only as an inert data record',
    $markerOne($cmd, '::MP_TICKET_B64:') === $ticket && strpos($cmd, $ticket) === false);
t('CMD carries the portal URL only as an inert data record',
    $markerOne($cmd, '::MP_PORTAL_B64:') === 'https://support.8westit.com'
    && strpos($cmd, 'https://support.8westit.com') === false);
$cmdPayloadOffset = strpos($cmd, "\r\n");
$cmdPayload = $cmdPayloadOffset === false ? '' : substr($cmd, $cmdPayloadOffset + 2);
$cmdPayloadSha = hash('sha256', $cmdPayload);
preg_match_all('/[a-f0-9]{64}/', $cmd, $cmdHexValues);
t('CMD contains only its non-secret renderer-pinned payload digest, never a raw enrollment key',
    strpos($cmd, $key64) === false
    && count($cmdHexValues[0]) === 1
    && hash_equals($cmdPayloadSha, $cmdHexValues[0][0] ?? ''));
t('CMD does not embed an artifact filesystem path', strpos($cmd, $tmp) === false && stripos($cmd, 'installers\\agent-template') === false);
t('CMD does not put the ticket in a URL query', !preg_match('#\?[^\"]*' . preg_quote($ticket, '#') . '#', $cmd));
t('CMD keeps ticket, portal, and bootstrap out of the elevated command line',
    strpos($cmd, '$env:MP_TICKET') === false && strpos($cmd, '$env:MP_PORTAL') === false
    && strpos($cmd, $ticket) === false && strpos($cmd, 'https://support.8westit.com') === false);
t('CMD pins every interpreter to cmd.exe own trusted inbox directory',
    strpos($cmd, 'set "__APPDIR__="') !== false
    && strpos($cmd, 'call "%%__APPDIR__%%WindowsPowerShell\v1.0\powershell.exe"') !== false
    && strpos($cmd, '$trustedPs=Join-Path $PSHOME') !== false
    && strpos($cmd, 'Start-Process -FilePath $trustedPs') !== false
    && strpos($cmd, 'Start-Process -FilePath $env:MP_CMD') === false
    && !preg_match('/^powershell\b/im', $cmd));
t('CMD avoids execution-policy overrides that endpoint security can reject',
    strpos($cmd, '-ExecutionPolicy') === false
    && strpos($cmd, '-EncodedCommand') === false
    && strpos($cmd, "\$q=[char]34;\$arguments='-NoProfile -Command '") !== false
    && substr_count($cmd, 'WindowsPowerShell\v1.0\powershell.exe" -NoProfile -Command') === 1);
$dataStart = strpos($cmd, '::MP_PORTAL_B64:');
$preElevation = $dataStart === false ? $cmd : substr($cmd, 0, $dataStart);
t('CMD completes the direct PowerShell UAC handoff before inert ticket data', $dataStart !== false
    && strpos($preElevation, $ticket) === false
    && strpos($cmd, 'set "MP_TICKET=') === false
    && strpos($cmd, ':mp_elevated') === false
    && strpos($cmd, '--mp-elevated') === false);
t('CMD performs no bootstrap filesystem or network mutation before elevation',
    !preg_match('/(?:mkdir|rmdir|del \/|installer_manifest|installer_artifact|Invoke-WebRequest|Invoke-RestMethod)/i', $preElevation));
$elevationLine = '';
foreach (explode("\r\n", $cmd) as $cmdLine) {
    if (strpos($cmdLine, '-Verb RunAs') !== false) { $elevationLine = $cmdLine; break; }
}
t('UAC command line contains only the script-path handoff, never install secrets',
    $elevationLine !== ''
    && strpos($elevationLine, '$env:MP_SELF') !== false
    && strpos($elevationLine, $ticket) === false
    && stripos($elevationLine, 'MP_TICKET') === false
    && stripos($elevationLine, 'ENROLLKEY') === false
    && stripos($elevationLine, 'Authorization') === false
    && stripos($elevationLine, 'manifest') === false);
t('CMD handles UAC cancellation visibly before returning the cancellation code',
    strpos($cmd, 'NativeErrorCode -eq 1223') !== false
    && strpos($cmd, '$cancelled=$true;$rc=1223') !== false
    && strpos($cmd, 'Milepost installation was canceled') !== false
    && strpos($cmd, 'Read-Host') !== false);
t('CMD keeps install failures visible and names the durable safe result log',
    strpos($cmd, 'Milepost installation failed with exit code') !== false
    && strpos($cmd, 'Milepost secure handoff failed before installation; stage=') !== false
    && strpos($cmd, 'Milepost bootstrap failed before protected logging; stage=') !== false
    && strpos($cmd, 'If InstallerCache is absent: stage=bootstrap_process') !== false
    && strpos($cmd, 'C:\\ProgramData\\8WestIT\\InstallerCache\\MilepostInstallerResult.log') !== false
    && strpos($cmd, 'Press Enter to close') !== false);
t('CMD exposes every secret-free protected-cache operation code before a result log exists',
    strpos($cmd, 'Milepost protected storage failed; cache_step=') !== false
    && strpos($cmd, '$rc -ge 221 -and $rc -le 239') !== false
    && strpos($cmd, "@('paths_resolution','programdata_path','programdata_owner','programdata_acl'") !== false
    && strpos($cmd, "'residue_inspection','residue_evidence','residue_removal'") !== false
    && strpos($cmd, "'vendor_validation','vendor_security','vendor_creation','vendor_verification'") !== false
    && strpos($cmd, "'cache_validation','cache_security','cache_creation','cache_verification'") !== false
    && strpos($cmd, "'result_log_validation','result_log_create','result_log_security','result_log_verification')") !== false);
t('CMD propagates the elevated child and PowerShell result codes',
    strpos($cmd, '$rc=[int]$process.ExitCode') !== false
    && strpos($cmd, 'exit $rc') !== false
    && strpos($cmd, 'call exit /b %%ERRORLEVEL%%') !== false);
$handoffSource = id_elevated_handoff_source();
t('both PowerShell stages consume one renderer-pinned payload snapshot in memory',
    strpos($cmd, 'ComputeHash($bytes)') !== false
    && strpos($cmd, 'Start-Process -FilePath $trustedPs') !== false
    && strpos($cmd, 'ComputeHash($bytes,$payloadOffset,$payloadLength)') !== false
    && strpos($cmd, 'Equals($payloadActual,$payloadExpect') < strpos($cmd, 'Start-Process -FilePath $trustedPs')
    && strpos($handoffSource, '[IO.FileShare]::Read') !== false
    && strpos($handoffSource, 'ComputeHash($bytes)') !== false
    && strpos($handoffSource, '$expectPayload=') !== false
    && strpos($handoffSource, "\$handoffStage='binding'") !== false
    && strpos($handoffSource, "\$handoffCode=201") !== false
    && strpos($handoffSource, 'exit $handoffCode') !== false
    && strpos($handoffSource, '$payloadText=[Text.Encoding]::UTF8.GetString($bytes,$payloadOffset,$payloadLength)') !== false
    && strpos($handoffSource, '[ScriptBlock]::Create($scriptText)') !== false
    && !preg_match('/(?:%TEMP%|MP_B64F|MP_PS1|\.ps1"|mkdir|rmdir|del \/|Start-Process[^\r\n]+MP_CMD)/i', $cmd));
$cmdExecutableLines = array_values(array_filter(explode("\r\n", $cmd),
    static fn(string $line): bool => $line !== '' && !str_starts_with($line, '::MP_')));
t('CMD has exactly one first executable line and only inert digest-bound records after it',
    count($cmdExecutableLines) === 1
    && str_starts_with($cmdExecutableLines[0], '@setlocal ')
    && strpos($cmdExecutableLines[0], 'call "%%__APPDIR__%%WindowsPowerShell') !== false);

try { id_render_bootstrap_cmd($ps1, 'http://insecure', $ticket); $threw = false; } catch (Throwable $e) { $threw = true; }
t('CMD rendering refuses a non-https portal', $threw);
try { id_render_bootstrap_cmd($ps1, 'https://support.8westit.com', 'bad ticket!'); $threw2 = false; } catch (Throwable $e) { $threw2 = true; }
t('CMD rendering refuses a malformed ticket', $threw2);

t('manifest response rejects a wrong same-host artifact path', id_manifest_response($key64, 'https://support.8westit.com/installer_manifest.php', hash('sha256', 'x'), 1234, 'lite', 'https://support.8westit.com', $cfg) === null);
$cfgReq = id_delivery_config(['mode' => 'immutable', 'require_authenticode' => true, 'expected_publisher' => '8 West IT, LLC', 'allowed_thumbprints' => [str_repeat('a', 40)]]);
t('manifest response allows required authenticode with complete policy', is_array(id_manifest_response($key64, 'https://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 10, 'lite', 'https://support.8westit.com', $cfgReq)));
$cfgReqBad = id_delivery_config(['mode' => 'immutable', 'require_authenticode' => true, 'expected_publisher' => '', 'allowed_thumbprints' => []]);
t('manifest response rejects required authenticode with empty policy', id_manifest_response($key64, 'https://support.8westit.com/installer_artifact.php', hash('sha256', 'x'), 10, 'lite', 'https://support.8westit.com', $cfgReqBad) === null);

/* ── C5: app_secret validation, exclusive expiry, strict nonce ────────────────────────────────── */
t('app_secret: sample placeholder rejected', !id_app_secret_ok('CHANGE_ME_64_HEX_CHARS'));
t('app_secret: too short rejected', !id_app_secret_ok(str_repeat('a', 31)));
t('app_secret: empty rejected', !id_app_secret_ok(''));
t('app_secret: strong value accepted', id_app_secret_ok(bin2hex(random_bytes(32))));
$tkExp = id_make_install_ticket($sub, 9, 1800, $now, str_repeat('a', 16));
t('ticket at EXACT expiry is rejected (exclusive boundary)', id_verify_install_ticket($sub, $tkExp, $now + 1800) === null);
t('ticket one second before expiry is accepted', id_verify_install_ticket($sub, $tkExp, $now + 1799) === 9);
t('ticket with a wrong-length nonce is rejected', id_verify_install_ticket($sub, $forge(array_merge($base, ['nonce' => id_b64url_encode(str_repeat('a', 8))])), $now) === null);
t('ticket with a correct 16-byte nonce is accepted', id_verify_install_ticket($sub, $forge(array_merge($base, ['nonce' => id_b64url_encode(str_repeat('a', 16))])), $now) === 5);

/* ── C2: release artifact evidence chain ──────────────────────────────────────────────────────── */
$goodSha = hash('sha256', 'FAKE-MSI-BYTES-0123456789');
$mkRecord = static function (string $variant, int $size, string $sha) {
    return ['variant' => $variant, 'filename' => "agent-template-$variant.msi", 'sizeBytes' => $size, 'sha256' => $sha,
        'signature' => ['status' => 'Valid', 'signerSubject' => 'CN=8 West IT, LLC', 'thumbprint' => str_repeat('A', 40), 'digestAlgorithm' => 'SHA256', 'timestamp' => 'none']];
};
$liteRec = $mkRecord('lite', 25, $goodSha);
$fullRec = $mkRecord('full', 99, hash('sha256', 'full'));
$evidenceOk = ['kind' => 'milepost-immutable-artifact-evidence', 'schemaVersion' => '1.0.0', 'artifacts' => [$liteRec, $fullRec]];
t('a well-formed evidence envelope validates', id_validate_artifact_evidence($evidenceOk));
t('an evidence envelope with the wrong kind is invalid',
    !id_validate_artifact_evidence(array_merge($evidenceOk, ['kind' => 'wrong'])));
t('an evidence envelope without a schema version is invalid',
    !id_validate_artifact_evidence(['kind' => 'milepost-immutable-artifact-evidence', 'artifacts' => [$liteRec, $fullRec]]));
t('a well-formed evidence record validates', id_validate_evidence_record($liteRec));
t('record with wrong filename is invalid', !id_validate_evidence_record(array_merge($liteRec, ['filename' => 'evil.msi'])));
t('record with zero size is invalid', !id_validate_evidence_record(array_merge($liteRec, ['sizeBytes' => 0])));
t('record with non-int size is invalid', !id_validate_evidence_record(array_merge($liteRec, ['sizeBytes' => '25'])));
t('record with uppercase sha is invalid', !id_validate_evidence_record(array_merge($liteRec, ['sha256' => strtoupper($goodSha)])));
t('record missing signature is invalid', !id_validate_evidence_record(['variant' => 'lite', 'filename' => 'agent-template-lite.msi', 'sizeBytes' => 25, 'sha256' => $goodSha]));
t('lite record is selected', id_evidence_record_for_variant($evidenceOk, 'lite')['sizeBytes'] === 25);
t('full record is selected', id_evidence_record_for_variant($evidenceOk, 'full')['sizeBytes'] === 99);
t('duplicate variant records are rejected', id_evidence_record_for_variant(['artifacts' => [$liteRec, $liteRec]], 'lite') === null);
t('missing variant record is rejected', id_evidence_record_for_variant(['artifacts' => [$fullRec]], 'lite') === null);
t('evidence matches the actual file', id_evidence_matches_actual($liteRec, 'agent-template-lite.msi', 25, $goodSha));
t('evidence mismatch on size fails', !id_evidence_matches_actual($liteRec, 'agent-template-lite.msi', 26, $goodSha));
t('evidence mismatch on sha fails', !id_evidence_matches_actual($liteRec, 'agent-template-lite.msi', 25, hash('sha256', 'other')));
t('evidence mismatch on filename fails', !id_evidence_matches_actual($liteRec, 'agent-template-full.msi', 25, $goodSha));
// Evidence file reader: present+valid, malformed→null (fail closed), absent→null.
$evDir = sys_get_temp_dir() . '/mp-ev-' . bin2hex(random_bytes(6));
@mkdir($evDir, 0700, true);
file_put_contents($evDir . '/immutable-artifact-evidence.json', json_encode($evidenceOk));
t('evidence file reads back valid', is_array(id_read_artifact_evidence([$evDir . '/immutable-artifact-evidence.json'])));
file_put_contents($evDir . '/bad.json', '{"kind":"wrong","artifacts":[]}');
t('evidence file with wrong kind fails closed', id_read_artifact_evidence([$evDir . '/bad.json']) === null);
t('absent evidence file yields null (fail closed)', id_read_artifact_evidence([$evDir . '/nope.json']) === null);
@unlink($evDir . '/immutable-artifact-evidence.json'); @unlink($evDir . '/bad.json'); @rmdir($evDir);

/* ── C1: real-bootstrap CMD reconstruction (non-cumulative, byte-for-byte, bounded lines) ──────── */
$realPs1 = (string)file_get_contents(__DIR__ . '/../resources/immutable_installer_bootstrap.ps1');
t('the real bootstrap file is non-trivial', strlen($realPs1) > 3000);
$cmdReal = id_render_bootstrap_cmd($realPs1, 'https://support.8westit.com', $ticket);
t('CMD does NOT use the cumulative %MP_B64% self-append', strpos($cmdReal, 'MP_B64=%MP_B64%') === false);
$cmdLines = explode("\r\n", $cmdReal);
// Worst-case expansion: substitute the env vars with pessimistic values and assert every line < 8191.
$sub200 = str_repeat('X', 200);
$maxExpanded = 0;
foreach ($cmdLines as $ln) {
    $ex = str_replace(['%MP_APPDIR%', '%MP_CMD%', '%MP_PS%', '%MP_SELF%', '%ERRORLEVEL%', '%MP_RC%', '%MP_TICKET%', '%MP_PORTAL%'],
        [$sub200, $sub200 . '\\cmd.exe', $sub200 . '\\powershell.exe', $sub200 . '\\installer.cmd', '2147483647', '2147483647', $ticket, 'https://support.8westit.com'], $ln);
    $maxExpanded = max($maxExpanded, strlen($ex));
}
t('every emitted CMD line stays under the 8191 expanded-command limit', $maxExpanded < 8191);
// Reconstruct the base64 from the independent chunk lines and decode byte-for-byte back to the PS1.
$reB64 = '';
foreach ($cmdLines as $ln) {
    if (preg_match('/^::MP_SCRIPT_B64:([A-Za-z0-9+\/]+={0,2})$/', $ln, $mm)) { $reB64 .= $mm[1]; }
}
t('the CMD reconstructs the bootstrap PS1 byte-for-byte', base64_decode($reB64) === $realPs1);
t('the real-bootstrap CMD carries the ticket in its digest-bound data region',
    $markerOne($cmdReal, '::MP_TICKET_B64:') === $ticket && strpos($cmdReal, $ticket) === false);
$realPayloadOffset = strpos($cmdReal, "\r\n");
$realPayload = $realPayloadOffset === false ? '' : substr($cmdReal, $realPayloadOffset + 2);
preg_match_all('/[a-f0-9]{64}/', $cmdReal, $realHexValues);
t('the real-bootstrap CMD contains only its non-secret payload digest, never a raw key',
    strpos($cmdReal, $key64) === false
    && count($realHexValues[0]) === 1
    && hash_equals(hash('sha256', $realPayload), $realHexValues[0][0] ?? ''));
// A portal URL requiring CMD-safe handling: a path is fine; metacharacters are refused.
$cmdPath = id_render_bootstrap_cmd($realPs1, 'https://support.8westit.com/webapp/portal', $ticket);
t('CMD handles a portal URL with a path segment',
    $markerOne($cmdPath, '::MP_PORTAL_B64:') === 'https://support.8westit.com/webapp/portal');
$safePortalUrls = [
    'https://portal.example',
    'https://portal.example:8443/milepost/install',
];
foreach ($safePortalUrls as $safePortalUrl) {
    t('portal URL grammar accepts a normal host, optional port, and safe path: ' . $safePortalUrl,
        id_portal_url_is_cmd_safe($safePortalUrl));
}
$unsafePortalUrls = [
    'https://portal.example/"$(not-run)',
    'https://portal.example/$(not-run)',
    'https://portal.example/`not-run`',
    "https://portal.example/line\nbreak",
    'https://portal.example/path?ticket=value',
    'https://portal.example/#fragment',
];
foreach ($unsafePortalUrls as $unsafePortalUrl) {
    t('portal URL grammar rejects shell, control, query, or fragment syntax',
        !id_portal_url_is_cmd_safe($unsafePortalUrl));
}

/* macOS hosted installer: render the exact root-run Bash from one pure helper. */
$macTicket = implode('', ['CI_', 'INSTALL_', 'TICKET']);
$macArmSha = str_repeat('a', 64);
$macAMD64Sha = str_repeat('b', 64);
$macScript = mp_mac_installer_script(
    'https://portal.example:8443/milepost',
    $macTicket,
    $macArmSha,
    $macAMD64Sha
);
t('Mac installer renders the validated base URL as a POSIX single-quoted literal',
    strpos($macScript, "BASE='https://portal.example:8443/milepost'") !== false);
t('Mac installer renders every required value and leaves no template placeholder',
    strpos($macScript, $macTicket) !== false
    && strpos($macScript, $macArmSha) !== false
    && strpos($macScript, $macAMD64Sha) !== false
    && strpos($macScript, '__MP_') === false);
t('Mac installer restricts initial and redirected ticket downloads to HTTPS',
    strpos($macScript, "--proto '=https' --proto-redir '=https' --config -") !== false);
t('Mac installer supplies the ticket through curl stdin config, never header argv',
    strpos($macScript, 'header = "Authorization: Milepost-Install ${TICKET}"') !== false
    && strpos($macScript, '-H "$AUTH"') === false
    && strpos($macScript, '--header') === false);
t('Mac binary digest config accepts canonical lowercase SHA-256 only',
    mp_mac_binary_sha256(['sha256_arm64' => strtoupper($macArmSha)], 'arm64') === $macArmSha
    && mp_mac_binary_sha256(['sha256_amd64' => 'bad'], 'amd64') === null
    && mp_mac_binary_sha256(['sha256_arm64' => $macArmSha], 'sparc') === null);

$macRejectsUnsafe = true;
foreach ([
    ['https://portal.example/$(not-run)', $macTicket, $macArmSha, $macAMD64Sha],
    ['https://portal.example', 'bad ticket', $macArmSha, $macAMD64Sha],
    ['https://portal.example', $macTicket, strtoupper($macArmSha), $macAMD64Sha],
] as $unsafeMacArgs) {
    try {
        mp_mac_installer_script(...$unsafeMacArgs);
        $macRejectsUnsafe = false;
    } catch (InvalidArgumentException $e) {
        // Expected: closed grammar rejects the input before rendering root-run text.
    }
}
t('Mac installer renderer rejects unsafe URL, ticket, and digest inputs', $macRejectsUnsafe);

/* Westy Companion for Mac is bundled only behind its own exact digest pin. */
$companionSha = str_repeat('c', 64);
$withCompanion = mp_mac_installer_script('https://portal.example/milepost', $macTicket, $macArmSha, $macAMD64Sha, '', $companionSha);
t('Mac installer pins the bundled companion digest when configured',
    strpos($withCompanion, 'EXPECTED_COMPANION_SHA="' . $companionSha . '"') !== false
    && strpos($withCompanion, '__MP_') === false);
t('Mac installer leaves the companion out by default',
    strpos($macScript, 'EXPECTED_COMPANION_SHA=""') !== false);
t('Mac installer installs the companion only after the agent is committed',
    strpos($withCompanion, 'SUCCESS=1') < strpos($withCompanion, 'install_westy_companion "$TMP/westy-companion.zip"'));
$companionRejectsUnsafe = true;
foreach ([strtoupper($companionSha), str_repeat('c', 63), $companionSha . "\n", 'x'] as $unsafeCompanion) {
    try {
        mp_mac_installer_script('https://portal.example', $macTicket, $macArmSha, $macAMD64Sha, '', $unsafeCompanion);
        $companionRejectsUnsafe = false;
    } catch (InvalidArgumentException $e) {
        // Expected: only an exact lowercase SHA-256 may enter root-run text.
    }
}
t('Mac installer renderer rejects a malformed companion digest', $companionRejectsUnsafe);
t('Companion digest config accepts canonical SHA-256 only',
    mp_mac_companion_sha256(['companion_sha256' => strtoupper($companionSha)]) === $companionSha
    && mp_mac_companion_sha256(['companion_sha256' => '']) === null
    && mp_mac_companion_sha256(['companion_sha256' => 'bad']) === null
    && mp_mac_companion_sha256([]) === null);

$threwMeta = false;
try { id_render_bootstrap_cmd($realPs1, 'https://h/a&b', $ticket); } catch (Throwable $e) { $threwMeta = true; }
t('CMD rendering refuses a portal URL with CMD metacharacters', $threwMeta);

/* ── Legacy placeholder untouched (byte-patch length invariant) ───────────────────────────────── */
t('legacy 64-char placeholder length is preserved', strlen('8WESTIT-ENROLLKEY-PLACEHOLDER-' . str_repeat('0', 64 - strlen('8WESTIT-ENROLLKEY-PLACEHOLDER-'))) === 64);

/* ── Installer drift: what the RPM incident actually was ───────────────────────────────────────
 * 2026-08-06: the MSIs in the trusted installers directory were replaced and the evidence file that
 * vouches for them was not regenerated. Every agent installation refused for ~37 HOURS with a bare
 * "unauthorized", and nobody found out until it failed in front of a client. Nothing was watching,
 * because the installers directory sits outside the deploy workflow — those files are placed by hand
 * and can drift apart silently. This is the comparison that would have caught it in minutes. */

$EV = ['kind' => 'milepost-immutable-artifact-evidence', 'schemaVersion' => '1.0.0', 'artifacts' => [
    $mkRecord('full', 100, str_repeat('a', 64)),
    $mkRecord('lite', 50, str_repeat('b', 64)),
]];
$PINS   = ['full' => str_repeat('a', 64), 'lite' => str_repeat('b', 64)];
$ACTUAL = [
    'full' => ['filename' => 'agent-template-full.msi', 'bytes' => 100, 'sha256' => str_repeat('a', 64)],
    'lite' => ['filename' => 'agent-template-lite.msi', 'bytes' => 50,  'sha256' => str_repeat('b', 64)],
];

t('a healthy installer directory reports no drift', id_drift_findings($EV, $PINS, $ACTUAL) === []);

// THE ACTUAL INCIDENT: new bytes on disk, stale evidence describing the old ones.
$replaced = $ACTUAL;
$replaced['full'] = ['filename' => 'agent-template-full.msi', 'bytes' => 111, 'sha256' => str_repeat('c', 64)];
$f1 = id_drift_findings($EV, $PINS, $replaced);
t('a replaced artifact with stale evidence is reported', count($f1) >= 1);
t('the finding names the variant', ($f1[0]['variant'] ?? '') === 'full');
t('the finding says the evidence does not match', in_array('evidence_mismatch', array_column($f1, 'kind'), true));

// THE OTHER HALF of the same incident: config pinned 1.15.0 while the served templates were 1.13.2,
// so self-update failed its hash check silently on every opt-in.
$f2 = id_drift_findings($EV, ['full' => str_repeat('d', 64), 'lite' => str_repeat('b', 64)], $ACTUAL);
t('a config pin that disagrees with the artifact is reported', in_array('pin_mismatch', array_column($f2, 'kind'), true));
t('only the disagreeing variant is reported', count($f2) === 1 && $f2[0]['variant'] === 'full');

// Absence must be loud, never "nothing to compare, therefore fine".
t('a missing artifact is reported', in_array('artifact_missing',
    array_column(id_drift_findings($EV, $PINS, ['lite' => $ACTUAL['lite']]), 'kind'), true));
t('a missing evidence record is reported', in_array('evidence_missing',
    array_column(id_drift_findings(array_merge($EV, ['artifacts' => []]), $PINS, $ACTUAL), 'kind'), true));
t('an unreadable evidence file is reported, not skipped',
    count(id_drift_findings([], $PINS, $ACTUAL)) > 0);
t('an envelope installer_manifest would reject cannot report healthy',
    id_drift_findings(array_merge($EV, ['kind' => 'wrong']), $PINS, $ACTUAL) !== []);
// A missing pin is NOT drift: agent_update may legitimately not pin a variant.
t('an absent config pin is not drift', id_drift_findings($EV, [], $ACTUAL) === []);

/* Three ways this reported HEALTHY when it should not have, found by running adversarial inputs
 * through it after another reviewer flagged that "evidence can falsely report healthy". */

// (1) A pin that EXISTS but is blank is a BROKEN pin, not "no pin". A half-edited config during a
//     release is exactly when this check should be loudest — self-update is failing hash checks.
t('a present-but-blank pin is drift, not "no pin"',
    in_array('pin_blank', array_column(id_drift_findings($EV, ['full' => '', 'lite' => $PINS['lite']], $ACTUAL), 'kind'), true));
t('a whitespace-only pin is drift too',
    in_array('pin_blank', array_column(id_drift_findings($EV, ['full' => "  \t ", 'lite' => $PINS['lite']], $ACTUAL), 'kind'), true));
t('only the blank one is reported',
    count(id_drift_findings($EV, ['full' => '', 'lite' => $PINS['lite']], $ACTUAL)) === 1);

// (2) Two records for one variant is an ambiguous evidence file. Taking the first silently blesses
//     whichever happens to be first; the honest answer is to refuse to interpret it.
$dupeEv = array_merge($EV, ['artifacts' => array_merge($EV['artifacts'],
    [$mkRecord('full', 1, str_repeat('f', 64))])]);
t('a duplicate evidence record for one variant is drift',
    in_array('evidence_ambiguous', array_column(id_drift_findings($dupeEv, $PINS, $ACTUAL), 'kind'), true));

// (3) A malformed record must not emit a PHP warning into the log while it reports, and even a
//     record whose filename/size/SHA happen to match must fail the same strict validation as the
//     live manifest endpoint (signature evidence, integer size, lowercase SHA).
$malformed = array_merge($EV, ['artifacts' => [
    ['variant' => 'full', 'filename' => 'agent-template-full.msi', 'sizeBytes' => 100],   // no sha256
    $EV['artifacts'][1],
]]);
$warned = false;
set_error_handler(function () use (&$warned) { $warned = true; return true; });
$mf = id_drift_findings($malformed, $PINS, $ACTUAL);
restore_error_handler();
t('a record missing sha256 is reported', $mf !== []);
t('and it does so without raising a PHP warning', $warned === false);
$missingSignature = array_merge($EV, ['artifacts' => [
    ['variant' => 'full', 'filename' => 'agent-template-full.msi', 'sizeBytes' => 100, 'sha256' => str_repeat('a', 64)],
    $EV['artifacts'][1],
]]);
t('matching filename/size/sha without signature evidence cannot report healthy',
    in_array('evidence_malformed', array_column(id_drift_findings($missingSignature, $PINS, $ACTUAL), 'kind'), true));
$stringSize = $EV;
$stringSize['artifacts'][0]['sizeBytes'] = '100';
t('a type-coerced size that installer_manifest refuses cannot report healthy',
    in_array('evidence_malformed', array_column(id_drift_findings($stringSize, $PINS, $ACTUAL), 'kind'), true));
$uppercaseSha = $EV;
$uppercaseSha['artifacts'][0]['sha256'] = strtoupper($uppercaseSha['artifacts'][0]['sha256']);
t('an uppercase SHA that installer_manifest refuses cannot report healthy',
    in_array('evidence_malformed', array_column(id_drift_findings($uppercaseSha, $PINS, $ACTUAL), 'kind'), true));
t('size disagreement alone is drift', in_array('evidence_mismatch', array_column(
    id_drift_findings($EV, $PINS, array_merge($ACTUAL, ['lite' => ['filename' => 'agent-template-lite.msi', 'bytes' => 51, 'sha256' => str_repeat('b', 64)]])),
    'kind'), true));

/* A signed release can match every byte/hash and still be rejected by the old certificate pin. */
$signingPolicy = id_delivery_config(['require_authenticode' => true,
    'expected_publisher' => '8 West IT, LLC', 'allowed_thumbprints' => [str_repeat('A', 40)]]);
t('matching release signing policy is healthy', id_signing_policy_findings($EV, $signingPolicy) === []);
$stalePolicy = $signingPolicy;
$stalePolicy['allowed_thumbprints'] = [str_repeat('B', 40)];
$staleFindings = id_signing_policy_findings($EV, $stalePolicy);
t('stale certificate policy fails for both otherwise healthy installers',
    id_drift_findings($EV, $PINS, $ACTUAL) === [] && count($staleFindings) === 2
    && array_column($staleFindings, 'kind') === ['signer_pin_mismatch', 'signer_pin_mismatch']);
$rotated = $EV;
$rotated['artifacts'][1]['signature']['thumbprint'] = str_repeat('B', 40);
$rotationFindings = id_signing_policy_findings($rotated, $signingPolicy);
t('different signing leaves are checked independently for full and lite',
    count($rotationFindings) === 1 && $rotationFindings[0]['variant'] === 'lite');
$overlapPolicy = $signingPolicy;
$overlapPolicy['allowed_thumbprints'][] = str_repeat('B', 40);
t('explicitly approved overlapping release certificates pass', id_signing_policy_findings($rotated, $overlapPolicy) === []);
$badPublisher = $signingPolicy;
$badPublisher['expected_publisher'] = 'Another Publisher';
t('valid certificates from an unexpected publisher fail',
    array_column(id_signing_policy_findings($EV, $badPublisher), 'kind') === ['publisher_mismatch', 'publisher_mismatch']);
$invalidSignature = $EV;
$invalidSignature['artifacts'][0]['signature']['status'] = 'NotTrusted';
t('matching publisher and pin never bless non-valid signature evidence',
    (id_signing_policy_findings($invalidSignature, $signingPolicy)[0]['kind'] ?? '') === 'signature_not_valid');
foreach (['expected_publisher' => '', 'allowed_thumbprints' => [], 'allowed_thumbprints_bad' => ['not-a-thumbprint']] as $field => $value) {
    $incomplete = $signingPolicy;
    $incomplete[$field === 'allowed_thumbprints_bad' ? 'allowed_thumbprints' : $field] = $value;
    t('required signing policy refuses incomplete ' . $field,
        (id_signing_policy_findings($EV, $incomplete)[0]['kind'] ?? '') === 'signing_policy_incomplete');
}
$notRequired = $stalePolicy;
$notRequired['require_authenticode'] = false;
t('optional signing policy does not invent a required check', id_signing_policy_findings($EV, $notRequired) === []);
$normalizedPolicy = $signingPolicy;
$normalizedPolicy['allowed_thumbprints'] = [strtolower(str_repeat('A', 40))];
$normalizedPolicy['expected_publisher'] = '8 west it, llc';
t('certificate and publisher comparison matches Windows case normalization', id_signing_policy_findings($EV, $normalizedPolicy) === []);

/* Modular catalog admission and exact-module byte delivery. Synthetic media only. */
$wp = ['schema'=>MP_WP_SCHEMA, 'source_commit'=>str_repeat('a',40), 'source_clean'=>true,
    'versions'=>['agent'=>'1.26.19','msi'=>'1.26.19.0','companion'=>'0.1.14','executor'=>'0.160.1'],
    'features'=>['included'=>['agent','westy','execution'], 'agent_exe_sha256'=>str_repeat('b',64),
        'companion_exe_sha256'=>str_repeat('c',64), 'executor_sha256'=>str_repeat('d',64), 'source_inventory_sha256'=>str_repeat('e',64)],
    'packages'=>[]];
$wpPolicy = ['require_authenticode'=>true,'expected_publisher'=>'8 West Ventures, LLC','allowed_thumbprints'=>[str_repeat('A',40)]];
$wpFiles = []; $wpDirs = [];
foreach (['embedded','modular'] as $layout) foreach (['lite','full'] as $variant) {
    $contents = "synthetic-$layout-$variant";
    $p = ['filename'=>id_installer_filename($variant),'bytes'=>strlen($contents),'sha256'=>hash('sha256',$contents),'payloads'=>[],
        'signature'=>['status'=>'Valid','digestAlgorithm'=>'SHA256','timestamp'=>'synthetic-test-only',
            'signerSubject'=>'CN=8 West Ventures, LLC','thumbprint'=>str_repeat('A',40)]];
    if ($layout==='modular') foreach (($variant==='full'?['execution','remote']:['execution']) as $module) {
        $p['payloads'][]=['module'=>$module,'filename'=>'milepost-'.$module.'.cab','bytes'=>strlen($contents),'sha256'=>hash('sha256',$contents)];
    }
    $wp['packages'][$layout][$variant]=$p;
    $dir=$tmp.'/installers/packages/'.$wp['source_commit'].'/'.$layout.'/'.$variant;
    mkdir($dir,0700,true); $wpDirs[]=$dir;
    foreach (array_merge([$p],$p['payloads']) as $a) { $path=$dir.'/'.$a['filename'];file_put_contents($path,$contents);$wpFiles[]=$path; }
}
$wpAccepts=static function(array $value,array $policy) : bool {try{mp_wp_validate($value,$policy);return true;}catch(Throwable){return false;}};
t('valid signed catalog preserves all included features in four package choices', $wpAccepts($wp,$wpPolicy));
foreach (['source_clean','signature','module','size','version','feature','path'] as $case) {
    $bad=$wp;
    if($case==='source_clean')$bad['source_clean']=false;
    if($case==='signature')$bad['packages']['modular']['lite']['signature']['status']='NotSigned';
    if($case==='module')$bad['packages']['modular']['lite']['payloads'][]=$wp['packages']['modular']['full']['payloads'][1];
    if($case==='size')$bad['packages']['modular']['full']['bytes']=25000000;
    if($case==='version')$bad['versions']['msi']='1.26.18.0';
    if($case==='feature')$bad['features']['included']=['agent'];
    if($case==='path')$bad['packages']['modular']['full']['payloads'][0]['filename']='../execution.cab';
    t('catalog refuses '.$case.' without weakening legacy delivery', !$wpAccepts($bad,$wpPolicy));
}
$wrongPin=$wpPolicy;$wrongPin['allowed_thumbprints']=[str_repeat('B',40)];
t('catalog refuses an otherwise valid signer outside current policy',!$wpAccepts($wp,$wrongPin));
$wpJson=json_encode($wp,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
file_put_contents($tmp.'/installers/windows-package-catalog.json',$wpJson);
$wpPolicy['package_catalog_sha256']=hash('sha256',$wpJson);
$loaded=mp_wp_load($tmp,$wpPolicy);
$p=mp_wp_package($loaded,'modular','lite');
mp_wp_verify_files($tmp,$p);
t('new-install module plan and updater plan share exact catalog/source',mp_wp_wire($p,'https://example.test','/installer_artifact.php')['catalog_sha256']===mp_wp_wire($p,'https://example.test','/api/agent_update.php')['catalog_sha256']);
t('Lite selects only the included executor cabinet',count($p['payloads'])===1 && $p['payloads'][0]['module']==='execution');
$remoteRefused=false;try{mp_wp_artifact($p,'remote');}catch(Throwable){$remoteRefused=true;}
t('a request cannot add Full remote media to a Lite enrollment',$remoteRefused);
$artifact=mp_wp_artifact($p,'execution');
$handle=mp_wp_open($tmp.'/installers/packages',mp_wp_relative($p,$artifact),$artifact);
t('streamed bytes are the exact bytes verified on the same descriptor',stream_get_contents($handle)==='synthetic-modular-lite');fclose($handle);
$stale=['catalog'=>str_repeat('f',64),'layout'=>'modular','variant'=>'lite','module'=>'core'];
t('stale release request cannot silently fetch the latest candidate',!mp_wp_request_matches($stale,$p));
$selector=['catalog'=>$p['catalog_sha256'],'layout'=>'modular','variant'=>'lite','module'=>'core'];
t('only an exact catalog and module tuple is accepted',mp_wp_request_matches($selector,$p));
foreach (['ticket'=>'credential','path'=>'../core.msi','url'=>'https://other.example/core'] as $field=>$value) {
    t('request rejects extra '.$field.' selector',!mp_wp_request_matches($selector+[$field=>$value],$p));
}
foreach (['../core','remote','',[]] as $module) {
    $bad=$selector;$bad['module']=$module;
    t('request rejects malformed or unselected module',!mp_wp_request_matches($bad,$p));
}
$updates=['enabled'=>true,'target_version'=>'1.26.19'];
t('drift report validates all four package sets and the enabled target',mp_wp_drift_findings($tmp,$wpPolicy,$updates)===[]);
t('drift report rejects target mismatch',(mp_wp_drift_findings($tmp,$wpPolicy,['enabled'=>true,'target_version'=>'1.26.20'])[0]['kind']??'')==='package_target');
$badPolicy=$wpPolicy;$badPolicy['allowed_thumbprints']=[str_repeat('F',40)];
t('drift report uses the same signer policy as serving',(mp_wp_drift_findings($tmp,$badPolicy,$updates)[0]['kind']??'')==='package_catalog');
file_put_contents($tmp.'/installers/packages/'.mp_wp_relative($p,$artifact),'tampered');
$refused=false;try{mp_wp_verify_files($tmp,$p);}catch(Throwable){$refused=true;}
t('tampered required module prevents candidate advertisement',$refused);
t('drift report names the exact damaged layout and variant',(mp_wp_drift_findings($tmp,$wpPolicy,$updates)[0]['variant']??'')==='modular/lite');
file_put_contents($tmp.'/installers/windows-package-catalog.json',$wpJson.' ');
$refused=false;try{mp_wp_load($tmp,$wpPolicy);}catch(Throwable){$refused=true;}
t('catalog itself is pinned independently of on-disk payloads',$refused);
t('no publication preserves existing enrollment behavior',mp_wp_load($tmp,[])===null);
foreach($wpFiles as $path)unlink($path);
foreach($wpDirs as $dir)rmdir($dir);
foreach(['embedded','modular'] as $layout)rmdir($tmp.'/installers/packages/'.$wp['source_commit'].'/'.$layout);
rmdir($tmp.'/installers/packages/'.$wp['source_commit']);rmdir($tmp.'/installers/packages');
unlink($tmp.'/installers/windows-package-catalog.json');

/* cleanup */
@unlink($tmp . '/installers/agent-template-lite.msi');
@rmdir($tmp . '/installers');
@rmdir($tmp);

echo "\n";
if ($FAIL > 0) { echo "IMMUTABLE DELIVERY TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "IMMUTABLE DELIVERY TESTS PASSED: all $PASS checks passed.\n";
exit(0);
