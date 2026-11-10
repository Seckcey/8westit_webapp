<?php
declare(strict_types=1);
require_once __DIR__ . '/bitdefender_workspace.php';
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/bitdefender_customer_view.php';
require_once __DIR__ . '/bitdefender_customer_install_view.php';

function mp_bd_workspace_protection_text(array $endpoint): string
{
    return match ($endpoint['detail_state'] ?? '') {
        'complete' => mp_security_gateway_protection_label($endpoint['protection_state'] ?? 'unknown'),
        'stale' => 'Report is out of date',
        default => 'Protection evidence unavailable',
    };
}

/** A selected client's report must never inherit account-wide totals. */
function mp_bd_workspace_client_overview(array $m): array
{
    $client = $m['client'] ?? null;
    if (!is_array($client)) return [];
    $directory = mp_bd_customer_directory([$client], $m['customerCatalogue'] ?? null);
    $connection = $directory['rows'][0] ?? ['state' => 'unavailable', 'label' => 'Connection unavailable'];
    $inventory = ($m['customerInventory'] ?? false) === true && ($m['summary']['last_source_mode'] ?? '') !== 'mock'
        ? ($m['visibleEndpoints'] ?? null) : null;
    $reported = is_array($inventory) ? count($inventory) : null;
    $needsReview = 0; $activeLicenses = 0; $linkedAgents = [];
    foreach ($inventory ?? [] as $endpoint) {
        if (($endpoint['mapping_state'] ?? '') === 'linked' && ($endpoint['milepost_linked'] ?? false)
            && (int)($endpoint['milepost_agent_id'] ?? 0) > 0) $linkedAgents[(int)$endpoint['milepost_agent_id']] = true;
        if (($endpoint['detail_state'] ?? '') === 'complete' && ($endpoint['license_state'] ?? '') === 'active') $activeLicenses++;
        if (($endpoint['detail_state'] ?? '') !== 'complete' || ($endpoint['mapping_state'] ?? '') !== 'linked'
            || ($endpoint['protection_state'] ?? '') !== 'agent_current') $needsReview++;
    }
    return ['connection' => $connection, 'reported' => $reported, 'active_licenses' => $reported === null ? null : $activeLicenses,
        'needs_review' => $reported === null ? null : $needsReview, 'managed' => count($m['visibleAgents'] ?? []),
        'without_report' => $reported === null ? null : count(array_filter($m['visibleAgents'] ?? [],
            static fn(array $agent): bool => !isset($linkedAgents[(int)$agent['id']])))];
}

