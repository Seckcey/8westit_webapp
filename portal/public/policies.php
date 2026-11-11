<?php
/**
 * Milepost — Phase 1F.2: Policy & group authoring (ADMIN-ONLY).
 *
 * The write surface over the Phase 1F.1 inheritance core: manage device groups, group
 * membership, policy documents (agent-operational keys ONLY — strict allowlist in
 * policy_validate_doc()), and scoped assignments. Every mutation is CSRF-checked, audited,
 * PRG-redirected, and finishes by refreshing the policy etag of every affected device so the
 * realtime backend / polling agents learn about the change.
 *
 * CONTAINMENT: `thresholds` and `patch_settings` are NOT authorable here (their own pages own
 * them); unknown doc keys are refused. Assignments bind existing policies to existing scopes —
 * nothing here executes, schedules, or activates anything on an endpoint.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/policy_admin.php';

enforce_https();
$user = require_admin();

$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);
$tab = in_array($_GET['tab'] ?? '', ['groups', 'policies', 'assignments'], true) ? $_GET['tab'] : 'groups';
$policyWrite = static function (callable $write): mixed {
    return mp_active_tenant_write(db(), tenant_require(), $write);
};

/** Redirect back to the page (PRG) keeping the active section. */
function pol_redirect(string $tab): void
{
    header('Location: policies.php?tab=' . urlencode($tab));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $uid = (int)$user['id'];

    try {
        if ($action === 'group_add') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $siteId   = (int)($_POST['site_id'] ?? 0);
            $name     = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
            $chk = tenant_prepare(db(), 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?'); $chk->execute([$clientId, tenant_require()]);
            if ($name === '' || !$chk->fetch()) {
                $_SESSION['mp_flash'] = ['err', 'A group needs a name and an existing client.'];
            } else {
                if ($siteId > 0) {
                    $sc = db()->prepare('SELECT id FROM sites WHERE id = ? AND client_id = ?');
                    $sc->execute([$siteId, $clientId]);
                    if (!$sc->fetch()) { $_SESSION['mp_flash'] = ['err', 'That site does not belong to the chosen client.']; pol_redirect('groups'); }
                }
                db()->prepare('INSERT INTO device_groups (client_id, site_id, name) VALUES (?,?,?)')
                    ->execute([$clientId, $siteId > 0 ? $siteId : null, $name]);
                audit($uid, null, 'policy_group_add', 'client=' . $clientId . ' name=' . $name);
                $_SESSION['mp_flash'] = ['ok', 'Group created.'];
            }
            pol_redirect('groups');
        }

        if ($action === 'group_rename') {
            $id = (int)($_POST['id'] ?? 0);
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
            if ($id > 0 && $name !== '') {
                // Ownership on the write: a group id from the form must resolve inside the acting
                // tenant (via its client) or match nothing.
                tenant_prepare(db(), 'UPDATE device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? SET g.name = ? WHERE g.id = ?')
                    ->execute([tenant_require(), $name, $id]);
                audit($uid, null, 'policy_group_rename', 'group=' . $id);
                $_SESSION['mp_flash'] = ['ok', 'Group renamed.'];
            } else { $_SESSION['mp_flash'] = ['err', 'A group needs a name.']; }
            pol_redirect('groups');
        }

        if ($action === 'group_delete') {
            $id = (int)($_POST['id'] ?? 0);
            // Members are detached by the FK (group_id SET NULL) and any group-scoped assignments
            // cascade away with nothing to match — refresh every member's etag AFTER the delete.
            $tid = tenant_require();
            $members = $policyWrite(static function (PDO $pdo) use ($id, $tid): array {
                $members = policy_agents_for_scope('group', $id);
                tenant_prepare($pdo, 'DELETE FROM policy_assignments WHERE scope_type = \'group\' AND scope_id = ? AND tenant_id = ?')->execute([$id, tenant_require()]);
                tenant_prepare($pdo, 'DELETE g FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?')
                    ->execute([tenant_require(), $id]);
                foreach ($members as $aid) refresh_agent_policy_etag($aid);
                return $members;
            });
            audit($uid, null, 'policy_group_delete', 'group=' . $id . ' members=' . count($members));
            $_SESSION['mp_flash'] = ['ok', 'Group deleted. Its computers are now ungrouped.'];
            pol_redirect('groups');
        }

        if ($action === 'member_set') {
            // Assign one device to a group (or clear with group_id=0). Client must match.
            $agentId = (int)($_POST['agent_id'] ?? 0);
            $groupId = (int)($_POST['group_id'] ?? 0);
            $memberResult = mp_active_tenant_write(
                db(),
                tenant_require(),
                static function (PDO $pdo) use ($agentId, $groupId, $uid): array {
                    // Re-read and lock ownership after the active-tenant proof. A stale page cannot
                    // put hierarchy back onto an endpoint after lifecycle reclaim clears it.
                    $ag = tenant_prepare(
                        $pdo,
                        'SELECT a.id, a.client_id FROM agents a
                          JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
                         WHERE a.id = ? AND a.tenant_id = ? AND a.is_archived = 0 FOR UPDATE',
                        tenant_require()
                    );
                    $ag->execute([tenant_require(), $agentId, tenant_require()]);
                    $agent = $ag->fetch();
                    if (!$agent) return ['ok' => false, 'error' => 'Unknown computer.'];

                    if ($groupId > 0) {
                        $gr = tenant_prepare(
                            $pdo,
                            'SELECT g.id, g.client_id FROM device_groups g
                              JOIN clients c ON c.id = g.client_id AND c.tenant_id = ?
                             WHERE g.id = ? FOR UPDATE',
                            tenant_require()
                        );
                        $gr->execute([tenant_require(), $groupId]);
                        $group = $gr->fetch();
                        if (!$group) return ['ok' => false, 'error' => 'Unknown group.'];
                        if ((int)$group['client_id'] !== (int)$agent['client_id']) {
                            return ['ok' => false, 'error' => 'A computer can only join a group that belongs to its own client.'];
                        }
                    }

                    $set = $pdo->prepare('UPDATE agents SET group_id = ? WHERE id = ? AND tenant_id = ?');
                    $set->execute([$groupId > 0 ? $groupId : null, $agentId, tenant_require()]);
                    refresh_agent_policy_etag($agentId);
                    audit($uid, $agentId, 'policy_member_set', 'group=' . ($groupId > 0 ? $groupId : 'none'));
                    return ['ok' => true, 'error' => null];
                }
            );
            $_SESSION['mp_flash'] = !empty($memberResult['ok'])
                ? ['ok', $groupId > 0 ? 'Computer added to the group.' : 'Computer removed from its group.']
                : ['err', (string)$memberResult['error']];
            pol_redirect('groups');
        }

        if ($action === 'policy_save') {
            $id   = (int)($_POST['id'] ?? 0);
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
            $desc = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255);
            $raw  = (string)($_POST['doc_json'] ?? '');
            $decoded = json_decode($raw, true);
            if ($name === '') { $_SESSION['mp_flash'] = ['err', 'The policy needs a name.']; pol_redirect('policies'); }
            if (!is_array($decoded) || !policy_is_assoc($decoded)) {
                $_SESSION['mp_flash'] = ['err', 'The policy document must be a JSON object, e.g. {"allow_remote": false}.'];
                pol_redirect('policies');
            }
            $v = policy_validate_doc($decoded);
            if (!$v['ok']) { $_SESSION['mp_flash'] = ['err', (string)$v['error']]; pol_redirect('policies'); }
            if ($id > 0) {
                // The `policies` table is SHARED with the Alerts/Updates writers (thresholds /
                // patch_settings live in the same doc_json). Read-modify-write: replace ONLY the
                // authorable dimension and preserve every server-only/unknown key already on the
                // row (mirrors alerts_action.php / patches_action.php). A blind overwrite here
                // would silently erase fleet-wide alert thresholds or patch rings.
                $tid = tenant_require();
                $updated = $policyWrite(static function (PDO $pdo) use ($id, $tid, $name, $desc, $v): bool {
                    $cur = tenant_prepare($pdo, 'SELECT doc_json FROM policies WHERE id = ? AND tenant_id = ? FOR UPDATE');
                    $cur->execute([$id, $tid]);
                    $existing = $cur->fetchColumn();
                    if ($existing === false) return false;
                    $curDoc = json_decode((string)$existing, true);
                    if (!is_array($curDoc)) $curDoc = [];
                    foreach (policy_admin_authorable_keys() as $ak) unset($curDoc[$ak]);
                    $merged = array_merge($curDoc, $v['doc']);
                    tenant_prepare($pdo, 'UPDATE policies SET name = ?, description = ?, doc_json = ? WHERE id = ? AND tenant_id = ?')
                        ->execute([$name, $desc, json_encode($merged, JSON_UNESCAPED_SLASHES), $id, $tid]);
                    $sc = tenant_prepare($pdo, 'SELECT DISTINCT scope_type, scope_id FROM policy_assignments WHERE policy_id = ? AND is_enabled = 1 AND tenant_id = ? FOR UPDATE');
                    $sc->execute([$id, $tid]);
                    policy_refresh_scope_rows($sc->fetchAll());
                    return true;
                });
                if (!$updated) { $_SESSION['mp_flash'] = ['err', 'That policy no longer exists.']; pol_redirect('policies'); }
                audit($uid, null, 'policy_save', 'policy=' . $id);
                $_SESSION['mp_flash'] = ['ok', 'Policy updated.'];
            } else {
                // Shared writer (Phase 6.2b): the same INSERT the Westy apply endpoint uses — one
                // behavior, two front doors. $v['doc'] is already validator-normalized above.
                policy_admin_create($name, $desc, $v['doc'], $uid);
                audit($uid, null, 'policy_save', 'policy=new name=' . $name);
                $_SESSION['mp_flash'] = ['ok', 'Policy created. Assign it to a scope to make it apply.'];
            }
            pol_redirect('policies');
        }

        if ($action === 'policy_delete') {
            $id = (int)($_POST['id'] ?? 0);
            $tid = tenant_require();
            $deleted = $policyWrite(static function (PDO $pdo) use ($id, $tid): ?array {
                $cur = tenant_prepare($pdo, 'SELECT doc_json FROM policies WHERE id = ? AND tenant_id = ? FOR UPDATE');
                $cur->execute([$id, $tid]);
                $existing = $cur->fetchColumn();
                if ($existing === false) return null;
                $sc = tenant_prepare($pdo, 'SELECT DISTINCT scope_type, scope_id FROM policy_assignments WHERE policy_id = ? AND tenant_id = ? FOR UPDATE');
                $sc->execute([$id, $tid]);
                $scopes = $sc->fetchAll();
                $doc = json_decode((string)$existing, true);
                if (!is_array($doc)) $doc = [];
                $remaining = $doc;
                foreach (policy_admin_authorable_keys() as $ak) unset($remaining[$ak]);
                if ($remaining === []) {
                    tenant_prepare($pdo, 'DELETE FROM policies WHERE id = ? AND tenant_id = ?')->execute([$id, $tid]);
                    $msg = 'Policy deleted.';
                } else {
                    tenant_prepare($pdo, 'UPDATE policies SET doc_json = ? WHERE id = ? AND tenant_id = ?')
                        ->execute([json_encode($remaining, JSON_UNESCAPED_SLASHES), $id, $tid]);
                    $msg = 'Removed this policy\'s operational settings; its alert/update settings were kept (manage those on their own pages).';
                }
                policy_refresh_scope_rows($scopes);
                return ['scopes' => $scopes, 'message' => $msg];
            });
            if ($deleted === null) { $_SESSION['mp_flash'] = ['err', 'That policy no longer exists.']; pol_redirect('policies'); }
            $scopes = $deleted['scopes'];
            $msg = $deleted['message'];
            audit($uid, null, 'policy_delete', 'policy=' . $id . ' scopes=' . count($scopes));
            $_SESSION['mp_flash'] = ['ok', $msg];
            pol_redirect('policies');
        }

        if ($action === 'assign_add') {
            $policyId  = (int)($_POST['policy_id'] ?? 0);
            $scopeType = (string)($_POST['scope_type'] ?? '');
            $scopeId   = (int)($_POST['scope_id'] ?? 0);
            $priority  = max(0, min(10000, (int)($_POST['priority'] ?? 100)));
            // Shared writer (Phase 6.2b): the same checks + INSERT + etag refresh the Westy apply
            // endpoint uses — one behavior, two front doors, one set of plain refusals.
            $r = policy_admin_assign($policyId, $scopeType, $scopeType === 'global' ? null : $scopeId, $priority);
            if (empty($r['ok'])) { $_SESSION['mp_flash'] = ['err', (string)$r['error']]; pol_redirect('assignments'); }
            audit($uid, null, 'policy_assign_add', 'policy=' . $policyId . ' scope=' . $scopeType . ':' . ($scopeType === 'global' ? '' : $scopeId));
            $_SESSION['mp_flash'] = ['ok', 'Policy assigned.'];
            pol_redirect('assignments');
        }

        if ($action === 'assign_toggle' || $action === 'assign_delete') {
            $id = (int)($_POST['id'] ?? 0);
            $tid = tenant_require();
            $mutation = $policyWrite(static function (PDO $pdo) use ($id, $tid, $action): ?array {
                $row = tenant_prepare($pdo, 'SELECT id, scope_type, scope_id, is_enabled FROM policy_assignments WHERE id = ? AND tenant_id = ? FOR UPDATE');
                $row->execute([$id, $tid]);
                $a = $row->fetch();
                if (!$a) return null;
                if ($action === 'assign_toggle') {
                    $to = ((int)($_POST['is_enabled'] ?? 0) === 1) ? 1 : 0;
                    tenant_prepare($pdo, 'UPDATE policy_assignments SET is_enabled = ? WHERE id = ? AND tenant_id = ?')->execute([$to, $id, $tid]);
                    $message = $to === 1 ? 'Assignment enabled.' : 'Assignment disabled.';
                } else {
                    tenant_prepare($pdo, 'DELETE FROM policy_assignments WHERE id = ? AND tenant_id = ?')->execute([$id, $tid]);
                    $to = null;
                    $message = 'Assignment removed.';
                }
                policy_refresh_scope_etags((string)$a['scope_type'], $a['scope_id'] === null ? null : (int)$a['scope_id']);
                return ['row' => $a, 'to' => $to, 'message' => $message];
            });
            $a = $mutation['row'] ?? null;
            if (!$a) { $_SESSION['mp_flash'] = ['err', 'Unknown assignment.']; pol_redirect('assignments'); }
            if ($action === 'assign_toggle') {
                $to = (int)$mutation['to'];
                $_SESSION['mp_flash'] = ['ok', $to === 1 ? 'Assignment enabled.' : 'Assignment disabled.'];
                audit($uid, null, 'policy_assign_toggle', 'assignment=' . $id . ' to=' . $to);
            } else {
                $_SESSION['mp_flash'] = ['ok', 'Assignment removed.'];
                audit($uid, null, 'policy_assign_delete', 'assignment=' . $id);
            }
            pol_redirect('assignments');
        }

        $_SESSION['mp_flash'] = ['err', 'Unknown action.'];
    } catch (Throwable $e) {
        $_SESSION['mp_flash'] = ['err', 'That change could not be saved.'];
    }
    pol_redirect($tab);
}

