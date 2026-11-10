<?php
/**
 * Milepost — the rail and the top bar: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/navigation_shell_test.php
 *
 * The rail is printed inline by layout_header(), which cannot run without bootstrap, config and a
 * database. This suite lifts the REAL rail template, the REAL top bar template and the navigation
 * helpers out of lib/render.php and renders them for every role and for every screen, so it proves
 * what a person actually gets:
 *
 *   - every screen that draws the shell highlights exactly one rail item, the right one;
 *   - "All computers" highlights itself and keeps its own group open;
 *   - a group is closed unless the current page is inside it;
 *   - the open-alert count sits on Needs attention (and quietly on Alerts), in words as well;
 *   - the search palette's page list is the rail: same pages, same order, same names, same roles;
 *   - the top bar offers search, and Add computer is not a second filled button.
 *
 * Nothing here signs in, reads a database or changes a permission: the rail only draws links, and
 * every page keeps its own check.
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

if (!defined('MP_ASSET_VER')) { define('MP_ASSET_VER', 'test'); }
if (!defined('MP_SINGLE_TENANT_ID')) { define('MP_SINGLE_TENANT_ID', 1); }
if (!function_exists('e')) {
    function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}
/** The shell's one count. The real function reads the database; the test sets the number. */
function alerts_open_count(): int { return (int)($GLOBALS['test_open_alerts'] ?? 0); }
/** The alerts the Needs attention page lists (not ignored, not on an archived computer). */
function alerts_attention_count(): int { return (int)($GLOBALS['test_attention_alerts'] ?? 0); }

/** Lift one top-level function's source out of render.php by brace matching (no bootstrap needed). */
function lift_function(string $src, string $name): string
{
    $at = strpos($src, "function $name(");
    if ($at === false) { throw new RuntimeException("render.php no longer defines $name"); }
    $open = strpos($src, '{', $at);
    $depth = 0;
    for ($i = $open, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') { $depth--; if ($depth === 0) { break; } }
    }
    return substr($src, $at, $i - $at + 1);
}

/** Cut a template out of render.php: from $from up to (not including) $to. */
function lift_template(string $src, string $from, string $to): string
{
    $a = strpos($src, $from);
    $b = $a === false ? false : strpos($src, $to, $a);
    if ($a === false || $b === false) { throw new RuntimeException("render.php no longer contains the template starting at $from"); }
    return substr($src, $a, $b - $a);
}

require_once __DIR__ . '/../lib/settings_access.php';

$render = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/render.php'));
eval(lift_function($render, 'mp_nav_icon') . "\n" . lift_function($render, 'mp_nav_chevron') . "\n"
    . lift_function($render, 'mp_nav_active') . "\n" . lift_function($render, 'mp_nav_link') . "\n"
    . lift_function($render, 'mp_nav_pages'));

$RAIL_TEMPLATE = lift_template($render, '<nav class="topnav"', '</header>');
$BAR_TEMPLATE  = lift_template($render, '<div class="workspace-bar">', '<?php /* The shared suite cluster');

/** Render the real rail for one person on one screen. */
function render_rail(?array $u, string $screen, bool $showGlobalAlertCount = true): string
{
    $_SERVER['SCRIPT_NAME'] = '/' . $screen;
    ob_start();
    eval('?>' . $GLOBALS['RAIL_TEMPLATE']);
    return (string)ob_get_clean();
}

/** Render the real top bar (up to the shared suite cluster). */
function render_bar(?array $u, bool $sensitiveResponse = false, bool $allowSensitiveLocalPolling = false): string
{
    ob_start();
    eval('?>' . $GLOBALS['BAR_TEMPLATE']);
    return (string)ob_get_clean();
}

