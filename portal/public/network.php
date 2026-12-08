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
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/client_filter.php';
require_once __DIR__ . '/../lib/lan.php';
require_once __DIR__ . '/../lib/lan_deploy.php';
require_once __DIR__ . '/../lib/lan_install.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/jobs.php';
require_once __DIR__ . '/../lib/network_navigation.php';
require_once __DIR__ . '/../lib/client_dashboard.php';   // client_dashboard_lead(), for one client's network
require_once __DIR__ . '/../lib/snmp_monitoring_gate_notice.php';
enforce_https();
$installMethod = li_method();
if ($installMethod !== 'legacy') require_once __DIR__ . '/../lib/lan_install_page.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $installMethod === 'legacy'
    && in_array($_POST['action'] ?? null, ['lan_install_review', 'lan_install_confirm'], true)) {
    http_response_code(404);
    exit;
}
$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && array_key_exists('li_status', $_GET)) {
    header('Cache-Control: no-store');
    if ($installMethod === 'legacy') json_out((object)[], 404);
    $response = lan_install_status_response($_GET['li_status'], $user, lan_deploy_enabled(), $installMethod);
    json_out($response['body'], $response['status']);
}

$lanOn = lan_enabled();
$deployOn = lan_deploy_enabled();
$isAdmin = ($user['role'] ?? '') === 'admin';
$installUi = $isAdmin && $deployOn && $installMethod !== 'legacy';

/**
 * Queue a lan_deploy job for one node or all compatible nodes on a /24 (admin action).
 * Returns the typed flash ['ok'|'err', msg]. Everything is resolved server-side — targets,
 * deployment, install ticket, optional credential reference, and the live sender; the browser
 * supplies only choices (never a payload, key, credential, or sender).
 */
