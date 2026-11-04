<?php
/** Shared HTML layout + small view helpers for the dashboard. */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/remote_readiness.php';
require_once __DIR__ . '/suite_managed_provider.php';
require_once __DIR__ . '/tenant_branding.php';
require_once __DIR__ . '/settings_access.php';

/** Cache-busting version for static assets. Hand-bump on css/js changes. */
if (!defined('MP_ASSET_VER')) define('MP_ASSET_VER', '20261104-westy-diagnostic-outcomes-v053');

/**
 * Technician Workspace (Phase 5.1) UI switch — DEFAULT ON since the Phase 5.1 completion sprint.
 *
 * The Workspace is a PRESENTATION shell (tabs over the same closures, same data, same server-side
 * permission gates); enabling it activates no automation, schedule, AI, or unattended execution.
 * The config key remains an operator KILL-SWITCH: 'workspace' => ['enabled' => false] forces the
 * classic stacked layout, and turning it OFF is always honored. A missing block/key — or a malformed
 * non-array value, which cannot express intent — renders the Workspace (the product default).
 * $w is injectable for tests; null reads cfg('workspace') (cfg() reads only TOP-LEVEL keys).
 */
function workspace_enabled(?array $w = null): bool
{
    if ($w === null) {
        $cfg = cfg('workspace', []);
        $w = is_array($cfg) ? $cfg : [];
    }
    if (array_key_exists('enabled', $w)) return !empty($w['enabled']);
    return true;   // Phase 5.1: DEFAULT ON — only an explicit enabled=false opts out
}

/** Online if seen within 2.5x its heartbeat interval. */
function agent_is_online(array $a): bool
{
    if (empty($a['last_seen_at'])) return false;
    $hb = max(30, (int)($a['heartbeat_secs'] ?: 60));
    return (time() - strtotime($a['last_seen_at'] . ' UTC')) <= $hb * 2.5;
}

/** Polling status plus additive real-time presence, shared by fleet and client dashboards. */
function agent_is_online_with_presence(array $agent, array $presence): bool
{
    $live = $presence[(int)($agent['id'] ?? 0)] ?? null;
    return ($live !== null && !empty($live['online'])) || agent_is_online($agent);
}

/** Render the shared patch-state language without exposing the stored patch payload. */
function render_agent_patch_state(
    ?array $patch,
    bool $patchActive,
    bool $compact = false,
    bool $showUnavailable = true
): void
{
    if ($patch !== null) {
        $pending = (int)($patch['pending_count'] ?? 0);
        $critical = (int)($patch['critical_count'] ?? 0);
        if ($critical > 0) {
            echo '<span class="tag tag-sev-critical" title="' . $critical
                . ' critical/security updates pending">' . $critical
                . ($compact ? '' : ' critical') . '</span>';
        } elseif ($pending > 0) {
            echo '<span class="tag tag-sev-warning" title="' . $pending
                . ' updates pending">' . $pending . ($compact ? '' : ' pending') . '</span>';
        } elseif ((int)($patch['reboot_pending'] ?? 0) === 1) {
            echo '<span class="tag tag-sev-warning" title="Restart needed to finish updates">reboot</span>';
        } else {
            echo '<span class="tag tag-st-resolved" title="' . ($compact ? 'up to date' : 'Up to date') . '">&#10003;'
                . ($compact ? '' : ' up to date') . '</span>';
        }
    } elseif ($patchActive) {
        echo '<span class="tag" title="No update scan reported yet — update status unknown" style="opacity:.55">no scan</span>';
    } elseif ($showUnavailable) {
        echo '<span class="muted small">Not available</span>';
    }
}

/**
 * Render only the already-authorized existing agent-detail or Remote In destinations.
 *
 * The shared readiness helper is authoritative for every surface. A caller may pass the
 * latest tenant-scoped verification receipt explicitly; list surfaces attach the same
 * receipt to `_remote_receipt` so this renderer remains convenient without ever querying.
 */
