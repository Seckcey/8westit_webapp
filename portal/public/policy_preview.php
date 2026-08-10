<?php
/**
 * Milepost — Phase 1F.1: Effective-policy preview (ADMIN-ONLY, READ-ONLY).
 *
 * Shows, for one device, the final effective policy and — per value — which scope supplied it
 * (platform default / client / site / group / device) and whether it overrode an inherited
 * value. Server-only keys (`thresholds`, `patch_settings`) are shown to the admin but clearly
 * labeled: they are stripped from every agent payload and excluded from the policy etag.
 *
 * HARD BOUNDARIES (guard-pinned): GET only; no form element, no POST handling, no fetch/XHR, no
 * mutation of any row — this page cannot edit, activate, execute, enqueue, or deploy anything.
 * It renders no secrets or credentials (policy docs carry operational settings only; the same
 * material is already visible to staff via the Alerts/Updates pages).
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/policy.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam

enforce_https();
$user = require_admin();

$agentId = (int)($_GET['agent_id'] ?? 0);

/** Friendly label for a provenance scope row. */
function pv_scope_label(string $scope, ?int $sid, array $names): string
{
    switch ($scope) {
        case 'default': return 'Platform default';
        case 'global':  return 'Global policy';
        case 'client':  return 'Client' . (isset($names['client'][$sid]) ? ' — ' . $names['client'][$sid] : ($sid !== null ? " #$sid" : ''));
        case 'site':    return 'Site' . (isset($names['site'][$sid]) ? ' — ' . $names['site'][$sid] : ($sid !== null ? " #$sid" : ''));
        case 'group':   return 'Group' . (isset($names['group'][$sid]) ? ' — ' . $names['group'][$sid] : ($sid !== null ? " #$sid" : ''));
        case 'device':  return 'This device';
    }
    return $scope;
}


// Resolve the target BEFORE any output so a missing/archived id can answer a real 404
// (the convention: 404, not 403, for missing/archived ids).
$agent = null;
if ($agentId > 0) {
    // Ownership, not existence — through the seam via `clients`, so T-2 scopes it unedited.
    $chk = tenant_prepare(db(), 'SELECT a.id, a.display_name, a.hostname FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id = ? AND a.is_archived = 0');
    $chk->execute([tenant_require(), $agentId]);
    $agent = $chk->fetch() ?: null;
    if (!$agent) http_response_code(404);
}

layout_header('Effective policy', $user, false);

