<?php
/**
 * The computer page's head (the $render_pagehead closure in public/agent.php), in the states a browser
 * test cannot reach with the gallery's data: the classic layout (workspace switched off), a workspace
 * with no saved script, and a computer whose platform is unknown.
 *
 * Hermetic: the REAL closure source is taken from agent.php and run with stand-ins for the handful of
 * helpers it calls. No database, no configuration. Names are made up.
 *
 * What it proves:
 *   - the tabbed page: Run a tool, Restart and More actions, each a link the page script turns into a
 *     tab and a section; "Run a saved script" only when there is a saved script;
 *   - the classic layout: none of those three (their script is not on that page), so nothing in the head
 *     reloads the page or lands at its top; Connect, Wake, the facts and the callout are still there, and
 *     the callout's repair link is a place on the same page;
 *   - a computer of an unknown platform: Rename and Remove point at the Overview, a tab it has, never at
 *     Details, which it does not;
 *   - remote access not ready: the callout with its reasons, online and offline alike;
 *   - a technician: the tools menu when tools are on, with no command, saved script, Restart, Remove or
 *     repair link; no menu when tools are off.
 *
 *   php portal/tests/computer_page_head_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$checks = 0;
function head_check(bool $ok, string $why): void { global $checks; if (!$ok) throw new RuntimeException($why); ++$checks; }

// ── stand-ins for what the closure calls ──
$GLOBALS['t_workspace'] = true;
$GLOBALS['t_scripts'] = [['id' => 1, 'name' => 'Clear print queue', 'language' => 'powershell']];
$GLOBALS['t_lan'] = true;
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function workspace_enabled(): bool { return $GLOBALS['t_workspace']; }
function scripts_list(): array { return $GLOBALS['t_scripts']; }
function lan_enabled(): bool { return $GLOBALS['t_lan']; }
function lan_wake_verdict_text(array $v): string { return 'Wake result: ' . $v['state']; }
function time_ago(?string $utc): string { return $utc ? '3m ago' : 'never'; }
function mp_remote_reason_text(string $code): string {
    return ['agent_offline' => 'The device is not currently online.', 'remote_status_stale' => 'The status report is old.',
            'remote_service_not_running' => 'The remote-access service is not running.'][$code] ?? 'Remote access is not ready.';
}

// ── the real closure, from the real page ──
$page = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../public/agent.php'));
$from = strpos($page, '$render_pagehead = function () use (');
$to = strpos($page, '$render_flash = function () use (');
head_check($from !== false && $to !== false && $to > $from, 'agent.php defines the page-head closure before the flash closure');
$source = rtrim(substr($page, $from + strlen('$render_pagehead = '), $to - $from - strlen('$render_pagehead = ')));
head_check(str_ends_with($source, '};'), 'the closure ends where the flash closure begins');
head_check(preg_match('/^function \(\) use \(([^)]*)\): void \{/', $source, $m) === 1, 'the closure names what it uses');
$uses = array_map(static fn(string $v): string => ltrim(trim($v), '$'), explode(',', $m[1]));

/** Render the head for one state. Every value the closure uses is given here, so a new one fails loudly. */
function head(array $over = []): string
{
    global $source, $uses;
    $vars = array_replace([
        'online' => true, 'id' => 7, 'csrf' => 'tok', 'isoBadge' => null, 'canWake' => false, 'wolMac' => '', 'wolSender' => null,
        'wolVerdict' => ['state' => 'none', 'seconds' => null], 'agentPlatform' => 'windows', 'isWindows' => true,
        'remoteDecision' => ['launch_allowed' => false, 'reason_codes' => ['remote_service_not_running']],
        'isAdmin' => true, 'toolsOn' => true, 'liveUptime' => 3700, 'liveUser' => 'maria.lopez',
        'fmtUp' => static fn(?int $s): string => $s === null ? 'Not reported' : '1h 1m', 'rdRepairAgentOk' => true, 'curVer' => '1.26.0',
        'canTerminal' => false,
        'agent' => ['id' => 7, 'client_id' => 3, 'client_name' => 'Cedar Ridge Dental', 'display_name' => 'Front desk 1', 'hostname' => 'CRD-FRONT-01',
                    'os_name' => 'Microsoft Windows 11 Pro', 'os_version' => '10.0.26100', 'local_ip' => '192.168.10.20', 'last_seen_at' => '2026-11-11 10:00:00'],
    ], $over);
    foreach ($uses as $name) {
        if (!array_key_exists($name, $vars)) throw new RuntimeException("the page head uses \$$name, which this test does not supply");
    }
    extract($vars, EXTR_SKIP);
    $render = eval('return ' . $source);
    ob_start();
    $render();
    return (string)ob_get_clean();
}
$has = static fn(string $html, string ...$all): bool => array_reduce($all, static fn(bool $ok, string $s): bool => $ok && str_contains($html, $s), true);
$none = static fn(string $html, string ...$all): bool => array_reduce($all, static fn(bool $ok, string $s): bool => $ok && !str_contains($html, $s), true);

