<?php
/**
 * Milepost — one row of tabs for screens that belong together (mp_tabs() and mp_tab_family() in
 * lib/render.php). CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/page_tabs_test.php
 *
 * A. mp_tabs() prints every tab as a link, marks this page's tab once, escapes what it is given, leaves
 *    out an address that is not a relative path, and prints nothing for a row of fewer than two tabs.
 * B. mp_tab_family() offers each reader the tabs the rail would: Approvals, Compliance packs and
 *    Policies to administrators, Protection and Westy to administrators and technicians, Platform
 *    operations to the house's administrators; Westy's Alert queue only while a queue is open to the
 *    reader, and Compliance packs only while that feature is on. Every address is a real page.
 * C. Every page a group lists draws that group's row, marked as itself, and so do the Fix library's own
 *    pages. A page that is still to get its row is named in $pending until it does.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

const MP_SINGLE_TENANT_ID = 1;
$portal = dirname(__DIR__);
require_once $portal . '/lib/settings_access.php';
require_once $portal . '/lib/bitdefender_workspace.php';   // MP_BD_WORKSPACE_TABS and mp_bd_workspace_url(), for B11
require_once __DIR__ . '/page_head_standin.php';
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
eval(tabs_source());

/* ── A. The row. ───────────────────────────────────────────────────────────────────────────────── */
$row = mp_tabs('Health board', [['Now', 'noc.php'], ['Unusual behaviour', 'baselines.php']], 'baselines.php');
t('A1: one nav named for the group, a link per tab, this page marked once',
    $row === '<nav class="seg mp-tabs" aria-label="Health board"><a class="seg-btn" href="noc.php">Now</a>'
        . '<a class="seg-btn is-on" href="baselines.php" aria-current="page">Unusual behaviour</a></nav>');
$keyed = mp_tabs('Scripts and fixes', [['Runs by itself', 'automation.php', 16, 'runs'], ['Fix library', 'automation.php?tab=library', 5, 'library'],
    ['Script assistant', 'automation_assistant.php']], 'runs', 'fx-tabs');
t('A2: a part of this page carries its key and is marked by it; a count follows its label quietly',
    str_contains($keyed, '<nav class="seg mp-tabs fx-tabs" aria-label="Scripts and fixes">')
    && str_contains($keyed, '<a class="seg-btn is-on" href="automation.php" data-tab="runs" aria-current="page">Runs by itself <small>16</small></a>')
    && str_contains($keyed, '<a class="seg-btn" href="automation.php?tab=library" data-tab="library">Fix library <small>5</small></a>')
    && str_contains($keyed, '<a class="seg-btn" href="automation_assistant.php">Script assistant</a>')
    && substr_count($keyed, 'aria-current') === 1);
t('A3: a keyed tab is not marked by its address alone', !str_contains(mp_tabs('x', [['A', 'automation.php', null, 'runs'], ['B', 'b.php']], 'automation.php'), 'is-on'));
t('A4: the page\'s own address marks an unkeyed tab, query string included',
    str_contains(mp_tabs('Policies', [['Groups', 'policies.php?tab=groups'], ['Rule sets', 'policies.php?tab=policies']], 'policies.php?tab=policies'),
        '<a class="seg-btn is-on" href="policies.php?tab=policies" aria-current="page">Rule sets</a>'));
$escaped = mp_tabs('A "group" & <more>', [['<b>One</b> & two', 'a.php?x=1&y=2'], ['Two', 'b.php', 3]], 'none');
t('A5: labels, the group name and addresses are escaped; nothing given is printed as markup',
    str_contains($escaped, 'aria-label="A &quot;group&quot; &amp; &lt;more&gt;"') && str_contains($escaped, '&lt;b&gt;One&lt;/b&gt; &amp; two')
    && str_contains($escaped, 'href="a.php?x=1&amp;y=2"') && !str_contains($escaped, '<b>') && !str_contains($escaped, 'is-on'));
foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'https://elsewhere.example', '//elsewhere.example/x', '/root.php', "a\\b.php", 'a b.php', "a\tb.php", "a\x7Fb.php", ''] as $i => $bad) {
    t("A6.$i: an address that is not a relative path on this site is left out (" . json_encode($bad) . ')',
        mp_tabs('x', [['Bad', $bad], ['Good', 'good.php'], ['Also good', 'also.php']], 'good.php') === mp_tabs('x', [['Good', 'good.php'], ['Also good', 'also.php']], 'good.php'));
}
t('A7: fewer than two tabs is no row', mp_tabs('x', [['Only', 'only.php']], 'only.php') === '' && mp_tabs('x', [], '') === ''
    && mp_tabs('x', [['Only', 'only.php'], ['Bad', 'javascript:x']], 'only.php') === '');