/* ── Read side ──────────────────────────────────────────────────────────────────────────────── */
$tid = tenant_require();
$clients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [$tid])->fetchAll();
$siteSt = tenant_prepare(db(), 'SELECT s.id, s.client_id, s.name FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? ORDER BY s.name');
$siteSt->execute([$tid]);
$sites = $siteSt->fetchAll();
$groups  = tenant_query(db(), 'SELECT g.id, g.client_id, g.site_id, g.name, c.name AS client_name, s.name AS site_name,
            (SELECT COUNT(*) FROM agents a WHERE a.group_id = g.id AND a.is_archived = 0) AS member_count
       FROM device_groups g
       JOIN clients c ON c.id = g.client_id AND c.tenant_id = ?
       LEFT JOIN sites s ON s.id = g.site_id
      ORDER BY c.name, g.name',
    [$tid]
)->fetchAll();
$policies = tenant_query(db(), 'SELECT id, name, description, doc_json, updated_at FROM policies WHERE tenant_id = ? ORDER BY name', [$tid])->fetchAll();
$assigns  = tenant_query(db(), 'SELECT pa.id, pa.scope_type, pa.scope_id, pa.priority, pa.is_enabled, p.name AS policy_name
       FROM policy_assignments pa JOIN policies p ON p.id = pa.policy_id AND p.tenant_id = ?
      WHERE pa.tenant_id = ?
      ORDER BY p.name, pa.scope_type, pa.priority',
    [$tid, $tid]
)->fetchAll();
$agents = tenant_query(db(), 'SELECT a.id, a.display_name, a.hostname, a.client_id, a.group_id, c.name AS client_name
       FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
      WHERE a.is_archived = 0 AND a.tenant_id = ? ORDER BY c.name, a.display_name, a.hostname LIMIT 500',
    [$tid, $tid]
)->fetchAll();

