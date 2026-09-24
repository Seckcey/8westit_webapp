<?php
declare(strict_types=1);
require_once __DIR__ . '/native_management.php';
require_once __DIR__ . '/native_telemetry.php';

function mp_native_snapshot(PDO $pdo, int $agentId): ?array
{
    $q = tenant_prepare($pdo, 'SELECT n.data_json,n.received_at,n.binding_since FROM native_telemetry_latest n JOIN agents a ON a.id=n.agent_id AND a.tenant_id=? AND a.client_id=n.client_id WHERE n.tenant_id=? AND n.agent_id=? AND a.is_archived=0');
    $q->execute([tenant_require(), tenant_require(), $agentId]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) return null;
    $r['data'] = json_decode((string)$r['data_json'], true) ?: [];
    unset($r['data_json']);
    return $r;
}

function mp_native_display(mixed $v, string $suffix = ''): string
{
    if ($v === null) return 'Unknown';
    if (is_bool($v)) return $v ? 'Yes' : 'No';
    return (is_float($v) ? (string)round($v, 1) : (string)$v) . $suffix;
}

function mp_native_render_summary(array $agent, ?array $snapshot): void
{
    $data = $snapshot['data'] ?? [];
    $age = $snapshot ? max(0, time() - (strtotime($snapshot['received_at'] . ' UTC') ?: 0)) : null;
    $platform = mp_agent_platform($agent) === 'macos' ? 'Mac' : 'Linux';
    $memory = isset($data['memory']['available_bytes']) ? round($data['memory']['available_bytes'] / 1073741824, 1) : null;
    ?>
    <section class="card">
      <h3><?= e($platform) ?> operational health</h3>
      <p class="muted"><?php if ($snapshot): ?>Received <?= e($snapshot['received_at']) ?> UTC<?= $age > 180 ? ' — stale; current health is unknown.' : '.' ?><?php else: ?>Waiting for the native management update and its first telemetry report.<?php endif; ?></p>
      <div class="mp-live-grid">
        <?php foreach ([['CPU', $data['cpu']['utilization_pct'] ?? null, '%'], ['Load (1 minute)', $data['cpu']['load_1m'] ?? null, ''], ['Available memory', $memory, ' GiB'], ['Failed services', $data['services']['failed_count'] ?? null, ''], ['Available updates', $data['updates']['available'] ?? null, ''], ['Restart required', $data['updates']['reboot_required'] ?? null, '']] as [$label, $value, $unit]): ?>
        <div class="mp-tile"><div class="mp-tile-label"><?= e($label) ?></div><div class="mp-tile-val"><?= e(mp_native_display($value, $unit)) ?></div></div>
        <?php endforeach; ?>
      </div>
      <p><a class="btn-primary" href="native_device.php?id=<?= (int)$agent['id'] ?>">Open <?= e($platform) ?> management</a></p>
      <p class="muted small">Observations use server receipt time. Unavailable readings remain unknown. Scripts run in an isolated account; local policy restricts privileged actions.</p>
    </section>
    <?php
}

function mp_native_render_trend(array $rows, string $key, string $label): void
{
    $points = [];
    foreach ($rows as $r) if ($r['metric_key'] === $key && is_numeric($r['v'])) $points[] = [strtotime($r['sampled_at'] . ' UTC'), (float)$r['v']];
    if (count($points) < 2) { ?><p class="muted"><?= e($label) ?>: waiting for at least two samples.</p><?php return; }
    $start = $points[0][0]; $span = max(1, end($points)[0] - $start);
    $coords = array_map(static fn($p) => round(10 + ($p[0] - $start) / $span * 580, 1) . ',' . round(110 - min(100, max(0, $p[1])), 1), $points);
    ?><figure><figcaption><?= e($label) ?> — last 24 hours (0–100%)</figcaption><svg viewBox="0 0 600 120" role="img" aria-label="<?= e($label) ?> history" style="width:100%;max-height:150px"><line x1="10" y1="110" x2="590" y2="110" stroke="currentColor" opacity=".2"/><polyline fill="none" stroke="currentColor" stroke-width="2" points="<?= e(implode(' ', $coords)) ?>"/></svg></figure><?php
}
