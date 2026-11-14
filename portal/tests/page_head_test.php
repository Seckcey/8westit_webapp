<?php
/**
 * Milepost — the one page head (mp_page_head) and the way back up (mp_crumbs): portal unit tests.
 * CLI only. HERMETIC and DB-FREE: the two functions are lifted out of the real lib/render.php.
 *
 *   php portal/tests/page_head_test.php
 *
 * What it proves:
 *   - the head prints the shape app.js's head layout expects: one copy block (crumbs, the h1, the line
 *     under it) and one actions block;
 *   - the title, the line under it and every breadcrumb label and address are escaped; only the two
 *     callables print markup;
 *   - the breadcrumb is one link a level, separators are hidden from screen readers, half-given levels
 *     are left out, and an empty trail prints nothing;
 *   - a page stylesheet's extra class cannot break out of the class attribute.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

require_once __DIR__ . '/page_head_standin.php';
eval(page_head_source());

function head(string $title, array $o = []): string
{
    ob_start();
    mp_page_head($title, $o);
    return (string)ob_get_clean();
}

/* ── 1. The shape. ─────────────────────────────────────────────────────────────────────────────── */
t('A: a bare title is one h1 inside the copy block',
    head('Team') === '<div class="page-head"><div class="page-head-copy"><h1>Team</h1></div></div>');
$full = head('Westy Troubleshooting', [
    'crumbs' => [['Westy', 'westy.php']],
    'summary' => 'Tell Westy what is wrong.',
    'actions' => function (): void { echo '<a class="btn-ghost" href="work_queue.php">Needs attention</a>'; },
]);
t('A: crumbs, then the h1, then the line under it, all in the copy block; the controls after it in their own block',
    $full === '<div class="page-head"><div class="page-head-copy">'
        . '<nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="westy.php">Westy</a></li></ol></nav>'
        . '<h1>Westy Troubleshooting</h1><p class="page-sub">Tell Westy what is wrong.</p></div>'
        . '<div class="page-head-actions"><a class="btn-ghost" href="work_queue.php">Needs attention</a></div></div>');
t('A: exactly one h1 and no h2', substr_count($full, '<h1') === 1 && !str_contains($full, '<h2'));
$noted = head('Email delivery', ['note' => function (): void { echo '<p class="page-sub">Reads <code>config.php</code>.</p>'; }]);
t('A: a note prints under the title, inside the copy block, as the page wrote it',
    str_contains($noted, '<h1>Email delivery</h1><p class="page-sub">Reads <code>config.php</code>.</p></div></div>'));
t('A: no summary, no note and no actions print no empty elements',
    !str_contains(head('Team'), 'page-sub') && !str_contains(head('Team'), 'page-head-actions') && !str_contains(head('Team'), 'mp-crumbs'));
t('A: an id goes on the h1', str_contains(head('MSP settings', ['id' => 'settings-title']), '<h1 id="settings-title">MSP settings</h1>'));
t('A: an extra class joins page-head', str_starts_with(head('Harbor Dental', ['class' => 'client-dashboard-head']), '<div class="page-head client-dashboard-head">'));

/* ── 2. Escaping. ──────────────────────────────────────────────────────────────────────────────── */
$hostile = head('<b>"Harbor" & Co</b>', [
    'crumbs' => [['Clients & computers', 'clients.php'], ['<img src=x onerror=alert(1)>', 'client.php?id=5&tab="x"']],
    'summary' => '<script>alert(1)</script>',
    'id' => '"><script>',
    'class' => 'x" onmouseover="alert(1)',
]);
t('B: the title is text', str_contains($hostile, '<h1 id="&quot;&gt;&lt;script&gt;">&lt;b&gt;&quot;Harbor&quot; &amp; Co&lt;/b&gt;</h1>'));
t('B: the line under it is text', str_contains($hostile, '<p class="page-sub">&lt;script&gt;alert(1)&lt;/script&gt;</p>'));
t('B: breadcrumb labels and addresses are text',
    str_contains($hostile, '<a href="clients.php">Clients &amp; computers</a>')
    && str_contains($hostile, '<a href="client.php?id=5&amp;tab=&quot;x&quot;">&lt;img src=x onerror=alert(1)&gt;</a>'));
t('B: an extra class keeps only letters, digits, spaces, - and _',
    str_starts_with($hostile, '<div class="page-head x onmouseoveralert1">'));
