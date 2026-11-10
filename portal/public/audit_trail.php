<?php
/**
 * Milepost — Phase 6.3 slice: audit-trail review (READ-ONLY, ADMIN).
 *
 * Fleet-wide view of the existing audit_log: who did what, to which device, from where, when —
 * filterable by window/action/user/device, newest first, capped at 500 rows with an honest
 * "showing X of N" count and a CSV export carrying the same filters. Reads existing tables only;
 * writes nothing, triggers nothing, redacts nothing, deletes nothing — retention remains whatever
 * the existing crons enforce, and any redaction/retention control would be its own reviewed slice.
 *
 * Admin-only on purpose: rows expose operator usernames and source IPs. Filters fold through the
 * PURE mp_audit_filters() (lib/audit_trail.php), which the hermetic suite proves fail-closed.
 * Agent labels deliberately include ARCHIVED agents — audit history references devices that no
 * longer exist, and an honest trail must still name them.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/audit_trail.php';

enforce_https();
$user = require_admin();

$f = mp_audit_filters($_GET);
$fromUtc = gmdate('Y-m-d H:i:s', time() - $f['days'] * 86400);

// --- Label maps (every query fails soft to [] — the page states ambiguity, never fake health). ---
$usersById = [];
try {
    foreach (tenant_query(db(), 'SELECT id, username FROM users WHERE tenant_id = ?', [tenant_require()])->fetchAll() as $r) {
        $usersById[(int)$r['id']] = (string)$r['username'];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no labels"
catch (Throwable $e) { $usersById = []; }

$agentsById = [];
try {
    foreach (db()->query('SELECT id, hostname, display_name FROM agents')->fetchAll() as $r) {
        $agentsById[(int)$r['id']] = (string)($r['display_name'] ?: $r['hostname']);
    }
} catch (Throwable $e) { $agentsById = []; }

// --- The trail (bound filters only; shapes already sanitized by the pure lib). ---
// T-SR: audit_log carries tenant_id (R3/R6) and must be scoped like every other tenant-owned read.
$where = 'created_at >= ? AND tenant_id = ?';
$bind  = [$fromUtc, tenant_require()];
if ($f['action'] !== null)   { $where .= ' AND action = ?';   $bind[] = $f['action']; }
if ($f['user_id'] !== null)  { $where .= ' AND user_id = ?';  $bind[] = $f['user_id']; }
if ($f['agent_id'] !== null) { $where .= ' AND agent_id = ?'; $bind[] = $f['agent_id']; }

$total = 0;
$rows  = [];
try {
    $st = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE $where");
    $st->execute($bind);
    $total = (int)$st->fetchColumn();
    $st = db()->prepare(
        "SELECT id, user_id, agent_id, action, detail, ip, created_at
           FROM audit_log WHERE $where
       ORDER BY created_at DESC, id DESC
          LIMIT " . MP_AUDIT_PAGE_LIMIT
    );
    $st->execute($bind);
    $rows = $st->fetchAll();
} catch (Throwable $e) { $total = 0; $rows = []; }

$events = mp_audit_normalize($rows, $usersById, $agentsById);

$qs = 'days=' . (int)$f['days']
    . ($f['action'] !== null ? '&action=' . rawurlencode($f['action']) : '')
    . ($f['user_id'] !== null ? '&user_id=' . (int)$f['user_id'] : '')
    . ($f['agent_id'] !== null ? '&agent_id=' . (int)$f['agent_id'] : '');

layout_header('Audit trail', $user);
?>
<div class="page-head">
  <h2>Audit trail</h2>
  <div class="row-actions">
    <div class="seg" role="group" aria-label="Time range">
    <?php foreach ([1 => '24 hours', 7 => '7 days', 30 => '30 days', 90 => '90 days'] as $d => $label): ?>
      <?php $dqs = preg_replace('/^days=\d+/', 'days=' . $d, $qs); ?>
      <a class="seg-btn<?= $d === $f['days'] ? ' is-on' : '' ?>" href="audit_trail.php?<?= e($dqs) ?>"<?= $d === $f['days'] ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
    </div>
    <a class="btn-ghost" href="audit_export.php?<?= e($qs) ?>">Export CSV</a>
  </div>
</div>
<p class="page-sub">Who did what, on which computer, from where — newest first.</p>
<p class="muted small">This page reviews the existing audit log and changes nothing — no delete, no
redaction, no retention control. Retention stays as configured; a retention/redaction surface would
be its own reviewed change.</p>

<form method="get" action="audit_trail.php" class="card inline-form">
  <input type="hidden" name="days" value="<?= (int)$f['days'] ?>">
  <label>Action <input type="text" name="action" value="<?= e((string)($f['action'] ?? '')) ?>"
    placeholder="e.g. login" maxlength="64" pattern="[A-Za-z0-9_.\-]{1,64}"></label>
  <label>Person number <input type="number" name="user_id" min="1"
    value="<?= $f['user_id'] !== null ? (int)$f['user_id'] : '' ?>"></label>
  <label>Computer number <input type="number" name="agent_id" min="1"
    value="<?= $f['agent_id'] !== null ? (int)$f['agent_id'] : '' ?>"></label>
  <button type="submit" class="btn-primary">Filter</button>
  <a class="btn-ghost" href="audit_trail.php?days=<?= (int)$f['days'] ?>">Clear</a>
</form>

<?php if ($events === []): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No audit events match.</div>
    <div class="mp-panel-sub muted">Either nothing matching happened in this window, or the audit
      reader was temporarily unavailable — an empty list cannot tell those apart, and is never proof
      that nothing occurred.</div>
  </div>
<?php else: ?>
  <p class="muted small">Showing <?= count($events) ?> of <?= (int)$total ?> matching event<?= $total === 1 ? '' : 's' ?><?= $total > count($events) ? ' (newest ' . MP_AUDIT_PAGE_LIMIT . ' shown — narrow the filters or export the CSV for the rest)' : '' ?>.</p>
  <section class="card">
    <table class="grid mini" data-phone="stack">
      <thead><tr><th>When (UTC)</th><th>User</th><th>Computer</th><th>Action</th><th>Detail</th><th>IP</th></tr></thead>
      <tbody>
      <?php foreach ($events as $ev): ?>
        <tr>
          <td class="muted small" data-label="When (UTC)"><?= e($ev['ts']) ?></td>
          <td><?= e($ev['user']) ?></td>
          <td class="muted small"><?= e($ev['agent'] !== '' ? $ev['agent'] : '—') ?></td>
          <td><span class="tag"><?= e($ev['action']) ?></span></td>
          <td class="muted small"><?= e($ev['detail']) ?></td>
          <td class="muted small"><?= e($ev['ip'] !== '' ? $ev['ip'] : '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
<?php endif; ?>
<?php layout_footer();