/** The production view also accepts synthetic models for isolated rendering tests. */
function mp_bd_workspace_render(array $m): void
{
    $tab = $m['query']['tab'];
    $clientId = $m['clientId'];
    $summary = $m['summary'];
    $modules = mp_bd_workspace_module_labels();
    $byAgent = [];
    foreach ($m['visibleEndpoints'] ?? [] as $endpoint) {
        if ($endpoint['milepost_linked']) $byAgent[$endpoint['milepost_agent_id']] = $endpoint;
    }
    ?>
<link rel="stylesheet" href="assets/css/bitdefender.css?v=8">
<div class="bd-workspace">
  <div class="bd-heading">
    <div><h1>Protection</h1>
      <p class="bd-subtitle">Antivirus installs, coverage and licenses for your clients.</p>
      <p class="bd-provider">Provided by <img class="bd-vendor-logo" src="assets/img/bitdefender-logo.png" alt="Bitdefender" width="192" height="30"></p></div>
    <form method="get" action="bitdefender.php" class="bd-client-picker">
      <input type="hidden" name="tab" value="<?= e($tab) ?>">
      <label for="bd-client">Client</label>
      <div><select id="bd-client" name="client_id">
        <option value="0">All clients</option>
        <?php foreach (array_slice($m['clients'], 0, 1000) as $item): ?>
          <option value="<?= (int)$item['id'] ?>"<?= (int)$item['id'] === $clientId ? ' selected' : '' ?>><?= e((string)$item['name']) ?></option>
        <?php endforeach; ?>
      </select><button class="btn-ghost" type="submit">View</button></div>
    </form>
  </div>
  <p class="bd-connection">Account report: <?= e(mp_bd_workspace_connection($summary)) ?>
    <?php if ($summary !== null): ?> · Last account refresh <?= e(mp_bd_workspace_time($summary['sync_health']['last_success_at'] ?? null)) ?><?php endif; ?>
  </p>
  <nav class="bd-tabs" aria-label="Protection sections">
    <?php foreach (MP_BD_WORKSPACE_TABS as $key => $label): ?>
      <a href="<?= e(mp_bd_workspace_url($key, $clientId)) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if (($m['customerVisible'] ?? false) === true && $clientId === 0 && $tab !== 'computers'): ?>
    <p class="bd-setup-link"><a class="btn-primary" href="<?= e(mp_bd_workspace_url('computers')) ?>#client-connections">Map clients to Bitdefender</a></p>
  <?php endif; ?>
  <?php if (!$m['connected'] || $summary === null): ?>
    <div class="bd-notice"><strong>Bitdefender reports are unavailable.</strong>
      <p>An administrator needs to check this workspace's connection and access. Computer inventory remains available below.</p></div>
  <?php elseif (($summary['last_source_mode'] ?? '') === 'mock'): ?>
    <div class="bd-notice"><strong>Test evidence</strong><p>This connection is returning mock data. It is not production protection or billing evidence.</p></div>
  <?php endif; ?>
  <?php if ($clientId > 0): ?>
    <p class="bd-scope">Viewing <?= e((string)$m['client']['name']) ?> · <a href="client.php?id=<?= $clientId ?>">Open client</a></p>
    <?php $overview = mp_bd_workspace_client_overview($m); ?>
    <section class="bd-client-overview" aria-label="Client protection overview">
      <div class="bd-section-head"><h2><?= e((string)$m['client']['name']) ?> at a glance</h2><a href="<?= e(mp_bd_workspace_url('computers', $clientId)) ?>#client-computers">Review computers</a></div>
      <div class="bd-client-metrics">
        <div><span>Company connection</span><strong><?= e($overview['connection']['label']) ?></strong><small>Client assignment, not protection proof</small></div>
        <div><span>Provider computers</span><strong><?= $overview['reported'] === null ? 'Unavailable' : (int)$overview['reported'] ?></strong><small><?= $overview['reported'] === null ? 'Client report could not be verified' : 'Reported for this client' ?></small></div>
        <div><span>Active licenses reported</span><strong><?= $overview['active_licenses'] === null ? 'Unavailable' : (int)$overview['active_licenses'] ?></strong><small>A license does not confirm active protection</small></div>
        <div><span>Managed computers</span><strong><?= (int)$overview['managed'] ?></strong><small><?= $overview['without_report'] === null ? 'Provider links could not be checked' : (int)$overview['without_report'] . ' without a linked provider report' ?></small></div>
      </div>
      <?php if ($overview['reported'] === null): ?><p class="bd-overview-attention">Client provider evidence is unavailable. Review the company connection and refresh this page before judging protection.</p>
      <?php elseif ($overview['needs_review'] > 0 || $overview['without_report'] > 0): ?><div class="bd-overview-attention"><strong>Protection evidence needs review</strong><ul>
        <?php if ($overview['needs_review'] > 0): ?><li><?= (int)$overview['needs_review'] ?> provider computer<?= $overview['needs_review'] === 1 ? ' needs' : 's need' ?> a protection, detail, or link review.</li><?php endif; ?>
        <?php if ($overview['without_report'] > 0): ?><li><?= (int)$overview['without_report'] ?> managed computer<?= $overview['without_report'] === 1 ? ' has' : 's have' ?> no linked provider report. Protection is unknown; check existing installations before deploying again.</li><?php endif; ?>
        </ul><a href="<?= e(mp_bd_workspace_url('computers', $clientId)) ?>#client-computers">Review computers and evidence</a></div>
      <?php elseif ($overview['reported'] === 0): ?><p class="bd-help">No provider computers were returned for this client. This is not confirmation of protection.</p>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php if (is_string($m['provisionNotice'] ?? null)): ?><p class="bd-notice" role="status"><?= e($m['provisionNotice']) ?></p><?php endif; ?>
  <?php if (($m['canProvision'] ?? false)===true): ?>
    <?php if (($m['provisionOperations'] ?? null)===null): ?><p class="bd-notice">Creation status could not be refreshed. Check again before submitting another creation.</p>
    <?php elseif ($m['provisionOperations']!==[]): ?>
    <details class="bd-provision-history" open><summary>Creation results</summary>
      <?php foreach($m['provisionOperations'] as $op): ?><div class="bd-provision-result"><strong><?= e($op['name']) ?></strong><span><?= e(mp_bd_provision_status($op['state'],$op['error_code'] ?? '')) ?></span>
      <?php if ($op['kind']==='package' && $op['state']==='unknown'): ?><a class="btn-ghost" href="bitdefender_provision_review.php?client_id=<?= $clientId ?>&amp;operation_ref=<?= e($op['operation_ref']) ?>">Review existing package</a><?php endif; ?>
      <?php if ($op['state']!=='succeeded'): ?><form method="post" action="bitdefender_provision.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="client_id" value="<?= $clientId ?>"><input type="hidden" name="kind" value="<?= e($op['kind']) ?>"><input type="hidden" name="operation_ref" value="<?= e($op['operation_ref']) ?>"><button class="btn-ghost" type="submit">Check result</button></form><?php endif; ?></div><?php endforeach; ?>
    </details>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($tab === 'products'): ?>
    <?php /* Package creation is always scoped to a mapped client. */ ?>
    <?php if (function_exists('mp_bd_provision_render') && isset($m['customerCatalogue']['bindings'][$m['client']['suite_customer_id'] ?? ''])) mp_bd_provision_render($m,'package'); ?>
    <div class="bd-section-head"><h2>Products & add-ons</h2><a href="<?= e(mp_bd_workspace_url('computers', $clientId)) ?>">View computers</a></div>
    <div class="bd-products">
      <section><h3>Endpoint protection</h3><p>Antimalware and the protection modules included in your approved package.</p><span>Choose from the available packages below.</span></section>
      <section><h3>Detection & response</h3><p>EDR adds endpoint detection and response. The EDR sensor must be included and active.</p><span>Check the package's reported modules.</span></section>
      <section><h3>Managed response</h3><p>MDR adds a managed response service. Its entitlement and monitoring are verified separately.</p><a href="<?= e(mp_bd_workspace_url('billing', $clientId)) ?>">Review licensing</a></section>
    </div>
    <div class="bd-notice"><strong>Product changes need licensing and package configuration.</strong>
      <p>Selecting a module filter below finds existing packages. It does not purchase an add-on or change a client's protection.</p></div>
    <div class="bd-section-head"><h2>Available installation packages</h2><span>Windows · Managed Milepost computers</span></div>
    <?php if ($clientId > 0 && $m['packages'] === null): ?>
      <div class="bd-empty"><strong>Client installation packages are not connected yet.</strong>
        <p>Verify this client's company connection, then refresh its packages. <a href="<?= e(mp_bd_workspace_url('computers', $clientId)) ?>#client-connection">Review client connection</a>.</p></div>
    <?php elseif ($m['packages'] === null): ?>
      <div class="bd-empty"><strong><?= $m['deployEnabled'] ? 'Packages could not be read.' : 'Deployment connection is not enabled.' ?></strong>
        <p>An administrator can check the separate deployment connection. Existing protection reports remain available in Clients & computers.</p></div>
    <?php elseif ($m['packages'] === []): ?>
      <div class="bd-empty"><strong>No eligible Windows packages were reported.</strong><p><?= ($m['canProvision'] ?? false) ? 'Select a connected client and use Create Package to prepare its installation package.' : 'An administrator can enable package creation and check this client’s deployment connection.' ?></p></div>
    <?php else: ?>
      <fieldset class="bd-module-filters"><legend>Find packages with these included modules</legend>
        <?php foreach ($modules as $key => $label): ?><label><input type="checkbox" data-bd-filter="<?= e($key) ?>"> <?= e($label) ?></label><?php endforeach; ?>
      </fieldset>
      <p class="bd-filter-count" data-bd-filter-count aria-live="polite"><?= count($m['packages']) ?> packages</p>
      <div class="bd-package-list">
        <?php foreach ($m['packages'] as $package): ?>
          <details class="bd-package" data-bd-modules="<?= e(implode(' ', array_keys(array_filter($package['modules'], static fn(string $value): bool => $value === 'enabled')))) ?>">
            <summary><strong><?= e($package['name']) ?></strong><span>View modules and installation requirements</span></summary>
            <?php if ($package['description'] !== ''): ?><p><?= e($package['description']) ?></p><?php endif; ?>
            <dl class="bd-facts">
              <?php foreach ($modules as $key => $label): ?><div><dt><?= e($label) ?></dt><dd><?= e(ucfirst($package['modules'][$key])) ?></dd></div><?php endforeach; ?>
              <div><dt>Removes other antivirus</dt><dd><?= e(mp_security_gateway_fact_label($package['removes_competitors'])) ?></dd></div>
              <div><dt>Reported</dt><dd><?= e(mp_bd_workspace_time($package['observed_at'])) ?></dd></div>
            </dl>
            <p><a class="btn-primary" href="<?= e(mp_bd_workspace_url('computers', $clientId)) ?>">Choose a computer</a></p>
            <p class="bd-help">Choose one computer to review this package and confirm installation. An administrator and a compatible agent are required.</p>
          </details>
        <?php endforeach; ?>
      </div>
      <p class="bd-empty" data-bd-no-packages hidden>No packages report every selected module as enabled.</p>
    <?php endif; ?>
  <?php elseif ($tab === 'computers'): ?>
    <div class="bd-section-head"><h2>Clients & computers</h2><a href="security.php">Detailed protection reports</a></div>
    <?php mp_bd_customer_render($m); ?>
    <?php bd_customer_install_render($m); ?>
    <h2 class="bd-secondary-heading" id="client-computers">Computers<?= $clientId > 0 ? ' for ' . e((string)$m['client']['name']) : '' ?></h2>
    <?php if (!$m['ledgerAvailable']): ?><p class="bd-notice">Deployment links could not be read. Provider evidence is shown without assuming a new link.</p><?php endif; ?>
    <?php if ($m['agentLimitReached']): ?><p class="bd-notice">This view is limited to the first 1,000 computers. Counts below cover the displayed records.</p><?php endif; ?>
    <div class="bd-table-scroll bd-computer-directory"><table><caption class="sr-only">Managed computers and their provider evidence</caption><thead><tr><th scope="col">Computer</th><th scope="col">Client</th><th scope="col">Protection report</th><th scope="col">Next step</th></tr></thead><tbody>
      <?php foreach ($m['visibleAgents'] as $agent): $endpoint = $byAgent[(int)$agent['id']] ?? null;
        $needsClientReport = $clientId === 0 && !empty($m['customerVisible']) && $endpoint === null;
        $reportUrl = !empty($m['customerInventory']) ? bd_customer_install_url((int)$agent['client_id'], (int)$agent['id'])
            : 'security.php?endpoint=' . ($endpoint['endpoint_ref'] ?? '') . '#security-computer-detail'; ?>
        <tr><td><a class="bd-device-name" href="agent.php?id=<?= (int)$agent['id'] ?>&amp;tab=actions#bitdefender-deploy"><?= e((string)($agent['display_name'] ?: $agent['hostname'])) ?></a><small><?= e((string)$agent['os_name']) ?> · Agent <?= e((string)$agent['agent_version']) ?></small></td>
          <td><?= e($m['clientNames'][(int)$agent['client_id']] ?? 'Unavailable') ?></td>
          <td><?php if ($endpoint !== null): ?><a href="<?= e($reportUrl) ?>"><?= e(mp_bd_workspace_protection_text($endpoint)) ?></a><small>Linked to this computer</small><?php elseif ($needsClientReport): ?>Client report not loaded<small>Open this client's report to check protection.</small><?php else: ?><?= $m['visibleEndpoints'] === null ? 'Unavailable' : 'Not linked' ?><small>Protection is not inferred from inventory.</small><?php endif; ?></td>
          <td><?php if ($endpoint !== null): ?><a href="<?= e($reportUrl) ?>">Review protection</a>
            <?php elseif ($needsClientReport): ?><a href="<?= e(bd_customer_install_url((int)$agent['client_id'], (int)$agent['id'])) ?>">Open client report</a>
            <?php elseif (stripos((string)$agent['os_name'], 'windows') === false): ?>Supported installation method needed
            <?php elseif (!mp_agent_supports_capability($agent, 'bitdefender_install')): ?><a href="agent.php?id=<?= (int)$agent['id'] ?>&amp;tab=details#agent-update">Update Milepost agent</a>
            <?php else: ?><a href="<?= e(bd_customer_install_url((int)$agent['client_id'], (int)$agent['id'])) ?>">Review installation</a><?php endif; ?></td></tr>
      <?php endforeach; ?>
      <?php if ($m['visibleAgents'] === []): ?><tr><td colspan="4">No managed computers in this view.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php $unlinked = array_filter($m['visibleEndpoints'] ?? [], static fn(array $e): bool => !$e['milepost_linked']); ?>
    <?php if (($clientId === 0 || !empty($m['customerInventory'])) && $unlinked !== []): ?>
      <h2 class="bd-secondary-heading">Provider computers needing a link</h2>
      <p class="bd-help">These reports have no unambiguous Milepost computer link. Verify the existing installation before deploying again.</p>
      <div class="bd-table-scroll"><table><thead><tr><th>Provider computer</th><th>Link status</th><th>Report</th></tr></thead><tbody>
        <?php foreach ($unlinked as $endpoint): ?><tr><td><?= e($endpoint['name']) ?></td><td><?= $endpoint['mapping_state'] === 'needs_review' ? 'Conflicting links — review required' : 'Not linked' ?></td><td><?php if (!empty($m['customerInventory'])): ?><?= e(mp_bd_workspace_protection_text($endpoint)) ?> · License: <?= e(mp_bd_workspace_license($endpoint)) ?><?php else: ?><a href="security.php?endpoint=<?= e($endpoint['endpoint_ref']) ?>#security-computer-detail">Review provider evidence</a><?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  <?php elseif ($tab === 'deployments'): ?>
    <?php if (($m['waitingRequests'] ?? null) !== null): ?>
      <div class="bd-section-head"><h2>Waiting protection requests</h2></div>
      <p class="bd-help">Customers asked for included protection on these computers. Open a computer to review and install it.</p>
      <?php if ($m['waitingRequests'] === false): ?><div class="bd-empty">Waiting requests are unavailable.</div>
      <?php else: ?><?php if (count($m['waitingRequests']) > 100): ?><p class="bd-help">Showing the oldest 100 waiting requests.</p><?php endif; ?><?php mp_cbrn_render_open($m['waitingRequests']); ?><?php endif; ?>
    <?php endif; ?>
    <div class="bd-section-head"><h2>Deployment history</h2><a href="<?= e(mp_bd_workspace_url('computers', $clientId)) ?>">Choose a computer</a></div>
    <p class="bd-help">Installation receipts and current protection are separate. Open an in-progress computer to reconcile its latest provider evidence.</p>
    <?php if ($m['deployments'] === null): ?><div class="bd-empty">Deployment history is unavailable.</div>
    <?php else: ?>
      <?php if (count($m['deployments']) > 100): ?><p class="bd-help">Showing the latest 100 deployments.</p><?php endif; ?>
      <div class="bd-table-scroll"><table><thead><tr><th>Computer</th><th>Package</th><th>Installation receipt</th><th>Last update</th></tr></thead><tbody>
        <?php foreach (array_slice($m['deployments'], 0, 100) as $deployment): ?>
          <tr><td><a href="agent.php?id=<?= (int)$deployment['agent_id'] ?>&amp;tab=actions#bitdefender-deploy"><?= e((string)($deployment['display_name'] ?: $deployment['hostname'])) ?></a></td><td><?= e($deployment['package_name']) ?></td><td><?= e(bd_deploy_state_text($deployment['state'])) ?><?php if (($reason = mp_bd_workspace_receipt_reason($deployment['state_reason'])) !== ''): ?><small><?= e($reason) ?></small><?php endif; ?></td><td><?= e(mp_bd_workspace_time($deployment['updated_at'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($m['deployments'] === []): ?><tr><td colspan="4">No deployment receipts in this view.</td></tr><?php endif; ?>
      </tbody></table></div>
    <?php endif; ?>
  <?php elseif ($tab === 'billing'): $usage = mp_bd_workspace_usage($summary); ?>
    <div class="bd-section-head"><h2>Licenses & billing</h2><span><?= e($usage['month'] ?: 'Period unavailable') ?></span></div>
    <?php if ($clientId > 0): ?><div class="bd-notice"><strong>Client-level license usage is not connected yet.</strong><p>The connected account's totals cannot be assigned to this client. <a href="<?= e(mp_bd_workspace_url('billing')) ?>">Review account-level evidence</a>.</p></div>
    <?php elseif ($summary !== null): $license = $summary['license_evidence']; ?>
      <div class="bd-metrics"><section><span>Reported license slots used</span><strong><?= $license['used_slots'] === null ? 'Not reported' : (int)$license['used_slots'] ?></strong><small>Account evidence · <?= e(ucfirst($license['state'])) ?></small></section>
        <section><span>Reported slot allocation</span><strong><?= $license['total_slots'] === null ? 'Not reported' : (int)$license['total_slots'] ?></strong><small>Not a device inventory count</small></section>
        <section><span>Monthly usage evidence</span><strong><?= $usage['source'] === 'test' ? 'Test data' : ($usage['available'] ? 'Available' : 'Needs review') ?></strong><small><?= e(mp_bd_workspace_time($license['observed_at'])) ?></small></section></div>
      <dl class="bd-facts"><div><dt>EDR entitlement</dt><dd><?= e(mp_security_gateway_fact_label($license['edr_available'])) ?></dd></div><div><dt>MDR service</dt><dd><?= e(mp_security_gateway_fact_label($license['mdr_service_state'])) ?></dd></div><div><dt>Company MDR enrollment</dt><dd><?= e(mp_security_gateway_fact_label($license['mdr_company_enrollment_state'])) ?></dd></div></dl>
      <p class="bd-help">Account entitlement does not confirm that each computer is licensed or monitored by MDR. Individual license evidence is available in the computer's protection report.</p>
      <h2 class="bd-secondary-heading">Reported product usage</h2>
      <?php if (!$usage['available']): ?><p class="bd-notice">Current production usage is unavailable or incomplete. Any retained quantities below require review and cannot be used as current billable usage.</p><?php endif; ?>
      <div class="bd-table-scroll"><table><thead><tr><th>Provider product</th><th>Reported quantity</th><th>Billing treatment</th></tr></thead><tbody>
        <?php foreach ($usage['rows'] as $row): ?><tr><td><?= e($row['label']) ?></td><td><?= (int)$row['quantity'] ?><?= !$row['current'] ? ' (last reported)' : '' ?></td><td><?= $row['control_total'] ? 'Control total — do not add to product charges' : 'Approved SKU and agreement mapping required' ?></td></tr><?php endforeach; ?>
        <?php if ($usage['rows'] === []): ?><tr><td colspan="3"><?= $usage['available'] ? 'No product usage reported for this period.' : 'Product usage unavailable.' ?></td></tr><?php endif; ?>
      </tbody></table></div>
    <?php endif; ?>
    <h2 class="bd-secondary-heading">Pricing and invoice readiness</h2>
    <dl class="bd-facts"><div><dt>Supplier cost and product mapping</dt><dd>Current rate card verification required</dd></div><div><dt>Client price</dt><dd>Customer agreement in Coastmark</dd></div><div><dt>Automatic security usage billing</dt><dd>Not connected</dd></div></dl>
    <p class="bd-help">Managed Milepost computers are not MDR consumption. Included bundle components and the aggregate endpoint count must not become duplicate charges. Removing a computer does not erase earlier usage in the billing period.</p>
  <?php endif; ?>
</div>
<script src="assets/js/bitdefender.js?v=2" defer></script>
<?php
}