// ── the tabbed page, an administrator, online, remote access not ready ──
$html = head();
head_check($has($html, '>Set up remote access</a>', 'Run a tool', 'data-cp-tools', 'data-cp-go="actions">All tools</a>', 'data-cp-go="console">Run a command</a>',
    'data-cp-go="scripts">Run a saved script</a>', 'data-cp-go="console" data-cp-restart>Restart</a>', 'More actions'), 'The tabbed page offers Run a tool, Restart and More actions');
head_check($has($html, 'href="agent.php?id=7&amp;tab=details#rename" data-cp-go="details" data-cp-target="rename">Rename or move</a>',
    'href="agent.php?id=7&amp;tab=details#remove-computer" data-cp-go="details" data-cp-target="remove-computer">Remove this computer</a>'), 'Rename and Remove open Details on a Windows computer');
head_check($none($html, 'ep-button-primary', 'btn-primary'), 'Nothing is filled while remote access is not ready');
head_check($has($html, "Remote access isn't ready on this computer", '<li>The remote-access service is not running.</li>', '>See how to fix it</a>',
    'href="agent.php?id=7&amp;tab=details#remote-repair" data-cp-go="details" data-cp-target="remote-repair">Repair remote access</a>'), 'The callout says why, with the next step');
head_check($has($html, '<dt>Signed in</dt><dd><span data-metric="user">maria.lopez</span>', '<dt>Up for</dt><dd><span data-metric="uptime">1h 1m</span>', '<dt>Last report</dt>', '<dt>Agent</dt><dd>1.26.0</dd>'), 'The facts are under the name');

// ── no saved script: the entry is not offered; the command form still is ──
$GLOBALS['t_scripts'] = [];
$html = head();
head_check($none($html, 'Run a saved script', 'data-cp-go="scripts"') && $has($html, 'data-cp-go="console">Run a command</a>'), 'With no saved script, "Run a saved script" is not in the menu');
$GLOBALS['t_scripts'] = [['id' => 1, 'name' => 'Clear print queue', 'language' => 'powershell']];

// ── the terminal: a link in More actions, only where the page says this person may open one here ──
head_check($none(head(), 'terminal.php'), 'No terminal link unless the page says so');
$html = head(['canTerminal' => true]);
head_check($has($html, '<a href="terminal.php#computer-7">Open terminal</a>') && substr_count($html, 'terminal.php') === 1, 'One link, to the terminal page with this computer chosen');
head_check(strpos($html, 'More actions') < strpos($html, '>Open terminal</a>') && strpos($html, '>Open terminal</a>') < strpos($html, '>Rename or move</a>'), 'It is the first entry in More actions');
head_check($none($html, 'terminal_open.php', 'data-term-open'), 'The link opens nothing by itself: the session button is on the terminal page');
$GLOBALS['t_workspace'] = false;
$html = head(['canTerminal' => true]);
head_check($has($html, '<a class="ep-button" href="terminal.php#computer-7">Open terminal</a>') && $none($html, 'More actions'), 'The classic layout has it as a plain link');
$GLOBALS['t_workspace'] = true;
// what the page decides it from: the terminal page's own gate and filter, the live channel, and online
$decides = substr($page, (int)strpos($page, '$canTerminal = '), 260);
head_check(str_contains($decides, "\$canTerminal = \$isWindows && \$online && rt_enabled()\n    && in_array(\$user['role'] ?? '', ['admin', 'tech'], true)\n    && mp_agent_supports_capability(\$agent, 'terminal');"), 'Admin or technician, a computer that can open a terminal, the live channel set up, and online');