t('B: nothing the caller gave became a tag', !str_contains($hostile, '<script') && !str_contains($hostile, '<img') && !str_contains($hostile, '<b>'));

/* ── 3. The way back up. ───────────────────────────────────────────────────────────────────────── */
$two = mp_crumbs([['Clients & computers', 'clients.php'], ['Harbor Dental', 'client.php?id=5']]);
t('C: one link a level, with a separator that screen readers skip',
    $two === '<nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="clients.php">Clients &amp; computers</a></li>'
        . '<li><span class="mp-crumb-sep" aria-hidden="true">/</span><a href="client.php?id=5">Harbor Dental</a></li></ol></nav>');
t('C: an empty trail prints nothing', mp_crumbs([]) === '');
t('C: a level without a label or an address is left out',
    mp_crumbs([['', 'clients.php'], ['Westy', ''], 'not a pair', ['Westy', 'westy.php']])
        === '<nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="westy.php">Westy</a></li></ol></nav>');
t('C: a trail of only half-given levels prints nothing', mp_crumbs([['', ''], ['Westy']]) === '');
$refused = [];
foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'https://evil.example/x', 'data:text/html,x', 'mailto:a@b.c', 'vbscript:x',
    '//evil.example/x', '/clients.php', "\\\\evil.example\\x", 'back\\slash.php', "\tjavascript:alert(1)", " clients.php",
    "java\nscript:alert(1)", "clients.php\x00", 'client.php:8080/x'] as $href) {
    if (mp_crumbs([['Up', $href]]) !== '') $refused[] = $href;
}
t('C: an address with a scheme, another host, a root or backslash path, or a space or control character is left out ('
    . implode(' | ', array_map('json_encode', $refused)) . ')', $refused === []);
$kept = [];
foreach (['clients.php', 'client.php?id=5&tab=a:b', 'clients.php#top', 'westy.php?q=x:y#z', '../../index.php'] as $href) {
    if (!str_contains(mp_crumbs([['Up', $href]]), '<a href="' . e($href) . '">Up</a>')) $kept[] = $href;
}
t('C: a relative path is kept, with a colon only after its / ? or # (' . implode(' | ', $kept) . ')', $kept === []);
t('C: a refused level is skipped and the rest of the trail stays, without a stray separator',
    mp_crumbs([['Evil', 'javascript:alert(1)'], ['Clients & computers', 'clients.php']])
        === '<nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="clients.php">Clients &amp; computers</a></li></ol></nav>');
$meta = (string)file_get_contents(__DIR__ . '/../public/suite_customer_metadata.php');
t('C: Shared client details shows the way up only inside the shell',
    str_contains($meta, "mp_page_head('Shared client details', \$sharedChrome ? ['crumbs' => [['Clients & computers', 'clients.php']]] : []);"));

/* ── 4. The pages this helper was written for use it. ──────────────────────────────────────────── */
$pages = ['clients', 'onboarding', 'users', 'branding', 'email_test', 'audit_trail', 'westy', 'westy_diag', 'westy_queue',
    'westy_settings', 'enroll-keys', 'suite_customer_metadata', 'msp_settings', 'tenants', 'account', 'customer_monitoring'];
$plain = [];
foreach ($pages as $page) {
    $src = (string)file_get_contents(__DIR__ . "/../public/$page.php");
    if (substr_count($src, 'mp_page_head(') !== 1 || preg_match('~<div class="page-head"~', $src) === 1) $plain[] = $page;
}
$dash = (string)file_get_contents(__DIR__ . '/../lib/client_dashboard.php');
t('D: each of these pages prints its head through mp_page_head(), once, and writes no head of its own (' . implode(', ', $plain) . ')', $plain === []);
t('D: the client page and its unavailable page do too', substr_count($dash, 'mp_page_head(') === 2 && !str_contains($dash, '<div class="page-head'));
$deploy = (string)file_get_contents(__DIR__ . '/../public/deploy.php');
t('D: Add a computer keeps its own heading and gains the way back up above it',
    str_contains($deploy, "<div><?= mp_crumbs([['Clients & computers', 'clients.php']]) ?><h1>Add a computer</h1>"));
$queue = (string)file_get_contents(__DIR__ . '/../public/westy_queue.php');
t('D: the Westy alert queue has no second <main> inside the shell\'s', !str_contains($queue, '<main') && !str_contains($queue, '</main>'));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
