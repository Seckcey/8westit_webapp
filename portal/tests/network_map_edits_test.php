<?php
/**
 * Pure tests for administrators' network map edits (network_map_edits.php) and the editor the map
 * card draws (network_map_presentation.php): every action is validated against the saved map,
 * edits survive any rebuild because they are applied when the map is shown, and every form carries
 * the CSRF token and the map version.
 *
 *   php portal/tests/network_map_edits_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = sys_get_temp_dir() . '/mp-network-map-edits-' . bin2hex(random_bytes(6));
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
    'snmp_lldp_topology.php','snmp_client_secrets.php','snmp_network_topology.php','snmp_topology_presentation.php',
    'network_map_types.php','network_map_build.php','network_map_edits.php','network_map_presentation.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $fixture . '/lib/' . $file)) { fwrite(STDERR, "fixture copy failed\n"); exit(2); }
}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function time_ago(string $at): string { return 'moments ago'; }
require $fixture . '/lib/network_map_presentation.php';

$pass = 0; $fail = 0;
function nme_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
function nme_refused(callable $fn, ?int $status = null): bool
{
    try { $fn(); return false; }
    catch (NetworkMapEditRefused $e) { return $status === null || $e->status === $status; }
}

$now = 1794500000;
$node = static fn(string $key, string $type, string $name, array $replace = []): array => array_replace(['key' => $key, 'aliases' => [$key], 'type' => $type,
    'name' => $name, 'detail' => '', 'ip' => '', 'mac' => '', 'status' => '', 'sources' => ['agent'], 'refs' => [], 'state' => 'present',
    'first_seen_at' => '2026-11-01T08:00:00Z', 'last_seen_at' => '2026-11-12T17:59:00Z', 'clients' => null], $replace);
$link = static fn(string $key, string $from, string $to, string $class, array $replace = []): array => array_replace(['key' => $key, 'from' => $from, 'to' => $to,
    'class' => $class, 'sources' => [$class === 'inferred' ? 'subnet' : 'unifi_uplink'], 'state' => 'present', 'medium' => '', 'from_port' => '', 'to_port' => '',
    'parent' => $to, 'basis' => $class === 'inferred' ? 'Same subnet (10.0.0.0/24) as the gateway the network scan found.' : '', 'last_seen_at' => null], $replace);
$map = ['version' => 1, 'state' => 'links', 'truncated' => false, 'changes' => [], 'sources' => [], 'counts' => ['nodes' => 4, 'not_seen' => 1, 'links' => 3, 'inferred' => 1],
    'nodes' => [
        $node('unifi:gw', 'gateway', 'RPM', ['aliases' => ['unifi:gw', 'mac:aa:00:00:00:00:01', 'lan:1']]),
        $node('unifi:ap', 'access_point', 'Shop AP', ['aliases' => ['unifi:ap', 'snmp:1000']]),
        $node('agent:7', 'computer', 'FRONT-DESK'),
        $node('agent:8', 'computer', 'BACK-OFFICE'),
        $node('agent:55', 'computer', 'OLD-PC', ['state' => 'not_seen']),
    ],
    'links' => [$link('kUp', 'unifi:ap', 'unifi:gw', 'confirmed'), $link('kInf', 'agent:7', 'unifi:gw', 'inferred'), $link('kRep', 'agent:8', 'unifi:ap', 'reported', ['sources' => ['unifi_client']]),
        $link('kOld', 'agent:55', 'unifi:ap', 'reported', ['state' => 'missing'])]];
$edit = static fn(string $kind, string $subject, array $value): array => ['kind' => $kind, 'subject' => $subject, 'value' => $value, 'revision' => 1, 'updated_by' => 1, 'updated_at' => '2026-11-12 10:00:00'];
$plan = static fn(string $action, array $input, array $edits = [], array $positions = []): array => network_map_edit_plan($map, $edits, $action, $input, $now, $positions, static fn(int $n): string => str_repeat("\xab", $n));

// ── every action is validated against the saved map ──
nme_t('an unknown action is refused', nme_refused(fn() => $plan('delete_everything', [])));
nme_t('rename stores the cleaned name under the device\'s current key, even when addressed by an alias',
    $plan('rename', ['node' => 'snmp:1000', 'label' => "  Shop\u{202E} AP\x07 (barn)  "]) === [['op' => 'set', 'kind' => 'node_label', 'subject' => 'unifi:ap', 'value' => ['label' => 'Shop AP (barn)']]]);
nme_t('an empty name goes back to the automatic name', $plan('rename', ['node' => 'agent:7', 'label' => '  '])[0]['op'] === 'delete');
nme_t('a name longer than 64 characters is refused, not cut', nme_refused(fn() => $plan('rename', ['node' => 'agent:7', 'label' => str_repeat('x', 65)])));
nme_t('a device that is not on this map is refused', nme_refused(fn() => $plan('rename', ['node' => 'agent:999', 'label' => 'x']))
    && nme_refused(fn() => $plan('hide', ['node' => ['agent:7']])) && nme_refused(fn() => $plan('hide', [])));
nme_t('a device type must come from the shared list', nme_refused(fn() => $plan('set_type', ['node' => 'agent:7', 'type' => 'toaster']))
    && $plan('set_type', ['node' => 'agent:7', 'type' => 'phone_tablet'])[0]['value'] === ['type' => 'phone_tablet']
    && $plan('set_type', ['node' => 'agent:7', 'type' => 'auto'])[0]['op'] === 'delete');
nme_t('only an inferred link can be confirmed or rejected', nme_refused(fn() => $plan('reject_link', ['link' => 'kUp']))
    && nme_refused(fn() => $plan('confirm_link', ['link' => 'kRep'])) && nme_refused(fn() => $plan('confirm_link', ['link' => 'kNope']))
    && $plan('reject_link', ['link' => 'kInf'])[0] === ['op' => 'set', 'kind' => 'link_decision', 'subject' => 'kInf', 'value' => ['decision' => 'reject']]);
nme_t('undo needs an existing decision, unhide an existing hidden device', nme_refused(fn() => $plan('undo_link', ['link' => 'kInf']))
    && nme_refused(fn() => $plan('unhide', ['node' => 'agent:7']))
    && $plan('undo_link', ['link' => 'kInf'], [$edit('link_decision', 'kInf', ['decision' => 'reject'])])[0]['op'] === 'delete');
$added = $plan('add_link', ['from' => 'agent:7', 'to' => 'lan:1', 'note' => "Patch panel <b>12</b>\u{200B}"]);
nme_t('a manual link joins two devices on the map with a cleaned note and a fresh id',
    $added === [['op' => 'set', 'kind' => 'manual_link', 'subject' => 'm' . str_repeat('ab', 8), 'value' => ['from' => 'agent:7', 'to' => 'unifi:gw', 'note' => 'Patch panel <b>12</b>']]]);
nme_t('a manual link needs two different devices that are on the map', nme_refused(fn() => $plan('add_link', ['from' => 'agent:7', 'to' => 'agent:7']))
    && nme_refused(fn() => $plan('add_link', ['from' => 'agent:7', 'to' => 'agent:404'])));
nme_t('a note longer than 200 characters is refused', nme_refused(fn() => $plan('add_link', ['from' => 'agent:7', 'to' => 'agent:8', 'note' => str_repeat('n', 201)])));
$manualEdit = $edit('manual_link', 'm0000000000000001', ['from' => 'unifi:gw', 'to' => 'agent:7', 'note' => '']);
nme_t('the same two devices cannot get a second manual link', nme_refused(fn() => $plan('add_link', ['from' => 'agent:7', 'to' => 'unifi:gw'], [$manualEdit])));
$many = [];
for ($i = 0; $i < MP_NETWORK_MAP_MAX_MANUAL_LINKS; $i++) $many[] = $edit('manual_link', sprintf('m%016x', $i), ['from' => 'x' . $i, 'to' => 'y' . $i, 'note' => '']);
nme_t('manual links are capped', nme_refused(fn() => $plan('add_link', ['from' => 'agent:7', 'to' => 'agent:8'], $many)));
nme_t('removing a manual link needs one that exists', nme_refused(fn() => $plan('remove_link', ['link' => 'm0000000000000002'], [$manualEdit]))
    && $plan('remove_link', ['link' => 'm0000000000000001'], [$manualEdit])[0]['op'] === 'delete');
nme_t('saved positions are whole numbers inside the map, for devices on it', count($plan('save_positions', ['positions' => '{"agent:7":[10,20],"snmp:1000":[400,30]}'])) === 2
    && $plan('save_positions', ['positions' => '{"snmp:1000":[400,30]}'])[0] === ['op' => 'set', 'kind' => 'node_position', 'subject' => 'unifi:ap', 'value' => ['x' => 400, 'y' => 30]]);
foreach (['{"agent:7":[10.5,20]}', '{"agent:7":[-1,20]}', '{"agent:7":[10,4001]}', '{"agent:7":[10]}', '{"agent:999":[1,1]}', '{"agent:7":{"x":1,"y":2}}', '[]', 'not json',
    json_encode(array_fill_keys(array_map(static fn(int $i): string => 'k' . $i, range(1, 300)), [1, 1]))] as $bad) {
    nme_t('a bad layout save is refused: ' . substr($bad, 0, 30), nme_refused(fn() => $plan('save_positions', ['positions' => $bad])));
}
$lock = $plan('lock', [], [$edit('node_position', 'agent:7', ['x' => 5, 'y' => 5])], ['agent:7' => [1, 1], 'unifi:gw' => [300, 20], 'agent:404' => [9, 9]]);
nme_t('locking saves where every unplaced device is drawn now, keeps placed ones, then locks',
    $lock === [['op' => 'set', 'kind' => 'node_position', 'subject' => 'unifi:gw', 'value' => ['x' => 300, 'y' => 20]],
        ['op' => 'set', 'kind' => 'layout_lock', 'subject' => '', 'value' => ['locked' => true]]]);
nme_t('mark reviewed stores the time', $plan('mark_reviewed', [])[0]['value'] === ['at' => gmdate('Y-m-d\TH:i:s\Z', $now)]);

// ── applying edits when the map is shown ──
$edits = [
    $edit('node_label', 'snmp:1000', ['label' => 'Barn AP']), $edit('node_type', 'agent:8', ['type' => 'server']), $edit('node_hidden', 'agent:55', ['hidden' => true]),
    $edit('node_position', 'agent:7', ['x' => 120, 'y' => 999999]), $edit('link_decision', 'kInf', ['decision' => 'confirm']),
    $edit('link_decision', 'kUp', ['decision' => 'reject']), $edit('manual_link', 'm00000000000000aa', ['from' => 'agent:8', 'to' => 'mac:aa:00:00:00:00:01', 'note' => "Run <i>B</i>\u{202E}"]),
    $edit('manual_link', 'm00000000000000bb', ['from' => 'agent:55', 'to' => 'agent:8', 'note' => 'to a hidden device']),
    $edit('node_label', 'agent:404', ['label' => 'Gone']), $edit('layout_lock', '', ['locked' => true]), $edit('reviewed', '', ['at' => '2026-11-10T09:00:00Z']),
    $edit('node_type', 'agent:7', ['type' => 'toaster']), $edit('manual_link', 'not-an-id', ['from' => 'agent:7', 'to' => 'agent:8']),
];
$shown = network_map_apply_edits($map, $edits);
$byKey = array_column($shown['nodes'], null, 'key');
$links = array_column($shown['links'], null, 'key');
nme_t('a person\'s name and type replace the automatic ones and keep them for "use automatic"',
    $byKey['unifi:ap']['name'] === 'Barn AP' && $byKey['unifi:ap']['auto_name'] === 'Shop AP' && $byKey['agent:8']['type'] === 'server' && $byKey['agent:8']['auto_type'] === 'computer');
nme_t('a hidden device leaves the map, with its links, and is listed to show again',
    !isset($byKey['agent:55']) && !in_array('kOld', array_column($shown['links'], 'key'), true) && $shown['edits']['hidden'][0]['subject'] === 'agent:55');
nme_t('a confirmed inferred link becomes manual and says a person confirmed it; a decision never touches a non-inferred link',
    $links['kInf']['class'] === 'manual' && $links['kInf']['confirmed_by_person'] === true && $links['kUp']['class'] === 'confirmed');
nme_t('a manual link is drawn between two shown devices with its cleaned note, and one to a hidden device is listed, not drawn',
    $links['m00000000000000aa']['class'] === 'manual' && $links['m00000000000000aa']['basis'] === 'Run <i>B</i>'
    && !isset($links['m00000000000000bb']) && count(array_filter($shown['edits']['manual'], static fn(array $m): bool => !$m['shown'])) === 1);
nme_t('positions are clamped to the map; edits for devices not on the map or with bad values do nothing',
    $byKey['agent:7']['pos'] === [120, MP_NETWORK_MAP_CANVAS_MAX] && $byKey['agent:7']['type'] === 'computer' && !isset($links['not-an-id']) && count($shown['nodes']) === 4);
nme_t('the lock and the review time are carried to the view', $shown['edits']['locked'] === true && $shown['edits']['reviewed_at'] === '2026-11-10T09:00:00Z');
$rejected = network_map_apply_edits($map, [$edit('link_decision', 'kInf', ['decision' => 'reject'])]);
nme_t('a rejected inferred link is not drawn and is listed to undo, and the counts follow',
    !in_array('kInf', array_column($rejected['links'], 'key'), true) && $rejected['edits']['rejected'][0]['key'] === 'kInf' && $rejected['counts']['inferred'] === 0);
nme_t('applying edits never adds a device the saved map lacks',
    array_diff(array_column($shown['nodes'], 'key'), array_column($map['nodes'], 'key')) === []);

// ── the editor in the card ──
$current = ['state' => 'ready', 'map' => $map, 'map_version' => 7, 'built_at' => '2026-11-12 17:59:00', 'created_at' => '2026-11-01 08:00:00'];
ob_start(); render_network_map_card($current, null, 30, $edits, 'csrf-token-1'); $html = (string)ob_get_clean();
$forms = preg_match_all('/<form method="post" action="network_map_edit\.php"/', $html);
nme_t('every editor form posts to the edit endpoint with the CSRF token, the client and the map version',
    $forms > 8 && $forms === substr_count($html, 'name="csrf" value="csrf-token-1"') && $forms === substr_count($html, 'name="client_id" value="30"')
    && $forms === substr_count($html, 'name="map_version" value="7"'));
$actions = [];
preg_match_all('/name="action" value="([a-z_]+)"/', $html, $m);
foreach ($m[1] as $a) $actions[$a] = true;
nme_t('the editor offers only allowed actions', array_diff(array_keys($actions), MP_NETWORK_MAP_EDIT_ACTIONS) === []
    && isset($actions['rename'], $actions['set_type'], $actions['hide'], $actions['unhide'], $actions['undo_link'], $actions['remove_link'], $actions['add_link'], $actions['mark_reviewed'], $actions['unlock'], $actions['save_positions']));
nme_t('a person\'s note and names are escaped in the editor', str_contains($html, 'Run &lt;i&gt;B&lt;/i&gt;') && !str_contains($html, '<i>B</i>'));
nme_t('the wide drawing is draggable and carries each device\'s key and position; the narrow one is not',
    substr_count($html, 'data-nm-editable="1"') === 1 && str_contains($html, 'data-nm-key="agent:7" data-nm-x="120" data-nm-y="' . MP_NETWORK_MAP_CANVAS_MAX . '"'));
nme_t('the layout script loads only with the editor, from this site, versioned', substr_count($html, '<script src="assets/js/network_map.js?v=') === 1);
ob_start(); render_network_map_card($current, null, 30, $edits, null); $readOnly = (string)ob_get_clean();
nme_t('without a CSRF token the card draws the edited map but no editor and no script',
    !str_contains($readOnly, 'network_map_edit.php') && !str_contains($readOnly, '<script') && str_contains($readOnly, 'Barn AP'));
$layout = network_map_view_layout(network_map_apply_edits($map, $edits), MP_TOPOLOGY_VIEW_WIDE, true);
$boxes = array_column($layout['nodes'], null, 'id');
nme_t('the wide layout puts a placed device exactly where it was saved and redraws its links straight',
    $boxes['agent:7']['x'] === 120 && $boxes['agent:7']['y'] === MP_NETWORK_MAP_CANVAS_MAX
    && array_filter($layout['edges'], static fn(array $e): bool => $e['cx'] !== null) === []);
$lockedOnly = network_map_apply_edits($map, [$edit('layout_lock', '', ['locked' => true]), $edit('node_position', 'unifi:gw', ['x' => 40, 'y' => 30])]);
$lockedBoxes = array_column(network_map_view_layout($lockedOnly, MP_TOPOLOGY_VIEW_WIDE, true)['nodes'], null, 'id');
nme_t('with the layout locked, unplaced devices go below the placed ones and never on top of them',
    $lockedBoxes['unifi:gw']['x'] === 40 && $lockedBoxes['unifi:gw']['y'] === 30
    && array_filter($lockedBoxes, static fn(array $b): bool => $b['id'] !== 'unifi:gw' && $b['y'] <= 30 + MP_TOPOLOGY_VIEW_WIDE['node_h']) === []);
nme_t('"lock" saves the positions the wide drawing shows', network_map_layout_positions($lockedOnly, MP_TOPOLOGY_VIEW_WIDE)['unifi:gw'] === [40, 30]);
// A person's label and a node key stay inside their attributes in the editor and the draggable drawing.
$evilLabel = '"><script>alert(1)</script>';
$evilKey = 'agent:7"><script>alert(2)</script>';
$hostile = $map;
$hostile['nodes'][2]['key'] = $evilKey; $hostile['nodes'][2]['aliases'] = [$evilKey];
$hostile['links'][1]['from'] = $evilKey;
ob_start();
render_network_map_card(['state' => 'ready', 'map' => $hostile, 'map_version' => 7, 'built_at' => '2026-11-12 17:59:00', 'created_at' => '2026-11-01 08:00:00'],
    null, 30, [$edit('node_label', $evilKey, ['label' => $evilLabel])], 'csrf-token-1');
$hostileHtml = (string)ob_get_clean();
$doc = new DOMDocument();
libxml_use_internal_errors(true);
$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $hostileHtml . '</body>');
libxml_clear_errors();
$hx = new DOMXPath($doc);
$labelInputs = array_values(array_filter(iterator_to_array($hx->query('//input[@name="label"]')), static fn(DOMElement $i): bool => $i->getAttribute('value') === $evilLabel));
$keyed = array_values(array_filter(iterator_to_array($hx->query('//a[@data-nm-key]')), static fn(DOMElement $a): bool => $a->getAttribute('data-nm-key') === $evilKey));
nme_t('a hostile label and node key become no markup in the editor or the drawing', $hx->query('//script[not(@src)]')->length === 0 && $hx->query('//script')->length === 1);
nme_t('the rename field holds the hostile label as its value, escaped', count($labelInputs) === 1);
nme_t('the draggable device holds the hostile key in data-nm-key, escaped', count($keyed) === 1);
// NEW means first seen after the last "Mark map reviewed", not after the map's first build.
$fresh = $map;
$fresh['nodes'][] = $node('agent:9', 'computer', 'NEW-LAPTOP', ['first_seen_at' => '2026-11-11T12:00:00Z']);
$render = static function (array $edits) use ($fresh): string {
    ob_start(); render_network_map_card(['state' => 'ready', 'map' => $fresh, 'map_version' => 7, 'built_at' => '2026-11-12 17:59:00', 'created_at' => '2026-11-01 08:00:00'], null, 30, $edits, 'csrf-token-1');
    return (string)ob_get_clean();
};
$beforeReview = $render([]);
$afterReview = $render([$edit('reviewed', '', ['at' => '2026-11-12T09:00:00Z'])]);
$laterDevice = $render([$edit('reviewed', '', ['at' => '2026-11-10T09:00:00Z'])]);
nme_t('a device added after the first build is NEW until the map is marked reviewed, and then it is not',
    str_contains($beforeReview, 'class="nm-badge nm-marker-new"') && !str_contains($afterReview, 'class="nm-badge nm-marker-new"') && str_contains($laterDevice, 'class="nm-badge nm-marker-new"')
    && str_contains($beforeReview, 'name="action" value="mark_reviewed"'));
nme_t('marking reviewed is a validated edit, stored per client with its time', $plan('mark_reviewed', [])
    === [['op' => 'set', 'kind' => 'reviewed', 'subject' => '', 'value' => ['at' => gmdate('Y-m-d\TH:i:s\Z', $now)]]]);
nme_t('every action has a plain done message', array_filter(MP_NETWORK_MAP_EDIT_ACTIONS, static fn(string $a): bool => network_map_edit_done($a) === 'Saved.') === []);

echo "\nnetwork map edits: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