t('A8: a count that is not a whole number is not shown; a tab with no label or address is left out',
    !str_contains(mp_tabs('x', [['A', 'a.php', '7'], ['B', 'b.php', 2.5]], ''), '<small>')
    && mp_tabs('x', [['', 'a.php'], ['B', ''], 'not a tab', ['C', 'c.php'], ['D', 'd.php']], '') === mp_tabs('x', [['C', 'c.php'], ['D', 'd.php']], ''));
t('A9: the extra class keeps only letters, digits, - and _', str_contains(mp_tabs('x', [['A', 'a.php'], ['B', 'b.php']], '', 'fx-tabs" onclick="x'), 'class="seg mp-tabs fx-tabs onclickx"'));

/* ── B. Who is offered which tabs. ────────────────────────────────────────────────────────────── */
$house = ['role' => 'admin', 'tenant_id' => 1];
$admin = ['role' => 'admin', 'tenant_id' => 2];
$tech = ['role' => 'tech', 'tenant_id' => 2];
$viewer = ['role' => 'viewer', 'tenant_id' => 2];
$hrefs = static fn(array $tabs): array => array_map(static fn(array $tab): string => $tab[1], $tabs);
$scriptsBase = ['automation.php', 'automation.php?tab=library', 'automation.php?tab=activity', 'automation.php?tab=safety', 'automation_assistant.php'];
t('B1: Scripts and fixes: its four parts for everyone who can open it, and Script assistant for the staff it lets in',
    $hrefs(mp_tab_family('scripts', $tech)) === $scriptsBase && $hrefs(mp_tab_family('scripts', $viewer)) === array_slice($scriptsBase, 0, 4));
t('B2: Approvals is offered to administrators only, last', $hrefs(mp_tab_family('scripts', $admin)) === [...$scriptsBase, 'automation_approvals.php']);
$counted = mp_tab_family('scripts', $tech, ['runs' => 4, 'library' => 9, 'automation_assistant.php' => 2, 'activity' => 'many']);
t('B3: a count is added by key or address, and only a whole number', $counted[0][2] === 4 && $counted[1][2] === 9 && $counted[4][2] === 2
    && ($counted[2][2] ?? null) === null && ($counted[0][3] ?? '') === 'runs' && !isset($counted[4][3]));
t('B4: Health board: now and unusual behaviour, for everyone', $hrefs(mp_tab_family('health', $viewer)) === ['noc.php', 'baselines.php']);
t('B5: Policies is administrators\' only; anyone else gets no row',
    $hrefs(mp_tab_family('policies', $admin)) === ['policies.php?tab=groups', 'policies.php?tab=policies', 'policies.php?tab=assignments', 'policy_preview.php']
    && mp_tab_family('policies', $tech) === [] && mp_tabs('Policies', mp_tab_family('policies', $tech), 'policy_preview.php') === '');
t('B6: Platform operations is the house\'s administrators\' only, as the rail and the pages have it',
    $hrefs(mp_tab_family('platform', $house)) === ['tenants.php', 'email_test.php'] && mp_tab_family('platform', $admin) === []
    && mp_tab_family('platform', ['role' => 'tech', 'tenant_id' => 1]) === []);
t('B7: an unknown group is no tabs', mp_tab_family('nonsense', $house) === []);
$queue = 'q-7f3a/b c';   // an id needing escape, to show the address is built safely
t('B9: Westy: overview and troubleshooting for administrators and technicians, the alert queue only while one is open to them',
    $hrefs(mp_tab_family('westy', $tech)) === ['westy.php', 'westy_diag.php'] && $hrefs(mp_tab_family('westy', $admin, [], ['queue' => null])) === ['westy.php', 'westy_diag.php']
    && $hrefs(mp_tab_family('westy', $tech, [], ['queue' => ''])) === ['westy.php', 'westy_diag.php']
    && $hrefs(mp_tab_family('westy', $tech, [], ['queue' => $queue])) === ['westy.php', 'westy_diag.php', 'westy_queue.php?id=q-7f3a%2Fb%20c']
    && mp_tab_family('westy', $viewer, [], ['queue' => $queue]) === []);
