<?php
/**
 * What a person sees when a setup link cannot be used.
 *
 * The page behind a setup link (download.php) is the one Milepost screen a client's own employee
 * can meet, and they meet it with no account and no context. When the link works they get a
 * download. When it does not, they get one of two plain messages and the same thing to do next:
 * ask their IT provider.
 *
 *   - "This setup link has stopped working."   The link is unknown, switched off or expired. The
 *     three are the SAME page, word for word, so a failure never tells anyone whether a link exists.
 *   - "Setup isn't available right now."        The server is not set up to hand out an installer.
 *     Why goes to the server's log for whoever runs it, and never to the person.
 *
 * The Mac and Linux installer addresses (mac-install.php, linux-install.php) answer a Terminal, so
 * they give the same two messages as plain text.
 *
 * Presentation only. Nothing here reads a database, a session, a key, a token or a ticket, and the
 * callers keep their own status codes and their own success paths. Never pass a key, token or
 * ticket as a log detail.
 */
declare(strict_types=1);
require_once __DIR__ . '/asset_version.php';

const MP_SETUP_LINK_STOPPED     = 'This setup link has stopped working. Ask your IT provider for a new one.';
const MP_SETUP_LINK_UNAVAILABLE = "Setup isn't available right now. Ask your IT provider to try again later.";

/** PURE. The one sentence pair for a failure: the link's own fault, or the server's. */
function mp_setup_link_message(bool $serverSide): string
{
    return $serverSide ? MP_SETUP_LINK_UNAVAILABLE : MP_SETUP_LINK_STOPPED;
}

/** Why the server could not hand out an installer, for the server's log only. One line. */
function mp_setup_link_log(string $detail): void
{
    $detail = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail));
    if ($detail !== '') error_log('[milepost setup link] ' . $detail);
}

/** PURE. The page a browser shows: the Milepost mark and the message, and nothing else. */
function mp_setup_link_page(string $message): string
{
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    // "First sentence. Second sentence." is shown as a heading and a line under it.
    $cut = strpos($message, '. ');
    $head = $cut === false ? $message : substr($message, 0, $cut + 1);
    $rest = $cut === false ? '' : substr($message, $cut + 2);
    $ver = rawurlencode(MP_ASSET_VER);
    return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
        . '<title>Setup link · Milepost</title>'
        . '<link rel="stylesheet" href="assets/css/app.css?v=' . $ver . '">'
        . '<link rel="stylesheet" href="assets/css/setup-link.css?v=' . $ver . '"></head>'
        . '<body class="setup-link-page"><main class="setup-link-card">'
        . '<img class="setup-link-mark" src="assets/brand/milepost-logo-horizontal-transparent-20260909.png" alt="Milepost" width="180">'
        . '<h1>' . $esc($head) . '</h1>'
        . ($rest !== '' ? '<p>' . $esc($rest) . '</p>' : '')
        . '</main></body></html>';
}

/** End the request with the page, under the caller's own status code. */
function mp_setup_link_fail_page(int $status, bool $serverSide, string $logDetail = ''): never
{
    if ($serverSide) mp_setup_link_log($logDetail);
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo mp_setup_link_page(mp_setup_link_message($serverSide));
    exit;
}

/**
 * End the request with the message as plain text, under the caller's own status code. For the
 * addresses a Terminal fetches (the Mac and Linux installers), where there is no page to draw.
 */
function mp_setup_link_fail_text(int $status, bool $serverSide, string $logDetail = ''): never
{
    if ($serverSide) mp_setup_link_log($logDetail);
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit(mp_setup_link_message($serverSide));
}
