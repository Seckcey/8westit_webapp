<?php
/**
 * Milepost managed endpoint-security view (READ-ONLY, INTERNAL).
 *
 * Reads normalized Bitdefender evidence from the separate 8 West Security Gateway. This page has
 * no POST path and no provider or endpoint action. GravityZone remains the policy, deployment,
 * licensing, incident-response, and MDR system of record.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/security_gateway.php';

enforce_https();
$user = require_login();

/** Neutral unavailable response for an off, invalid, unauthorized, or unallowlisted integration. */
function mp_security_page_unavailable(array $user, int $status = 404): void
{
    http_response_code($status);
    layout_header('Endpoint security unavailable', $user, false);
    echo '<div class="mp-panel is-info"><div class="mp-panel-title">Endpoint security is unavailable.</div>'
        . '<div class="mp-panel-sub muted">Return to the Milepost dashboard or ask an administrator to check the integration.</div></div>';
    layout_footer();
    exit;
}

if (!in_array((string)($user['role'] ?? ''), ['admin', 'tech'], true)) {
    mp_security_page_unavailable($user, 403);
}

// DEFAULT-OFF gate and full server-side configuration validation happen before tenant or provider reads.
$rawConfig = cfg('security_gateway', []);
if (!is_array($rawConfig) || mp_security_gateway_config($rawConfig) === null) {
    mp_security_page_unavailable($user);
}

$tenantId = tenant_require();
$tenantSlug = null;
try {
    if (!mp_tenant_registry_exists(db()) && tenant_mode() === 'single' && $tenantId === MP_SINGLE_TENANT_ID) {
        $tenantSlug = '8west';
    } else {
        $st = db()->prepare('SELECT slug FROM tenants WHERE id = ? AND status = ?');
        $st->execute([$tenantId, 'active']);
        $value = $st->fetchColumn();
        if (is_string($value) && mp_security_gateway_tenant_valid($value)) $tenantSlug = $value;
    }
} catch (TenantScopeMissing|TenantNotScoped $e) {
    throw $e;
} catch (Throwable $e) {
    $tenantSlug = null;
}

$gatewayConfig = mp_security_gateway_config($rawConfig);
if ($tenantSlug === null || $gatewayConfig === null
    || !mp_security_gateway_tenant_allowed($tenantSlug, $gatewayConfig)) {
    mp_security_page_unavailable($user);
}

$summaryResult = mp_security_gateway_read_summary($tenantSlug, $rawConfig);
$endpointResult = $summaryResult['ok']
    ? mp_security_gateway_read_endpoints($tenantSlug, $rawConfig)
    : ['ok' => false, 'error' => 'summary_unavailable'];
$summary = $summaryResult['ok'] ? $summaryResult['data'] : null;
$endpoints = $endpointResult['ok'] ? $endpointResult['data'] : null;

$componentClass = static function (string $state): string {
    return $state === 'complete' ? 'tag-done'
        : ($state === 'stale' ? 'tag-sev-warning' : '');
};
$protectionClass = static function (string $state): string {
    return match ($state) {
        'agent_current' => 'tag-done',
        'attention_required', 'stale' => 'tag-sev-warning',
        'not_enrolled' => 'tag-sev-critical',
        default => '',
    };
};

layout_header('Endpoint security', $user, false);
?>
<div class="page-head">
  <h2>Managed endpoint security</h2>
  <?php if (is_array($summary)): ?>
    <div class="stat-pills">
      <span class="pill"><b><?= (int)$summary['endpoint_count'] ?></b> Bitdefender endpoints</span>
      <span class="pill"><b><?= (int)$summary['agent_current_count'] ?></b> BEST current</span>
      <span class="pill"><b><?= (int)$summary['attention_count'] ?></b> need attention</span>
      <span class="pill"><b><?= (int)$summary['active_incident_count'] ?></b> active MDR incidents</span>
    </div>
  <?php endif; ?>
</div>
<p class="page-sub">Read-only provider evidence from the separate 8 West Security Gateway.</p>

<div class="mp-panel is-info">
  <div class="mp-panel-title">GravityZone remains the system of record.</div>
  <div class="mp-panel-sub">Milepost cannot install BEST, change security policy, start a scan, quarantine a file,
    isolate a device, approve an MDR response, or alter licensing from this page. “BEST current” means the
    Bitdefender agent is installed and not reported outdated; it does not claim every protection module is enabled.</div>