t('B10: Reports: client reports for everyone; compliance packs for administrators while that feature is on',
    $hrefs(mp_tab_family('reports', $tech, [], ['compliance' => true])) === ['reports.php'] && $hrefs(mp_tab_family('reports', $admin)) === ['reports.php']
    && $hrefs(mp_tab_family('reports', $admin, [], ['compliance' => 1])) === ['reports.php']
    && $hrefs(mp_tab_family('reports', $admin, [], ['compliance' => true])) === ['reports.php', 'reports.php?view=compliance']
    && mp_tabs('Reports', mp_tab_family('reports', $tech), 'reports.php') === '');
$parts = array_slice(mp_tab_family('protection', $tech, [], ['client' => 21]), 0, 4);
t('B11: Protection: its four parts are MP_BD_WORKSPACE_TABS, by key, at the addresses bitdefender.php gives them, for one client or all',
    array_map(static fn(array $t): string => (string)$t[3], $parts) === array_keys(MP_BD_WORKSPACE_TABS)
    && array_map(static fn(array $t): string => $t[0], $parts) === array_values(MP_BD_WORKSPACE_TABS)
    && $hrefs($parts) === array_map(static fn(string $k): string => mp_bd_workspace_url($k, 21), array_keys(MP_BD_WORKSPACE_TABS))
    && $hrefs(array_slice(mp_tab_family('protection', $admin), 0, 4)) === array_map(static fn(string $k): string => mp_bd_workspace_url($k), array_keys(MP_BD_WORKSPACE_TABS))
    && $hrefs(array_slice(mp_tab_family('protection', $admin, [], ['client' => -3]), 0, 4)) === array_map(static fn(string $k): string => mp_bd_workspace_url($k), array_keys(MP_BD_WORKSPACE_TABS)));
t('B12: Protection ends with its detailed reports, and only administrators and technicians are offered it',
    array_slice(mp_tab_family('protection', $tech), 4) === [['Detailed reports', 'security.php']] && mp_tab_family('protection', $viewer) === []);
t('B13: Updates: its three parts, by key, for everyone who can open it',
    array_map(static fn(array $t): array => [$t[0], $t[1], $t[3]], mp_tab_family('updates', $viewer)) === [['Status', 'patches.php', 'status'],
        ['Update plans', 'patches.php?tab=plans', 'plans'], ['Update rules', 'patches.php?tab=rules', 'rules']]
    && mp_tab_family('updates', $tech) === mp_tab_family('updates', $admin));
$every = ['westy' => ['queue' => $queue], 'reports' => ['compliance' => true]];   // the context that shows each group's every tab
$groups = ['scripts', 'health', 'policies', 'platform', 'westy', 'reports', 'protection', 'updates'];
$missing = [];
foreach ($groups as $group) {
    foreach (mp_tab_family($group, $house, [], $every[$group] ?? []) as $tab) {
        $file = explode('?', $tab[1], 2)[0];
        if (!is_file($portal . '/public/' . $file)) $missing[] = $tab[1];
    }
}
t('B8: every tab is a page that exists (' . implode(', ', $missing) . ')', $missing === []);

