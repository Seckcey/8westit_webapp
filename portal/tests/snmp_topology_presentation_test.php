<?php
/**
 * Pure tests for the drawn network diagram (lib/snmp_topology_presentation.php).
 *
 *   php portal/tests/snmp_topology_presentation_test.php
 *
 * Renders the real card from fixture models: plain server-side SVG with no script, every device a
 * keyboard-reachable link with a text-list twin, a phone-width drawing, honest empty states, hostile
 * device strings escaped, and a layout that keeps every box inside the drawing without overlaps.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = sys_get_temp_dir() . '/mp-snmp-topology-view-' . bin2hex(random_bytes(6));
if (!mkdir($fixture . '/lib', 0700, true)) { fwrite(STDERR, "fixture mkdir failed\n"); exit(2); }
register_shutdown_function(static function () use ($fixture): void {
    foreach (glob($fixture . '/lib/*') ?: [] as $file) @unlink($file);
    @rmdir($fixture . '/lib'); @rmdir($fixture);
});
file_put_contents($fixture . '/lib/bootstrap.php', "<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
$portal = dirname(__DIR__);
foreach (['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php',
    'snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php',
    'snmp_lldp_topology.php','snmp_client_secrets.php','snmp_network_topology.php','snmp_topology_presentation.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $fixture . '/lib/' . $file)) { fwrite(STDERR, "fixture copy failed\n"); exit(2); }
}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function time_ago(string $at): string { return 'moments ago'; }
require $fixture . '/lib/snmp_topology_presentation.php';

$pass = 0; $fail = 0;
function view_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
function view_render(?array $model, int $clientId = 30): string
{
    ob_start();
    render_snmp_client_topology($model, $clientId);
    return (string)ob_get_clean();
}

$now = new DateTimeImmutable('2026-11-12T18:00:00Z');
$seen = '2026-11-12 17:40:00';
$device = static fn(int $id, string $name): array => ['id' => $id, 'sys_name' => $name, 'model' => 'Switch', 'vendor' => 'Acme',
    'device_status' => 'reachable', 'ip_address' => '10.0.0.' . $id, 'site_name' => 'Office'];
$run = static fn(string $status, array $neighbors = [], string $failure = ''): array => ['run_status' => $status, 'failure_code' => $failure,
    'observed_at' => $status === 'completed' ? $seen : null, 'finished_at' => $seen, 'neighbors' => $neighbors];
$neighbor = static fn(string $local, string $chassis, string $remotePort, ?int $resolved, string $name, string $desc = 'Switch'): array => [
    'local_port_num' => 1, 'local_port_id_subtype' => 5, 'local_port_id_hex' => bin2hex($local), 'local_port_desc' => $local,
    'remote_chassis_id_subtype' => 4, 'remote_chassis_id_hex' => $chassis, 'remote_port_id_subtype' => 5,
    'remote_port_id_hex' => bin2hex($remotePort), 'remote_port_desc' => $remotePort, 'remote_system_name' => $name,
    'remote_system_desc' => $desc, 'is_present' => 1, 'last_seen_at' => $seen, 'resolved_device_id' => $resolved, 'resolved_if_index' => null];
$noIf = ['schema_available' => false, 'devices' => []];

$hostile = '<script>alert(1)</script>"><img src=x onerror=alert(2)>';
$links = snmp_topology_build(
    [$device(1, 'core-sw'), $device(2, 'ap-studio'), $device(3, 'nas'), $device(4, 'printer'), $device(5, $hostile)],
    ['schema_available' => true, 'devices' => [
        // Every device-supplied string the card shows is hostile somewhere: both port descriptions of
        // core-sw to nas, and the gateway sighting's local port, remote port, name and description.
        1 => $run('completed', [$neighbor('Port 2', '000000000002', 'eth0', 2, 'ap-studio'), $neighbor($hostile, '000000000003', $hostile, 3, 'nas'),
            $neighbor($hostile, 'f00000000001', $hostile, null, $hostile, $hostile)]),
        2 => $run('completed', [$neighbor('eth0', '000000000001', 'Port 2', 1, 'core-sw')]),
        3 => $run('completed'),
        5 => $run('completed', [$neighbor('ge-0/0/1', '000000000001', 'Port 9', 1, 'core-sw')]),
    ]], $noIf, [1, 2, 3, 5], $now);
$html = view_render($links);

view_t('links model renders a card with the diagram, its legend and the text list',
    str_contains($html, 'class="card network-topology-card"') && str_contains($html, 'data-network-topology-state="links"')
    && substr_count($html, '<svg class="network-topology-svg') === 2 && str_contains($html, 'network-topology-legend')
    && str_contains($html, '<h4>Links</h4>') && str_contains($html, '<h4>Unmanaged neighbours</h4>'));
view_t('a wide and a phone-width drawing are both drawn, the narrow one at most 360 units wide',
    str_contains($html, 'is-wide') && str_contains($html, 'is-narrow')
    && snmp_topology_layout($links, MP_TOPOLOGY_VIEW_NARROW)['width'] <= 360);
view_t('no script, canvas, inline handler or outside resource is drawn',
    !preg_match('/<script|<canvas|<foreignObject|<[^>]*\son[a-z]+=|https?:\/\/(?!www\.w3\.org\/2000\/svg)/i', $html));
view_t('hostile device names are escaped everywhere', !str_contains($html, '<img') && !str_contains($html, '<script>')
    && str_contains($html, '&lt;script&gt;'));
view_t('each saved device is a keyboard-reachable link to its details with a spoken name',
    preg_match_all('/<a class="network-topology-node is-[a-z]+" href="#network-device-(\d+)" aria-label="[^"]+">/', $html, $m) === 10
    && array_values(array_unique($m[1])) === ['1', '2', '3', '5', '4']);
view_t('the drawing is a labelled group with a title that counts what it shows',
    str_contains($html, 'role="group" aria-labelledby="network-topology-svg-title-wide"')
    && str_contains($html, '<title id="network-topology-svg-title-wide">Network diagram: 5 saved devices, 3 links, 1 unmanaged neighbour</title>'));
// Exactly how each device-supplied string must appear: cleaned and capped by the model, clipped for
// the drawing, then escaped. Removing e() at any one of these places fails its check.
$esc = static fn(int $modelCap, ?int $clip = null): string =>
    e($clip === null ? snmp_topology_text($hostile, $modelCap) : snmp_topology_clip(snmp_topology_text($hostile, $modelCap), $clip));
$wideView = MP_TOPOLOGY_VIEW_WIDE;
view_t('an unmanaged neighbour is drawn as a non-link image and is listed with who saw it',
    str_contains($html, 'role="img" aria-label="' . e('Unmanaged neighbour: ' . snmp_topology_clip(snmp_topology_text($hostile, 64), $wideView['name_chars'])))
    && str_contains($html, 'Seen by <a href="#network-device-1">core-sw</a> on ' . $esc(48) . ' (its port: ' . $esc(48) . ')'));
// Both ends of the core-sw to nas link and the gateway sighting's port: three port labels per drawing.
view_t('escaped: every port label drawn in both SVGs (both link ends and the sighting)',
    substr_count($html, 'text-anchor="middle">' . $esc(48, MP_TOPOLOGY_VIEW_WIDE['port_chars']) . '</text>') === 3
    && substr_count($html, 'text-anchor="middle">' . $esc(48, MP_TOPOLOGY_VIEW_NARROW['port_chars']) . '</text>') === 3);
view_t('escaped: both port labels of a link in the links list',
    str_contains($html, '<a href="#network-device-1">core-sw</a> <span class="muted">' . $esc(48) . '</span>')
    && str_contains($html, '<a href="#network-device-3">nas</a> <span class="muted">' . $esc(48) . '</span>'));
view_t('escaped: the unmanaged neighbour name in the list and in its box',
    str_contains($html, '<li><strong>' . $esc(64) . '</strong>')
    && preg_match('/<text class="network-topology-node-name" x="[0-9.]+" y="[0-9.]+">' . preg_quote($esc(64, $wideView['name_chars']), '/') . '<\/text>/', $html) === 1);
view_t('escaped: the unmanaged neighbour description in the list and in its box',
    str_contains($html, '</strong> <span class="muted small">' . $esc(120) . '</span>')
    && preg_match('/<text class="network-topology-node-sub" x="[0-9.]+" y="[0-9.]+">' . preg_quote($esc(120, $wideView['line_chars']), '/') . '<\/text>/', $html) === 1);
view_t('escaped: the remote port the unmanaged neighbour reported, where it was seen',
    str_contains($html, '(its port: ' . $esc(48) . ')') && !str_contains($html, '(its port: <'));
view_t('the text list names both ends with their ports and how the link was confirmed',
    str_contains($html, '<a href="#network-device-1">core-sw</a> <span class="muted">Port 2</span>')
    && str_contains($html, '<a href="#network-device-2">ap-studio</a> <span class="muted">eth0</span>')
    && str_contains($html, 'Reported by both devices') && str_contains($html, 'Reported by core-sw'));
view_t('a device with no link check says so in the list and on its box',
    str_contains($html, '<a href="#network-device-4">printer</a> <span class="muted">No link check yet</span>'));
view_t('the page offers the diagram data from the read-only endpoint',
    str_contains($html, 'href="network_topology.php?id=30" download="network-diagram-30.json"'));

// Layout: deterministic, every box inside the drawing, no two boxes overlapping.
foreach (['wide' => MP_TOPOLOGY_VIEW_WIDE, 'narrow' => MP_TOPOLOGY_VIEW_NARROW] as $name => $view) {
    $layout = snmp_topology_layout($links, $view);
    $inside = true; $overlap = false;
    foreach ($layout['nodes'] as $i => $a) {
        if ($a['x'] < 0 || $a['y'] < 0 || $a['x'] + $a['w'] > $layout['width'] || $a['y'] + $a['h'] > $layout['height']) $inside = false;
        foreach ($layout['nodes'] as $j => $b) {
            if ($j <= $i) continue;
            if ($a['x'] < $b['x'] + $b['w'] && $b['x'] < $a['x'] + $a['w'] && $a['y'] < $b['y'] + $b['h'] && $b['y'] < $a['y'] + $a['h']) $overlap = true;
        }
    }
    view_t("$name layout keeps every box inside the drawing without overlaps", $inside && !$overlap && count($layout['nodes']) === 6);
    view_t("$name layout is deterministic", $layout === snmp_topology_layout($links, $view));
    view_t("$name layout draws one line per link and a tether per sighting",
        count($layout['edges']) === 3 && count($layout['tethers']) === 1);
}
$wide = snmp_topology_layout($links, MP_TOPOLOGY_VIEW_WIDE);
$rowOf = []; $colOf = [];
foreach ($wide['nodes'] as $n) { $rowOf[$n['id']] = $n['y']; $colOf[$n['id']] = $n['x']; }
$gatewayId = array_values(array_filter(array_keys($rowOf), static fn($k) => $k[0] === 'u'))[0];
view_t('the best-connected device leads, its neighbours sit a row below and unlinked devices last',
    $rowOf['d1'] < $rowOf['d2'] && $rowOf['d2'] === $rowOf['d3'] && $rowOf['d2'] === $rowOf['d5']
    && $rowOf['d4'] > $rowOf['d2'] && max($rowOf) === $rowOf['d4']);
view_t('an unmanaged neighbour sits right beside the device that saw it when the row has room',
    $rowOf[$gatewayId] === $rowOf['d1'] && $colOf[$gatewayId] === $colOf['d1'] + MP_TOPOLOGY_VIEW_WIDE['node_w'] + MP_TOPOLOGY_VIEW_WIDE['gap_x']);
// A link that would pass through another box bends around it.
$chain = snmp_topology_build([$device(1, 'a'), $device(2, 'b'), $device(3, 'c'), $device(4, 'd'), $device(5, 'e')],
    ['schema_available' => true, 'devices' => [
        1 => $run('completed', [$neighbor('p2', '000000000002', 'x', 2, 'b'), $neighbor('p3', '000000000003', 'x', 3, 'c'),
            $neighbor('p4', '000000000004', 'x', 4, 'd'), $neighbor('p5', '000000000005', 'x', 5, 'e')]),
    ]], $noIf, [1], $now);
$narrowChain = snmp_topology_layout($chain, MP_TOPOLOGY_VIEW_NARROW);
$boxesOf = [];
foreach ($narrowChain['nodes'] as $n) $boxesOf[$n['id']] = $n;
$clear = true;
foreach ($narrowChain['edges'] as $edge) {
    if ($edge['over'] === true) continue;   // drawn above the boxes with a halo instead
    for ($i = 1; $i < 32; $i++) {
        $t = $i / 32;
        $cx = $edge['cx'] ?? null; $cy = $edge['cy'] ?? null;
        $x = $cx === null ? $edge['x1'] + ($edge['x2'] - $edge['x1']) * $t : (1 - $t) ** 2 * $edge['x1'] + 2 * (1 - $t) * $t * $cx + $t ** 2 * $edge['x2'];
        $y = $cy === null ? $edge['y1'] + ($edge['y2'] - $edge['y1']) * $t : (1 - $t) ** 2 * $edge['y1'] + 2 * (1 - $t) * $t * $cy + $t ** 2 * $edge['y2'];
        foreach ($boxesOf as $id => $b) {
            if ($id === $edge['from'] || $id === $edge['to']) continue;
            if ($x > $b['x'] && $x < $b['x'] + $b['w'] && $y > $b['y'] && $y < $b['y'] + $b['h']) $clear = false;
        }
    }
}
view_t('a link that would pass through another box bends around it, or is drawn above it (wrapped narrow rows)',
    $clear && array_filter($narrowChain['edges'], static fn(array $e): bool => $e['cx'] !== null || $e['over']) !== []);
$wideChain = snmp_topology_layout($chain, MP_TOPOLOGY_VIEW_WIDE);
view_t('with room, every link is a straight line under the boxes',
    array_filter($wideChain['edges'], static fn(array $e): bool => $e['cx'] !== null || $e['over']) === []);
$overHtml = (static function () use ($narrowChain): string { ob_start(); render_snmp_topology_svg($narrowChain, 'narrow', 't'); return (string)ob_get_clean(); })();
view_t('a line drawn above the boxes comes after them with a halo',
    !in_array(true, array_column($narrowChain['edges'], 'over'), true)
    || (str_contains($overHtml, 'network-topology-edges is-over') && strpos($overHtml, 'is-over') > strpos($overHtml, 'network-topology-nodes')
        && str_contains($overHtml, 'network-topology-halo')));

// Honest empty states: no drawing, the shared plain words, and the per-device check list.
$unsupported = snmp_topology_build([$device(1, 'rpm-a'), $device(2, 'rpm-b')],
    ['schema_available' => true, 'devices' => [1 => $run('failed', [], 'unsupported'), 2 => $run('failed', [], 'unsupported')]], $noIf, [1, 2], $now);
$u = view_render($unsupported);
view_t('LLDP unsupported shows the plain message and no drawing',
    !str_contains($u, '<svg') && str_contains($u, 'These devices don’t report LLDP links')
    && str_contains($u, 'The map can come from UniFi, or from a switch that reports its LLDP neighbours over SNMP.')
    && str_contains($u, 'Doesn’t report its LLDP neighbours over SNMP'));
$empty = snmp_topology_build([$device(1, 'a'), $device(2, 'b')],
    ['schema_available' => true, 'devices' => [1 => $run('completed'), 2 => $run('completed')]], $noIf, [1, 2], $now);
$n = view_render($empty);
view_t('complete checks with no shared links say "turn on LLDP on the switch" and draw nothing',
    !str_contains($n, '<svg') && str_contains($n, 'Link mapping is on but these devices don’t share links yet — turn on LLDP on the switch.')
    && str_contains($n, 'Checked moments ago · 0 neighbours'));
$off = snmp_topology_build([$device(1, 'a')], ['schema_available' => true, 'devices' => [1 => $run('completed')]], $noIf, [], $now);
view_t('a device whose link mapping is off says so, and the message never claims it is on',
    str_contains(view_render($off), 'link mapping off for this device') && !str_contains(view_render($off), 'Link mapping is on'));
$unavailable = snmp_topology_build([$device(1, 'a')], ['schema_available' => false, 'devices' => []], $noIf, [], $now);
$x = view_render($unavailable);
view_t('a missing schema says unavailable and offers no data download',
    str_contains($x, 'Network diagram unavailable') && !str_contains($x, 'network_topology.php'));
view_t('nothing renders without a model', view_render(null) === '');

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
