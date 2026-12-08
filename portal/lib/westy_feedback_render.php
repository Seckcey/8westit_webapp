<?php
/** Existing Westy hub section; no transcript, mutation, or new dashboard. */
declare(strict_types=1);

function mp_feedback_render(array $query, ?array $data, ?string $error = null): void
{
    $value = static fn(string $key): string => e($query['filters'][$key]);
    ?>
<section class="card" id="westy-feedback" aria-labelledby="westy-feedback-title">
  <h3 id="westy-feedback-title">Reply feedback</h3>
  <p class="muted small">Review the latest reaction to each saved response. Changed and cleared reactions keep their original history in Safeharbor.</p>
  <nav class="filters" aria-label="Filter reply feedback by reaction">
    <?php foreach ([''=>'All reactions','down'=>'Not helpful','up'=>'Helpful'] as $reaction=>$label):
        $current = $query['filters']['reaction'] === $reaction; ?>
      <a class="btn-sm <?= $current ? 'btn-primary' : 'btn-ghost' ?>" href="<?= e(mp_feedback_quick_link($query,$reaction)) ?>"<?= $current ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <form method="get" action="westy.php#westy-feedback" class="inline-form">
    <label>Model <input name="fb_model" value="<?= $value('model') ?>" maxlength="64" placeholder="Any model"></label>
    <label>Model version <select name="fb_model_version">
      <?php foreach ([''=>'Any','unknown'=>'Unknown (not recorded)'] as $key=>$label): ?>
      <option value="<?= e($key) ?>"<?= $query['filters']['model_version']===$key?' selected':'' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select></label>
    <label>Task <select name="fb_task">
      <?php foreach ([''=>'Any','saved_portal_turn'=>'Saved chat reply'] as $key=>$label): ?>
      <option value="<?= e($key) ?>"<?= $query['filters']['task']===$key?' selected':'' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select></label>
    <label>Outcome <select name="fb_outcome">
      <?php foreach ([''=>'Any','complete'=>'Reply completed','unavailable'=>'Reply interrupted'] as $key=>$label): ?>
      <option value="<?= e($key) ?>"<?= $query['filters']['outcome']===$key?' selected':'' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select></label>
    <label>Reaction <select name="fb_reaction">
      <?php foreach ([''=>'Any','up'=>'Helpful','down'=>'Not helpful','none'=>'Cleared'] as $key=>$label): ?>
      <option value="<?= e($key) ?>"<?= $query['filters']['reaction']===$key?' selected':'' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select></label>
    <label>From (UTC) <input type="date" name="fb_from" value="<?= $value('from') ?>"></label>
    <label>Through (UTC) <input type="date" name="fb_to" value="<?= $value('to') ?>"></label>
    <label>Order <select name="fb_sort">
      <?php foreach (MP_FEEDBACK_SORTS as $key=>$label): ?>
      <option value="<?= e($key) ?>"<?= $query['sort']===$key?' selected':'' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select></label>
    <button class="btn-ghost" type="submit">Apply filters</button>
    <a href="westy.php#westy-feedback">Clear filters</a>
  </form>
  <?php if ($error!==null): ?><p role="status"><?= e($error) ?></p>
  <?php elseif ($data===null): ?><p class="muted">Apply filters to load current feedback.</p>
  <?php elseif ($data!==null): ?>
  <p class="muted small">Page <?= (int)$query['page'] ?> · up to 50 replies per page · reaction dates in UTC.
    <?php if ($data['items']): ?>
      <a class="btn-sm" href="<?= e(mp_feedback_link($query,1,true)) ?>"><?= e($query['filters']['reaction'] === 'down'
          ? 'Export up to 1,000 not-helpful matches' : 'Export up to 1,000 matches') ?></a>
    <?php endif; ?>
  </p>
  <p class="muted small">The CSV starts at the first match with these filters, uses one source read, and is limited to 1,000 rows or 4 MiB. It includes the actual exported count and whether more results were omitted. Narrow the filters when an export is truncated.</p>
  <?php if (!$data['items']): ?><p class="muted">No retained feedback matches these filters.</p>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="table"><thead><tr><th scope="col">Reaction</th><th scope="col">Date (UTC)</th><th scope="col">Model</th><th scope="col">Task &amp; outcome</th><th scope="col">Details</th></tr></thead><tbody>
  <?php foreach ($data['items'] as $item): ?>
  <tr>
    <td><?= e(['up'=>'Helpful','down'=>'Not helpful','none'=>'Cleared'][$item['reaction']]) ?><br><span class="muted small">Revision <?= (int)$item['revision'] ?></span></td>
    <td><?= e($item['reacted_at']) ?></td>
    <td><?= e($item['model'] ?? 'Unknown') ?><br><span class="muted small">Build: <?= e($item['model_version'] ?? 'Unknown') ?></span></td>
    <td><?= e($item['task_kind']==='saved_portal_turn'?'Saved chat reply':$item['task_kind']) ?><br><?= e(['complete'=>'Reply completed','unavailable'=>'Reply interrupted'][$item['outcome']] ?? $item['outcome']) ?></td>
    <td><details><summary>Recorded context</summary>
      <p><?= e($item['context_summary']) ?></p>
      <p class="muted small"><?= $item['context_unavailable_reason']==='no_existing_conversation_access'
        ? 'Private prompt and reply text are unavailable: no existing conversation access was established for this review.'
        : 'Private prompt and reply text are unavailable because no existing safe text projection is available.' ?></p>
      <dl class="kv">
      <?php foreach (['context_kind'=>'Context','provider'=>'Provider','catalog_version'=>'Catalog','ai_revision'=>'AI settings revision','reason_code'=>'Recorded reason','created_at'=>'First reaction (UTC)','expires_at'=>'Expires (UTC)','conversation'=>'Conversation','operation'=>'Operation','response_id'=>'Response'] as $key=>$label): ?>
        <dt><?= e($label) ?></dt><dd><?= e($item[$key]===null?'Unknown':(string)$item[$key]) ?></dd>
      <?php endforeach; ?>
      </dl>
    </details></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  <nav class="filters" aria-label="Feedback pages">
    <?php if ($query['page']>1): ?><a href="<?= e(mp_feedback_link($query,$query['page']-1)) ?>">Previous page</a><?php endif; ?>
    <?php if ($data['has_more'] && $query['page']<1000): ?><a href="<?= e(mp_feedback_link($query,$query['page']+1)) ?>">Next page</a><?php endif; ?>
    <?php if ($data['has_more'] && $query['page']===1000): ?><span>Narrow the filters to review more matches.</span><?php endif; ?>
  </nav>
  <?php endif; ?>
  <p class="muted small">Feedback expires with its saved conversation and follows Safeharbor’s existing exact-scope erasure. Expired or erased records are excluded. An export is a separate downloaded copy; keep it only as long as needed. Exports contain the same permitted summary and provenance shown here. They do not start training.</p>
</section>
    <?php
}