function lan_deploy_queue(array $post, array $user): array
{
    $clientId = (int)($post['client_id'] ?? 0);
    // T-SR remediation round 2 (2026-08-10): $clientId is untrusted POST input and feeds THREE
    // reads below (the node sweep, the enrollment-key lookup, and the credential's client match).
    // Validating it ONCE here is the root-cause fix — otherwise each read has to be defended
    // separately and the next one added silently is not. A deploy always names a client of this
    // tenant: a client-less enrollment key or node has no tenant of its own, so it is never usable.
    $tenantId = tenant_require();
    if ($clientId <= 0) return ['err', 'Pick a client.'];
    $co = tenant_prepare(db(), 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?');
    $co->execute([$clientId, $tenantId]);
    if (!$co->fetch()) return ['err', 'Pick a valid client.'];
    $s24 = (string)($post['s24'] ?? '');
    if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $s24)) return ['err', 'Bad network.'];
    $depId  = (int)($post['deployment_id'] ?? 0);
    $credId = (int)($post['cred_id'] ?? 0);
    $allowInteractive = !empty($post['allow_interactive']);

    // Targets: the single posted node, or every deployable node on the network.
    // T-SR: every lan_nodes read must be scoped to this tenant via clients.
    $targets = [];
    if (!empty($post['target_node'])) {
        // The node must belong to the posted client, not just to this tenant.
        $n = lan_deploy_target_node(db(), (int)$post['target_node'], $clientId, $tenantId);
        if ($n && lan_node_deployable($n)) $targets[] = (string)$n['ip'];
    } else {
        // T-SR: every lan_nodes read must be scoped to this tenant via clients.
        $s = tenant_prepare(db(),
            'SELECT n.ip, n.os_guess, n.is_online, n.matched_agent_id FROM lan_nodes n
             JOIN clients c ON c.id = n.client_id AND c.tenant_id = ?
             WHERE n.client_id <=> ? AND n.ip LIKE ? AND n.is_online = 1'
        );
        $s->execute([$tenantId, $clientId, $s24 . '.%']);
        foreach ($s->fetchAll() as $n) { if (lan_node_deployable($n)) $targets[] = (string)$n['ip']; }
    }
    if (!$targets) return ['err', 'No deployable targets (need online Windows nodes without an agent).'];

    // Deployment (enrollment key): must belong to this client and be usable right now.
    $dep = lan_deploy_deployment_row(db(), $depId, $clientId, $tenantId);
    if (!id_row_is_valid($dep, time())) return ['err', 'Pick a valid, active deployment for that client.'];

    // Optional credential: must belong to this client (the claim path re-verifies against the
    // SENDER agent's client before decrypting).
    if ($credId > 0) {
        $c = tenant_prepare(db(),
            'SELECT cr.client_id FROM lan_deploy_creds cr
               JOIN clients c ON c.id = cr.client_id AND c.tenant_id = ?
              WHERE cr.id = ?');
        $c->execute([$tenantId, $credId]);
        $crow = $c->fetch();
        if (!$crow || (int)$crow['client_id'] !== $clientId) return ['err', 'That credential does not belong to this client.'];
    }

    // The signed installer is delivered unmodified through the immutable path (manifest +
    // artifact, both ticket-authenticated). Nothing is patched and no hash is computed here: the
    // manifest is the one place that names the artifact, and the sending agent checks it.
    $baseUrl = rtrim((string)cfg('base_url', ''), '/');
    $notReady = ld_delivery_not_ready(cfg('installer_delivery'), cfg('app_secret', ''), $baseUrl);
    if ($notReady !== null) return ['err', $notReady];

    // Sender: an online agent on the targets' own /24 that can install the signed package.
    $sender = lan_wol_sender_for(db(), $clientId, $targets[0], $tenantId, 'lan_deploy');
    if ($sender === null) {
        return ['err', 'No online computer on ' . $s24 . '.0/24 can run the install. It needs a Milepost agent that supports signed installs over the network.'];
    }

    $ticket = id_make_install_ticket(id_derive_subkey((string)cfg('app_secret', '')), (int)$dep['id'],
        id_delivery_config(cfg('installer_delivery'))['install_ticket_ttl_seconds'], time());
    $payload = ld_build_payload($targets, ld_manifest_url($baseUrl),
        $ticket, $credId > 0 ? $credId : null, $allowInteractive);
    $jid = mp_job_insert(db(), (int)$sender['id'], (int)$user['id'], 'lan_deploy', $payload);
    audit((int)$user['id'], (int)$sender['id'], 'lan_deploy',
        'targets=' . count($targets) . ' dep=' . (int)$dep['id'] . ($credId > 0 ? ' cred=stored' : '') . ' job#' . $jid);
    return ['ok', 'Deploy queued for ' . count($targets) . ' machine(s) via ' . ($sender['hostname'] ?: ('agent #' . $sender['id']))
        . ' — watch the deploy status on each node below: "enrolled" means the install actually turned into a managed agent.'];
}