$scopeName = static function (string $type, ?int $id) use ($clients, $sites, $groups, $agents): string {
    if ($type === 'global') return 'All computers';
    $pools = ['client' => [$clients, 'Client'], 'site' => [$sites, 'Site'], 'group' => [$groups, 'Group']];
    if (isset($pools[$type])) {
        [$pool, $label] = $pools[$type];
        foreach ($pool as $row) if ((int)$row['id'] === (int)$id) return $label . ' — ' . $row['name'];
        return $label . " #$id";
    }
    foreach ($agents as $a) if ((int)$a['id'] === (int)$id) return 'Computer — ' . ($a['display_name'] ?: $a['hostname']);
    return "Computer #$id";
};

$csrf = csrf_token();
layout_header('Policies', $user);
?>
<link rel="stylesheet" href="assets/css/fleet-screens.css?v=<?= e(MP_ASSET_VER) ?>-fleet5">
<div class="page-head"><h2>Policies</h2><a class="btn-ghost" href="policy_preview.php">See rules for a computer</a></div>
<p class="page-sub">Set rules once for a client, site or group, and change them only where needed. The rule set closest to the computer applies: its own, then its group's, its site's, its client's, then the one for all computers. Block lists are the exception: they add up, and a closer rule set can never remove a block set above it.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<div class="seg" role="tablist">
  <a class="seg-btn<?= $tab === 'groups' ? ' is-on' : '' ?>" href="policies.php?tab=groups">Groups</a>
  <a class="seg-btn<?= $tab === 'policies' ? ' is-on' : '' ?>" href="policies.php?tab=policies">Rule sets</a>
  <a class="seg-btn<?= $tab === 'assignments' ? ' is-on' : '' ?>" href="policies.php?tab=assignments">Assignments</a>
