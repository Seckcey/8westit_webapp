<?php
/**
 * Network — LAN discovery fleet page (PR 1).
 *
 * Discovered nodes grouped by client → /24 network, as reported by 1.7.0+ agents to
 * /api/lan_report.php. Actions:
 *   - "Scan now"  queues a lan_scan job to an ONLINE agent on that /24 (the sender).
 *   - "Wake"      queues a wol_send job carrying the node's MAC to an online agent on the
 *                 same /24, which broadcasts the magic packet. Offered only when the network
 *                 has a live sender — the "more than one node" rule: there is no one to send
 *                 the packet when every machine on the segment is asleep.
 *
 * Everything here is gated by lan_discovery.enabled (config): while off, no directives reach
 * agents, reports are ignored, and this page shows only the enablement note. WoL needs no
 * credentials (magic packets are unauthenticated by design — broadcast, L2). Push-deploy is
 * PR 2 and deliberately absent from this page.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/lan.php';
require_once __DIR__ . '/../lib/jobs.php';
enforce_https();
$user = require_login();

$lanOn = lan_enabled();

// PRG: read + clear the typed flash. ['ok'|'err', msg] or null.
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if (!$lanOn) {
        $_SESSION['mp_flash'] = ['err', 'LAN discovery is disabled (lan_discovery.enabled in config).'];
    } elseif ($action === 'scan_now') {
        // Queue a scan to an online agent — re-verified live (never trust a posted "online" claim).
        $aid = (int)($_POST['agent_id'] ?? 0);
        $a = db()->prepare('SELECT id, hostname, last_seen_at, heartbeat_secs FROM agents WHERE id = ? AND is_archived = 0');
        $a->execute([$aid]);
        $sender = $a->fetch();
        if (!$sender || !agent_is_online($sender)) {
            $_SESSION['mp_flash'] = ['err', 'No live agent on that network — a scan needs an online sender.'];
        } else {
            $jid = mp_job_insert(db(), (int)$sender['id'], (int)$user['id'], 'lan_scan', '');
            audit((int)$user['id'], (int)$sender['id'], 'lan_scan', 'job#' . $jid);
            $_SESSION['mp_flash'] = ['ok', 'Scan queued — results appear here within a couple of minutes.'];
        }
    } elseif ($action === 'wol_send') {
        $nid = (int)($_POST['node_id'] ?? 0);
        $n = db()->prepare('SELECT * FROM lan_nodes WHERE id = ?');
        $n->execute([$nid]);
        $node = $n->fetch();
        $mac = $node ? (string)$node['mac'] : '';
        if (!$node || $mac === '') {
            $_SESSION['mp_flash'] = ['err', 'Cannot wake that node — its MAC address is unknown.'];
        } else {
            // Find a live sender on the node's own /24 (same client): the packet has to be
            // broadcast by someone awake on the segment.
            $s24 = lan_subnet24((string)$node['ip']);
            $cand = db()->prepare(
                'SELECT id, hostname, last_seen_at, heartbeat_secs FROM agents
                 WHERE client_id <=> ? AND is_archived = 0 AND local_ip LIKE ?'
            );
            $cand->execute([$node['client_id'], $s24 . '.%']);
            $sender = null;
            foreach ($cand->fetchAll() as $c) { if (agent_is_online($c)) { $sender = $c; break; } }
            if ($sender === null) {
                $_SESSION['mp_flash'] = ['err', 'No online Milepost agent on ' . $s24 . '.0/24 to send the wake packet.'];
            } else {
                $jid = mp_job_insert(db(), (int)$sender['id'], (int)$user['id'], 'wol_send', $mac);
                audit((int)$user['id'], (int)$sender['id'], 'wol_send', 'mac=' . $mac . ' node=' . $node['ip'] . ' job#' . $jid);
                $_SESSION['mp_flash'] = ['ok', 'Wake packet queued for ' . $node['ip'] . ' via ' . ($sender['hostname'] ?: ('agent #' . $sender['id'])) . '.'];
            }
        }
    }
    header('Location: network.php'); exit;
}

// ── GET: assemble the client → /24 → nodes tree + the online-sender map ──────────────────────
$agents = db()->query(
    'SELECT id, hostname, client_id, local_ip, last_seen_at, heartbeat_secs FROM agents WHERE is_archived = 0'
)->fetchAll();
$senders = [];   // "clientId|a.b.c" => online agent row (one is enough to send)
foreach ($agents as $a) {
    if (!agent_is_online($a)) continue;
    $s24 = lan_subnet24((string)$a['local_ip']);
    if ($s24 === '') continue;
    $senders[(string)($a['client_id'] ?? 0) . '|' . $s24] = $a;
}

$tree = [];      // clientName => [ "a.b.c" => [nodes...] ]
if ($lanOn) {
    $rows = db()->query(
        'SELECT n.*, c.name AS client_name FROM lan_nodes n
           LEFT JOIN clients c ON c.id = n.client_id
          ORDER BY c.name IS NULL, c.name, n.ip'
    )->fetchAll();
    foreach ($rows as $r) {
        $cn = $r['client_name'] ?? '— Unassigned —';
        $s24 = lan_subnet24((string)$r['ip']);
        $tree[$cn][$s24][] = $r;
    }
}

$csrf = csrf_token();
layout_header('Network', $user);
?>
<div class="page-head"><h2>Network discovery</h2></div>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<?php if (!$lanOn): ?>
<section class="card">
  <h3>LAN discovery is off</h3>
  <p class="muted">Set <code>lan_discovery.enabled = true</code> in <code>config.php</code> to let
    1.7.0+ agents scan their own /24 subnets and report what they find here. Wake-on-LAN and
    on-demand scans stay hidden while the gate is off.</p>
</section>
<?php elseif (!$tree): ?>
<section class="card">
  <h3>No discoveries yet</h3>
  <p class="muted">Nodes appear after an agent on that network finishes a scan (every
    <?= lan_scan_interval_hours() ?>h once it runs 1.7.0+, or sooner via a scheduled scan). The
    first scan happens on the agent's next heartbeat after the gate is enabled.</p>
</section>
<?php endif; ?>

<?php foreach ($tree as $clientName => $nets): ?>
<section class="card">
  <h3><?= e($clientName) ?></h3>
  <?php foreach ($nets as $s24 => $nodes):
      // Senders are keyed "clientId|a.b.c" from online agents' local_ip; nodes carry the
      // reporting agent's client, so one direct lookup finds this network's sender (if any).
      $sender = $senders[(string)($nodes[0]['client_id'] ?? 0) . '|' . $s24] ?? null; ?>
    <div class="lan-net">
      <div class="lan-net-head">
        <h4><?= e($s24) ?>.0/24 <span class="muted small">(<?= count($nodes) ?> node<?= count($nodes) === 1 ? '' : 's' ?>)</span></h4>
        <?php if ($sender): ?>
        <form method="post" class="inline-form">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="scan_now">
          <input type="hidden" name="agent_id" value="<?= (int)$sender['id'] ?>">
          <button class="btn-sm btn-ghost" title="Queue a fresh scan via <?= e($sender['hostname'] ?: ('agent #' . $sender['id'])) ?>">Scan now</button>
        </form>
        <?php else: ?>
        <span class="muted small">no online agent on this network</span>
        <?php endif; ?>
      </div>
      <table class="grid">
        <thead><tr><th></th><th>IP</th><th>MAC</th><th>Hostname</th><th>Type</th><th>Open ports</th><th>Last seen</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($nodes as $n): ?>
          <tr class="<?= $n['is_online'] ? '' : 'row-off' ?>">
            <td><span class="dot <?= $n['is_online'] ? 'dot-on' : 'dot-off' ?>" title="<?= $n['is_online'] ? 'responding' : 'not seen in last scan' ?>"></span></td>
            <td><code><?= e($n['ip']) ?></code><?= $n['is_gateway'] ? ' <span class="tag" title="default gateway">gw</span>' : '' ?></td>
            <td class="small"><code><?= e($n['mac'] !== '' ? $n['mac'] : '—') ?></code></td>
            <td><?= e($n['hostname'] !== '' ? $n['hostname'] : '—') ?></td>
            <td><?php if ($n['matched_agent_id']): ?>
                  <a class="tag tag-done" href="agent.php?id=<?= (int)$n['matched_agent_id'] ?>" title="Already managed by Milepost">Milepost</a>
                <?php else: ?><span class="tag"><?= e($n['os_guess'] !== '' ? $n['os_guess'] : 'unknown') ?></span><?php endif; ?></td>
            <td class="small muted"><?= e($n['open_ports'] !== '' ? $n['open_ports'] : '—') ?></td>
            <td class="small muted"><?= e(time_ago($n['last_seen_at'])) ?></td>
            <td>
              <?php if (!$n['is_online'] && !$n['matched_agent_id'] && $n['mac'] !== '' && $sender): ?>
              <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="wol_send">
                <input type="hidden" name="node_id" value="<?= (int)$n['id'] ?>">
                <button class="btn-sm btn-ghost">Wake</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endforeach; ?>
</section>
<?php endforeach; ?>
<?php layout_footer();