/* ── C. Every page of a group draws the group's row, marked as itself. ───────────────────────── */
$read = static fn(string $file): string => str_replace("\r\n", "\n", (string)file_get_contents($portal . '/' . (str_contains($file, '/') ? $file : 'public/' . $file)));
$drawnIn = ['bitdefender.php' => 'lib/bitdefender_workspace_view.php'];   // a page whose row its view draws
$draws = [
    'automation.php' => "mp_tabs('Scripts and fixes', mp_tab_family('scripts', \$user), \$tab, 'fx-tabs')",
    'automation_assistant.php' => "mp_tabs('Scripts and fixes', mp_tab_family('scripts', \$user), 'automation_assistant.php')",
    'automation_approvals.php' => "mp_tabs('Scripts and fixes', mp_tab_family('scripts', \$user), 'automation_approvals.php')",
    'noc.php' => "mp_tabs('Health board', mp_tab_family('health', \$user), 'noc.php')",
    'baselines.php' => "mp_tabs('Health board', mp_tab_family('health', \$user), 'baselines.php')",
    'policies.php' => "mp_tabs('Policies', mp_tab_family('policies', \$user), 'policies.php?tab=' . \$tab)",
    'policy_preview.php' => "mp_tabs('Policies', mp_tab_family('policies', \$user), 'policy_preview.php')",
    'tenants.php' => "mp_tabs('Platform operations', mp_tab_family('platform', \$user), 'tenants.php')",
    'email_test.php' => "mp_tabs('Platform operations', mp_tab_family('platform', \$user), 'email_test.php')",
    'westy.php' => "mp_tabs('Westy', mp_tab_family('westy', \$user, [], ['queue' => \$queueOpen]), 'westy.php')",
    'westy_diag.php' => "mp_tabs('Westy', mp_tab_family('westy', \$user, [], ['queue' => \$queueOpen]), 'westy_diag.php')",
    'westy_queue.php' => "mp_tabs('Westy', mp_tab_family('westy', \$user, [], ['queue' => (string)\$queue['id']]), 'westy_queue.php?id=' . rawurlencode((string)\$queue['id']))",
    'reports.php' => "mp_tabs('Reports', mp_tab_family('reports', \$user, [], ['compliance' => \$compliance]), \$view === 'compliance' ? 'reports.php?view=compliance' : 'reports.php')",
    'bitdefender.php' => "mp_tabs('Protection sections', mp_tab_family('protection', (array)(\$m['user'] ?? []), [], ['client' => (int)\$clientId]), \$tab)",
    'security.php' => "mp_tabs('Protection sections', mp_tab_family('protection', \$user), 'security.php')",
    'patches.php' => "mp_tabs('Updates', mp_tab_family('updates', \$user), \$tab)",
    // the Fix library's own pages, under Scripts and fixes' Fix library
    'script_catalog.php' => "mp_tabs('Scripts and fixes', mp_tab_family('scripts', \$user), 'library')",
    'script_library.php' => "mp_tabs('Scripts and fixes', mp_tab_family('scripts', \$user), 'library')",
];
foreach ($draws as $file => $call) {
    t("C1: $file draws its group's row, marked as itself", substr_count($read($drawnIn[$file] ?? $file), $call) === 1);
}
t('C1: policy_preview.php shows Policies\' row on the picker and on one computer\'s rules alike', substr_count($read('policy_preview.php'), '<?= $policyTabs ?>') === 2);
t('C1: Westy\'s pages ask for the queue the reader may open, and bitdefender.php hands its reader to the view',
    str_contains($read('westy.php'), '$queueOpen = mp_westy_hub_queue_open($pdo,$user);') && str_contains($read('westy_diag.php'), '$queueOpen = westy_queue_open_for($pdo, $user);')
    && str_contains($read('bitdefender.php'), "\$model = compact('user', "));
$pending = [];   // [file => why]: a page a group lists that does not draw the row yet
$unlisted = [];
foreach ($groups as $group) {
    foreach (mp_tab_family($group, $house, [], $every[$group] ?? []) as $tab) {
        $file = explode('?', $tab[1], 2)[0];
        if (!isset($draws[$file]) && !isset($pending[$file])) $unlisted[] = $file;
    }
}
t('C2: every page a group lists draws the row or is named as next (' . implode(', ', array_unique($unlisted)) . ')', $unlisted === []);
foreach ($pending as $file => $why) {
    t("C3: $file does not draw the row yet ($why); take it out of \$pending when it does", !str_contains($read($file), 'mp_tab_family('));
}
t('C4: Scripts and fixes\' old hand-built row is gone', !str_contains($read('automation.php'), 'role="navigation" aria-label="Scripts and fixes"')
    && !str_contains($read('policies.php'), 'role="tablist"'));
$css = $read('public/assets/css/app.css'); $js = $read('public/assets/js/app.js');
$phone = substr($css, (int)strpos($css, '@media(max-width:780px){' . "\n" . '  .seg.mp-tabs{'));
t('C5: on a phone a row keeps one line and scrolls sideways, with an edge shade only while there is more, and the current tab is scrolled into view',
    str_starts_with($phone, "@media(max-width:780px){\n  .seg.mp-tabs{flex-wrap:nowrap;overflow-x:auto;")
    && substr_count(substr($phone, 0, (int)strpos($phone, "\n}\n")), ' no-repeat local') === 2 && substr_count(substr($phone, 0, (int)strpos($phone, "\n}\n")), ' no-repeat scroll') === 2
    && str_contains($js, "row.scrollLeft += (tab.left - box.left) - (box.width - tab.width) / 2;")
    && !str_contains(substr($js, (int)strpos($js, '/* A row of tabs (mp_tabs()'), 900), 'scrollIntoView'));
t('C4: Protection\'s old hand-built row is gone, page and stylesheet', !str_contains($read('lib/bitdefender_workspace_view.php'), 'bd-tabs')
    && !str_contains($read('public/assets/css/bitdefender.css'), 'bd-tabs'));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
