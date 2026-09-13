<?php
declare(strict_types=1);
require_once __DIR__ . '/bitdefender_customers.php';

function mp_bd_customer_render(array $m): void
{
    if (($m['customerVisible'] ?? false) !== true || ($m['client'] ?? null) === null) return;
    $client = $m['client'];
    $data = $m['customerCatalogue'] ?? null;
    $uuid = $client['suite_customer_id'] ?? null;
    ?>
    <section class="bd-client-connection" aria-label="Client Bitdefender connection">
      <h3>Bitdefender company for <?= e((string)$client['name']) ?></h3>
      <?php if (($m['customerNotice'] ?? false) === true): ?><p class="bd-notice" role="status">Client connection saved. Deployment and licensing are checked separately.</p><?php endif; ?>
      <?php if (is_string($m['customerError'] ?? null)): ?><p class="bd-notice" role="alert"><?= e($m['customerError']) ?></p><?php endif; ?>
      <?php if (!mp_bd_customer_uuid_valid($uuid)): ?>
        <p>This client's shared customer identity is not ready. An administrator must finish client setup before connecting Bitdefender.</p>
      <?php elseif ($data === null): ?>
        <p>The company connection could not be verified. Refresh after an administrator checks the connection.</p>
      <?php elseif (isset($data['bindings'][$uuid])):
          $binding = $data['bindings'][$uuid]; $company = $data['companies'][$binding['company_ref']]; ?>
        <p><strong><?= e($company['display_name']) ?></strong> · <?= $company['available'] ? 'Connected and verified' : 'Connection needs review' ?></p>
        <p class="bd-help">Verified <?= e(mp_bd_workspace_time($company['verified_at'])) ?>. The company assignment is retained with this client's history. Changing it requires an administrator review.</p>
      <?php else:
          $available = array_filter($data['companies'], static fn(array $c): bool => $c['available'] && !isset($data['assigned'][$c['company_ref']])); ?>
        <p>Choose the existing Bitdefender company that belongs to this client. This saves the company assignment; product licenses and installations are separate steps.</p>
        <?php if ($available === []): ?><p>No verified, unassigned companies are available. An administrator needs to prepare this client's company in GravityZone.</p>
        <?php elseif (($m['customerCanMap'] ?? false) !== true): ?><p>An administrator can connect this client once mapping access is enabled.</p>
        <?php else: ?>
          <form method="post" action="<?= e(mp_bd_workspace_url('computers', $m['clientId'])) ?>" class="bd-company-form">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="connect_client">
            <label for="bd-company">Bitdefender company</label>
            <select id="bd-company" name="company_ref" required>
              <option value="">Choose a verified company</option>
              <?php foreach ($available as $company): ?><option value="<?= e($company['company_ref']) ?>"><?= e($company['display_name']) ?></option><?php endforeach; ?>
            </select>
            <label for="bd-company-confirm">Type <?= e(MP_BD_CUSTOMER_CONFIRMATION) ?> to connect <?= e((string)$client['name']) ?></label>
            <input id="bd-company-confirm" name="confirmation" type="text" autocomplete="off" required>
            <button class="btn-primary" type="submit">Connect client</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}