// PRG: read + clear the typed flash. ['ok'|'err', msg] or null.
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'scan_now') {
        if (!$lanOn) { $_SESSION['mp_flash'] = ['err', 'LAN discovery is disabled (lan_discovery.enabled in config).']; }
        else {
        // Queue a scan to an online agent — re-verified live (never trust a posted "online" claim).
        $aid = (int)($_POST['agent_id'] ?? 0);
        // Ownership, not existence — this dispatches a scan job from the named device. Through the
        // seam via `clients`, so T-2's tenant predicate lands here unedited.
        $a = tenant_prepare(db(), 'SELECT a.id, a.hostname, a.last_seen_at, a.heartbeat_secs FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id = ? AND a.is_archived = 0');
        $a->execute([tenant_require(), $aid]);
        $sender = $a->fetch();
        if (!$sender || !agent_is_online($sender)) {
            $_SESSION['mp_flash'] = ['err', 'No live agent on that network — a scan needs an online sender.'];
        } else {
            $jid = mp_job_insert(db(), (int)$sender['id'], (int)$user['id'], 'lan_scan', '');
            audit((int)$user['id'], (int)$sender['id'], 'lan_scan', 'job#' . $jid);
            $_SESSION['mp_flash'] = ['ok', 'Scan queued — results appear here within a couple of minutes.'];
        }
        }
    } elseif ($action === 'wol_send') {
        if (!$lanOn) { $_SESSION['mp_flash'] = ['err', 'LAN discovery is disabled (lan_discovery.enabled in config).']; }
        else {
        $nid = (int)($_POST['node_id'] ?? 0);
        // T-SR: scope the node read to this tenant via clients; a foreign id must 404.
        $n = tenant_prepare(db(),
            'SELECT n.* FROM lan_nodes n
             JOIN clients c ON c.id = n.client_id AND c.tenant_id = ?
             WHERE n.id = ?'
        );
        $n->execute([tenant_require(), $nid]);
        $node = $n->fetch();
        $mac = $node ? (string)$node['mac'] : '';
        if (!$node || $mac === '') {
            $_SESSION['mp_flash'] = ['err', 'Cannot wake that node — its MAC address is unknown.'];
        } else {
            // Find a live sender on the node's own /24 (same client): the packet has to be
            // broadcast by someone awake on the segment.
            $sender = lan_wol_sender_for(db(), $node['client_id'] !== null ? (int)$node['client_id'] : null,
                (string)$node['ip']);
            if ($sender === null) {
                $_SESSION['mp_flash'] = ['err', 'No online Milepost agent on ' . lan_subnet24((string)$node['ip']) . '.0/24 to send the wake packet.'];
            } else {
                $jid = mp_job_insert(db(), (int)$sender['id'], (int)$user['id'], 'wol_send', $mac);
                audit((int)$user['id'], (int)$sender['id'], 'wol_send', 'mac=' . $mac . ' node=' . $node['ip'] . ' job#' . $jid);
                $_SESSION['mp_flash'] = ['ok', 'Wake packet queued for ' . $node['ip'] . ' via ' . ($sender['hostname'] ?: ('agent #' . $sender['id'])) . '.'];
            }
        }
        }
    // ── PR 2: deploy credentials + push-deploy (ADMIN-only, destructive tier) ──────────────────
    } elseif (in_array($action, ['cred_add', 'cred_delete', 'deploy', 'lan_install_review', 'lan_install_confirm'], true) && !$isAdmin) {
        $_SESSION['mp_flash'] = ['err', 'Only admins can manage deploy credentials and push installations.'];
    } elseif ($action === 'cred_add') {
        try {
            ld_cred_add(db(), (int)($_POST['client_id'] ?? 0), (string)($_POST['label'] ?? ''),
                (string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''), (int)$user['id']);
            audit((int)$user['id'], null, 'lan_cred_add', 'client=' . (int)$_POST['client_id'] . ' label=' . mb_substr(trim((string)$_POST['label']), 0, 64));
            $_SESSION['mp_flash'] = ['ok', 'Credential stored (encrypted). It is never shown again.'];
        } catch (InvalidArgumentException $e) {
            $_SESSION['mp_flash'] = ['err', $e->getMessage()];
        } catch (PDOException $e) {
            $_SESSION['mp_flash'] = ['err', 'A credential with that label already exists for this client.'];
        }
    } elseif ($action === 'cred_delete') {
        ld_cred_delete(db(), (int)($_POST['cred_id'] ?? 0));
        audit((int)$user['id'], null, 'lan_cred_delete', 'cred#' . (int)$_POST['cred_id']);
        $_SESSION['mp_flash'] = ['ok', 'Credential deleted.'];
    } elseif ($action === 'deploy') {
        if (!$deployOn) {
            $_SESSION['mp_flash'] = ['err', 'Push-deploy is disabled (lan_deploy.enabled in config).'];
        } elseif ($installMethod !== 'legacy' && ($refusal = lan_install_legacy_refusal(db(), $_POST, $installMethod)) !== null) {
            $_SESSION['mp_flash'] = $refusal;
        } else {
            $_SESSION['mp_flash'] = lan_deploy_queue($_POST, $user);
        }
    } elseif ($action === 'lan_install_review' || $action === 'lan_install_confirm') {
        if (!$deployOn) { http_response_code(404); exit; }
        $result = $action === 'lan_install_review' ? lan_install_review($_POST, $user) : lan_install_confirm($_POST, $user);
        if (isset($result['view'])) {
            layout_header('Network', $user, false, true);
            echo lan_install_review_html($result['view'], csrf_token());
            layout_footer(true);
            exit;
        }
        $_SESSION['mp_flash'] = $result['flash'];
    }
    // Return to this workspace's selected client; this is navigation, never action authority.
    $returnClient = is_string($_POST['client'] ?? null) && ctype_digit($_POST['client']) ? (int)$_POST['client'] : null;
    $returnUrl = 'network.php';
    $returnClients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
    foreach ($returnClients as $candidate) {
        if ((int)$candidate['id'] === $returnClient) { $returnUrl .= '?client=' . $returnClient; break; }
    }
    header('Location: ' . $returnUrl); exit;
}