if ($agentId <= 0) {
    // Picker: read-only list of devices to inspect.
    $rows = [];
    try {
        $rows = tenant_query(db(), 'SELECT a.id, a.display_name, a.hostname, c.name AS client_name
               FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
              WHERE a.is_archived = 0 AND a.tenant_id = ? ORDER BY c.name, a.display_name, a.hostname LIMIT 500',
            [tenant_require(), tenant_require()]
        )->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no devices"
    catch (Throwable $e) { $rows = []; }
    ?>
    <div class="page-head"><h2>Effective policy</h2></div>
    <p class="page-sub">Read-only: what policy each computer actually gets, and which level of your Client &rsaquo; Site &rsaquo; Group &rsaquo; Device hierarchy decided each value.</p>
    <section class="card">
      <h3>Pick a computer</h3>
      <?php if (!$rows): ?>
        <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true">&#9776;</span>No computers found.</div>
      <?php else: ?>
        <table class="grid mini"><thead><tr><th>Computer</th><th>Client</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= e($r['display_name'] ?: $r['hostname'] ?: ('#' . (int)$r['id'])) ?></td>
            <td class="muted"><?= e($r['client_name'] ?: '—') ?></td>
            <td><a class="btn-sm btn-ghost" href="policy_preview.php?agent_id=<?= (int)$r['id'] ?>">View effective policy</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table>
      <?php endif; ?>
    </section>
    <?php
    layout_footer();
    exit;
}

// ── Single-device view ────────────────────────────────────────────────────────────────────────
if (!$agent) { echo '<div class="alert">Not found.</div>'; layout_footer(); exit; }

$chain  = policy_agent_chain($agentId) ?? ['id' => $agentId, 'client_id' => null, 'site_id' => null, 'group_id' => null];
$scopes = policy_scope_chain($chain);
$byScope = policy_load_assignments();
$migrated = $byScope !== null;
$res = policy_resolve_with_provenance($scopes, $byScope ?? []);
$effective = $res['effective'];
$sources   = $res['sources'];
$etag      = policy_agent_etag($effective);   // the one seam for the server-only exclusion

// Names for friendly scope labels (best effort; tolerant of missing rows).
$names = ['client' => [], 'site' => [], 'group' => []];
try {
    if (!empty($chain['client_id'])) {
        $q = tenant_prepare(db(), 'SELECT name FROM clients WHERE id = ? AND tenant_id = ?'); $q->execute([(int)$chain['client_id'], tenant_require()]);
        if ($n = $q->fetchColumn()) $names['client'][(int)$chain['client_id']] = (string)$n;
    }
    // T-SR remediation (2026-08-10, §10.4 lead — defense in depth): the chain ids are the OWN
    // device's, so these raw name reads were not reachable with a foreign id today; scoping them
    // through clients makes that a property of the statement instead of the caller.
    if (!empty($chain['site_id'])) {
        $q = tenant_prepare(db(), 'SELECT s.name FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? WHERE s.id = ?');
        $q->execute([tenant_require(), (int)$chain['site_id']]);
        if ($n = $q->fetchColumn()) $names['site'][(int)$chain['site_id']] = (string)$n;
    }
    if (!empty($chain['group_id'])) {
        $q = tenant_prepare(db(), 'SELECT g.name FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?');
        $q->execute([tenant_require(), (int)$chain['group_id']]);
        if ($n = $q->fetchColumn()) $names['group'][(int)$chain['group_id']] = (string)$n;
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a seam refusal is a caller bug, never "ids only"
catch (Throwable $e) { /* pre-migration DB — ids only */ }

$SERVER_ONLY = ['thresholds', 'patch_settings'];
$leaves = policy_flatten_leaves($effective);
$deviceLabel = $agent['display_name'] ?: $agent['hostname'] ?: ('#' . (int)$agent['id']);
?>
<a class="back-link" href="agent.php?id=<?= (int)$agentId ?>">&larr; <?= e($deviceLabel) ?></a>
<div class="page-head"><h2>Effective policy</h2></div>
<p class="page-sub">What <?= e($deviceLabel) ?> actually gets after inheritance — strongest wins: Device &rsaquo; Group &rsaquo; Site &rsaquo; Client &rsaquo; Platform default. Read-only.</p>

<?php if (!$migrated): ?>
  <div class="mp-panel is-info"><span class="mp-panel-title">Defaults only</span>
  <div class="mp-panel-sub">The policy tables are not present in this database yet, so every value below is the platform default.</div></div>
<?php endif; ?>

<section class="card">
  <div class="card-head"><h3>Inheritance chain</h3><span class="tag"><?= e($etag) ?></span></div>
  <table class="grid mini"><thead><tr><th>Level</th><th>Value</th></tr></thead><tbody>
    <tr><td>Client</td><td><?= !empty($chain['client_id']) ? e(pv_scope_label('client', (int)$chain['client_id'], $names)) : '<span class="muted">none</span>' ?></td></tr>
    <tr><td>Site</td><td><?= !empty($chain['site_id']) ? e(pv_scope_label('site', (int)$chain['site_id'], $names)) : '<span class="muted">none — inheritance skips to client</span>' ?></td></tr>
    <tr><td>Group</td><td><?= !empty($chain['group_id']) ? e(pv_scope_label('group', (int)$chain['group_id'], $names)) : '<span class="muted">none — inheritance skips to site/client</span>' ?></td></tr>
    <tr><td>Device</td><td><?= e($deviceLabel) ?></td></tr>
  </tbody></table>
</section>

<section class="card">
  <h3>Effective values</h3>
  <table class="grid mini">
    <thead><tr><th>Setting</th><th>Value</th><th>Decided by</th><th>State</th></tr></thead>
    <tbody>
    <?php foreach ($leaves as $path => $val): ?>
      <?php
        $top = explode('.', $path)[0];
        $src = $sources[$path] ?? ['scope' => 'default', 'scope_id' => null, 'overridden' => false];
        $isServerOnly = in_array($top, $SERVER_ONLY, true);
      ?>
      <tr>
        <td><code><?= e($path) ?></code><?php if ($isServerOnly): ?> <span class="tag" title="Server-side setting: stripped from every agent payload and excluded from the policy etag.">server-only</span><?php endif; ?></td>
        <td><?= e(policy_leaf_display($val)) ?></td>
        <td><?= e(pv_scope_label((string)$src['scope'], $src['scope_id'] ?? null, $names)) ?><?php
          if ($path === 'deny' && !empty($src['contributors']) && count($src['contributors']) > 1): ?>
          <div class="small muted">union of: <?= e(implode(', ', $src['contributors'])) ?></div>
        <?php endif; ?></td>
        <td><?= !empty($src['overridden'])
            ? '<span class="tag tag-sev-info">overridden</span>'
            : '<span class="tag">inherited</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small">"Inherited" = the value flowed down unchanged from the level shown. "Overridden" = that level replaced a value set higher up. Attribution follows <em>values</em>: a level that sets a value identical to what it already inherits is not credited — the earlier source keeps the attribution. The <code>deny</code> list only ever grows down the chain — a device can never remove a restriction set above it. Server-only settings never reach the computer itself.</p>
</section>
<?php layout_footer(); ?>
