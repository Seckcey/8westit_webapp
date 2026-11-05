<?php
declare(strict_types=1);

/** Caller has already checked staff authorization and current tenant/client visibility. */
function mp_westy_opportunities_render(array $items,bool $unavailable=false):void
{
    ?>
    <section class="card" id="westy-recommendations" aria-labelledby="westy-recommendations-title" style="overflow-wrap:anywhere">
      <h3 id="westy-recommendations-title">Recommended next steps</h3>
      <p class="muted small">Prioritized findings from the latest 50 permitted cases. Observation dates show when facts were measured; this view does not run new checks or send messages to clients.</p>
      <?php if($unavailable): ?><p role="status">Saved recommendations are unavailable right now.</p>
      <?php elseif(!$items): ?><p class="muted">No measured upgrade or hardware recommendations were found in these cases. Unassessed computers may still need attention.</p><?php endif; ?>
      <?php foreach($items as $item): ?>
      <article style="margin:1rem 0;padding:1rem;border:1px solid var(--border,#d1d5db);border-radius:.5rem">
        <h4><?= e($item['device_name']) ?> · <?= e($item['client_name']) ?></h4>
        <p><strong><?= $item['priority']===1?'Urgent hardware review':'Plan support and upgrades' ?></strong> · <?= e(ucfirst($item['status'])) ?></p>
        <p><?= e($item['recommendation']) ?></p>
        <p><strong>Impact:</strong> <?= e($item['impact']) ?></p>
        <ul><?php foreach($item['facts'] as $fact): ?><li><?= e($fact) ?></li><?php endforeach; ?></ul>
        <p class="small"><strong>Measured:</strong> <?= e($item['evidence_at']) ?> · <strong>Confidence:</strong> <?= e($item['confidence']) ?></p>
        <p><strong>Still needed:</strong> <?= e(implode('; ',$item['missing_facts'])) ?>.</p>
        <p><strong>Options:</strong> <?= e(implode('; ',$item['options'])) ?>.</p>
        <p><strong>Service coverage:</strong> <?= e($item['coverage']) ?> <strong>Quote:</strong> <?= e($item['quote_need']) ?></p>
        <p><strong>Next step:</strong> <?= e($item['next_step']) ?></p>
        <p><a class="btn-sm" href="agent.php?id=<?= (int)$item['agent_id'] ?>">Open computer</a>
        <a class="btn-sm" href="westy_diag.php?session=<?= (int)$item['session_id'] ?>">Saved case <?= (int)$item['session_id'] ?></a>
        <?php if($item['ticket_id']&&preg_match('~^https://~i',(string)$item['ticket_url'])): ?>
          <a class="btn-sm" href="<?= e($item['ticket_url']) ?>" rel="noopener noreferrer">Ticket <?= (int)$item['ticket_id'] ?></a>
        <?php else: ?><span class="small">No linked ticket in this case.</span><?php endif; ?></p>
      </article>
      <?php endforeach; ?>
    </section>
    <?php
}
