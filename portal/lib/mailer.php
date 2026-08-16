<?php
/**
 * Milepost — minimal, dependency-free SMTP mailer.
 *
 * The portal has no composer/build step, so this is a small hand-rolled SMTP client (AUTH LOGIN,
 * STARTTLS or implicit SSL) rather than PHPMailer. Config comes from config.php `alerts`:
 *   from, from_name, smtp{host,port,secure('tls'|'ssl'|''),user,pass}.
 * When smtp.host is empty it falls back to PHP mail() (works, but deliverability is poorer).
 *
 * Body is sent as UTF-8 text/plain, base64-encoded, so unicode in alert messages (°C, ≥) survives.
 * Returns true on success; on failure returns false and sets $err.
 *
 * Delivery transports, first match wins:
 *   1. Microsoft Graph sendMail (config `alerts.graph{tenant_id,client_id,client_secret,sender}`) —
 *      OAuth client-credentials over HTTPS. Works with Entra security defaults ON (basic-auth SMTP
 *      is blocked there: "535 5.7.139 ... locked by your organization's security defaults policy",
 *      measured 2026-07-22) and is unaffected by Microsoft's basic-auth retirement (default-off end
 *      of Dec 2026). Needs a single-tenant Entra app/client secret plus an exact-mailbox Exchange
 *      Online `Application Mail.Send` RBAC assignment. Do not add tenant-wide Graph Mail.Send: Entra
 *      API permissions and Exchange application RBAC are additive. No mailbox password is stored.
 *   2. SMTP (config `alerts.smtp`) — kept intact as the provider-agnostic fallback.
 *   3. PHP mail() when neither is configured.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** The configured alerts.graph block, or null unless ALL four fields are non-empty (fail closed). */
function mailer_graph_config(): ?array
{
    $a = cfg('alerts', []);
    $g = (is_array($a) && isset($a['graph']) && is_array($a['graph'])) ? $a['graph'] : [];
    $out = [];
    foreach (['tenant_id', 'client_id', 'client_secret', 'sender'] as $k) {
        $v = trim((string)($g[$k] ?? ''));
        if ($v === '') return null;
        $out[$k] = $v;
    }
    return $out;
}

/** One place that touches cURL (mirrors ai_http_post). ['http'=>int,'body'=>string] or ['error'=>string]. */
function mailer_http_post(string $url, array $headers, string $payload, int $timeout = 20): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => $payload,
    ]);
    $resp  = curl_exec($ch);
    $errno = curl_errno($ch);
    $cerr  = curl_error($ch);
    $http  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno !== 0) return ['error' => "could not reach Microsoft ({$cerr})"];
    return ['http' => $http, 'body' => (string)$resp];
}

/**
 * Send via Microsoft Graph /sendMail with an app-only (client-credentials) token.
 * The token is cached in-process per request only — the cron sends batches within one process, and
 * persisting tokens to disk would be a new secret store for a value that is refetched in <1s.
 * Errors carry the HTTP status + Microsoft's response body (capped) — never the secret or token.
 */
function mailer_send_graph(array $g, array $to, string $subject, string $body, ?string &$err = null): bool
{
    static $tokenCache = null;   // [client_id, expires_at, token]
    $now = time();
    $token = null;
    if (is_array($tokenCache) && $tokenCache[0] === $g['client_id'] && $tokenCache[1] > $now + 60) {
        $token = $tokenCache[2];
    }
    if ($token === null) {
        $r = mailer_http_post(
            'https://login.microsoftonline.com/' . rawurlencode($g['tenant_id']) . '/oauth2/v2.0/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type'    => 'client_credentials',
                'client_id'     => $g['client_id'],
                'client_secret' => $g['client_secret'],
                'scope'         => 'https://graph.microsoft.com/.default',
            ])
        );
        if (isset($r['error'])) { $err = 'Graph token request failed: ' . $r['error']; return false; }
        $j = json_decode($r['body'], true);
        if ($r['http'] !== 200 || !is_array($j) || trim((string)($j['access_token'] ?? '')) === '') {
            // Microsoft's error JSON names the actual cause (bad secret, consent missing, bad tenant).
            $detail = is_array($j) ? (string)($j['error_description'] ?? ($j['error'] ?? '')) : (string)$r['body'];
            $err = 'Graph token request rejected (HTTP ' . $r['http'] . '): '
                 . substr(trim(preg_replace('/\s+/', ' ', $detail)), 0, 300);
            return false;
        }
        $token = (string)$j['access_token'];
        $tokenCache = [$g['client_id'], $now + max(60, (int)($j['expires_in'] ?? 3600)), $token];
    }

    $msg = [
        'message' => [
            'subject' => $subject,
            'body'    => ['contentType' => 'Text', 'content' => $body],
            'toRecipients' => array_map(
                static fn(string $rcpt) => ['emailAddress' => ['address' => $rcpt]],
                $to
            ),
        ],
        'saveToSentItems' => false,
    ];
    $r = mailer_http_post(
        'https://graph.microsoft.com/v1.0/users/' . rawurlencode($g['sender']) . '/sendMail',
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    );
    if (isset($r['error'])) { $err = 'Graph sendMail failed: ' . $r['error']; return false; }
    if ($r['http'] !== 202) {
        $err = 'Graph sendMail rejected (HTTP ' . $r['http'] . '): '
             . substr(trim(preg_replace('/\s+/', ' ', (string)$r['body'])), 0, 300);
        return false;
    }
    return true;
}