function render_agent_operator_action(array $agent, bool $online, ?array $receipt = null): void
{
    $agentId = (int)($agent['id'] ?? 0);
    if ($receipt === null && isset($agent['_remote_receipt']) && is_array($agent['_remote_receipt'])) {
        $receipt = $agent['_remote_receipt'];
    }
    $remote = mp_remote_access_decision($agent, $receipt, $online);
    if (!empty($remote['launch_allowed'])) {
        ?><a class="btn-sm btn-primary" href="remote.php?id=<?= $agentId ?>" title="Connect to this computer's screen.">Connect</a><?php
    } elseif (mp_agent_platform($agent) === 'macos' && !empty($remote['attended_launch_allowed'])) {
        // Attended only: the remote page withholds every credential and the person at the Mac accepts.
        ?><a class="btn-sm btn-primary" href="remote.php?id=<?= $agentId ?>" title="Connect with the person at this Mac. They click Accept in RustDesk.">Connect</a><?php
    } elseif (mp_agent_platform($agent) === 'macos'
        && (($remote['state'] ?? 'blocked') === 'verification_required'
            || !empty($remote['credential_entry_allowed']))) {
        ?><a class="btn-sm btn-ghost" href="remote.php?id=<?= $agentId ?>" title="Finish remote-access verification for this Mac.">Set&nbsp;up</a><?php
    } else {
        ?><a class="btn-sm btn-ghost" href="agent.php?id=<?= $agentId ?>">View&nbsp;details</a><?php
    }
}

/**
 * Plain-language display label for a job type (display only — data values stay raw).
 * Mirrors JOB_LABELS in assets/js/app.js: change both together.
 */
function mp_job_type_label(string $type): string
{
    static $map = [
        'patch_scan' => 'Windows Update scan', 'patch_install' => 'Install updates',
        'winget_upgrade' => 'App upgrades', 'winget_install' => 'Install app', 'winget_scan' => 'App inventory scan',
        'rustdesk_refresh' => 'Remote-access repair', 'agent_update' => 'Milepost agent update',
        'powershell' => 'PowerShell command', 'cmd' => 'Command Prompt command', 'restart' => 'Restart computer',
        'message' => 'Message to user', 'script' => 'Saved script',
    ];
    return $map[$type] ?? str_replace('_', ' ', $type);
}

/** Title-case display label for a job status (CSS classes keep the raw value: tag-done, tag-error, …). */
function mp_job_status_label(string $status): string
{
    static $map = ['queued' => 'Queued', 'running' => 'Running', 'done' => 'Done', 'error' => 'Failed', 'expired' => 'Expired'];
    return $map[$status] ?? $status;
}

function time_ago(?string $utc): string
{
    if (!$utc) return 'never';
    $diff = time() - strtotime($utc . ' UTC');
    if ($diff < 0) $diff = 0;
    if ($diff < 60)    return $diff . 's ago';
    if ($diff < 3600)  return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    return floor($diff / 86400) . 'd ago';
}

/**
 * Small inline SVG icon set for the navigation (stroke-based, currentColor, no external assets).
 * Icons are decorative only (aria-hidden); the link text remains the accessible name.
 */
