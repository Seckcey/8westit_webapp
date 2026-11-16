<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/script_run_web.php';
$user=script_run_web_user(); $rows=[]; $error='';
try {
    $pdo=db(); if(!script_runs_storage_available($pdo)) throw new ScriptRunUnavailable();
    $before=isset($_GET['before'])?script_run_id($_GET['before']):4294967295;
    $rows=tenant_query($pdo,'SELECT r.id,r.script_name,r.script_version,r.created_at,r.target_count,r.paused_at,r.closed_at,
        SUM(CASE WHEN st.state=\'failed\' THEN 1 ELSE 0 END) AS failed,
        SUM(CASE WHEN st.state=\'unknown\' OR (st.state=\'unavailable\' AND st.sent_at IS NOT NULL) THEN 1 ELSE 0 END) AS unknown_count,
        SUM(CASE WHEN st.state IN (\'pending\',\'sent\') THEN 1 ELSE 0 END) AS waiting,
        SUM(CASE WHEN st.state=\'succeeded\' THEN 1 ELSE 0 END) AS succeeded
        FROM script_runs r LEFT JOIN script_run_targets st ON st.run_id=r.id AND st.tenant_id=r.tenant_id AND st.tenant_id=?
        WHERE r.tenant_id=? AND r.id<? GROUP BY r.id,r.script_name,r.script_version,r.created_at,r.target_count,r.paused_at,r.closed_at
        ORDER BY r.id DESC LIMIT 50',[tenant_require(),tenant_require(),$before])->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) { http_response_code(503); $error='Could not load script runs. Refresh this page to try again.'; }
script_run_web_head('Script runs',$user,'Results and history for scripts sent to several computers.');
?>
<div class="sr-page">
<p><a class="btn btn-primary" href="script_run_new.php">Run a script</a> <a class="btn btn-ghost" href="automation.php?tab=library">Fix library</a></p>
<?php if($error): ?><p role="alert"><?= e($error) ?></p>
<?php elseif(!$rows): ?><div class="sr-empty"><h2>No script runs yet</h2><p>Choose an approved saved script and computers belonging to one client to start a run.</p></div>
<?php else: ?><table class="grid sr-table"><thead><tr><th>Script</th><th>Created</th><th>Computers</th><th>Results</th></tr></thead><tbody>
<?php foreach($rows as $row): ?><tr><td data-label="Script"><a href="script_run.php?id=<?= (int)$row['id'] ?>"><?= e($row['script_name']) ?></a><span class="sr-reason">Version <?= (int)$row['script_version'] ?></span></td><td data-label="Created"><time data-sr-time datetime="<?= e(str_replace(' ','T',$row['created_at']).'Z') ?>"><?= e($row['created_at']) ?> UTC</time></td><td data-label="Computers"><?= (int)$row['target_count'] ?></td><td data-label="Results"><?= (int)$row['succeeded'] ?> succeeded · <?= (int)$row['failed'] ?> failed · <?= (int)$row['unknown_count'] ?> unknown · <?= (int)$row['waiting'] ?> waiting<span class="sr-reason"><?= (int)$row['waiting']===0?'Finished':($row['paused_at']!==null?'Paused':'Sending and waiting for results') ?></span></td></tr><?php endforeach; ?>
</tbody></table><p>Showing up to 50 runs, newest first.</p><?php if(count($rows)===50): ?><a class="btn btn-ghost" href="script_runs.php?before=<?= (int)end($rows)['id'] ?>">Older runs</a><?php endif; ?>
<?php endif; ?></div><script src="assets/script-runs.js?v=<?= e(MP_ASSET_VER) ?>-sr1" defer></script>
<?php layout_footer(true); ?>
