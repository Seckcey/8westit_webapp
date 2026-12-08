<?php
declare(strict_types=1);

/** The three lists are one screen. A partial migration must not look like an empty queue. */
function mp_westy_runbook_queue(PDO $pdo, int $tenantId): array
{
    $lessons = tenant_query($pdo, 'SELECT cause_code, COUNT(*) AS lessons, SUM(successes) AS successes,
            COUNT(DISTINCT client_id) AS clients, MAX(last_success_at) AS newest
        FROM westy_lessons WHERE tenant_id=? GROUP BY cause_code ORDER BY newest DESC,cause_code',
        [$tenantId], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    $runbooks = tenant_query($pdo, 'SELECT id,title,body,status,successes,client_count,approved_by,approved_at,allow_again
        FROM westy_runbooks WHERE tenant_id=? ORDER BY updated_at DESC,id DESC',
        [$tenantId], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    $requests = tenant_query($pdo, 'SELECT cause_code,cases,clients FROM westy_recipe_requests
        WHERE tenant_id=? ORDER BY cases DESC,clients DESC,last_seen_at DESC,cause_code', [$tenantId], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    return compact('lessons', 'runbooks', 'requests');
}

/** The caller owns the transaction and audit. A stale form and a missing row get distinct responses. */
function mp_westy_runbook_change(PDO $pdo, int $tenantId, int $userId, int $id, string $action): int
{
    if ($action === 'withdraw') {
        $update = tenant_query($pdo, "UPDATE westy_runbooks SET status='withdrawn',withdrawn_by=?,
            withdrawn_at=CURRENT_TIMESTAMP,allow_again=0 WHERE tenant_id=? AND id=?
            AND status IN ('approved','draft','needs_reviewer','reviewing')", [$userId,$tenantId,$id], $tenantId);
    } elseif ($action === 'allow_again') {
        $update = tenant_query($pdo, "UPDATE westy_runbooks SET allow_again=1,review_attempts=0 WHERE tenant_id=? AND id=?
            AND status='withdrawn' AND allow_again<>1", [$tenantId,$id], $tenantId);
    } else {
        throw new InvalidArgumentException('Unknown runbook action.');
    }
    if ($update->rowCount() === 1) return 303;
    $exists = tenant_query($pdo, 'SELECT id FROM westy_runbooks WHERE tenant_id=? AND id=?', [$tenantId,$id], $tenantId);
    return $exists->fetchColumn() === false ? 404 : 409;
}

function mp_westy_runbook_queue_render(PDO $pdo, int $tenantId, bool $admin): void
{
    $labels = ['draft'=>'Draft', 'needs_reviewer'=>'Waiting for a reviewer', 'reviewing'=>'Being reviewed',
        'approved'=>'Approved', 'refused'=>'Refused', 'refused_scrub'=>'Refused: names found',
        'withdrawn'=>'Withdrawn', 'stale'=>'Out of date'];
    try {
        $queue = mp_westy_runbook_queue($pdo, $tenantId);
    } catch (PDOException $error) {
        $missing = $error->getCode() === '42S02' || str_contains($error->getMessage(), 'no such table');
        ?><p role="status"><?= $missing ? 'Lessons and runbooks are not set up yet.' : 'Lessons and runbooks are unavailable.' ?></p>
        <?php return;
    } ?>
  <h4>Lessons by cause</h4>
  <?php if (!$queue['lessons']): ?><p class="muted">No lessons have been recorded yet.</p>
  <?php else: ?><table class="grid mini westy-list" data-phone="stack">
    <thead><tr><th>Cause code</th><th>Lessons</th><th>Total successes</th><th>Clients</th><th>Newest success (UTC)</th></tr></thead>
    <tbody><?php foreach ($queue['lessons'] as $row): ?><tr>
      <td data-label="Cause code"><?= e($row['cause_code']) ?></td>
      <td data-label="Lessons"><?= (int)$row['lessons'] ?></td>
      <td data-label="Total successes"><?= (int)$row['successes'] ?></td>
      <td data-label="Clients"><?= (int)$row['clients'] ?></td>
      <td data-label="Newest success (UTC)"><?= e($row['newest']) ?></td>
    </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
  <h4>Runbooks</h4>
  <?php if (!$queue['runbooks']): ?><p class="muted">No runbooks have been drafted yet.</p>
  <?php else: ?><table class="grid mini westy-list" data-phone="stack">
    <thead><tr><th>Runbook</th><th>Status</th><th>Results</th><th>Approved by</th><th>Approved (UTC)</th><?php if ($admin): ?><th>Action</th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($queue['runbooks'] as $row): ?><tr>
      <td data-label="Runbook"><details><summary><?= e($row['title']) ?></summary><p><?= nl2br(e($row['body'])) ?></p></details></td>
      <td data-label="Status"><?= e($labels[$row['status']] ?? 'Unknown') ?></td>
      <td data-label="Results">Worked <?= (int)$row['successes'] ?> times at <?= (int)$row['client_count'] ?> clients.</td>
      <td data-label="Approved by"><?= e($row['approved_by'] ?? '—') ?></td>
      <td data-label="Approved (UTC)"><?= e($row['approved_at'] ?? '—') ?></td>
      <?php if ($admin): ?><td data-label="Action">
        <?php $withdraw = in_array($row['status'], ['approved','draft','needs_reviewer','reviewing'], true);
        if ($withdraw || ($row['status'] === 'withdrawn' && (int)$row['allow_again'] !== 1)): ?>
        <form method="post" action="api/westy_runbook_action.php">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
          <button class="btn-sm" type="submit" name="action" value="<?= $withdraw ? 'withdraw' : 'allow_again' ?>"><?= $withdraw ? 'Withdraw' : 'Allow again' ?></button>
        </form>
        <?php elseif ($row['status'] === 'withdrawn'): ?>Waiting to be drafted again.<?php endif; ?>
      </td><?php endif; ?>
    </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
  <h4>Recipe requests</h4>
  <?php if (!$queue['requests']): ?><p class="muted">No recipe requests are waiting.</p>
  <?php else: ?><p>A reviewed fix doesn't exist for this yet. Ask 8 West IT to review one.</p>
  <table class="grid mini westy-list" data-phone="stack">
    <thead><tr><th>Cause code</th><th>Cases</th><th>Clients</th></tr></thead>
    <tbody><?php foreach ($queue['requests'] as $row): ?><tr>
      <td data-label="Cause code"><?= e($row['cause_code']) ?></td>
      <td data-label="Cases"><?= (int)$row['cases'] ?></td><td data-label="Clients"><?= (int)$row['clients'] ?></td>
    </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
<?php }