</div>

<?php if ($tab === 'groups'): ?>
<section class="card">
  <h3>Computer groups</h3>
  <?php if (!$groups): ?>
    <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('policies') ?></span><b>No groups yet</b><span>Create the first one below. A group lets a set of computers inside one client share the same rules.</span></div>
  <?php else: ?>
  <table class="grid mini fleet-stack fs-groups"><thead><tr><th>Group</th><th>Client</th><th>Site</th><th>Computers</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($groups as $g): ?>
    <tr>
      <td><?= e($g['name']) ?></td>
      <td><?= e($g['client_name']) ?></td>
      <td class="muted"><?= e($g['site_name'] ?: '—') ?></td>
      <td><?= (int)$g['member_count'] ?></td>
      <td>
        <div class="row-actions pol-actions">
          <form method="post" class="inline-form">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="group_rename">
            <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
            <label>Rename<input name="name" value="<?= e($g['name']) ?>" required></label>
            <button class="btn-sm btn-ghost">Save</button>
          </form>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="group_delete">
            <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
            <button class="btn-sm btn-danger">Delete</button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Create a group</h3>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="group_add">
    <label>Client
      <select name="client_id" required>
        <?php foreach ($clients as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Site (optional)
      <select name="site_id">
        <option value="0">— none —</option>
        <?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Group name<input name="name" required placeholder="Front-desk PCs"></label>
    <button class="btn-primary">Create group</button>
  </form>
  <p class="muted small">A site is optional and only narrows where the group lives; the group always belongs to one client.</p>
</section>

<section class="card">
  <h3>Group membership</h3>
  <?php if (!$agents): ?>
    <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('computers') ?></span><b>No computers yet</b><span>A computer appears here once it is added to Milepost.</span></div>
  <?php else: ?>
  <table class="grid mini fleet-stack fs-members"><thead><tr><th>Computer</th><th>Client</th><th>Group</th><th>Change</th></tr></thead><tbody>
    <?php foreach ($agents as $a): ?>
    <tr>
      <td><?= e($a['display_name'] ?: $a['hostname'] ?: ('#' . (int)$a['id'])) ?></td>
      <td class="muted"><?= e($a['client_name'] ?: '—') ?></td>
      <td><?php
        $gname = '—';
        foreach ($groups as $g) if ((int)$g['id'] === (int)($a['group_id'] ?? 0)) { $gname = $g['name']; break; }
        echo e($gname);
      ?></td>
      <td>
        <form method="post" class="inline-form">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="member_set">
          <input type="hidden" name="agent_id" value="<?= (int)$a['id'] ?>">
          <label>Move to group
            <select name="group_id">
              <option value="0">— no group —</option>
              <?php foreach ($groups as $g): if ((int)$g['client_id'] !== (int)($a['client_id'] ?? -1)) continue; ?>
                <option value="<?= (int)$g['id'] ?>"<?= (int)$g['id'] === (int)($a['group_id'] ?? 0) ? ' selected' : '' ?>><?= e($g['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="btn-sm btn-ghost">Save</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table>
  <p class="muted small">Only groups belonging to the computer's own client are offered — a computer can never join another client's group.</p>
  <?php endif; ?>
</section>

<?php elseif ($tab === 'policies'): ?>
<section class="card">
  <h3>Rule sets</h3>
  <?php if (!$policies): ?>
    <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('policies') ?></span><b>No rule sets yet</b><span>Create one below, then assign it on the Assignments tab.</span></div>
  <?php else: ?>
  <table class="grid mini fleet-stack fs-rulesets"><thead><tr><th>Name</th><th>Description</th><th>Settings</th><th>Updated</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($policies as $p): ?>
    <tr>
      <td><?= e($p['name']) ?></td>
      <td class="muted"><?= e($p['description'] ?: '—') ?></td>
      <td><code class="small"><?= e((string)$p['doc_json']) ?></code></td>
      <td class="muted"><span data-utc="<?= e(substr((string)$p['updated_at'], 0, 16)) ?>"><?= e(time_ago($p['updated_at'])) ?></span></td>
      <td>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="policy_delete">
          <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <button class="btn-sm btn-danger">Delete</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Create or update a rule set</h3>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="policy_save">
    <div class="cols">
      <label>Rule set to update (optional)
        <select name="id">
          <option value="0">— create new —</option>
          <?php foreach ($policies as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Name<input name="name" required placeholder="Locked-down kiosks"></label>
    </div>
    <label>Description (optional)<input name="description" placeholder="What this policy is for"></label>
    <label>Rules (JSON)
      <textarea name="doc_json" rows="5" required placeholder='{"allow_remote": false, "deny": ["cmd"]}'></textarea>
    </label>
    <!-- Sticky submit (UX sweep #7): stays visible while editing the JSON on a small viewport. -->
    <div class="mp-sticky-actions"><button class="btn-primary">Save policy</button></div>
  </form>
  <p class="muted small">Authorable settings: <code>metrics_interval_s</code> (15–3600), <code>allow_remote</code> (true/false), <code>allowed_tools</code>, <code>deny</code> (lists of tool names — in resolution, deny only ever grows down the chain), <code>auto_approve_tiers</code> (<code>read</code>/<code>mutate</code>), <code>max_blast_radius</code> (1–100), <code>monitor_services</code> (up to 32 Windows service names — watched devices report each as running/stopped, and a stopped watched service raises a critical alert after 3 minutes by default), <code>alert_dependency</code> (<code>{"gateway_device": &lt;device id&gt;}</code> — while that gateway is offline, alert notifications for devices in this scope are recorded as skipped instead of sent; the alerts themselves still open, the gateway's own alert always pages, and a cross-client gateway is structurally ignored). <code>sensor_av_posture</code> (<code>{"enabled": true, "interval_minutes": 15}</code> — Phase 6.1a AV/EDR posture sensing on Windows agents 1.10.0+: real-time protection, tamper protection, and signature age sampled every 5–1440 minutes and alerted through the standard engine; sensing only, never remediation). <code>sensor_rw_canary</code> (<code>{"enabled": true, "interval_minutes": 5}</code> — Phase 6.1b ransomware canary + write-velocity sensing on Windows agents: the agent plants a few decoy documents per volume and reports a critical alert the moment one is touched, plus a critical-only file-write-velocity gauge at ≥200 writes/min sustained 2 minutes; checked every 1–60 minutes; sensing only, never any response action). Alert thresholds and update rings are managed on their own pages, not here. Unknown settings are refused.</p>
  <p class="mp-panel is-info" style="margin-top:12px"><span class="mp-panel-title">These operational settings are resolved, not yet enforced.</span><span class="mp-panel-sub">Today they are computed per device and shown under "See rules for a computer"; agents and job queues begin honoring them in a later phase — they do not block or change any action yet. <strong>Alert thresholds and update rings</strong> (on their own pages) are the settings that change device behavior right now.</span></p>
</section>

<?php else: ?>
<section class="card">
  <h3>Assignments</h3>
  <?php if (!$assigns): ?>
    <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('policies') ?></span><b>Nothing assigned yet</b><span>A rule set only applies once it is assigned below.</span></div>
  <?php else: ?>
  <table class="grid mini fleet-stack fs-assign"><thead><tr><th>Rule set</th><th>Applies to</th><th>Priority</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($assigns as $a): ?>
    <tr>
      <td><?= e($a['policy_name']) ?></td>
      <td><?= e($scopeName((string)$a['scope_type'], $a['scope_id'] === null ? null : (int)$a['scope_id'])) ?></td>
      <td><?= (int)$a['priority'] ?></td>
      <td><?= $a['is_enabled'] ? '<span class="tag tag-done">Active</span>' : '<span class="tag">Off</span>' ?></td>
      <td>
        <div class="row-actions">
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="assign_toggle">
            <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <input type="hidden" name="is_enabled" value="<?= $a['is_enabled'] ? 0 : 1 ?>">
            <button class="btn-sm btn-ghost"><?= $a['is_enabled'] ? 'Disable' : 'Enable' ?></button>
          </form>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="assign_delete">
            <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <button class="btn-sm btn-danger">Remove</button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Assign a rule set</h3>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="assign_add">
    <label>Rule set
      <select name="policy_id" required>
        <?php foreach ($policies as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Applies to
      <select name="scope_type" id="pol-scope-type" required>
        <option value="global">All computers</option>
        <option value="client">Client</option>
        <option value="site">Site</option>
        <option value="group">Group</option>
        <option value="device">Computer</option>
      </select>
    </label>
    <label>Client<select name="scope_id_client"><?php foreach ($clients as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
    <label>Site<select name="scope_id_site"><?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></label>
    <label>Group<select name="scope_id_group"><?php foreach ($groups as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['client_name'] . ' — ' . $g['name']) ?></option><?php endforeach; ?></select></label>
    <label>Computer<select name="scope_id_device"><?php foreach ($agents as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['display_name'] ?: $a['hostname'] ?: ('#' . (int)$a['id'])) ?></option><?php endforeach; ?></select></label>
    <input type="hidden" name="scope_id" id="pol-scope-id" value="0">
    <label>Priority<input type="number" name="priority" value="100" min="0" max="10000"></label>
    <button class="btn-primary">Assign</button>
  </form>
  <p class="muted small">Priority matters only when two assignments are at the same level: the higher number wins there. Between levels the closer one always wins: the computer, then its group, then its site, then its client, then all computers. Check the result under <a href="policy_preview.php">See rules for a computer</a>.</p>
</section>
<script>
(function () {
  'use strict';
  // Pick the scope id from whichever selector matches the chosen scope type (display-only glue;
  // the server re-validates existence and type).
  var typeSel = document.getElementById('pol-scope-type');
  var hidden = document.getElementById('pol-scope-id');
  if (!typeSel || !hidden) return;
  var map = { client: 'scope_id_client', site: 'scope_id_site', group: 'scope_id_group', device: 'scope_id_device' };
  var form = typeSel.closest('form');
  function sync() {
    var t = typeSel.value;
    Object.keys(map).forEach(function (k) {
      var sel = form.querySelector('[name="' + map[k] + '"]');
      if (sel) sel.closest('label').style.display = (k === t) ? '' : 'none';
    });
    var active = map[t] ? form.querySelector('[name="' + map[t] + '"]') : null;
    hidden.value = active ? active.value : '0';
  }
  typeSel.addEventListener('change', sync);
  form.addEventListener('change', function (ev) {
    if (ev.target && ev.target.name && ev.target.name.indexOf('scope_id_') === 0) sync();
  });
  sync();
})();
</script>
<?php endif; ?>
<?php layout_footer(); ?>
