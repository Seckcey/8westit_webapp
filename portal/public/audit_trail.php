<?php
/**
 * Milepost — Phase 6.3 slice: audit-trail review (READ-ONLY, ADMIN).
 *
 * Fleet-wide view of the existing audit_log: who did what, to which device, from where, when —
 * filterable by window/action/user/device, newest first, 500 rows to a page with an honest
 * "showing X of N" count and a CSV export carrying the same filters. Reads existing tables only;
 * writes nothing, triggers nothing, redacts nothing, deletes nothing — retention remains whatever
 * the existing crons enforce, and any redaction/retention control would be its own reviewed slice.
 *
 * Admin-only on purpose: rows expose operator usernames and source IPs. Filters fold through the
 * PURE mp_audit_filters() (lib/audit_trail.php), which the hermetic suite proves fail-closed.
 * Agent labels deliberately include ARCHIVED agents — audit history references devices that no
 * longer exist, and an honest trail must still name them.
 *
 * What is shown is worded for people: each entry's action is put in plain words, its time is in the
 * reader's own time zone, and the filters are lists of this workspace's people, computers and
 * actions. Nothing is hidden by that: every row keeps the stored action code, the stored detail, the
 * UTC time and the IP address under "Details", and the CSV is unchanged.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/audit_trail.php';
require_once __DIR__ . '/../lib/suite_preferences.php';

enforce_https();
$user = require_admin();

$f = mp_audit_filters($_GET);
$actorFilters=mp_audit_actor_filters($_GET);
$actorColumns=mp_audit_actor_columns(db());$staffById=[];
if($actorColumns){
    try{foreach(tenant_query(db(),'SELECT id,display_name FROM ai_staff_members WHERE tenant_id=?',[tenant_require()])->fetchAll(PDO::FETCH_ASSOC) as $member)$staffById[(int)$member['id']]=$member['display_name'];}
    catch(Throwable $e){$staffById=[];}   // a name map failing soft never hides the entries themselves
}
$fromUtc = gmdate('Y-m-d H:i:s', time() - $f['days'] * 86400);

// --- Label maps (every query fails soft to [] — the page states ambiguity, never fake health). ---
$usersById = [];
try {
    foreach (tenant_query(db(), 'SELECT id, username, full_name FROM users WHERE tenant_id = ?', [tenant_require()])->fetchAll() as $r) {
        // the name people know each other by; the sign-in name when no name was ever given
        $usersById[(int)$r['id']] = trim((string)($r['full_name'] ?? '')) !== '' ? trim((string)$r['full_name']) : (string)$r['username'];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no labels"
catch (Throwable $e) { $usersById = []; }

$clientsById = [];
try {
    // this MSP's clients only, to name the client an entry was about (mp_audit_subject)
    foreach (tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ?', [tenant_require()])->fetchAll() as $r) {
        $clientsById[(int)$r['id']] = (string)$r['name'];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no labels"
catch (Throwable $e) { $clientsById = []; }

$agentsById = [];
try {
    // this workspace's computers only: another workspace's computer is never named here
    $agentsById = mp_audit_agent_labels(db(), tenant_require());
} catch (Throwable $e) { $agentsById = []; }
$agentPages = [];
try {
    // which of those names can be a link: this workspace's computers that are not archived
    $agentPages = mp_audit_agent_pages(db(), tenant_require());
} catch (Throwable $e) { $agentPages = []; }

// --- The trail (bound filters only; shapes already sanitized by the pure lib). ---
// T-SR: audit_log carries tenant_id (R3/R6) and must be scoped like every other tenant-owned read.
$where = 'created_at >= ? AND tenant_id = ?';
$bind  = [$fromUtc, tenant_require()];
if ($f['action'] !== null)   { $where .= ' AND action = ?';   $bind[] = $f['action']; }
if ($f['user_id'] !== null)  { $where .= ' AND user_id = ?';  $bind[] = $f['user_id']; }
if ($f['agent_id'] !== null) { $where .= ' AND agent_id = ?'; $bind[] = $f['agent_id']; }
[$actorWhere,$actorBind]=mp_audit_actor_where($actorFilters,$actorColumns);
$where = $where . $actorWhere;$bind=array_merge($bind,$actorBind);

$total  = 0;
$rows   = [];
$window = mp_audit_page_window(1, 0);
try {
    $st = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE $where");
    $st->execute($bind);
    $total = (int)$st->fetchColumn();
    // The page asked for, held inside what exists. The offset is worked out here from a whole
    // number and the page limit; it is never read from the address.
    $window = mp_audit_page_window(mp_audit_page($_GET), $total);
    $st = db()->prepare(
        "SELECT id, user_id, agent_id, action, detail, ip, created_at" . ($actorColumns ? ', actor_type, ai_staff_id, on_behalf_of_user_id' : '') . "
           FROM audit_log WHERE $where
       ORDER BY created_at DESC, id DESC
          LIMIT " . MP_AUDIT_PAGE_LIMIT . " OFFSET " . (int)$window['offset']
    );
    $st->execute($bind);
    $rows = $st->fetchAll();
} catch (Throwable $e) { $total = 0; $rows = []; $window = mp_audit_page_window(1, 0); }

$events = mp_audit_normalize($rows, $usersById, $agentsById,$staffById);

// What was recorded in this window, for the "What" list: this workspace's entries only.
$actionsSeen = [];
try {
    $st = db()->prepare('SELECT DISTINCT action FROM audit_log WHERE created_at >= ? AND tenant_id = ? ORDER BY action LIMIT 500');
    $st->execute([$fromUtc, tenant_require()]);
    $actionsSeen = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
} catch (Throwable $e) { $actionsSeen = []; }
$actionOptions = mp_audit_action_options($actionsSeen, $f['action']);

// The lists name only this workspace's people and computers. A filter set to a number that is not
// among them stays visible as that number, the same way the rows show it.
$personOptions = $usersById;
if ($f['user_id'] !== null && !isset($personOptions[$f['user_id']])) $personOptions[$f['user_id']] = 'user #' . $f['user_id'];
$computerOptions = array_filter($agentsById, static fn($name): bool => trim((string)$name) !== '');
if ($f['agent_id'] !== null && !isset($computerOptions[$f['agent_id']])) $computerOptions[$f['agent_id']] = 'agent #' . $f['agent_id'];
natcasesort($personOptions);
natcasesort($computerOptions);

// Times are shown in the reader's own time zone (their 8 West ID preference, as Home uses); the
// stored UTC value stays in each row's details and in the CSV.
$preferences = is_array($_SESSION['suite_preferences'] ?? null) ? $_SESSION['suite_preferences'] : [];
$zone = mp_display_time_zone($preferences);
$clock24 = ($preferences['time_format'] ?? 'locale') === '24h'
    || (($preferences['time_format'] ?? 'locale') === 'locale' && ($preferences['locale'] ?? '') === 'en-GB');
$now = time();

$qs = 'days=' . (int)$f['days']
    . ($f['action'] !== null ? '&action=' . rawurlencode($f['action']) : '')
    . ($f['user_id'] !== null ? '&user_id=' . (int)$f['user_id'] : '')
    . ($f['agent_id'] !== null ? '&agent_id=' . (int)$f['agent_id'] : '');
$qs.=($actorFilters['actor_type']!==null?'&actor_type='.rawurlencode($actorFilters['actor_type']):'')
    .($actorFilters['on_behalf_of_user_id']!==null?'&on_behalf_of_user_id='.$actorFilters['on_behalf_of_user_id']:'');
$shown = count($events);
$first = $shown > 0 ? $window['offset'] + 1 : 0;
$last  = $window['offset'] + $shown;

layout_header('Audit trail', $user);
?>
<?php mp_page_head('Audit trail', [
    'summary' => 'Who did what, on which computer, newest first.',
    'actions' => function () use ($qs): void { ?>
    <a class="btn-ghost" href="audit_export.php?<?= e($qs) ?>">Export CSV</a>
<?php }]); ?>

<form method="get" action="audit_trail.php" class="card inline-form audit-filter">
  <input type="hidden" name="days" value="<?= (int)$f['days'] ?>">
  <div class="seg" role="group" aria-label="Time range">
  <?php foreach ([1 => '24 hours', 7 => '7 days', 30 => '30 days', 90 => '90 days'] as $d => $label): ?>
    <?php $dqs = preg_replace('/^days=\d+/', 'days=' . $d, $qs); ?>
    <a class="seg-btn<?= $d === $f['days'] ? ' is-on' : '' ?>" href="audit_trail.php?<?= e($dqs) ?>"<?= $d === $f['days'] ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
  </div>
  <label>Actor kind <select name="actor_type"><option value="">All actors</option><?php foreach(['user'=>'People','ai_staff'=>'AI staff','system'=>'System'] as $kind=>$label):?><option value="<?= e($kind) ?>"<?= e($actorFilters['actor_type']===$kind?' selected':'') ?>><?= e($label) ?></option><?php endforeach;?></select></label>
  <label>On behalf of <select name="on_behalf_of_user_id"><option value="">Any sponsor or case owner</option><?php foreach($usersById as $id=>$name):?><option value="<?= (int)$id ?>"<?= e($actorFilters['on_behalf_of_user_id']===(int)$id?' selected':'') ?>><?= e($name) ?></option><?php endforeach;?></select></label>
  <label>Person <select name="user_id">
    <option value="">Anyone</option>
    <?php foreach ($personOptions as $id => $name): ?>
    <option value="<?= (int)$id ?>"<?= $f['user_id'] === (int)$id ? ' selected' : '' ?>><?= e((string)$name) ?></option>
    <?php endforeach; ?>
  </select></label>
  <label>Computer <select name="agent_id">
    <option value="">Any computer</option>
    <?php foreach ($computerOptions as $id => $name): ?>
    <option value="<?= (int)$id ?>"<?= $f['agent_id'] === (int)$id ? ' selected' : '' ?>><?= e((string)$name) ?></option>
    <?php endforeach; ?>
  </select></label>
  <label>What <select name="action">
    <option value="">Anything</option>
    <?php foreach ($actionOptions as $code => $words): ?>
    <option value="<?= e((string)$code) ?>"<?= $f['action'] === (string)$code ? ' selected' : '' ?>><?= e($words) ?></option>
    <?php endforeach; ?>
  </select></label>
  <button type="submit" class="btn-primary">Filter</button>
  <a class="btn-ghost" href="audit_trail.php?days=<?= (int)$f['days'] ?>">Clear</a>
</form>

<?php if ($events === []): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No events match.</div>
    <div class="mp-panel-sub muted">Either nothing matching happened in this window, or the log could
      not be read; an empty list cannot tell those apart and is never proof
      that nothing occurred.</div>
  </div>
<?php else: ?>
  <section class="card">
    <table class="grid mini audit-table" data-phone="stack">
      <thead><tr><th>When</th><th>Who</th><th>What</th><th>Computer</th></tr></thead>
      <tbody>
      <?php foreach ($events as $ev): ?>
        <?php $when = mp_audit_when($ev['ts'], $zone, $now, $clock24); ?>
        <tr>
          <td class="muted small" data-label="When"><?php if ($when['iso'] !== ''): ?><time datetime="<?= e($when['iso']) ?>" title="<?= e($when['utc']) ?> UTC"><?= e($when['label']) ?></time><?php else: ?><?= e($when['label']) ?><?php endif; ?></td>
          <td><?php if(isset($ev['ai_staff_name'])):?><strong><?= e($ev['ai_staff_name']) ?></strong><div>On behalf of <?= e($ev['on_behalf_name']) ?></div><?php else:?><?= e(mp_audit_actor_label($ev['user_id'], $ev['user'], $ev['action'])) ?><?php endif;?></td>
          <td>
            <div><?= e(mp_audit_action_label($ev['action'], $ev['detail'])) ?></div>
            <?php $about = mp_audit_subject($ev['action'], $ev['detail'], $clientsById, $usersById); if ($about !== ''): ?><div class="audit-about muted small"><?= e($about) ?></div><?php endif; ?>
            <details class="audit-more">
              <summary>Details</summary>
              <dl class="kv">
                <dt>Time (UTC)</dt><dd><?= e($ev['ts'] !== '' ? $ev['ts'] : 'Not recorded') ?></dd>
                <dt>Recorded as</dt><dd><code><?= e($ev['action']) ?></code></dd>
                <dt>Recorded detail</dt><dd><?= e($ev['detail'] !== '' ? $ev['detail'] : 'None') ?></dd>
                <dt>IP address</dt><dd><?= e($ev['ip'] !== '' ? $ev['ip'] : 'None') ?></dd>
              </dl>
            </details>
          </td>
          <td><?php if ($ev['agent'] === ''): ?><span class="muted">—</span><?php elseif ($ev['agent_id'] !== null && isset($agentPages[$ev['agent_id']], $agentsById[$ev['agent_id']])): ?><a href="agent.php?id=<?= (int)$ev['agent_id'] ?>"><?= e($ev['agent']) ?></a><?php else: ?><?= e($ev['agent']) ?><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <div class="audit-foot">
    <p class="muted small">Showing <?= $first === 1 && $last === $total ? number_format($shown) : number_format($first) . ' to ' . number_format($last) ?> of <?= number_format($total) ?> matching event<?= $total === 1 ? '' : 's' ?>.</p>
    <?php if ($window['newer'] !== null || $window['older'] !== null): ?>
    <nav class="row-actions" aria-label="More events">
      <?php if ($window['newer'] !== null): ?><a class="btn-ghost" href="audit_trail.php?<?= e($qs) ?><?= $window['newer'] > 1 ? '&amp;page=' . (int)$window['newer'] : '' ?>">Newer</a><?php endif; ?>
      <?php if ($window['older'] !== null): ?><a class="btn-ghost" href="audit_trail.php?<?= e($qs) ?>&amp;page=<?= (int)$window['older'] ?>">Older</a><?php endif; ?>
    </nav>
    <?php endif; ?>
  </div>
<?php endif; ?>
<p class="muted small">This page only reads the log. It changes nothing and cannot delete or hide an event.
  <?php if ($zone === 'UTC'): ?>Times are in UTC.<?php else: ?>Times are in <?= e(str_replace('_', ' ', $zone)) ?> time; each entry's details give the UTC time.<?php endif; ?></p>
<?php layout_footer();
