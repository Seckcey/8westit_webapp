<?php
declare(strict_types=1);

function mp_help_health_render(?array $view, int $days, int $page, ?string $error): void
{ ?>
<section class="card" id="westy-help-health" aria-labelledby="westy-help-health-title">
  <h3 id="westy-help-health-title">Help health</h3>
  <form method="get" action="westy.php#westy-help-health">
    <label>Show activity from <select name="hh_days">
      <?php foreach ([7,30,90] as $period): ?><option value="<?= $period ?>" <?= $period===$days ? 'selected' : '' ?>>Last <?= $period ?> days</option><?php endforeach; ?>
    </select></label> <button class="btn-sm" type="submit">Show</button>
    <a class="btn-sm btn-ghost" href="westy_help_health_export.php">Download marked rows (CSV)</a>
  </form>
  <?php if ($error !== null): ?><p role="status"><?= e($error) ?></p>
  <?php elseif ($view !== null): ?>
    <?php if ($view['remote_available'] === null): ?><p><a href="<?= e(mp_help_health_link($days,$page)) ?>">Load customer portal data</a></p>
    <?php elseif (!$view['remote_available']): ?><p role="status">Customer portal data is unavailable right now</p><?php endif; ?>
    <?php if (!$view['catalog_available']): ?><p role="status">Guide titles and check dates are unavailable right now.</p><?php endif; ?>
    <?php if (!$view['rows']): ?><p>No help issues to show for this period.</p><?php endif; ?>
    <?php $units = ['disliked_answer'=>'Dislikes','gap'=>'Times asked','unhelpful_guide'=>'Unhelpful votes',
        'runbook_failed'=>'Failed cases','stale_guide'=>'Days since last check']; ?>
    <?php foreach (MP_HELP_HEALTH_KINDS as $kind=>$heading):
        $group = array_filter($view['rows'], static fn(array $row): bool => $row['kind']===$kind);
        if (!$group) continue; ?>
      <h4><?= e($heading) ?></h4>
      <table class="grid mini westy-list" data-phone="stack">
        <thead><tr><th>Item</th><th><?= e($units[$kind]) ?></th><th>Action</th></tr></thead><tbody>
        <?php foreach ($group as $row): ?><tr>
          <td data-label="Item"><?= e($row['title']) ?><div class="muted small"><?= e($row['detail']) ?></div></td>
          <td data-label="<?= e($units[$kind]) ?>"><?= (int)$row['metric'] ?></td>
          <td data-label="Action"><form method="post" action="westy_help_health_action.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="kind" value="<?= e($kind) ?>"><input type="hidden" name="key" value="<?= e($row['key']) ?>">
            <input type="hidden" name="hh_days" value="<?= $days ?>"><input type="hidden" name="hh_page" value="<?= $page ?>">
            <?php if ($row['marked']): ?><span>Marked for fixing</span>
            <?php else: ?><button class="btn-sm" name="state" value="marked">Mark for fixing</button><?php endif; ?>
            <button class="btn-sm btn-ghost" name="state" value="dismissed">Dismiss</button>
          </form></td>
        </tr><?php endforeach; ?>
        </tbody></table>
    <?php endforeach; ?>
    <?php if ($view['remote_available'] !== null && $page>1): ?><a href="<?= e(mp_help_health_link($days,$page-1)) ?>">Previous disliked answers</a><?php endif; ?>
    <?php if ($view['more']): ?><a href="<?= e(mp_help_health_link($days,$page+1)) ?>">More disliked answers</a><?php endif; ?>
  <?php endif; ?>
</section>
<?php }