// ── the classic layout: nothing in the head that needs the tabbed page's script ──
$GLOBALS['t_workspace'] = false;
$html = head();
head_check($none($html, 'data-cp-go', 'data-cp-menu', 'data-cp-restart', 'Run a tool', '>Restart</a>', 'More actions', 'tab='), 'The classic layout has no Run a tool, Restart or More actions, and no link to a tab');
head_check($has($html, '>Set up remote access</a>', "Remote access isn't ready on this computer", '>See how to fix it</a>', '<dt>Signed in</dt>', '<dt>Client</dt>'), 'It keeps the remote access button, the callout and the facts');
head_check($has($html, 'href="#remote-repair">Repair remote access</a>'), 'Its repair link is a place on the same page');
$html = head(['remoteDecision' => ['launch_allowed' => true]]);
head_check($has($html, 'href="remote.php?id=7" title="Connect to this computer\'s screen.">Connect</a>') && $none($html, 'cp-callout'), 'Connect is there when remote access is ready');
$html = head(['online' => false, 'canWake' => true, 'wolMac' => 'AA:BB:CC:DD:EE:FF', 'wolSender' => ['id' => 9, 'hostname' => 'CRD-SERVER']]);
head_check($has($html, '<input type="hidden" name="action" value="wol_send">', '>Wake</button>') && $none($html, 'data-cp-go', 'data-cp-menu'), 'Wake is the same one-click form');
$html = head(['agent' => ['id' => 7, 'client_id' => 3, 'client_name' => 'Cedar Ridge Dental', 'display_name' => 'Spare PC', 'hostname' => 'CRD-SPARE', 'os_name' => 'Microsoft Windows 11 Pro', 'os_version' => '', 'local_ip' => '', 'last_seen_at' => null], 'online' => false]);
head_check($has($html, '<a class="ep-button" href="remote.php?id=7">Remote access</a>', 'This computer has not reported yet.') && $none($html, 'cp-callout', 'More actions'), 'A computer that has not reported keeps its Remote access link');
$GLOBALS['t_workspace'] = true;
// the page script is the tabbed page's own: the classic layout is the one that must not depend on it
head_check(str_contains((string)file_get_contents(__DIR__ . '/../lib/agent_workspace.php'), "document.querySelectorAll('[data-cp-go]')")
    && !str_contains($page, "querySelectorAll('[data-cp-go]')"), 'The handlers for those links live in the tabbed page only, which is why the classic head has none');

// ── a computer of an unknown platform: its record is on the Overview, the tab it has ──
$html = head(['agentPlatform' => 'unknown', 'isWindows' => false, 'remoteDecision' => ['launch_allowed' => false, 'reason_codes' => ['unknown_platform']]]);
head_check($has($html, 'href="agent.php?id=7&amp;tab=overview#rename" data-cp-go="overview" data-cp-target="rename">Rename or move</a>',
    'href="agent.php?id=7&amp;tab=overview#remove-computer" data-cp-go="overview" data-cp-target="remove-computer">Remove this computer</a>'), 'Rename and Remove open the Overview on a computer of another kind');
head_check($none($html, 'tab=details', 'Run a tool', '>Restart</a>', 'cp-callout', '>Connect</a>', 'Set up remote access'), 'And it is offered nothing that needs a Windows computer');
head_check(preg_match('/\$isRestrictedPlatform\) \$WS_TAB_ALLOW = \[\'overview\', \'timeline\'\];/', $page) === 1, 'Overview is a tab such a computer has; Details is not');
head_check(preg_match('/<\?php else: \$C\[\'system\'\]\(\); \$C\[\'inventory\'\]\(\); \$C\[\'archive\'\]\(\); endif; \?>/', (string)file_get_contents(__DIR__ . '/../lib/agent_workspace.php')) === 1, 'And its rename and remove forms are on that tab');
head_check(substr_count($page, 'id="remove-computer"') === 1 && substr_count($page, 'id="rename"') === 1
    && !str_contains((string)file_get_contents(__DIR__ . '/../lib/agent_workspace.php'), 'id="remove-computer"'), 'Each of those places exists once, on the form itself, in either layout');

// ── offline, remote access not ready: the reasons are still said ──
$html = head(['online' => false, 'remoteDecision' => ['launch_allowed' => false, 'reason_codes' => ['agent_offline', 'remote_status_stale']]]);
head_check($has($html, "Remote access isn't ready on this computer", '<li>The device is not currently online.</li>', '<li>The status report is old.</li>', '>Set up remote access</a>'), 'Offline, the callout still lists the reasons');
head_check($none($html, 'Run a tool', '>Restart</a>', '<dt>Up for</dt>') && $has($html, '<dt>Last seen</dt>', 'data-cp-when'), 'And nothing that needs the computer to be on is offered');
$html = head(['remoteDecision' => ['launch_allowed' => false, 'reason_codes' => ['a', 'b', 'c', 'd', 'e']]]);
head_check(substr_count($html, '<li>') === 5 && $has($html, '<summary>2 more reasons</summary>'), 'A long list keeps three reasons in view and the rest behind one line');

// ── a technician ──
$html = head(['isAdmin' => false]);
head_check($has($html, 'Run a tool', 'data-cp-tools', 'data-cp-go="actions">All tools</a>'), 'A technician with tools on has the tools menu');
head_check($none($html, 'Run a command', 'Run a saved script', '>Restart</a>', 'Remove this computer', 'Repair remote access', 'Rename or move') && $has($html, '>Rename</a>'), 'With nothing an administrator alone may do');
$html = head(['isAdmin' => false, 'toolsOn' => false]);
head_check($none($html, 'Run a tool', 'data-cp-tools') && $has($html, 'More actions', '>Rename</a>'), 'With tools off a technician has no tools menu');
$html = head(['isAdmin' => true, 'rdRepairAgentOk' => false]);
head_check($none($html, 'Repair remote access'), 'The repair link shows only where a repair button exists');

echo "Computer page head: $checks checks passed\n";