function mp_nav_icon(string $name): string
{
    $paths = [
        'home'     => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z"/>',
        'reports'  => '<path d="M4 20V12h3v8M10.5 20V4h3v16M17 20V8h3v12"/>',
        'settings' => '<path d="m9 3-.6 3-2.8 1-2.3-1.1L1.8 8.5l2.2 2v3l-2.2 2 1.5 2.6 2.8-.9L8.5 19l.5 2h6l.5-2 2.4-1.8 2.8.9 1.5-2.6-2.2-2v-3l2.2-2-1.5-2.6L18 7l-2.8-1L15 3z"/><circle cx="12" cy="12" r="3"/>',
        'dashboard' => '<rect x="3" y="3" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="2"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="2"/>',
        'queue'     => '<path d="M4 6h12M4 12h16M4 18h9"/><path d="M19.5 16.5l1.5 1.5 3-3" transform="translate(-4 0)"/>',
        'alerts'    => '<path d="M12 4a5.5 5.5 0 0 0-5.5 5.5c0 4.2-1.6 5.6-2.3 6.5h15.6c-.7-.9-2.3-2.3-2.3-6.5A5.5 5.5 0 0 0 12 4z"/><path d="M10 19a2 2 0 0 0 4 0"/>',
        'updates'   => '<path d="M12 3v10"/><path d="M8 9.5 12 13.5 16 9.5"/><path d="M4 15v3a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-3"/>',
        'network'   => '<circle cx="12" cy="5" r="2.4"/><circle cx="5" cy="19" r="2.4"/><circle cx="19" cy="19" r="2.4"/><path d="M10.9 7.1 6.2 16.8M13.1 7.1l4.7 9.7M7.4 19h9.2"/>',
        'software'  => '<rect x="3.5" y="3.5" width="17" height="17" rx="3.5"/><path d="M3.5 9h17M9 20.5V9"/>',
        'clients'   => '<path d="M4 20.5V6a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v14.5"/><path d="M14 10h4a2 2 0 0 1 2 2v8.5"/><path d="M2.5 20.5h19"/><path d="M7.5 8h2M7.5 12h2M7.5 16h2"/>',
        'deploy'    => '<rect x="3" y="4" width="18" height="12" rx="2.5"/><path d="M12 8v4M10 10h4"/><path d="M8.5 20h7M12 16v4"/>',
        'mobile'    => '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M10.5 18h3"/>',
        'fixes'     => '<path d="M14.5 6.5a4.2 4.2 0 0 0-5.8 5L4 16.2a2 2 0 1 0 2.8 2.8l4.7-4.7a4.2 4.2 0 0 0 5-5.8L13.7 11l-2.7-2.7 3.5-1.8z"/>',
        'assistant' => '<path d="M12 3l1.7 4.6L18 9.3l-4.3 1.7L12 15.6l-1.7-4.6L6 9.3l4.3-1.7z"/><path d="M18.5 15l.8 2.2 2.2.8-2.2.8-.8 2.2-.8-2.2-2.2-.8 2.2-.8z"/>',
        'users'     => '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 20c.6-3.4 2.8-5 5.5-5s4.9 1.6 5.5 5"/><circle cx="17" cy="9" r="2.4"/><path d="M15.8 15.2c2.3.2 4.1 1.6 4.7 4.3"/>',
        'policies'  => '<path d="M12 3l7.5 3v5.2c0 4.6-3 8.1-7.5 9.8-4.5-1.7-7.5-5.2-7.5-9.8V6z"/><path d="M8.8 12l2.2 2.2 4.2-4.4"/>',
        'security'  => '<path d="M12 3l7.5 3v5.2c0 4.6-3 8.1-7.5 9.8-4.5-1.7-7.5-5.2-7.5-9.8V6z"/><path d="M9 12h6M12 9v6"/>',
        'noc'       => '<path d="M3 12h4l2.5-6 4 12 2.5-6h5"/>',
        'baseline'  => '<path d="M3 17c3-6 6-6 9 0s6 6 9 0"/><path d="M3 8h18" stroke-dasharray="2.5 2.5"/>',
        'audit'     => '<path d="M7 3.5h8.5a2 2 0 0 1 2 2V20.5H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2z"/><path d="M8.5 8h6M8.5 11.5h6M8.5 15h3.5"/>',
        'tenants'   => '<path d="M3.5 20.5V6a1.5 1.5 0 0 1 1.5-1.5h5A1.5 1.5 0 0 1 11.5 6v14.5"/><path d="M11.5 20.5V11a1.5 1.5 0 0 1 1.5-1.5h6A1.5 1.5 0 0 1 20.5 11v9.5"/><path d="M6 8h2.5M6 11.5h2.5M6 15h2.5M14.5 13h3.5M14.5 16.5h3.5"/>',
    ];
    $d = $paths[$name] ?? '';
    return '<svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/**
 * Which nav item the current request belongs to (deep pages highlight their parent section),
 * so the navigation always answers "where am I?". Returns a public/*.php basename.
 */
function mp_nav_active(): string
{
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $map = [
        'agent.php' => 'clients.php', 'native_device.php' => 'clients.php', 'remote.php' => 'clients.php',
        'terminal.php' => 'clients.php', 'computers.php' => 'clients.php',
        'client.php' => 'clients.php',
        'security.php' => 'bitdefender.php',
        'android_devices.php' => 'mobile_devices.php',
        'westy_diag.php' => 'westy.php', 'westy_queue.php' => 'westy.php',
        'deploy.php' => 'clients.php', 'enroll-keys.php' => 'clients.php',
        'client_report.php' => 'reports.php',
        'automation_review.php' => 'automation.php', 'automation_closeout.php' => 'automation.php',
        'script_audit.php' => 'automation.php', 'automation_approvals.php' => 'automation.php',
        'script_library.php' => 'automation.php',
        'policy_preview.php' => 'policies.php',
    ];
    return $map[$page] ?? $page;
}

/**
 * The account menu beside the app drawer (the shared w365 placement contract): who you are,
 * My settings, eligible workspaces, and Sign out. It replaces the
 * identity block and the Sign out button that used to sit at the bottom of the sidebar, so identity
 * lives in the same place in every 8 West IT 365 app: top right, after the squares.
 *
 * WHO. With a suite session the menu shows the 8 West ID identity — the token's `name`, `email` and
 * the `8west:avatar` picture — so a person sees the same name and picture in every suite app (the
 * w365 identity rule). A local Milepost login shows the Milepost account name and a letter mark.
 *
 * THE PICTURE. 8 West ID serves avatars from https://id.8westit.com, which Milepost's CSP allows in
 * img-src (the same allowance Logbook, Cloudline and Control Panel carry). Only that origin or a
 * same-origin path is ever rendered; anything else falls back to the initials. Pages that answer
 * with the stricter self-only policy ($allowRemoteAvatar = false) render the initials too, so a
 * secret-bearing response never references another host.
 */
function mp_account_menu(array $u, bool $allowRemoteAvatar = true, ?array $settingsContext = null): void
{
    $hasSuite = array_key_exists('suite_products', $_SESSION ?? []);
    $suiteName = $hasSuite ? trim((string)($_SESSION['suite_name'] ?? '')) : '';
    $suiteEmail = $hasSuite ? trim((string)($_SESSION['suite_email'] ?? '')) : '';
    $localName = trim((string)(($u['full_name'] ?? '') ?: ($u['username'] ?? '')));
    $name = $suiteName !== '' ? $suiteName : $localName;
    $initials = mp_name_initials($name);
    $role = (string)($u['role'] ?? '');
    $roleLabel = mp_settings_role_label($role);
    $currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $secondary = $suiteEmail !== '' ? $suiteEmail : (string)($u['username'] ?? '');
    $avatar = $hasSuite ? (string)($_SESSION['suite_avatar'] ?? '') : '';
    $avatarUsable = $allowRemoteAvatar && $avatar !== ''
        && (str_starts_with($avatar, 'https://id.8westit.com/') || preg_match('~^(?![a-z][a-z0-9+.-]*:)(?!//)~i', $avatar) === 1);
    ?>
    <div class="w365-anchor" data-w365-account>
      <button type="button" class="w365-account-btn" data-w365-account-button aria-haspopup="menu" aria-expanded="false"
              aria-controls="w365-account-menu" aria-label="Account menu for <?= e($name) ?>">
        <?php if ($avatarUsable): ?><img class="w365-avatar" src="<?= e($avatar) ?>" alt="" width="32" height="32" referrerpolicy="no-referrer"><?php else: ?><span class="w365-avatar" aria-hidden="true"><?= e($initials) ?></span><?php endif; ?>
        <span class="w365-account-name"><?= e($name) ?></span>
        <svg viewBox="0 0 10 10" aria-hidden="true" focusable="false"><path d="M1 3l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
      </button>
      <div class="w365-menu" id="w365-account-menu" data-w365-account-menu role="menu" hidden>
        <div class="w365-menu-who"><strong><?= e($name) ?></strong><span><?= e($secondary) ?><?= $roleLabel !== '' ? ' · ' . e($roleLabel) : '' ?></span></div>
        <div class="w365-menu-group" role="group" aria-label="Personal">
          <div class="w365-menu-label">Personal</div>
          <a class="w365-menu-item" role="menuitem" href="<?= $hasSuite ? 'https://id.8westit.com/settings.php' : 'account.php' ?>"<?= !$hasSuite && $currentPage === 'account.php' ? ' aria-current="page"' : '' ?>><?= $hasSuite ? 'My settings' : 'My Milepost preferences' ?><?php if ($hasSuite): ?><span class="w365-menu-hint">In 8 West ID</span><?php endif; ?></a>
        </div>
        <?php if (in_array($role, ['admin','tech'], true) || ($settingsContext !== null && in_array('client_admin', $settingsContext['panels'], true))): ?>
        <div class="w365-menu-group" role="group" aria-label="Workspaces">
          <div class="w365-menu-label">Workspaces</div>
          <?php if ($settingsContext !== null && in_array('client_admin', $settingsContext['panels'], true)): ?><a class="w365-menu-item" role="menuitem" href="https://id.8westit.com/admin.php?panel=client_admin">Client Admin in 8 West ID<span class="w365-menu-hint">Selected client</span></a><?php endif; ?>
          <?php if (in_array($role, ['admin','tech'], true)): ?><a class="w365-menu-item" role="menuitem" href="work_queue.php"<?= $currentPage === 'work_queue.php' ? ' aria-current="page"' : '' ?>>Technician Workspace<span class="w365-menu-hint">Needs attention</span></a><?php endif; ?>
          <?php if ($role === 'admin'): ?><a class="w365-menu-item" role="menuitem" href="msp_settings.php"<?= $currentPage === 'msp_settings.php' ? ' aria-current="page"' : '' ?>>MSP Admin<span class="w365-menu-hint">Current MSP</span></a><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($role === 'admin' && (int)($u['tenant_id'] ?? 0) === 1): ?><div class="w365-menu-group" role="group" aria-label="Platform"><div class="w365-menu-label">Platform</div><a class="w365-menu-item" role="menuitem" href="tenants.php"<?= $currentPage === 'tenants.php' ? ' aria-current="page"' : '' ?>>Platform Operations<span class="w365-menu-hint">House platform administrators</span></a></div><?php endif; ?>
        <hr class="w365-menu-sep">
        <a class="w365-menu-item" role="menuitem" href="logout.php">Sign out</a>
      </div>
    </div>
    <?php
}

/** Initials for the letter mark: first letters of the first and last word, one letter for one word. */
function mp_name_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $parts = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    if ($parts === []) {
        return '?';
    }
    $first = mb_substr($parts[0], 0, 1);
    $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/**
 * The 8 West IT 365 app drawer — the Office-style waffle, in the shared w365 markup that every suite
 * app renders in the same place (top right, before the account menu).
 *
 * Always rendered for a signed-in user (founder requirement: "always available"), but its CONTENTS
 * are only ever what we honestly know. The three states come from suite_apps_drawer(); there is no
 * fourth state that guesses. Tiles carry the product's SAME-ORIGIN mark from the vendored package
 * (the CSP is img-src 'self'; a cross-origin logo would be blocked and would leak a request on every
 * page load); the shared launcher script swaps in the product's initial if a mark ever fails to load.
 *
 * Presentation only — read-only links, no new permission, no switch, nothing executable.
 */
function mp_app_drawer(): void
{
    require_once __DIR__ . '/suite_apps.php';

    $hasSuite = array_key_exists('suite_products', $_SESSION ?? []);
    $drawer = suite_apps_drawer($hasSuite, $_SESSION['suite_products'] ?? null, suite_app_registry(), 'milepost');
    ?>
    <div class="w365-anchor" data-w365-drawer>
      <button type="button" class="w365-waffle" data-w365-drawer-button
              aria-label="Open 8 West IT 365 apps" aria-haspopup="true" aria-expanded="false"
              aria-controls="w365-app-drawer" title="8 West IT 365 apps">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><g fill="currentColor">
          <rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9.5" y="2" width="5" height="5" rx="1"/><rect x="17" y="2" width="5" height="5" rx="1"/>
          <rect x="2" y="9.5" width="5" height="5" rx="1"/><rect x="9.5" y="9.5" width="5" height="5" rx="1"/><rect x="17" y="9.5" width="5" height="5" rx="1"/>
          <rect x="2" y="17" width="5" height="5" rx="1"/><rect x="9.5" y="17" width="5" height="5" rx="1"/><rect x="17" y="17" width="5" height="5" rx="1"/>
        </g></svg>
      </button>
      <div class="w365-drawer" id="w365-app-drawer" data-w365-drawer-panel hidden>
        <div class="w365-drawer-head"><strong>8 West IT 365</strong><span>Your apps</span></div>
        <?php if ($drawer['state'] === 'apps'): ?>
          <nav class="w365-drawer-grid" aria-label="8 West IT 365 apps">
            <?php foreach ($drawer['apps'] as $app): ?>
              <a class="w365-tile" href="<?= e($app['url']) ?>" target="_blank" rel="noopener noreferrer"
                 title="<?= e($app['desc']) ?>">
                <span class="w365-tile-mark"><?php if (($app['mark'] ?? '') !== ''): ?><img src="assets/w365/marks/<?= e($app['mark']) ?>?v=<?= MP_ASSET_VER ?>" alt="" width="48" height="48" loading="lazy" data-initial="<?= e(suite_app_initial($app['name'])) ?>"><?php else: ?><?= e(suite_app_initial($app['name'])) ?><?php endif; ?></span>
                <span class="w365-tile-name"><?= e($app['name']) ?></span>
              </a>
            <?php endforeach; ?>
          </nav>
        <?php elseif ($drawer['state'] === 'none'): ?>
          <p class="w365-drawer-note">No other 8 West IT 365 apps are licensed for your account.</p>
        <?php else: ?>
          <p class="w365-drawer-note">Sign in with 8 West ID to see the apps licensed for your account.</p>
          <a class="w365-drawer-link" href="https://id.8westit.com/" target="_blank" rel="noopener noreferrer">Go to 8 West ID</a>
        <?php endif; ?>
        <?php if ($drawer['state'] !== 'no_suite'): ?>
          <div class="w365-drawer-foot"><a href="https://id.8westit.com/?apps=1" target="_blank" rel="noopener noreferrer">8 West IT 365 home</a></div>
        <?php endif; ?>
      </div>
    </div>
    <?php
}

/** One sidebar/topbar nav link with icon, label, optional badge, and active state. */
function mp_nav_link(string $href, string $icon, string $label, string $active, string $extraClass = '', int $badge = 0): void
{
    $cls = trim(($extraClass !== '' ? $extraClass . ' ' : '') . ($active === $href ? 'active' : ''));
    echo '<a href="' . e($href) . '"' . ($cls !== '' ? ' class="' . e($cls) . '"' : '')
        . ($active === $href ? ' aria-current="page"' : '') . '>'
        . mp_nav_icon($icon) . '<span class="nav-txt">' . $label . '</span>';
    if ($badge > 0) echo '<span class="nav-badge">' . $badge . '</span>';
    echo '</a>';
}

function layout_header(
    string $title,
    ?array $user,
    bool $showGlobalAlertCount = true,
    bool $sensitiveResponse = false,
    string $extraConnectSrc = '',
    bool $allowSensitiveLocalPolling = false
): void
{
    security_headers();   // bootstrap.php — CSP/XFO/nosniff/referrer (+HSTS when on HTTPS)
    // Opt-in connect-src widening for pages with a legitimate cross-origin connection (Phase 6.4:
    // terminal.php's WSS to the RT backend). header() REPLACES the baseline CSP, so this re-emits it
    // verbatim with the extra source appended to connect-src only — every other directive stays
    // byte-identical. The source is validated to a bare wss origin so a page can never widen script/
    // style/img through this seam. Ignored for sensitive responses (their stricter CSP wins below).
    if (!$sensitiveResponse && $extraConnectSrc !== '' && !headers_sent()
        && preg_match('#^wss://[A-Za-z0-9.-]+(?::[0-9]{1,5})?$#D', $extraConnectSrc) === 1) {
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://westy.8westit.com; "
            . "style-src 'self' 'unsafe-inline' https://westy.8westit.com; img-src 'self' data: https://id.8westit.com; "
            . "connect-src 'self' " . $extraConnectSrc . "; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    }
    if ($sensitiveResponse && !headers_sent()) {
        header('Cache-Control: no-store, private, max-age=0');
        header('Pragma: no-cache');
        header('Referrer-Policy: no-referrer');
        // Secret-bearing handoffs never authorize Westy or any other cross-origin script. Replacing
        // the normal CSP here is deliberate: multiple policy headers can be hard to reason about,
        // while this response has a small, explicit self-only dependency surface.
        $sensitivePolicy = "Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'none'; "
            . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
        // Only explicitly opted-in native job views can poll same-origin status. Credential
        // handoffs retain connect-src none and no sensitive page permits an external connection.
        if ($allowSensitiveLocalPolling) $sensitivePolicy = str_replace("connect-src 'none'", "connect-src 'self'", $sensitivePolicy);
        header($sensitivePolicy);
    }
    $u = $user;
    $suitePreferences = is_array($_SESSION['suite_preferences'] ?? null)
        ? $_SESSION['suite_preferences'] : suite_preferences_defaults();
    ?><!doctype html>
<html lang="<?= e((string)$suitePreferences['locale']) ?>"
      data-preferences-source="8west-id"
      data-density="<?= e((string)$suitePreferences['density']) ?>"
      data-contrast="<?= e((string)$suitePreferences['contrast']) ?>"
      data-motion="<?= e((string)$suitePreferences['motion']) ?>"
      data-time-zone="<?= e((string)$suitePreferences['time_zone']) ?>"
      data-date-format="<?= e((string)$suitePreferences['date_format']) ?>"
      data-time-format="<?= e((string)$suitePreferences['time_format']) ?>"
      data-default-product="<?= e((string)($suitePreferences['default_product'] ?? '')) ?>"
      data-westy-detail="<?= e((string)$suitePreferences['westy_detail']) ?>"
      data-notifications-enabled="<?= $suitePreferences['notifications_enabled'] ? 'true' : 'false' ?>"
      data-quiet-hours-start="<?= e((string)($suitePreferences['quiet_hours_start'] ?? '')) ?>"
      data-quiet-hours-end="<?= e((string)($suitePreferences['quiet_hours_end'] ?? '')) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<?php if (!empty($_SESSION['suite_theme'])): ?>
<script>(function(){try{var t=<?= json_encode($_SESSION['suite_theme']) ?>;localStorage.setItem('mp-theme',t);document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<?php endif; ?>
<link rel="stylesheet" href="assets/w365/w365.css?v=<?= MP_ASSET_VER ?>">
<link rel="stylesheet" href="assets/css/app.css?v=<?= MP_ASSET_VER ?>">
<link rel="stylesheet" href="assets/css/experience.css?v=<?= MP_ASSET_VER ?>">
<link rel="stylesheet" href="assets/css/endpoint.css?v=<?= MP_ASSET_VER ?>">
<link rel="stylesheet" href="assets/vendor/driver/driver.css?v=1.8.0">
<link rel="stylesheet" href="assets/css/onboarding-tour.css?v=<?= MP_ASSET_VER ?>">
</head>
<body class="experience-shell">
<a class="skip-link" href="#main-content">Skip to main content</a>
<header class="topbar">
  <a class="brand" href="index.php">
    <?php $mpBrand = mp_brand_descriptor($u); ?>
    <img src="<?= e($mpBrand['src']) ?>" alt="<?= e($mpBrand['alt']) ?>" class="brand-logo suite-brand-logo" width="1802" height="487"<?= $mpBrand['src']==='/tenant-brand-logo.php' ? ' style="aspect-ratio:1802/487;object-fit:contain"' : '' ?>
         onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
    <span class="brand-fallback">
      <span class="badge">8</span>
      <span class="brand-name">Milepost <small>by 8 West IT</small></span>
    </span>
  </a>
  <button type="button" class="nav-toggle" id="nav-toggle" aria-expanded="false" aria-controls="topnav" aria-label="Open menu">
    <span class="nav-toggle-bars" aria-hidden="true"><span></span><span></span><span></span></span>
  </button>
  <nav class="topnav" id="topnav" aria-label="Main navigation">
    <?php $mpActive = mp_nav_active(); ?>
    <?php mp_nav_link('index.php', 'home', 'Home', $mpActive); ?>
    <?php mp_nav_link('work_queue.php', 'alerts', 'Needs attention', $mpActive); ?>
    <?php mp_nav_link('clients.php', 'deploy', 'Clients &amp; computers', $mpActive); ?>
    <?php if ($u && in_array((string)($u['role'] ?? ''), ['admin', 'tech'], true)): ?>
      <?php mp_nav_link('mobile_devices.php', 'mobile', 'Phones &amp; tablets', $mpActive); ?>
    <?php endif; ?>
    <?php mp_nav_link('reports.php', 'reports', 'Reports', $mpActive); ?>
    <?php if ($u && in_array((string)($u['role'] ?? ''), ['admin', 'tech'], true)): ?>
      <?php mp_nav_link('bitdefender.php', 'security', 'Bitdefender', $mpActive); ?>
      <?php mp_nav_link('westy.php', 'assistant', 'Westy', $mpActive); ?>
    <?php endif; ?>
    <?php $mpAdvancedPages = ['noc.php', 'baselines.php', 'alerts.php', 'patches.php', 'software.php', 'network.php', 'automation.php', 'automation_assistant.php']; ?>
    <details class="nav-advanced"<?= in_array($mpActive, $mpAdvancedPages, true) ? ' open' : '' ?>>
    <summary><?= mp_nav_icon('fixes') ?><span>Technician Workspace</span><span class="nav-chevron" aria-hidden="true">⌄</span></summary>
    <div class="nav-advanced-links">
    <span class="nav-sec">Monitor &amp; manage</span>
    <?php mp_nav_link('computers.php', 'deploy', 'All computers', $mpActive); ?>
    <?php mp_nav_link('noc.php', 'noc', 'NOC', $mpActive); ?>
    <?php mp_nav_link('baselines.php', 'baseline', 'Baselines', $mpActive); ?>
    <?php $openAlerts = ($u && $showGlobalAlertCount) ? alerts_open_count() : 0; ?>
    <?php mp_nav_link('alerts.php', 'alerts', 'Alerts', $mpActive, 'nav-alerts', $openAlerts); ?>
    <?php mp_nav_link('patches.php', 'updates', 'Updates', $mpActive); ?>
    <?php mp_nav_link('software.php', 'software', 'Software', $mpActive); ?>
    <?php mp_nav_link('network.php', 'network', 'Network', $mpActive); ?>
    <span class="nav-sec">Tools</span>
    <?php mp_nav_link('automation.php', 'fixes', 'Automatic&nbsp;Fixes', $mpActive); ?>
    <?php mp_nav_link('automation_assistant.php', 'assistant', 'Script assistant', $mpActive); ?>
    </div>
    </details>
    <?php if ($u && ($u['role'] ?? '') === 'admin'): ?>
    <details class="nav-advanced"<?= in_array($mpActive, ['msp_settings.php','users.php','branding.php','policies.php','audit_trail.php','westy_settings.php'], true) ? ' open' : '' ?>>
    <summary><?= mp_nav_icon('settings') ?><span>MSP Admin</span><span class="nav-chevron" aria-hidden="true">⌄</span></summary>
    <div class="nav-advanced-links">
      <?php mp_nav_link('msp_settings.php', 'settings', 'Overview &amp; recipients', $mpActive); ?>
      <?php mp_nav_link('users.php', 'users', 'Users', $mpActive); ?>
      <?php mp_nav_link('branding.php', 'settings', 'Company branding', $mpActive); ?>
      <?php mp_nav_link('policies.php', 'policies', 'Policies', $mpActive); ?>
      <?php mp_nav_link('westy_settings.php', 'assistant', 'Westy capabilities', $mpActive); ?>
      <?php mp_nav_link('audit_trail.php', 'audit', 'Audit&nbsp;Trail', $mpActive); ?>
    </div>
    </details>
      <?php if (mp_settings_platform($u)): ?>
      <?php mp_nav_link('tenants.php', 'tenants', 'Platform Operations', $mpActive); ?>
      <?php endif; ?>
    <?php endif; ?>
    <?php mp_nav_link('account.php', 'settings', 'My Milepost preferences', $mpActive, 'nav-settings'); ?>
  </nav>
</header>
<div class="workspace-bar">
  <a class="workspace-name" href="index.php">Milepost · <?= e(mp_settings_workspace_label(basename($_SERVER['SCRIPT_NAME'] ?? ''), $u ?? [])) ?></a>
  <div class="workspace-actions">
    <?php if ($u && in_array((string)($u['role'] ?? ''), ['admin', 'tech'], true)): ?>
      <a class="btn-primary workspace-add" href="deploy.php"><span aria-hidden="true">＋</span> Add computer</a>
    <?php endif; ?>
    <?php /* The shared suite cluster (w365): the app drawer, then the account menu, at the right end of
             the page header — the same place in every 8 West IT 365 app. */ ?>
    <?php
    $settingsContext = null;
    if ($u && auth_session_origin($_SESSION ?? []) === 'sso') {
        [$settingsClaims] = suite_sso_current_claims_reason();
        if (is_array($settingsClaims)) $settingsContext = mp_settings_context($settingsClaims, $u);
    }
    ?>
    <?php if ($u): ?>
      <div class="w365-cluster">
      <?php mp_app_drawer(); ?>
      <?php mp_account_menu($u, !$sensitiveResponse, $settingsContext); ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<main class="container" id="main-content" tabindex="-1">
<?php
}

function layout_footer(bool $sensitiveResponse = false): void
{
    ?>
</main>
<footer class="foot">Milepost · an 8 West IT product · <?= date('Y') ?></footer>
<?php
    // Phase 6 build 6.0c — Westy chat bubble on every authed page. The renderer fails closed (emits
    // nothing) when signed out, for a non-internal role, or when the assistant is not configured.
    if (!$sensitiveResponse) {
        $__mpWesty = __DIR__ . '/westy.php';
        if (is_file($__mpWesty)) { require_once $__mpWesty; westy_bubble_render(); }
        unset($__mpWesty);
    }
?>
<script src="assets/w365/w365-launcher.js?v=<?= MP_ASSET_VER ?>" defer></script>
<script src="assets/js/app.js?v=<?= MP_ASSET_VER ?>"></script>
<?php if (!$sensitiveResponse): ?>
<script src="assets/vendor/driver/driver.js.iife.js?v=1.8.0"></script>
<script src="assets/js/onboarding-tour.js?v=<?= MP_ASSET_VER ?>"></script>
<?php endif; ?>
</body>
</html>
<?php
}