// ── GET: assemble the client → /24 → nodes tree + the online-sender map ──────────────────────
// T-SR: the sender map is built from this tenant's online agents only.
// agents is an inheriting table (R3), not in the closed world, so the predicate is explicit.
$agents = db()->prepare(
    'SELECT id, hostname, client_id, local_ip, last_seen_at, heartbeat_secs FROM agents WHERE is_archived = 0 AND tenant_id = ?'
);
$agents->execute([tenant_require()]);
$agents = $agents->fetchAll();
$senders = [];   // "clientId|a.b.c" => online agent row (one is enough to send)
foreach ($agents as $a) {
    if (!agent_is_online($a)) continue;
    $s24 = lan_subnet24((string)$a['local_ip']);
    if ($s24 === '') continue;
    $senders[(string)($a['client_id'] ?? 0) . '|' . $s24] = $a;
}

$tree = [];      // clientName => [ "a.b.c" => [nodes...] ]
if ($lanOn) {
    $rows = tenant_query(db(), 'SELECT n.*, c.name AS client_name FROM lan_nodes n
           LEFT JOIN clients c ON c.id = n.client_id
           LEFT JOIN agents reporting_agent ON reporting_agent.id = n.agent_id
          WHERE (c.tenant_id = ? OR (n.client_id IS NULL AND reporting_agent.tenant_id = ?))
          ORDER BY c.name IS NULL, c.name, n.ip',
        [tenant_require(), tenant_require()]
    )->fetchAll();
    foreach ($rows as $r) {
        $cn = $r['client_name'] ?? '— Unassigned —';
        $s24 = lan_subnet24((string)$r['ip']);
        $tree[$cn][$s24][] = $r;
    }
}

// PR 2 render data (admin-only surfaces): deployments + stored credentials per client.
$depsByClient = [];
$credsByClient = [];
$allClients = [];
if ($isAdmin && $deployOn) {
    $allClients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
    // Only this tenant's clients' deployments (a client-less key has no tenant and is never offered).
    foreach (tenant_query(db(),
        'SELECT k.id, k.client_id, k.label, k.site, k.bundle_rustdesk, k.expires_at FROM enrollment_keys k
           JOIN clients c ON c.id = k.client_id AND c.tenant_id = ?
          WHERE k.is_active = 1 ORDER BY k.label', [tenant_require()]
    )->fetchAll() as $d) {
        if (!empty($d['expires_at']) && strtotime($d['expires_at'] . ' UTC') < time()) continue;
        $depsByClient[(int)$d['client_id']][] = $d;
    }
    $credsByClient = $installUi ? lan_install_accounts(db(), tenant_require()) : ld_creds_all(db());
}

// PR 2 verification: the latest lan_deploy job per target IP, plus the enrollment timestamp
// of every matched agent in the tree — so each node row can say whether a pushed install
// actually enrolled (an install success that never enrolls must NOT look like a success).
$deployJobByIp = [];    // ip => ['status','output','finished_at'] (latest job wins)
$agentEnrolledTs = [];  // agent id => unix ts of agents.enrolled_at
if ($isAdmin && $deployOn && $lanOn && $tree) {
    $jq = tenant_prepare(db(),
        'SELECT j.id, j.payload, j.status, j.output, j.finished_at
           FROM jobs j
           JOIN agents a ON a.id = j.agent_id
           JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE j.job_type = \'lan_deploy\'
          ORDER BY j.id DESC'
    );
    $jq->execute([tenant_require()]);
    foreach ($jq->fetchAll() as $j) {
        $p = json_decode((string)$j['payload'], true);
        foreach ((is_array($p) ? ($p['targets'] ?? []) : []) as $ip) {
            $ip = (string)$ip;
            if (!isset($deployJobByIp[$ip])) {
                $deployJobByIp[$ip] = ['status' => (string)$j['status'],
                    'output' => (string)($j['output'] ?? ''), 'finished_at' => $j['finished_at']];
            }
        }
    }
    $matchedIds = [];
    foreach ($tree as $nets) foreach ($nets as $nodes) foreach ($nodes as $n) {
        if (!empty($n['matched_agent_id'])) $matchedIds[(int)$n['matched_agent_id']] = true;
    }
    if ($matchedIds && !$installUi) {
        $tenantId = tenant_require();
        // The node list has no size limit. Keep each prepared read within MySQL's parameter limit.
        foreach (array_chunk(array_keys($matchedIds), 1000) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $mq = db()->prepare("SELECT id, enrolled_at FROM agents WHERE id IN ($placeholders) AND tenant_id=?");
            $mq->execute([...$ids, $tenantId]);
            foreach ($mq->fetchAll() as $m) {
                $ts = strtotime((string)$m['enrolled_at'] . ' UTC');
                if ($ts !== false) $agentEnrolledTs[(int)$m['id']] = $ts;
            }
        }
    }
}