function mailer_send(array $to, string $subject, string $body, ?string &$err = null): bool
{
    $to = array_values(array_filter(array_map('trim', $to), 'strlen'));
    if (!$to) { $err = 'no recipients'; return false; }

    $g = mailer_graph_config();
    if ($g !== null) return mailer_send_graph($g, $to, $subject, $body, $err);

    $a    = cfg('alerts', []);
    $from = (string)($a['from'] ?? 'milepost-alerts@localhost');
    $name = (string)($a['from_name'] ?? 'Milepost Alerts');
    $smtp = (isset($a['smtp']) && is_array($a['smtp'])) ? $a['smtp'] : [];
    $host = trim((string)($smtp['host'] ?? ''));

    $subjEnc = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $fromHdr = '=?UTF-8?B?' . base64_encode($name) . '?= <' . $from . '>';

    if ($host === '') {
        // Fallback: PHP mail().
        $headers = "From: {$fromHdr}\r\n"
                 . "MIME-Version: 1.0\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: base64\r\n";
        $ok = @mail(implode(', ', $to), $subjEnc, chunk_split(base64_encode($body)), $headers);
        if (!$ok) { $err = 'php mail() returned false'; return false; }
        return true;
    }

    $port   = (int)($smtp['port'] ?? 587);
    $secure = (string)($smtp['secure'] ?? 'tls');
    $user   = (string)($smtp['user'] ?? '');
    $pass   = (string)($smtp['pass'] ?? '');
    $timeout = 15;

    $transport = ($secure === 'ssl') ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp  = @stream_socket_client($transport, $eno, $estr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { $err = "connect failed: {$estr} ({$eno})"; return false; }
    stream_set_timeout($fp, $timeout);

    // Local closures over $fp for the request/response dance.
    $read = static function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            // Multiline replies keep "code-" until the final "code " line.
            if (strlen($line) >= 4 && $line[3] === ' ') break;
        }
        $code = (int)substr($data, 0, 3);
        return [$code, rtrim($data)];
    };
    $write = static function (string $cmd) use ($fp): void { fwrite($fp, $cmd . "\r\n"); };

    $fail = static function (string $why) use ($fp, &$err): bool {
        $err = $why;
        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        return false;
    };
    // The server's response VERBATIM (flattened, capped) for error messages. A bare status code
    // ("535") hides the actionable reason ("535 5.7.139 ... disabled for the Tenant") — Exchange
    // debugging is blind without the extended text. Responses are server-generated, non-secret,
    // and shown only to the admin/log surfaces that already receive $err.
    $resp_text = static function (string $resp): string {
        return substr(trim(preg_replace('/\s+/', ' ', $resp)), 0, 300);
    };

    $host_ehlo = (string)($_SERVER['SERVER_NAME'] ?? 'milepost.local');

    [$code, $resp] = $read();
    if ($code !== 220) return $fail('bad greeting: ' . $resp_text($resp));

    $write("EHLO {$host_ehlo}");
    [$code, $resp] = $read();
    if ($code !== 250) return $fail('EHLO rejected: ' . $resp_text($resp));

    if ($secure === 'tls') {
        $write('STARTTLS');
        [$code, $resp] = $read();
        if ($code !== 220) return $fail('STARTTLS rejected: ' . $resp_text($resp));
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT
                | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT)) {
            return $fail('TLS negotiation failed');
        }
        $write("EHLO {$host_ehlo}");
        [$code, $resp] = $read();
        if ($code !== 250) return $fail('EHLO after STARTTLS rejected: ' . $resp_text($resp));
    }

    if ($user !== '') {
        $write('AUTH LOGIN');
        [$code, $resp] = $read();
        if ($code !== 334) return $fail('AUTH LOGIN rejected: ' . $resp_text($resp));
        $write(base64_encode($user));
        [$code, $resp] = $read();
        if ($code !== 334) return $fail('AUTH user rejected: ' . $resp_text($resp));
        $write(base64_encode($pass));
        [$code, $resp] = $read();
        if ($code !== 235) return $fail('AUTH failed: ' . $resp_text($resp));
    }

    $write('MAIL FROM:<' . $from . '>');
    [$code, $resp] = $read();
    if ($code !== 250) return $fail('MAIL FROM rejected: ' . $resp_text($resp));

    foreach ($to as $rcpt) {
        $write('RCPT TO:<' . $rcpt . '>');
        [$code, $resp] = $read();
        if ($code !== 250 && $code !== 251) return $fail("RCPT TO <{$rcpt}> rejected: " . $resp_text($resp));
    }

    $write('DATA');
    [$code, $resp] = $read();
    if ($code !== 354) return $fail('DATA rejected: ' . $resp_text($resp));

    $headers = 'Date: ' . gmdate('r') . "\r\n"
             . 'From: ' . $fromHdr . "\r\n"
             . 'To: ' . implode(', ', $to) . "\r\n"
             . 'Subject: ' . $subjEnc . "\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: base64\r\n";
    // base64 output contains no leading dots, but dot-stuff defensively per RFC 5321 §4.5.2.
    $payload = $headers . "\r\n" . chunk_split(base64_encode($body));
    $payload = preg_replace('/^\./m', '..', $payload);
    fwrite($fp, $payload . "\r\n.\r\n");
    [$code, $resp] = $read();
    if ($code !== 250) return $fail('message rejected: ' . $resp_text($resp));

    $write('QUIT');
    @fclose($fp);
    return true;
}
