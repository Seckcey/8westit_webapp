<?php
declare(strict_types=1);
require_once __DIR__ . '/update_policy.php';

function agent_update_policy_render(array $agent, bool $isAdmin, string $csrf): void
{
    $state = agent_update_policy_state($agent);
    $au = cfg('agent_update', []);
    $automatic = ($au['fleet_wide'] ?? true) === true;
    $platform = mp_agent_platform($agent);
    $native = in_array($platform, ['linux', 'macos'], true);
    $nativeStatus = null;
    if ($native) {
        try {
            $q = tenant_prepare(db(), 'SELECT r.target_version,j.status,j.id AS job_id FROM agent_auto_updates r LEFT JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.client_id=? AND r.agent_id=? AND r.superseded_by IS NULL ORDER BY r.id DESC LIMIT 1');
            $q->execute([(int)$agent['tenant_id'], (int)$agent['client_id'], (int)$agent['id']]);
            $nativeStatus = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { $nativeStatus = ['status' => 'unavailable']; }
    }
    ?>
    <div class="agent-update-policy">
      <?php if (!$state['available']): ?>
        <p class="tag tag-error">Update policy unavailable — updates paused. Ask an administrator to verify the update-policy migration.</p>
      <?php else: ?>
        <p><strong><?= $state['held'] ? 'Updates held' : 'Updates allowed' ?></strong>
          <?php if ($state['held']): ?> — until an administrator resumes them.<?php endif; ?>
        </p>
        <?php if (empty($au['enabled'])): ?>
          <p>Agent updates are paused globally.</p>
        <?php elseif (!$automatic): ?>
          <p>Automatic rollout is paused globally. Administrators can select individual updates; device holds still apply.</p>
        <?php else: ?>
          <p>Eligible devices follow the current published release when they check in. Busy devices wait.</p>
        <?php endif; ?>
        <?php if ($native && !mp_agent_supports_capability($agent, 'native_update_' . $platform)): ?>
          <p>This installed agent cannot upgrade itself. A local administrator must first install a supported native agent and its update component.</p>
        <?php elseif ($native): ?>
          <p>Native updates also require an approved client scope and a published, signed package for this platform.</p>
        <?php endif; ?>
        <?php if (is_array($nativeStatus)): ?>
          <?php if ($nativeStatus['status'] === 'unavailable'): ?>
            <p>Automatic update tracking is unavailable. Ask an administrator to verify the update-policy migration.</p>
          <?php else: ?>
            <p>Automatic request <?= (int)$nativeStatus['job_id'] ?> for <?= e($nativeStatus['target_version']) ?>:
              <?= e((string)($nativeStatus['status'] ?? 'unavailable')) ?>.
              <?php if (in_array($nativeStatus['status'], ['error','expired'], true)): ?>
                Administrator review required. This request will not retry automatically; check Activity before requesting a new manual upgrade.
              <?php endif; ?>
            </p>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($state['reason'] !== ''): ?><p><?= e($state['reason']) ?></p><?php endif; ?>
        <?php if ($isAdmin): ?>
          <form method="post" action="agent_update_policy.php">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="agent_id" value="<?= (int)$agent['id'] ?>">
            <input type="hidden" name="revision" value="<?= e($state['revision']) ?>">
            <input type="hidden" name="action" value="<?= $state['held'] ? 'resume' : 'hold' ?>">
            <?php if (!$state['held']): ?>
              <label>Reason (optional) <input name="reason" maxlength="255" placeholder="Why this computer needs to wait"></label>
            <?php endif; ?>
            <button class="btn-sm"><?= $state['held'] ? 'Resume updates' : 'Hold updates' ?></button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php
}