// Navigation metadata uses the same client list boundary as the existing client picker.
$networkClients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
// The client filter that stays across Alerts, Updates, Software and Network (audit D, D12): a client chosen
// on another list opens here too. Any other number in ?client= ("Unassigned" is 0) is this page's own
// choice, as before, and is never remembered.
$clientChoice = mp_client_filter($networkClients);
$rawClient = is_string($_GET['client'] ?? null) && ctype_digit($_GET['client']) ? (int)$_GET['client'] : null;
$selectedClient = $clientChoice['client'] !== null ? $clientChoice['client']['id'] : $rawClient;
$networkClient = null;
foreach ($networkClients as $candidate) if ((int)$candidate['id'] === $selectedClient) $networkClient = $candidate;
$scanCounts = [];
foreach ($tree as $nets) foreach ($nets as $nodes) foreach ($nodes as $node) {
    $cid = (int)($node['client_id'] ?? 0);
    $scanCounts[$cid] = ($scanCounts[$cid] ?? 0) + 1;
}
if (isset($scanCounts[0])) {
    $networkClients[] = ['id' => 0, 'name' => 'Unassigned'];
    if ($selectedClient === 0) $networkClient = ['id' => 0, 'name' => 'Unassigned'];
}
$displayTree = $networkClient === null ? [] : network_scan_tree_for_client($tree, $selectedClient);
if ($installUi && $displayTree) {
    [$installTargets, $deployJobByIp] = lan_install_verdict_sources(db(), tenant_require(), (int)$selectedClient, $deployJobByIp);
    $agentEnrolledTs = lan_install_enrollment_times(db(), tenant_require(), (int)$selectedClient);
    $installNow = time();
}
// One client's network is that client's Network tab for a reader whose row of the client's tabs has one
// (administrators): the client's crumb and row lead, Network marked. Anyone else's row has no tab for
// this page, so client_dashboard_lead() gives nothing and the head keeps its Back button. Unassigned is
// no client and has none.
$networkLead = $networkClient === null ? ''
    : client_dashboard_lead($user, $networkClient, 'network_integrations.php?id=' . (int)$networkClient['id']);

