<?php
/**
 * Milepost — Phase 6.4: real-time interactive terminal (spec docs/PHASE_6_4_REALTIME_TERMINAL.md §5).
 *
 * A THIN SHELL. The authorization decision (role, tenant ownership, capability, RT-online), the
 * grant/ticket mint, the audit pair, and the backend open all live server-side in
 * terminal_open.php; the wire protocol lives in the backend and the agent. This page:
 *
 *   1. renders a tenant-scoped card grid of terminal-capable Windows agents (the 'terminal'
 *      capability advertisement, agent ≥ 1.24.0 — the honest gate from spec §7) with their live
 *      RT presence; offline devices are shown but disabled, and the endpoint re-checks everything;
 *   2. hands a minted browser ticket to assets/js/terminal.js, which opens WSS …/term (subprotocol
 *      milepost.v1), sends term_hello, and attaches xterm.js;
 *   3. shows the session state plainly: connecting / live / closed with the real close reason, the
 *      15-minute idle clock, and the 2-hour hard cap;
 *   4. states honestly that sessions are NOT recorded (spec §3: term_in/term_out bytes never touch
 *      MySQL or backend logs — only the open/close audit pair is kept, user+agent+duration+reason).
 *
 * The terminal runs a PowerShell console as the device's SYSTEM service account — the same trust
 * class as running a script on the device, which is why the same admin/tech + tenant gates apply.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam — mandatory on every tenant-bounded read
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/terminal_grant.php';
enforce_https();
$user = require_login();

// Internal roles only — mirrors the endpoint's own gate (spec §3: admin/tech only).
$role = (string)($user['role'] ?? '');
if (!in_array($role, ['admin', 'tech'], true)) {
    http_response_code(403);
    exit('The terminal is available only to authorized support staff.');
}

$pdo      = db();
$tenantId = tenant_require();

// Device grid: tenant-scoped through the seam (belt-and-suspenders client predicate, same as
// index.php), then filtered to the capability that actually matters — 'terminal' (Windows,
// agent ≥ 1.24.0) — so a device that cannot open a console is never offered.
$devices = [];
$st = tenant_prepare($pdo,
    'SELECT a.id, a.hostname, a.display_name, a.os_name, a.agent_version, a.capabilities_json,
            a.last_seen_at, a.heartbeat_secs, c.name AS client_name
       FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
      WHERE a.is_archived = 0 AND a.tenant_id = ?
      ORDER BY c.name IS NULL, c.name, a.hostname');
$st->execute([$tenantId, $tenantId]);
foreach ($st->fetchAll() as $a) {
    if (!mp_agent_supports_capability($a, 'terminal')) continue;
    $devices[] = $a;
}

// RT presence (NOT the heartbeat rule): the terminal needs a live milepost.v1 socket. Fails
// gracefully to [] — every device then honestly shows offline and no button can be clicked.
$presence = rt_presence(array_map(static fn($d) => (int)$d['id'], $devices), $tenantId);
$anyOnline = false;
foreach ($devices as $i => $a) {
    $live = $presence[(int)$a['id']] ?? null;
    $devices[$i]['_rt_online'] = $live !== null && !empty($live['online']);
    if ($devices[$i]['_rt_online']) $anyOnline = true;
}

$rtOn     = rt_enabled();
$wsUrl    = mp_term_ws_url();
$wsOrigin = mp_term_ws_origin($wsUrl);
$csrf     = csrf_token();

// The WSS connect-src is the ONE cross-origin browser dependency this page has; the layout re-emits
// the baseline CSP with exactly this origin appended (validated to a bare wss origin there).
layout_header('Terminal', $user, true, false, $wsOrigin);
?>
<link rel="stylesheet" href="assets/vendor/xterm/xterm.css?v=5.5.0">
<div class="page-head"><h2>Terminal</h2></div>
<p class="page-sub">A live PowerShell console on a managed Windows computer, streamed over the real-time
  channel. The console runs as the computer's SYSTEM service account — the same trust class as running a
  script. Sessions close after 15 minutes without input and never run longer than 2 hours.</p>

<div class="mp-panel is-info" role="note">
  <div class="mp-panel-title">Sessions are not recorded</div>
  <div class="mp-panel-sub">Keystrokes and console output are relayed in memory only — they are never
    written to the database or to logs. Milepost records only who opened and closed the session, on
    which computer, how long it lasted, and why it ended.</div>
</div>

<?php if (!$rtOn || $wsUrl === ''): ?>
  <p class="alert alert-info">The real-time channel is not configured on this Milepost installation, so the
    terminal is unavailable. This changes nothing else — every other computer workflow keeps working.</p>
<?php endif; ?>

<div id="mp-term" data-csrf="<?= e($csrf) ?>" data-ws-url="<?= e($wsUrl) ?>"
     data-idle-secs="<?= MP_TERM_IDLE_SECS ?>" data-max-age-secs="<?= MP_TERM_MAX_AGE_SECS ?>">

  <section class="card">
    <div class="card-head"><h3>Pick a computer</h3></div>
    <?php if (!$devices): ?>
      <p class="muted">No computers can run a terminal yet. The terminal needs a Windows computer running
        agent 1.24.0 or newer (the agent advertises the <code>terminal</code> capability), connected
        to the real-time channel.</p>
    <?php else: ?>
      <?php if (!$anyOnline): ?>
        <p class="alert alert-info">Every terminal-capable computer is offline right now — a terminal
          needs a live real-time connection.</p>
      <?php endif; ?>
      <div class="mp-term-grid">
        <?php $primaryGiven = false;   // one filled button on the page: the first computer that can open a terminal
        foreach ($devices as $a):
          $name    = (string)(($a['display_name'] ?? '') ?: ($a['hostname'] ?? 'Computer'));
          $version = trim((string)($a['agent_version'] ?? ''));
          $online  = !empty($a['_rt_online']); ?>
          <div class="mp-term-device">
            <div class="mp-term-device-name">
              <span class="dot <?= $online ? 'dot-on' : 'dot-off' ?>"></span><?= e($name) ?>
            </div>
            <div class="muted small">
              <?= e((string)($a['client_name'] ?? '') !== '' ? (string)$a['client_name'] : 'Unassigned') ?>
              · agent <?= e($version !== '' ? $version : 'unknown') ?>
              <?= $online ? '' : ' · offline' ?>
            </div>
            <?php $filled = $online && $wsUrl !== '' && !$primaryGiven; if ($filled) $primaryGiven = true; ?>
            <button type="button" class="btn-sm <?= $filled ? 'btn-primary' : 'btn-ghost' ?>" data-term-open="<?= (int)$a['id'] ?>"
                    data-name="<?= e($name) ?>"<?= ($online && $wsUrl !== '') ? '' : ' disabled' ?>>
              Open terminal
            </button>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="card" id="mp-term-session" hidden>
    <div class="card-head">
      <h3>Terminal · <span id="mp-term-device"></span> <span class="tag" id="mp-term-state">connecting</span></h3>
      <button type="button" class="btn-sm btn-ghost" id="mp-term-close">Close</button>
    </div>
    <p class="muted small mp-term-clocks">
      <span id="mp-term-idle"></span> · <span id="mp-term-life"></span>
    </p>
    <div class="mp-term-screen" id="mp-term-screen"></div>
    <p class="muted small" id="mp-term-status" role="status"></p>
  </section>
</div>

<!-- Vendored, version-pinned xterm.js (portal/public/assets/vendor/xterm/README.md records the
     upstream versions + SHA-256 of each file). No CDN, no build step. -->
<script src="assets/vendor/xterm/xterm.js?v=5.5.0"></script>
<script src="assets/vendor/xterm/xterm-addon-fit.js?v=0.10.0"></script>
<script src="assets/js/terminal.js?v=<?= MP_ASSET_VER ?>"></script>
<?php layout_footer();
