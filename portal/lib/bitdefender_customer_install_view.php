<?php
declare(strict_types=1);

function bd_customer_install_render(array $m): void
{
    $agent = $m['installationAgent'] ?? null; $context = $m['installationContext'] ?? null;
    if ($agent === null) return;
    ?>
    <section id="client-installation" class="bd-package">
      <h2>Install on <?= e((string)($agent['display_name'] ?: $agent['hostname'])) ?></h2>
      <p><?= e($m['client']['name']) ?> · One computer · <?= e($agent['os_name']) ?></p>
      <?php if (isset($m['installationFlash'])): ?><p role="status" class="bd-notice"><?= e($m['installationFlash'][1]) ?></p><?php endif; ?>
      <?php if ($context === null): ?><p>Client installation is unavailable. Check the verified client connection and deployment setup.</p>
      <?php else: ?>
        <?php $receipt = $context['deployment']; $detail = $context['provider_endpoint']; ?>
        <dl class="bd-facts">
          <div><dt>Selected</dt><dd><?= $receipt === null ? 'Choose a package below' : e($receipt['package_name']) ?></dd></div>
          <div><dt>Licensed</dt><dd><?= e(mp_bd_workspace_license($detail)) ?></dd></div>
          <div><dt>Installed</dt><dd><?= $receipt === null ? 'No installation receipt' : e(bd_deploy_state_text($receipt['state'])) ?></dd></div>
          <div><dt>Active protection</dt><dd><?= $detail === null ? 'Provider verification required' : e(mp_security_gateway_protection_label($detail['protection_state'])) ?></dd></div>
        </dl>
        <p class="bd-help">Package selection does not purchase a license. An installation receipt does not prove current protection or MDR monitoring.</p>
        <?php if (!$context['may_request']): ?>
          <p><?= $context['eligibility']['ok'] ? 'An admin or technician must review an available package and confirm installation.' : e(bd_deploy_reason_text($context['eligibility']['reason'])) ?></p>
        <?php elseif (!empty($m['installationReview'])): ?>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="install_computer">
            <input type="hidden" name="review_token" value="<?= e($m['installationReview']) ?>">
            <fieldset><legend>Choose the exact installation package</legend>
            <?php foreach ($context['packages'] as $package): ?>
              <div class="bd-package">
                <label><input type="radio" name="package_ref" value="<?= e($package['package_ref']) ?>" required> <strong><?= e($package['name']) ?></strong></label>
                <dl class="bd-facts"><?php foreach (mp_bd_workspace_module_labels() as $key => $label): ?>
                  <div><dt><?= e($label) ?></dt><dd><?= e(ucfirst($package['modules'][$key])) ?></dd></div>
                <?php endforeach; ?></dl>
                <p><strong>Competing antivirus:</strong> <?= match ($package['removes_competitors']) {
                    'yes' => 'This package removes other security software from this computer.',
                    'no' => 'This package reports that it will not remove other security software; existing software may prevent installation.',
                    default => 'Bitdefender has not confirmed removal behavior. This package may remove existing security software.',
                } ?></p>
                <?php foreach ($package['warnings'] as $warning): ?><p class="bd-help"><?= e(bd_deploy_warning_text($warning)) ?></p><?php endforeach; ?>
              </div>
            <?php endforeach; ?></fieldset>
            <p>Installation runs with full system rights at the next agent check-in. It may take several minutes and may require a restart. The receipt remains pending until Bitdefender confirms enrollment, policy and the selected modules.</p>
            <label for="bd-customer-confirm">Type <strong>INSTALL BITDEFENDER</strong> to confirm installation on this computer.</label>
            <input id="bd-customer-confirm" name="confirm" autocomplete="off" required>
            <button type="submit" class="btn-primary">Confirm installation</button>
          </form>
        <?php endif; ?>
        <?php if ($receipt !== null): ?><p><a href="agent.php?id=<?= (int)$agent['id'] ?>&amp;tab=actions#bitdefender-deploy">View receipt history and provider matching</a></p><?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}