$csrf = csrf_token();
layout_header('Network', $user);
?>
<link rel="stylesheet" href="assets/css/fleet-screens.css?v=<?= e(MP_ASSET_VER) ?>-fleet5">
<?php if ($networkClient === null): ?><link rel="stylesheet" href="assets/css/network-navigation.css?v=<?= e(MP_ASSET_VER) ?>-network2"><?php endif; ?>
<?php if ($networkClient !== null): render_network_navigation($networkClient, 'scan', $isAdmin, $networkLead); echo mp_client_filter_chip($clientChoice, 'network.php', [], false); else: ?>
<?php mp_page_head('Network', ['summary' => 'Choose a client to see its network sources.']); ?>
<?php endif; ?>
<?php render_snmp_monitoring_gate_notice(snmp_monitoring_gate_notice($user, tenant_require(), $networkClient === null ? null : (int)$networkClient['id'])); ?>
<form method="get" class="network-client-picker">
  <label>Client<select name="client" aria-label="Client"><option value="">All clients</option><?php foreach ($networkClients as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $selectedClient ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
  <button class="btn-ghost">Open network</button>
</form>
<?php if ($selectedClient !== null && $networkClient === null): ?><p role="status">Choose a client from the list to view its network.</p><?php endif; ?>
<?php if ($networkClient === null): ?>
<section class="card"><h3>Client networks</h3>
  <?php if (!$networkClients): ?><p>No clients yet. <a href="clients.php">Open clients</a> to get started.</p><?php else: ?>
  <ul class="network-client-list"><?php foreach ($networkClients as $c): $cid = (int)$c['id']; ?><li>
    <a href="network.php?client=<?= $cid ?>"><?= e($c['name']) ?></a>
    <span class="muted"><?= (int)($scanCounts[$cid] ?? 0) ?> found by scan</span>
  </li><?php endforeach; ?></ul><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<?php if (!$lanOn): ?>
<section class="card">
  <h3>Network scanning is turned off</h3>
  <p class="muted">Nothing is scanned while it is off, and Scan now and Wake are hidden. When it is on,
    each computer looks at its own network and what it finds is listed here.</p>
  <?php if ($isAdmin): ?>
  <details class="mp-adv"><summary>Administrator details</summary>
    <p class="muted small">Set <code>lan_discovery.enabled = true</code> in <code>config.php</code>. Computers need Milepost agent 1.7.0 or newer to scan.</p>
  </details>
  <?php endif; ?>
</section>
<?php elseif ($networkClient !== null && !$displayTree): ?>
<section class="card">
  <h3>Nothing found yet</h3>
  <p class="muted">Devices appear here after a computer on that network finishes a scan. Scans run every
    <?= lan_scan_interval_hours() ?> hours, and the first one starts the next time a computer checks in.</p>
</section>
<?php endif; ?>

<?php if ($installUi): echo lan_install_accounts_html($allClients, $credsByClient, $csrf, $selectedClient); elseif ($isAdmin && $deployOn): ?>
<!-- PR 2: deploy credential store (admin-only; secrets are never re-displayed) -->
<section class="card">
  <h3>Deploy credentials</h3>
  <p class="muted small">Optional per-client admin accounts for unattended push installs. Stored
    AES-256-GCM-encrypted, decrypted only into a claiming agent's job — never shown again. With no
    credential, the push tries the agent's own identity, then can prompt at the source computer.</p>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="client" value="<?= $selectedClient === null ? '' : (int)$selectedClient ?>">
    <input type="hidden" name="action" value="cred_add">
    <label>Client
      <select name="client_id" required>
        <option value="">— choose —</option>
        <?php foreach ($allClients as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Label <input name="label" placeholder="domain admin" required maxlength="64"></label>
    <label>Username <input name="username" placeholder="ACME\administrator" required maxlength="128"></label>
    <label>Password <input name="password" type="password" required autocomplete="new-password"></label>
    <button class="btn-sm btn-primary">Store credential</button>
  </form>
  <?php if ($credsByClient): ?>
  <table class="grid" style="margin-top:10px">
    <thead><tr><th>Client</th><th>Label</th><th>Username</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($allClients as $c): foreach (($credsByClient[(int)$c['id']] ?? []) as $cr): ?>
      <tr>
        <td><?= e($c['name']) ?></td>
        <td><?= e($cr['label']) ?></td>
        <td><code><?= e($cr['username']) ?></code></td>
        <td>
          <form method="post" class="inline-form" data-confirm="Delete this credential?" data-confirm-body="Push-installs that use it will fail until a new one is stored." data-confirm-ok="Delete credential" data-confirm-danger>
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="client" value="<?= $selectedClient === null ? '' : (int)$selectedClient ?>">
            <input type="hidden" name="action" value="cred_delete">
            <input type="hidden" name="cred_id" value="<?= (int)$cr['id'] ?>">
            <button class="btn-sm btn-ghost">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php foreach ($displayTree as $clientName => $nets): ?>
<section class="card">
  <h3><?= e($clientName) ?></h3>
  <?php foreach ($nets as $s24 => $nodes):
      // Senders are keyed "clientId|a.b.c" from online agents' local_ip; nodes carry the
      // reporting agent's client, so one direct lookup finds this network's sender (if any).
      $sender = $senders[(string)($nodes[0]['client_id'] ?? 0) . '|' . $s24] ?? null; ?>
    <div class="lan-net">
      <div class="lan-net-head">
        <h4><span title="<?= e($s24) ?>.0/24"><?= e($s24) ?>.x</span> <span class="muted small"><?= count($nodes) ?> device<?= count($nodes) === 1 ? '' : 's' ?></span></h4>
        <?php if ($sender): ?>
        <form method="post" class="inline-form">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="client" value="<?= $selectedClient === null ? '' : (int)$selectedClient ?>">
          <input type="hidden" name="action" value="scan_now">
          <input type="hidden" name="agent_id" value="<?= (int)$sender['id'] ?>">
          <button class="btn-sm btn-ghost" title="Queue a fresh scan via <?= e($sender['hostname'] ?: ('agent #' . $sender['id'])) ?>">Scan now</button>
        </form>
        <?php else: ?>
        <span class="muted small">No online computer on this network to run a scan</span>
        <?php endif; ?>
      </div>
      <?php
      // PR 2 deploy surface (admin + gate + sender + something deployable + a deployment to use).
      $nodeClient = (int)($nodes[0]['client_id'] ?? 0);
      $deployables = array_values(array_filter($nodes, 'lan_node_deployable'));
      $formId = 'dep-' . $nodeClient . '-' . preg_replace('/\D/', '', $s24);
      $canDeployForm = $isAdmin && $deployOn && $sender !== null && $deployables && !empty($depsByClient[$nodeClient]);
      if ($installUi) {
          $route = lan_install_network_route(db(), tenant_require(), $nodeClient, (string)$nodes[0]['ip'], $installMethod);
          if ($route['path'] === 'v2') $formId = 'install-' . $nodeClient . '-' . $s24;
          echo lan_install_pick_html($route, $formId, $nodeClient, $s24, $depsByClient[$nodeClient] ?? [],
              $credsByClient[$nodeClient] ?? [], $csrf, $selectedClient, (bool)$deployables);
          $scanSender = $sender;
          $sender = $route['sender'];
          $canDeployForm = $route['path'] === 'legacy' && $deployables && !empty($depsByClient[$nodeClient]);
      }
      if ($canDeployForm): ?>
      <form method="post" class="inline-form lan-deploy-form" id="<?= e($formId) ?>"
            data-sender-hostname="<?= e($sender['hostname'] ?: ('agent #' . $sender['id'])) ?>"
            data-confirm="Push-install the Milepost agent on the chosen computers?"
            data-confirm-body="<?= e('They enroll under this client. Runs from ' . ($sender['hostname'] ?: ('agent #' . $sender['id'])) . '.') ?>"
            data-confirm-ok="Push-install">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="client" value="<?= $selectedClient === null ? '' : (int)$selectedClient ?>">
        <input type="hidden" name="action" value="deploy">
        <input type="hidden" name="client_id" value="<?= $nodeClient ?>">
        <input type="hidden" name="s24" value="<?= e($s24) ?>">
        <label class="small muted">Add to
          <select name="deployment_id">
            <?php foreach ($depsByClient[$nodeClient] as $d): ?>
              <option value="<?= (int)$d['id'] ?>"><?= e($d['label'] . ($d['site'] !== '' ? ' · ' . $d['site'] : '')) ?><?= ((int)($d['bundle_rustdesk'] ?? 1) === 1) ? ' (with remote control)' : ' (without remote control)' ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="small muted">Sign in with
          <select name="cred_id">
            <option value="0"><?= e($sender['hostname'] ?: 'The sending computer') ?>'s own account, then a prompt at <?= e($sender['hostname'] ?: 'the sending computer') ?></option>
            <?php foreach (($credsByClient[$nodeClient] ?? []) as $cr): ?>
              <option value="<?= (int)$cr['id'] ?>"><?= e($cr['label']) ?> (<?= e($cr['username']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="check small muted"><input type="checkbox" name="allow_interactive" checked> Ask at <?= e($sender['hostname'] ?: 'the sending computer') ?> if a sign-in is needed</label>
        <button class="btn-sm btn-primary" name="target_all" value="1">Deploy to all (<?= count($deployables) ?>)</button>
      </form>
      <?php endif;
      if ($installUi) {
          $sender = $scanSender;
          $installJob = lan_install_network_job(db(), tenant_require(), $nodeClient, $s24);
          if ($installJob !== null) echo lan_install_progress_html($installJob, $installNow);
      } ?>
      <table class="grid fleet-stack fs-network">
        <thead><tr><th><span title="Responding or not">Status</span></th><th>IP address</th><th>MAC address</th><th>Name</th><th>Type</th><th>Open ports</th><th>Last seen</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($nodes as $n): ?>
          <tr class="<?= $n['is_online'] ? '' : 'row-off' ?>">
            <td><span class="dot <?= $n['is_online'] ? 'dot-on' : 'dot-off' ?>" title="<?= $n['is_online'] ? 'Responding' : 'Not seen in the last scan' ?>"></span></td>
            <td><code><?= e($n['ip']) ?></code><?= $n['is_gateway'] ? ' <span class="tag" title="The router this network uses to reach the internet">Gateway</span>' : '' ?></td>
            <td class="small"><code><?= e($n['mac'] !== '' ? $n['mac'] : '—') ?></code></td>
            <td><?= e($n['hostname'] !== '' ? $n['hostname'] : '—') ?></td>
            <td><?php if ($n['matched_agent_id']): ?>
                  <a class="tag tag-done" href="agent.php?id=<?= (int)$n['matched_agent_id'] ?>" title="Already managed by Milepost">Milepost</a>
                <?php else: ?><span class="tag"><?= e($n['os_guess'] !== '' ? $n['os_guess'] : 'Unknown') ?></span><?php endif; ?>
                <?php
                if ($installUi && isset($installTargets[$n['ip']])) {
                    echo lan_install_chip_html(lan_install_target_status($installTargets[$n['ip']],
                        $agentEnrolledTs[(int)($n['matched_agent_id'] ?? 0)] ?? null, $installNow), (int)$installTargets[$n['ip']]['job_id']);
                }
                // PR 2 verification: when a deploy job has touched this node, say whether the
                // install actually turned into an enrollment (verdict text names the suspects).
                $nodeIp = (string)$n['ip'];
                if (isset($deployJobByIp[$nodeIp])):
                    $dv = ld_deploy_verdict($deployJobByIp[$nodeIp], $nodeIp,
                        !empty($n['matched_agent_id']) ? ($agentEnrolledTs[(int)$n['matched_agent_id']] ?? null) : null,
                        time());
                    $dvClass = ['enrolled' => 'tag-done', 'queued' => 'tag-queued',
                        'running' => 'tag-running', 'installed_waiting' => 'tag-running',
                        'not_installed' => 'tag-error', 'never_enrolled' => 'tag-error'][$dv['state']] ?? '';
                    $dvLabel = ['enrolled' => 'enrolled', 'queued' => 'deploy queued',
                        'running' => 'deploying', 'installed_waiting' => 'installed…',
                        'not_installed' => 'deploy failed', 'never_enrolled' => 'never enrolled'][$dv['state']] ?? '';
                    if ($dvClass !== ''): ?>
                <span class="tag <?= e($dvClass) ?>" title="<?= e(ld_deploy_verdict_text($dv)) ?>"><?= e($dvLabel) ?></span>
                <?php endif; endif; ?></td>
            <td class="small muted"><?= e($n['open_ports'] !== '' ? $n['open_ports'] : '—') ?></td>
            <td class="small muted"><?= e(time_ago($n['last_seen_at'])) ?></td>
            <td>
              <?php if (!$n['is_online'] && $n['mac'] !== '' && $sender): ?>
              <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="client" value="<?= $selectedClient === null ? '' : (int)$selectedClient ?>">
                <input type="hidden" name="action" value="wol_send">
                <input type="hidden" name="node_id" value="<?= (int)$n['id'] ?>">
                <button class="btn-sm btn-ghost">Wake</button>
              </form>
              <?php endif; if ($installUi && $route['path'] === 'v2') echo lan_install_checkbox_html($formId, $n); ?>
              <?php if ($canDeployForm && lan_node_deployable($n)): ?>
              <button class="btn-sm btn-ghost" form="<?= e($formId) ?>" name="target_node" value="<?= (int)$n['id'] ?>"
                      title="Push-install the agent on <?= e($n['ip']) ?> using the form above">Deploy</button>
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
<?php if ($installUi) echo lan_install_script_html();
layout_footer();
