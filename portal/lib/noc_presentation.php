<?php
/** Number tiles for the existing, read-only NOC snapshot. */
declare(strict_types=1);

function render_noc_number_tiles(array $k): void
{
    ?>
    <div class="noc-number-tiles" aria-label="Computer health summary">
      <div class="noc-number-tile"><span>Online</span><strong><?= (int)$k['online'] ?> <small>of <?= (int)$k['devices'] ?></small></strong>
        <?php if ((int)$k['devices'] > 0): ?><meter min="0" max="<?= (int)$k['devices'] ?>" value="<?= (int)$k['online'] ?>" aria-label="Computers online"><?= (int)$k['online'] ?> of <?= (int)$k['devices'] ?></meter><?php else: ?><small>No computers reported</small><?php endif; ?>
      </div>
      <div class="noc-number-tile"><span>Offline</span><strong><?= (int)$k['offline'] ?></strong><small>Computers not checked in</small></div>
      <div class="noc-number-tile"><span>Urgent alerts</span><strong><?= (int)$k['alerts_critical'] ?></strong><small>Critical conditions to review</small></div>
      <div class="noc-number-tile"><span>Alerts that can wait</span><strong><?= (int)$k['alerts_warning'] ?></strong><small>Warnings to review next</small></div>
      <div class="noc-number-tile"><span>Computers needing updates</span><strong><?= $k['patch_enabled'] ? (int)$k['patch_devices_pending'] : '—' ?></strong><small><?= $k['patch_enabled'] ? 'Reported updates waiting' : 'Update checks are off' ?></small></div>
    </div>
    <?php
}