/** The rail's links as [href, label, icon markup, selected], in order, with HTML entities decoded. */
function rail_links(string $html): array
{
    preg_match_all('~<a href="([^"]+)"([^>]*)>(<svg class="nav-ico".*?</svg>)<span class="nav-txt">(.*?)</span>~s', $html, $m, PREG_SET_ORDER);
    $links = [];
    foreach ($m as $hit) {
        $label = str_replace("\u{00A0}", ' ', html_entity_decode($hit[4], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $links[] = ['href' => $hit[1], 'label' => $label, 'icon' => $hit[3], 'selected' => str_contains($hit[2], 'aria-current="page"')];
    }
    return $links;
}

/** One rail group's opening tag, by its data-nav-group name ('' when the group is not drawn). */
function rail_group(string $html, string $name): string
{
    return preg_match('~<details class="nav-advanced" data-nav-group="' . preg_quote($name, '~') . '"[^>]*>~', $html, $m) === 1 ? $m[0] : '';
}

$tech  = ['id' => 7, 'tenant_id' => 2, 'role' => 'tech',  'username' => 'jordan'];
$admin = ['id' => 8, 'tenant_id' => 2, 'role' => 'admin', 'username' => 'maya'];
$house = ['id' => 1, 'tenant_id' => 1, 'role' => 'admin', 'username' => 'house'];
// No session can hold the viewer role today (sign-in admits administrators and technicians), but the
// role still has a label, so the rail and the search list are pinned for it too: a viewer is offered
// nothing that is drawn for staff only.
$viewer = ['id' => 9, 'tenant_id' => 2, 'role' => 'viewer', 'username' => 'sam'];
$people = ['technician' => $tech, 'administrator' => $admin, 'house administrator' => $house, 'viewer' => $viewer];

/* ── 1. The search palette's pages ARE the rail: same pages, order, names and roles. ──────────── */
foreach ($people as $who => $u) {
    $rail = array_map(static fn(array $l): array => [$l['href'], $l['label']], rail_links(render_rail($u, 'index.php')));
    $list = array_map(static fn(array $p): array => [$p['href'], $p['label']], mp_nav_pages($u));
    t("A: a $who's search pages are the rail's links, in the rail's order, by the rail's names", $rail === $list && count($rail) >= 13);
}
$viewerRail = render_rail($viewer, 'index.php');
$viewerLinks = array_column(rail_links($viewerRail), 'label', 'href');
t('A: a viewer gets no staff-only item and no admin page',
    !isset($viewerLinks['mobile_devices.php']) && !isset($viewerLinks['bitdefender.php']) && !isset($viewerLinks['westy.php'])
    && !isset($viewerLinks['users.php']) && !isset($viewerLinks['msp_settings.php']) && !isset($viewerLinks['policies.php'])
    && !isset($viewerLinks['audit_trail.php']) && !isset($viewerLinks['tenants.php']) && rail_group($viewerRail, 'admin') === '');
t('A: a viewer still gets the items drawn for every signed-in person, exactly as before',
    array_keys($viewerLinks) === ['index.php', 'work_queue.php', 'clients.php', 'reports.php', 'computers.php', 'alerts.php', 'patches.php',
        'software.php', 'network.php', 'automation.php', 'automation_assistant.php', 'noc.php', 'baselines.php', 'account.php']);
t('A: a viewer is offered search but not Add computer in the top bar',
    str_contains(render_bar($viewer), 'data-mp-palette-open') && !str_contains(render_bar($viewer), 'deploy.php'));
$order = array_keys(array_column(rail_links(render_rail($house, 'index.php')), 'label', 'href'));
t('A: the everyday items run Home, Needs attention, Clients, Phones, Protection, Reports, Westy',
    array_slice($order, 0, 7) === ['index.php', 'work_queue.php', 'clients.php', 'mobile_devices.php', 'bitdefender.php', 'reports.php', 'westy.php']);
$techLinks  = array_column(rail_links(render_rail($tech, 'index.php')), 'label', 'href');
$adminLinks = array_column(rail_links(render_rail($admin, 'index.php')), 'label', 'href');
$houseLinks = array_column(rail_links(render_rail($house, 'index.php')), 'label', 'href');
t('A: a technician gets the everyday items and the tools, and no admin page',
    isset($techLinks['index.php'], $techLinks['work_queue.php'], $techLinks['clients.php'], $techLinks['computers.php'], $techLinks['alerts.php'], $techLinks['account.php'])
    && !isset($techLinks['users.php']) && !isset($techLinks['msp_settings.php']) && !isset($techLinks['policies.php']) && !isset($techLinks['tenants.php'])
    && rail_group(render_rail($tech, 'index.php'), 'admin') === '');
t('A: an administrator of another MSP gets MSP Admin and no platform page',
    isset($adminLinks['users.php'], $adminLinks['msp_settings.php'], $adminLinks['policies.php'], $adminLinks['audit_trail.php']) && !isset($adminLinks['tenants.php']));
t('A: only a house administrator gets Platform operations', isset($houseLinks['tenants.php']) && $houseLinks['tenants.php'] === 'Platform operations');
foreach (mp_nav_pages($house) as $page) {
    if (!isset($page['keys'])) { continue; }
    t('A: extra search words for "' . $page['label'] . '" are lower-case words only', preg_match('/^[a-z0-9 ]+$/D', $page['keys']) === 1);
}

/* ── 2. Names: the target tree, with every test-pinned name left exactly as it was. ───────────── */
t('B: the rail names its groups and pages in plain words',
    ($houseLinks['noc.php'] ?? '') === 'Health board' && ($houseLinks['msp_settings.php'] ?? '') === 'MSP settings'
    && ($houseLinks['bitdefender.php'] ?? '') === 'Protection' && ($houseLinks['automation.php'] ?? '') === 'Scripts and fixes'
    && ($houseLinks['users.php'] ?? '') === 'Team' && ($houseLinks['westy_settings.php'] ?? '') === 'Westy settings'
    && ($houseLinks['audit_trail.php'] ?? '') === 'Audit trail' && ($houseLinks['computers.php'] ?? '') === 'All computers');
t('B: names pinned elsewhere are unchanged',
    ($houseLinks['clients.php'] ?? '') === 'Clients & computers' && ($houseLinks['mobile_devices.php'] ?? '') === 'Phones & tablets'
    && ($houseLinks['work_queue.php'] ?? '') === 'Needs attention' && ($houseLinks['account.php'] ?? '') === 'My Milepost preferences');
$homeRail = render_rail($house, 'index.php');
t('B: the two groups are labelled Technician tools and MSP Admin',
    str_contains($homeRail, '<span class="nav-group-label">Technician tools</span>') && str_contains($homeRail, '<span class="nav-group-label">MSP Admin</span>'));
t('B: the old group name and its sub-labels are gone from the rail',
    !str_contains($homeRail, 'Technician Workspace') && !str_contains($homeRail, 'nav-sec') && !str_contains($homeRail, 'NOC')
    && !str_contains($homeRail, 'Bitdefender') && !str_contains($homeRail, 'Automatic') && !str_contains($homeRail, 'Users'));
$icons = array_column(rail_links($homeRail), 'icon');
t('B: no two rail items share an icon', count($icons) === count(array_unique($icons)) && !in_array('', $icons, true));

/* ── 3. Selected state: every screen that draws the shell lights exactly one item, the right one. */
$railHrefs = array_column(rail_links($homeRail), 'href');
$screens = [];
$publicFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../public', FilesystemIterator::SKIP_DOTS));
foreach ($publicFiles as $file) {
    $pathName = str_replace('\\', '/', $file->getPathname());
    if ($file->getExtension() !== 'php' || str_contains($pathName, '/public/assets/')) { continue; }
    if (str_contains((string)file_get_contents($pathName), 'layout_header(')) { $screens[] = $file->getBasename(); }
}
sort($screens);
t('C: coverage self-test: the screens that draw the shell were found, sub-folders included',
    count($screens) >= 55 && in_array('agent.php', $screens, true) && in_array('android_enrollment.php', $screens, true)
    && count($screens) === count(array_unique($screens)));
$unplaced = []; $wrongCount = [];
foreach ($screens as $screen) {
    $selected = array_values(array_filter(rail_links(render_rail($house, $screen)), static fn(array $l): bool => $l['selected']));
    if (count($selected) !== 1) { $wrongCount[] = $screen . '=' . count($selected); continue; }
    $_SERVER['SCRIPT_NAME'] = '/' . $screen;
    if ($selected[0]['href'] !== mp_nav_active() || !in_array($selected[0]['href'], $railHrefs, true)) { $unplaced[] = $screen; }
}
t('C: every screen highlights exactly one rail item (' . implode(', ', $wrongCount) . ')', $wrongCount === []);
t('C: the highlighted item is the screen itself or the rail item it is reached from (' . implode(', ', $unplaced) . ')', $unplaced === []);
$expect = [
    'computers.php' => 'computers.php', 'agent.php' => 'clients.php', 'client.php' => 'clients.php', 'deploy.php' => 'clients.php',
    'customer_monitoring.php' => 'clients.php', 'network_integrations.php' => 'clients.php', 'suite_customer_metadata.php' => 'clients.php',
    'onboarding.php' => 'index.php', 'westy_diag.php' => 'westy.php', 'security.php' => 'bitdefender.php',
    'bitdefender_provision_review.php' => 'bitdefender.php', 'client_report.php' => 'reports.php', 'compliance_pack.php' => 'reports.php',
    'script_catalog.php' => 'automation.php', 'script_library_import.php' => 'automation.php', 'automation_approvals.php' => 'automation.php',
    'policy_preview.php' => 'policies.php', 'email_test.php' => 'tenants.php', 'android_devices.php' => 'mobile_devices.php',
    'android_enrollment.php' => 'mobile_devices.php', 'android_reconcile.php' => 'mobile_devices.php',
];
foreach ($expect as $screen => $item) {
    $_SERVER['SCRIPT_NAME'] = '/' . $screen;
    t("C: $screen highlights $item", mp_nav_active() === $item);
}

/* ── 4. Groups: closed by default, open while the current page is inside, and marked so. ───────── */
t('D: on Home both groups are closed',
    rail_group($homeRail, 'tools') === '<details class="nav-advanced" data-nav-group="tools">'
    && rail_group($homeRail, 'admin') === '<details class="nav-advanced" data-nav-group="admin">');
foreach (['computers.php', 'alerts.php', 'patches.php', 'software.php', 'network.php', 'automation.php', 'automation_assistant.php', 'noc.php', 'baselines.php', 'script_library.php'] as $screen) {
    $html = render_rail($house, $screen);
    t("D: the tools group is open on $screen and the admin group is not",
        str_contains(rail_group($html, 'tools'), ' open data-nav-current') && !str_contains(rail_group($html, 'admin'), ' open'));
}
foreach (['msp_settings.php', 'users.php', 'branding.php', 'policies.php', 'westy_settings.php', 'audit_trail.php', 'policy_preview.php'] as $screen) {
    $html = render_rail($house, $screen);
    t("D: the admin group is open on $screen and the tools group is not",
        str_contains(rail_group($html, 'admin'), ' open data-nav-current') && !str_contains(rail_group($html, 'tools'), ' open'));
}
$allComputers = render_rail($tech, 'computers.php');
t('D: All computers highlights itself, not Clients & computers',
    preg_match('~<a href="computers\.php" class="active" aria-current="page">~', $allComputers) === 1
    && !str_contains($allComputers, '<a href="clients.php" class="active"'));
foreach (['tools' => $homeRail, 'admin' => $homeRail] as $group => $html) {
    $start = strpos($html, rail_group($html, $group));
    $inside = array_column(rail_links(substr($html, $start, strpos($html, '</details>', $start) - $start)), 'href');
    $opens = [];
    foreach ($railHrefs as $href) { if (str_contains(rail_group(render_rail($house, $href), $group), ' open')) { $opens[] = $href; } }
    t("D: the $group group opens for exactly the pages listed inside it", $inside === $opens && $inside !== []);
}
t('D: a remembered group is re-opened before paint by the script after the nav',
    str_contains($homeRail, "localStorage.getItem('mp-nav-'+g[i].getAttribute('data-nav-group'))==='open'"));

/* ── 5. Needs attention shows a dot, never a number; Alerts keeps its count. ───────────────────── */
// Home and the Needs attention page show one number for every item (alerts, computers that stopped
// checking in, waiting updates, failed commands). The rail cannot afford that number on every page,
// so it must not show a different one: a dot when at least one alert needs attention, nothing else.
$needsAttention = static function (string $html): string {
    return preg_match('~<a href="work_queue\.php"[^>]*>.*?</a>~s', $html, $m) === 1 ? $m[0] : '';
};
// Five alerts are open; two of them are ignored, so three need attention.
$GLOBALS['test_open_alerts'] = 5; $GLOBALS['test_attention_alerts'] = 3;
$counted = render_rail($tech, 'index.php');
$link = $needsAttention($counted);
t('E: Needs attention carries a dot with its meaning in words',
    str_ends_with($link, 'Needs attention</span><span class="nav-dot" title="Alerts need attention"><span class="mp-visually-hidden">, Alerts need attention</span></span></a>'));
t('E: no number is shown beside Needs attention, so it cannot disagree with Home or the page',
    preg_match('~[0-9]~', strip_tags(substr($link, strpos($link, '<span class="nav-txt">')))) === 0 && !str_contains($link, 'nav-badge'));
t('E: Alerts carries the open-alert count as the quiet pill',
    preg_match('~<a href="alerts\.php" class="nav-alerts">.*?Alerts</span><span class="nav-badge" title="5 open alerts"><span aria-hidden="true">5</span>~s', $counted) === 1);
t('E: no other rail item carries a count or a dot', substr_count($counted, 'class="nav-badge"') === 1 && substr_count($counted, 'class="nav-dot"') === 1);
// Every alert is ignored: no alert needs attention, so no dot, while Alerts still counts them.
$GLOBALS['test_open_alerts'] = 3; $GLOBALS['test_attention_alerts'] = 0;
$ignored = render_rail($tech, 'index.php');
t('E: when every alert is ignored, Needs attention shows no dot',
    str_ends_with($needsAttention($ignored), 'Needs attention</span></a>') && !str_contains($ignored, 'nav-dot') && str_contains($ignored, 'title="3 open alerts"'));
$GLOBALS['test_open_alerts'] = 1; $GLOBALS['test_attention_alerts'] = 1;
$one = render_rail($tech, 'index.php');
t('E: one alert lights the same dot, and Alerts says "1 open alert"', substr_count($one, 'class="nav-dot"') === 1 && str_contains($one, 'title="1 open alert"'));
$GLOBALS['test_open_alerts'] = 250; $GLOBALS['test_attention_alerts'] = 250;
$many = render_rail($tech, 'index.php');
t('E: many alerts still light one dot; the Alerts pill is capped and exact in words',
    substr_count($many, 'class="nav-dot"') === 1 && substr_count($many, '<span aria-hidden="true">99+</span>') === 1 && str_contains($many, 'title="250 open alerts"'));
$GLOBALS['test_open_alerts'] = 0; $GLOBALS['test_attention_alerts'] = 0;
$none = render_rail($tech, 'index.php');
t('E: no alerts (or a failed read, which reports none) means no dot and no pill', !str_contains($none, 'nav-badge') && !str_contains($none, 'nav-dot'));
$GLOBALS['test_open_alerts'] = 3; $GLOBALS['test_attention_alerts'] = 3;
$optedOut = render_rail($tech, 'mobile_devices.php', false);
t('E: a page that opts out shows neither', !str_contains($optedOut, 'nav-badge') && !str_contains($optedOut, 'nav-dot'));
$signedOut = render_rail(null, 'index.php');
t('E: a signed-out shell never reads a count', !str_contains($signedOut, 'nav-badge') && !str_contains($signedOut, 'nav-dot'));
$GLOBALS['test_open_alerts'] = 0; $GLOBALS['test_attention_alerts'] = 0;

/* ── 6. The top bar: search on every screen, one quiet Add computer, no repeated area label. ───── */
$bar = render_bar($tech);
t('F: the top bar offers search as a button that opens the palette',
    preg_match('~<button type="button" class="mp-search" data-mp-palette-open aria-haspopup="dialog"[^>]*>\s*<svg class="nav-ico".*?</svg><span class="mp-search-text">Find a computer, person or client</span><kbd data-mp-palette-key>Ctrl K</kbd>\s*</button>~s', $bar) === 1);
t('F: Add computer is a secondary button', str_contains($bar, '<a class="btn-ghost workspace-add" href="deploy.php">') && !str_contains($bar, 'btn-primary'));
t('F: the repeated "Milepost · area" label is gone', !str_contains($bar, 'workspace-name') && !str_contains($bar, 'Milepost ·') && !str_contains($bar, 'Technician Workspace'));
t('F: a secret-bearing response, which may not connect anywhere, offers no search', !str_contains(render_bar($tech, true), 'data-mp-palette-open'));
t('F: a sensitive response that may poll its own origin keeps search', str_contains(render_bar($tech, true, true), 'data-mp-palette-open'));
t('F: a signed-out shell offers neither search nor Add computer', !str_contains(render_bar(null), 'data-mp-palette-open') && !str_contains(render_bar(null), 'deploy.php'));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
