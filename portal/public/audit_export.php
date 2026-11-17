<?php
/**
 * Milepost — Phase 6.3 slice: audit-trail CSV export (READ-ONLY, ADMIN).
 *
 * Same filters as audit_trail.php (folded through the same pure, hermetically proven
 * mp_audit_filters()), fputcsv-only output, capped at MP_AUDIT_EXPORT_LIMIT rows with the cap
 * stated in the file itself. Honest-empty: a no-match export still carries the header plus an
 * explicit comment row, so an empty file can never be mistaken for a successful "no events" proof.
 * No-store: an audit export must never come from a shared cache.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/csv_export.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/audit_trail.php';

enforce_https();
$user = require_admin();

$f = mp_audit_filters($_GET);
$actorFilters=mp_audit_actor_filters($_GET);$actorColumns=mp_audit_actor_columns(db());$staffById=[];
if($actorColumns){
    try{foreach(tenant_query(db(),'SELECT id,display_name FROM ai_staff_members WHERE tenant_id=?',[tenant_require()])->fetchAll(PDO::FETCH_ASSOC) as $member)$staffById[(int)$member['id']]=$member['display_name'];}
    catch(Throwable $e){$staffById=[];}   // a name map failing soft never hides the entries themselves
}
$fromUtc = gmdate('Y-m-d H:i:s', time() - $f['days'] * 86400);

$usersById = [];
try {
    foreach (tenant_query(db(), 'SELECT id, username FROM users WHERE tenant_id = ?', [tenant_require()])->fetchAll() as $r) {
        $usersById[(int)$r['id']] = (string)$r['username'];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no labels"
catch (Throwable $e) { $usersById = []; }
$agentsById = [];
try {
    // this workspace's computers only: another workspace's computer is never named here
    $agentsById = mp_audit_agent_labels(db(), tenant_require());
} catch (Throwable $e) { $agentsById = []; }

// T-SR: audit_log carries tenant_id (R3/R6) and must be scoped like every other tenant-owned read.
$where = 'created_at >= ? AND tenant_id = ?';
$bind  = [$fromUtc, tenant_require()];
if ($f['action'] !== null)   { $where .= ' AND action = ?';   $bind[] = $f['action']; }
if ($f['user_id'] !== null)  { $where .= ' AND user_id = ?';  $bind[] = $f['user_id']; }
if ($f['agent_id'] !== null) { $where .= ' AND agent_id = ?'; $bind[] = $f['agent_id']; }
[$actorWhere,$actorBind]=mp_audit_actor_where($actorFilters,$actorColumns);
$where = $where . $actorWhere;$bind=array_merge($bind,$actorBind);

$rows = [];
try {
    $st = db()->prepare(
        "SELECT id, user_id, agent_id, action, detail, ip, created_at" . ($actorColumns ? ', actor_type, ai_staff_id, on_behalf_of_user_id' : '') . "
           FROM audit_log WHERE $where
       ORDER BY created_at DESC, id DESC
          LIMIT " . MP_AUDIT_EXPORT_LIMIT
    );
    $st->execute($bind);
    $rows = $st->fetchAll();
} catch (Throwable $e) { $rows = []; }

$events = mp_audit_normalize($rows, $usersById, $agentsById,$staffById);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="milepost-audit-trail-' . gmdate('Ymd-His') . '.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
mp_csv_export_row($out, ['generated_utc', gmdate('Y-m-d H:i:s'), 'window_days', (string)$f['days'],
               'row_cap', (string)MP_AUDIT_EXPORT_LIMIT]);
mp_csv_export_row($out, ['when_utc', 'user', 'computer', 'action', 'detail', 'ip']);
if ($events === []) {
    mp_csv_export_row($out, ['# no audit events matched this window/filter — OR the reader was unavailable; an empty export proves nothing']);
} else {
    foreach ($events as $ev) {
        mp_csv_export_row($out, [$ev['ts'], $ev['user'], $ev['agent'], $ev['action'], $ev['detail'], $ev['ip']]);
    }
    if (count($events) === MP_AUDIT_EXPORT_LIMIT) {
        mp_csv_export_row($out, ['# row cap reached (' . MP_AUDIT_EXPORT_LIMIT . ') — narrow the window or filters for the remainder']);
    }
}
fclose($out);
