<?php
/** Shared HTML layout + small view helpers for the dashboard. */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/alerts.php';

/** Cache-busting version for static assets. Hand-bump on css/js changes. */
if (!defined('MP_ASSET_VER')) define('MP_ASSET_VER', '20260713a');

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

/** Render only the already-authorized existing agent-detail or Remote In destinations. */
function render_agent_operator_action(array $agent, bool $online): void
{
    $agentId = (int)($agent['id'] ?? 0);
    if ($online && !empty($agent['rustdesk_id'])) {
        ?><a class="btn-sm btn-primary" href="remote.php?id=<?= $agentId ?>" title="Connect to this computer's screen.">Remote&nbsp;In</a><?php
    } else {
        ?><a class="btn-sm btn-ghost" href="agent.php?id=<?= $agentId ?>">View&nbsp;details</a><?php
    }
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

function layout_header(string $title, ?array $user, bool $showGlobalAlertCount = true): void
{
    $u = $user;
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<link rel="stylesheet" href="assets/css/app.css?v=<?= MP_ASSET_VER ?>">
</head>
<body>
<header class="topbar">
  <a class="brand" href="index.php">
    <img src="assets/img/logo-horizontal.png" alt="Milepost" class="brand-logo"
         onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
    <span class="brand-fallback">
      <span class="badge">8</span>
      <span class="brand-name">Milepost <small>by 8 West IT</small></span>
    </span>
  </a>
  <button type="button" class="nav-toggle" id="nav-toggle" aria-expanded="false" aria-controls="topnav" aria-label="Open menu">
    <span class="nav-toggle-bars" aria-hidden="true"><span></span><span></span><span></span></span>
  </button>
  <nav class="topnav" id="topnav">
    <a href="index.php">Dashboard</a>
    <a href="work_queue.php">Work&nbsp;Queue</a>
    <a href="clients.php">Clients</a>
    <?php $openAlerts = ($u && $showGlobalAlertCount) ? alerts_open_count() : 0; ?>
    <a href="alerts.php" class="nav-alerts">Alerts<?php if ($openAlerts > 0): ?><span class="nav-badge"><?= (int)$openAlerts ?></span><?php endif; ?></a>
    <a href="patches.php">Updates</a>
    <a href="software.php">Software</a>
    <a href="automation.php">Automatic&nbsp;Fixes</a>
    <a href="automation_assistant.php">Automation&nbsp;Assistant</a>
    <a href="deploy.php">Deploy&nbsp;Agent</a>
    <?php if ($u && ($u['role'] ?? '') === 'admin'): ?>
      <a href="users.php">Users</a>
    <?php endif; ?>
    <?php if ($u): ?>
      <a class="who" href="account.php" title="My account"><?= e($u['full_name'] ?: $u['username']) ?></a>
      <a class="btn-ghost" href="logout.php">Sign out</a>
    <?php endif; ?>
  </nav>
</header>
<main class="container">
<?php
}

function layout_footer(): void
{
    ?>
</main>
<footer class="foot">Milepost · an 8 West IT, LLC product · <?= date('Y') ?></footer>
<script src="assets/js/app.js?v=<?= MP_ASSET_VER ?>"></script>
</body>
</html>
<?php
}