</div>

<?php if ($summary === null): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">Security evidence could not be read.</div>
    <div class="mp-panel-sub muted">No provider status is inferred. The gateway may be unavailable, unsynchronized,
      or refusing this reader. Milepost remains operational.</div>
  </div>
<?php else: ?>
  <?php if ($summary['last_source_mode'] === 'mock'): ?>
    <div class="alert">Test data only — this snapshot came from mock mode and is not production evidence.</div>
  <?php endif; ?>

  <?php if (!$summary['configured'] || !$summary['enabled']): ?>
    <div class="mp-panel is-info">
      <div class="mp-panel-title">The provider account is not active in the Security Gateway.</div>
      <div class="mp-panel-sub muted">This does not change the Bitdefender service itself. Gateway onboarding and
        synchronization must be completed separately before Milepost can display provider evidence.</div>
    </div>
  <?php endif; ?>

  <section class="card">
    <h3>Integration evidence</h3>
    <table class="grid mini">
      <thead><tr><th>Component</th><th>State</th><th>Meaning</th></tr></thead>
      <tbody>
      <?php foreach ([
          ['Endpoint inventory', $summary['endpoint_status'], 'Normalized BEST enrollment and freshness evidence.'],
          ['MDR incidents', $summary['incident_status'], 'Incident evidence is unavailable unless the gateway has a verified MDR incident contract.'],
          ['License usage', $summary['usage_status'], 'Observed provider quantity only; Milepost does not calculate customer billing.'],
      ] as [$name, $status, $meaning]): ?>
        <tr>
          <td><?= e($name) ?></td>
          <td><span class="tag <?= e($componentClass((string)$status['state'])) ?>"><?= e(mp_security_gateway_component_label((string)$status['state'])) ?></span></td>
          <td class="muted small"><?= e($meaning) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small">Last accepted gateway synchronization:
      <?= $summary['last_sync_at'] !== null ? e(gmdate('Y-m-d H:i:s', strtotime((string)$summary['last_sync_at']))) . ' UTC' : 'never' ?>.
      An active MDR welcome email confirms service activation, but endpoint monitoring is shown here only after synchronized evidence exists.</p>
  </section>

  <section class="card">
    <h3>Endpoint protection</h3>
    <?php if ($endpoints === null): ?>
      <p class="muted small">Endpoint details are unavailable. The summary above remains the last accepted component-level evidence.</p>
    <?php elseif ($endpoints === []): ?>
      <p class="muted small">No endpoints were returned. This does not prove that the environment is unprotected or fully protected;
        confirm synchronization and endpoint enrollment in GravityZone.</p>
    <?php else: ?>
      <table class="grid mini">
        <thead><tr><th>Endpoint</th><th>Operating system</th><th>Protection evidence</th><th>Observed</th></tr></thead>
        <tbody>
        <?php foreach ($endpoints as $endpoint): ?>
          <tr>
            <td>
              <?php if (is_int($endpoint['milepost_agent_id'])): ?>
                <a href="agent.php?id=<?= (int)$endpoint['milepost_agent_id'] ?>"><?= e((string)$endpoint['name']) ?></a>
              <?php else: ?>
                <?= e((string)$endpoint['name']) ?>
              <?php endif; ?>
              <?php if ($endpoint['fqdn'] !== ''): ?><div class="muted small"><?= e((string)$endpoint['fqdn']) ?></div><?php endif; ?>
            </td>
            <td class="muted small"><?= $endpoint['operating_system'] !== '' ? e((string)$endpoint['operating_system']) : 'Not reported' ?></td>
            <td>
              <span class="tag <?= e($protectionClass((string)$endpoint['protection_state'])) ?>"><?= e(mp_security_gateway_protection_label((string)$endpoint['protection_state'])) ?></span>
              <?php if ($endpoint['product_outdated']): ?><div class="muted small">Bitdefender reported the product outdated.</div><?php endif; ?>
            </td>
            <td class="muted small"><?= e(gmdate('Y-m-d H:i', strtotime((string)$endpoint['observed_at']))) ?> UTC</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php layout_footer();
