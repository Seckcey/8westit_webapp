<?php
/**
 * The drawn network diagram for one client's network page: plain SVG, rendered on the server.
 *
 * No script, canvas or outside library draws it. snmp_topology_layout() is a pure, deterministic grid
 * layout (devices in rows by link distance, unmanaged neighbours below them), so the same model always
 * draws the same picture, and Westy can reuse the layout. Each device is a link to its details on the
 * page, so the diagram works from the keyboard. A text list beside it says the same thing for screen
 * readers and anyone who prefers words. The page draws two sizes: a wide one, and a narrow one that
 * stays readable at phone width (CSS shows one). Colours are the app's light and dark tokens.
 *
 * Every string shown came from the model. Device-supplied strings there are already cleaned. Here
 * they are escaped with e(), because they stay untrusted.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_network_topology.php';

const MP_TOPOLOGY_VIEW_WIDE = ['columns' => 4, 'node_w' => 184, 'node_h' => 66, 'gap_x' => 44, 'gap_y' => 86,
    'pad' => 24, 'name_chars' => 22, 'line_chars' => 26, 'port_chars' => 16];
const MP_TOPOLOGY_VIEW_NARROW = ['columns' => 2, 'node_w' => 144, 'node_h' => 66, 'gap_x' => 20, 'gap_y' => 86,
    'pad' => 24, 'name_chars' => 16, 'line_chars' => 19, 'port_chars' => 12];

function snmp_topology_clip(string $text, int $max): string
{
    return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, max(1, $max - 1))) . '…';
}

/** A short, plain note for one node: what a reader most needs to know about it. @return array{note:string,tone:string} */
function snmp_topology_node_note(array $node): array
{
    if (($node['kind'] ?? '') === 'unmanaged') {
        return ['note' => ($node['state'] ?? '') === 'missing' ? 'Not saved · no longer seen' : 'Not saved in Milepost', 'tone' => 'unmanaged'];
    }
    $lldp = is_array($node['lldp'] ?? null) ? $node['lldp'] : [];
    if (($node['retired'] ?? false) === true) return ['note' => 'Retired', 'tone' => 'muted'];
    if (($lldp['status'] ?? '') === 'failed') {
        return ['note' => ($lldp['failure_code'] ?? '') === 'unsupported' ? 'No LLDP over SNMP' : 'Link check failed', 'tone' => 'warn'];
    }
    if (($lldp['status'] ?? 'not_run') === 'not_run') return ['note' => 'No link check yet', 'tone' => 'muted'];
    if (($lldp['stale'] ?? false) === true) return ['note' => 'Links may be out of date', 'tone' => 'warn'];
    $ports = is_array($node['ports'] ?? null) ? $node['ports'] : null;
    if ($ports !== null && (int)$ports['present'] > 0) {
        return ['note' => (int)$ports['up'] . ' of ' . (int)$ports['present'] . ' ports up', 'tone' => 'ok'];
    }
    return ['note' => '', 'tone' => 'ok'];
}

/**
 * Pure grid layout of the diagram model. Coordinates are in SVG user units.
 * @param array<string,int> $view MP_TOPOLOGY_VIEW_WIDE or MP_TOPOLOGY_VIEW_NARROW
 * @return array{width:int,height:int,nodes:list<array<string,mixed>>,edges:list<array<string,mixed>>,tethers:list<array<string,mixed>>}
 */
function snmp_topology_layout(array $model, array $view): array
{
    $columns = max(1, (int)$view['columns']);
    $w = (int)$view['node_w']; $h = (int)$view['node_h'];
    $gx = (int)$view['gap_x']; $gy = (int)$view['gap_y']; $pad = (int)$view['pad'];
    $byId = []; $managed = []; $unmanaged = [];
    foreach (is_array($model['nodes'] ?? null) ? $model['nodes'] : [] as $node) {
        if (!is_array($node) || !is_string($node['id'] ?? null)) continue;
        $byId[$node['id']] = $node;
        if (($node['kind'] ?? '') === 'unmanaged') $unmanaged[] = $node['id']; else $managed[] = $node['id'];
    }
    $edges = [];
    $adjacent = array_fill_keys($managed, []);
    foreach (is_array($model['edges'] ?? null) ? $model['edges'] : [] as $edge) {
        if (!is_array($edge) || !isset($adjacent[$edge['from'] ?? ''], $adjacent[$edge['to'] ?? ''])) continue;
        $edges[] = $edge;
        $adjacent[$edge['from']][$edge['to']] = true;
        $adjacent[$edge['to']][$edge['from']] = true;
    }

    // Rows: each connected group of devices in breadth-first layers from its best-connected device,
    // then devices with no link, then unmanaged neighbours. Every row wraps at the column count.
    $layers = [];
    $placed = [];
    while (true) {
        $root = null;
        foreach ($managed as $id) {
            if (isset($placed[$id]) || $adjacent[$id] === []) continue;
            if ($root === null || count($adjacent[$id]) > count($adjacent[$root])) $root = $id;
        }
        if ($root === null) break;
        $frontier = [$root];
        $placed[$root] = true;
        while ($frontier !== []) {
            $layers[] = $frontier;
            $next = [];
            foreach ($frontier as $id) {
                foreach ($managed as $candidate) {
                    if (isset($adjacent[$id][$candidate]) && !isset($placed[$candidate])) {
                        $placed[$candidate] = true;
                        $next[] = $candidate;
                    }
                }
            }
            $frontier = $next;
        }
    }
    $alone = array_values(array_filter($managed, static fn(string $id): bool => !isset($placed[$id])));
    if ($alone !== []) $layers[] = $alone;
    $managedOrder = array_flip(array_merge(...($layers === [] ? [[]] : $layers)));
    usort($unmanaged, static function (string $a, string $b) use ($byId, $managedOrder): int {
        $first = static fn(string $id): int => $managedOrder[$byId[$id]['seen_by'][0]['node'] ?? ''] ?? PHP_INT_MAX;
        return [$first($a), $byId[$a]['name'], $a] <=> [$first($b), $byId[$b]['name'], $b];
    });
    // An unmanaged neighbour sits right after the device that first saw it when that row has room, so
    // its dotted line stays short. The rest get a row of their own, above the devices with no links.
    $leftover = [];
    foreach ($unmanaged as $id) {
        $observer = (string)($byId[$id]['seen_by'][0]['node'] ?? '');
        $inserted = false;
        foreach ($layers as $index => $layer) {
            $at = array_search($observer, $layer, true);
            if ($at === false) continue;
            if (count($layer) < $columns) {
                $position = $at + 1;
                while ($position < count($layer) && ($byId[$layer[$position]]['kind'] ?? '') === 'unmanaged') $position++;
                array_splice($layers[$index], $position, 0, [$id]);
                $inserted = true;
            }
            break;
        }
        if (!$inserted) $leftover[] = $id;
    }
    if ($leftover !== []) {
        if ($alone !== []) array_splice($layers, count($layers) - 1, 0, [$leftover]);
        else $layers[] = $leftover;
    }

    $rows = [];
    foreach ($layers as $layer) foreach (array_chunk($layer, $columns) as $chunk) $rows[] = $chunk;
    $inner = $columns * $w + ($columns - 1) * $gx;
    $width = 2 * $pad + $inner;
    $height = $rows === [] ? 0 : 2 * $pad + count($rows) * $h + (count($rows) - 1) * $gy;

    $nodes = [];
    $centre = [];
    foreach ($rows as $r => $row) {
        $rowWidth = count($row) * $w + (count($row) - 1) * $gx;
        $x0 = $pad + intdiv($inner - $rowWidth, 2);
        foreach ($row as $c => $id) {
            $node = $byId[$id];
            $x = $x0 + $c * ($w + $gx);
            $y = $pad + $r * ($h + $gy);
            $centre[$id] = [$x + $w / 2, $y + $h / 2];
            $note = snmp_topology_node_note($node);
            $sub = (string)($node['ip'] ?? '') !== '' ? (string)$node['ip'] : (string)($node['description'] ?? '');
            $nodes[] = [
                'id' => $id, 'kind' => (string)$node['kind'], 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h,
                'device_id' => $node['device_id'] ?? null,
                'name' => snmp_topology_clip((string)$node['name'], (int)$view['name_chars']),
                'sub' => snmp_topology_clip($sub, (int)$view['line_chars']),
                'note' => snmp_topology_clip($note['note'], (int)$view['line_chars']),
                'tone' => $note['tone'],
                'title' => trim((string)$node['name'] . ((string)($node['description'] ?? '') !== '' ? ' — ' . $node['description'] : '')),
            ];
        }
    }

    // Where a line from one box centre towards a point leaves that box, and the direction it leaves in.
    $exit = static function (array $from, array $toward) use ($w, $h): array {
        $dx = $toward[0] - $from[0]; $dy = $toward[1] - $from[1];
        $length = sqrt($dx * $dx + $dy * $dy) ?: 1.0;
        $ux = $dx / $length; $uy = $dy / $length;
        $t = min(abs($ux) > 1e-9 ? ($w / 2) / abs($ux) : INF, abs($uy) > 1e-9 ? ($h / 2) / abs($uy) : INF);
        return [$from[0] + $ux * $t, $from[1] + $uy * $t, $ux, $uy];
    };
    $boxes = [];
    foreach ($nodes as $node) $boxes[$node['id']] = [$node['x'], $node['y']];
    // True when a straight or quadratic connection would pass through a box other than its own two,
    // or leave the drawing.
    $crosses = static function (array $p0, ?array $c, array $p1, string $skipA, string $skipB) use ($boxes, $w, $h, $width, $height): bool {
        for ($i = 1; $i < 32; $i++) {
            $t = $i / 32;
            if ($c === null) { $x = $p0[0] + ($p1[0] - $p0[0]) * $t; $y = $p0[1] + ($p1[1] - $p0[1]) * $t; }
            else {
                $x = (1 - $t) ** 2 * $p0[0] + 2 * (1 - $t) * $t * $c[0] + $t ** 2 * $p1[0];
                $y = (1 - $t) ** 2 * $p0[1] + 2 * (1 - $t) * $t * $c[1] + $t ** 2 * $p1[1];
            }
            if ($x < 3 || $y < 3 || $x > $width - 3 || $y > $height - 3) return true;
            foreach ($boxes as $id => [$bx, $by]) {
                if ($id === $skipA || $id === $skipB) continue;
                if ($x > $bx - 8 && $x < $bx + $w + 8 && $y > $by - 8 && $y < $by + $h + 8) return true;
            }
        }
        return false;
    };
    // A straight line when nothing is in the way; otherwise the gentlest bend that clears every box.
    // Parallel links between the same two devices always bow apart.
    $round = static fn(float $v): float => round($v, 1);
    $route = static function (string $fromId, string $toId, float $bow, float $labelAt) use ($centre, $exit, $crosses, $round): array {
        $a = $centre[$fromId]; $b = $centre[$toId];
        $length = sqrt(($b[0] - $a[0]) ** 2 + ($b[1] - $a[1]) ** 2) ?: 1.0;
        $px = -($b[1] - $a[1]) / $length; $py = ($b[0] - $a[0]) / $length;
        $mid = [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2];
        $chosen = null;
        $fallback = null;
        foreach ([0, 50, -50, 100, -100, 160, -160, 230, -230] as $extra) {
            $offset = $bow + $extra;
            $c = abs($offset) < 0.5 ? null : [$mid[0] + $px * $offset, $mid[1] + $py * $offset];
            $start = $exit($a, $c ?? $b); $end = $exit($b, $c ?? $a);
            $fallback ??= [$start, $c, $end];
            if (!$crosses([$start[0], $start[1]], $c, [$end[0], $end[1]], $fromId, $toId)) { $chosen = [$start, $c, $end]; break; }
        }
        [$start, $c, $end] = $chosen ?? $fallback;
        $gap = sqrt(($end[0] - $start[0]) ** 2 + ($end[1] - $start[1]) ** 2);
        $at = min($labelAt, max(10.0, $gap / 3));
        $d = 'M' . $round($start[0]) . ' ' . $round($start[1])
            . ($c === null ? ' L' : ' Q' . $round($c[0]) . ' ' . $round($c[1]) . ' ') . $round($end[0]) . ' ' . $round($end[1]);
        // A line no bend can route clear is drawn above the boxes, with a halo, so it can never look
        // as if it ends at a box it only passes.
        return ['d' => $d, 'x1' => $round($start[0]), 'y1' => $round($start[1]), 'x2' => $round($end[0]), 'y2' => $round($end[1]),
            'cx' => $c === null ? null : $round($c[0]), 'cy' => $c === null ? null : $round($c[1]), 'over' => $chosen === null,
            'from_label_x' => $round($start[0] + $start[2] * $at), 'from_label_y' => $round($start[1] + $start[3] * $at + 4),
            'to_label_x' => $round($end[0] + $end[2] * $at), 'to_label_y' => $round($end[1] + $end[3] * $at + 4)];
    };
    $pairCount = []; $pairSeen = [];
    foreach ($edges as $edge) {
        $pair = $edge['from'] . '|' . $edge['to'];
        $pairCount[$pair] = ($pairCount[$pair] ?? 0) + 1;
    }
    $edgeOut = [];
    foreach ($edges as $edge) {
        $pair = $edge['from'] . '|' . $edge['to'];
        $index = $pairSeen[$pair] = ($pairSeen[$pair] ?? -1) + 1;
        $bow = ($index - ($pairCount[$pair] - 1) / 2) * 44;
        $edgeOut[] = $route((string)$edge['from'], (string)$edge['to'], $bow, 22.0 + 14.0 * $index) + [
            'id' => (string)$edge['id'], 'from' => (string)$edge['from'], 'to' => (string)$edge['to'],
            'state' => (string)$edge['state'], 'stale' => (bool)$edge['stale'],
            'from_label' => snmp_topology_clip((string)($edge['from_port']['label'] ?? ''), (int)$view['port_chars']),
            'to_label' => snmp_topology_clip((string)($edge['to_port']['label'] ?? ''), (int)$view['port_chars']),
        ];
    }
    $tethers = [];
    foreach ($unmanaged as $id) {
        foreach ($byId[$id]['seen_by'] ?? [] as $seen) {
            $observer = (string)($seen['node'] ?? '');
            if (!isset($centre[$observer], $centre[$id])) continue;
            $path = $route($observer, $id, 0.0, 22.0);
            $tethers[] = ['from' => $observer, 'to' => $id, 'd' => $path['d'], 'x1' => $path['x1'], 'y1' => $path['y1'],
                'x2' => $path['x2'], 'y2' => $path['y2'], 'cx' => $path['cx'], 'cy' => $path['cy'], 'over' => $path['over'],
                'state' => (string)($seen['state'] ?? 'present'),
                'label' => snmp_topology_clip((string)($seen['port'] ?? ''), (int)$view['port_chars']),
                'label_x' => $path['from_label_x'], 'label_y' => $path['from_label_y']];
        }
    }
    return ['width' => $width, 'height' => $height, 'nodes' => $nodes, 'edges' => $edgeOut, 'tethers' => $tethers];
}

function snmp_topology_iso_db(?string $iso): string
{
    return is_string($iso) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $iso) === 1
        ? str_replace(['T', 'Z'], [' ', ''], $iso) : '';
}

/** Links and dotted sightings: under the boxes normally, above them (with a halo) when $over. */
function render_snmp_topology_lines(array $layout, bool $over): void
{
    $tethers = array_filter($layout['tethers'], static fn(array $t): bool => ($t['over'] ?? false) === $over);
    $edges = array_filter($layout['edges'], static fn(array $edge): bool => ($edge['over'] ?? false) === $over);
    if ($tethers === [] && $edges === []) return;
    ?>
      <g class="network-topology-edges<?= $over ? ' is-over' : '' ?>" aria-hidden="true">
      <?php foreach ($tethers as $t): ?>
        <?php if ($over): ?><path class="network-topology-halo" d="<?= e($t['d']) ?>"/><?php endif; ?>
        <path class="network-topology-tether<?= $t['state'] === 'missing' ? ' is-missing' : '' ?>" d="<?= e($t['d']) ?>"/>
      <?php endforeach; ?>
      <?php foreach ($edges as $edge): ?>
        <?php if ($over): ?><path class="network-topology-halo" d="<?= e($edge['d']) ?>"/><?php endif; ?>
        <path class="network-topology-edge is-<?= $edge['state'] === 'missing' ? 'missing' : 'present' ?><?= $edge['stale'] ? ' is-stale' : '' ?>" d="<?= e($edge['d']) ?>"/>
      <?php endforeach; ?>
      </g>
    <?php
}

function render_snmp_topology_svg(array $layout, string $variant, string $label): void
{
    if ($layout['nodes'] === []) return;
    $titleId = 'network-topology-svg-title-' . $variant;
    ?>
    <svg class="network-topology-svg is-<?= e($variant) ?>" viewBox="0 0 <?= (int)$layout['width'] ?> <?= (int)$layout['height'] ?>" role="group" aria-labelledby="<?= e($titleId) ?>" xmlns="http://www.w3.org/2000/svg">
      <title id="<?= e($titleId) ?>"><?= e($label) ?></title>
      <?php render_snmp_topology_lines($layout, false); ?>
      <g class="network-topology-nodes">
      <?php foreach ($layout['nodes'] as $node):
        $tx = $node['x'] + 12; $managed = $node['kind'] === 'managed';
        $aria = $node['name'] . ($node['sub'] !== '' ? ', ' . $node['sub'] : '') . ($node['note'] !== '' ? ', ' . $node['note'] : '');
        if ($managed): ?>
        <a class="network-topology-node is-<?= e($node['tone']) ?>" href="#network-device-<?= (int)$node['device_id'] ?>" aria-label="<?= e($aria) ?>">
        <?php else: ?>
        <g class="network-topology-node is-unmanaged" role="img" aria-label="<?= e('Unmanaged neighbour: ' . $aria) ?>">
        <?php endif; ?>
          <title><?= e($node['title']) ?></title>
          <rect class="network-topology-node-box" x="<?= (int)$node['x'] ?>" y="<?= (int)$node['y'] ?>" width="<?= (int)$node['w'] ?>" height="<?= (int)$node['h'] ?>" rx="10"/>
          <text class="network-topology-node-name" x="<?= $tx ?>" y="<?= (int)$node['y'] + 22 ?>"><?= e($node['name']) ?></text>
          <?php if ($node['sub'] !== ''): ?><text class="network-topology-node-sub" x="<?= $tx ?>" y="<?= (int)$node['y'] + 39 ?>"><?= e($node['sub']) ?></text><?php endif; ?>
          <?php if ($node['note'] !== ''): ?><text class="network-topology-node-note" x="<?= $tx ?>" y="<?= (int)$node['y'] + 55 ?>"><?= e($node['note']) ?></text><?php endif; ?>
        <?= $managed ? '</a>' : '</g>' ?>
      <?php endforeach; ?>
      </g>
      <?php render_snmp_topology_lines($layout, true); ?>
      <g class="network-topology-ports" aria-hidden="true">
      <?php foreach ($layout['edges'] as $edge): ?>
        <?php if ($edge['from_label'] !== ''): ?><text class="network-topology-port" x="<?= $edge['from_label_x'] ?>" y="<?= $edge['from_label_y'] ?>" text-anchor="middle"><?= e($edge['from_label']) ?></text><?php endif; ?>
        <?php if ($edge['to_label'] !== ''): ?><text class="network-topology-port" x="<?= $edge['to_label_x'] ?>" y="<?= $edge['to_label_y'] ?>" text-anchor="middle"><?= e($edge['to_label']) ?></text><?php endif; ?>
      <?php endforeach; ?>
      <?php foreach ($layout['tethers'] as $t): ?>
        <?php if ($t['label'] !== ''): ?><text class="network-topology-port is-tether" x="<?= $t['label_x'] ?>" y="<?= $t['label_y'] ?>" text-anchor="middle"><?= e($t['label']) ?></text><?php endif; ?>
      <?php endforeach; ?>
      </g>
    </svg>
    <?php
}

/** The network diagram card: honest state, the drawing, and the same facts as a list. */
function render_snmp_client_topology(?array $model, int $clientId): void
{
    if ($model === null || !is_array($model['nodes'] ?? null)) return;
    $state = (string)($model['state'] ?? 'unavailable');
    $message = snmp_topology_state_message($state, ($model['link_mapping_on'] ?? false) === true);
    $names = [];
    foreach ($model['nodes'] as $node) $names[(string)$node['id']] = (string)$node['name'];
    $managed = array_values(array_filter($model['nodes'], static fn(array $n): bool => ($n['kind'] ?? '') === 'managed'));
    $unmanaged = array_values(array_filter($model['nodes'], static fn(array $n): bool => ($n['kind'] ?? '') === 'unmanaged'));
    $edges = is_array($model['edges'] ?? null) ? $model['edges'] : [];
    $draw = $edges !== [] || $unmanaged !== [];
    $linkCount = count($edges);
    $label = 'Network diagram: ' . count($managed) . ' saved ' . (count($managed) === 1 ? 'device' : 'devices') . ', '
        . $linkCount . ' ' . ($linkCount === 1 ? 'link' : 'links')
        . ($unmanaged !== [] ? ', ' . count($unmanaged) . ' unmanaged ' . (count($unmanaged) === 1 ? 'neighbour' : 'neighbours') : '');
    $deviceLink = static function (string $nodeId) use ($names): string {
        $id = (int)substr($nodeId, 1);
        return '<a href="#network-device-' . $id . '">' . e($names[$nodeId] ?? ('Device ' . $id)) . '</a>';
    };
    ?>
    <section class="card network-topology-card" id="network-diagram" aria-labelledby="network-topology-title" data-network-topology-state="<?= e($state) ?>">
      <div class="card-head"><div><h3 id="network-topology-title">Network diagram</h3><p class="muted small">Saved devices and the links they report over LLDP. Only exact matches between saved devices are drawn as links. Select a device to see its details.</p></div>
        <?php if ($clientId > 0 && $state !== 'unavailable'): ?><a class="btn-sm btn-ghost" href="network_topology.php?id=<?= $clientId ?>" download="network-diagram-<?= $clientId ?>.json">Download diagram data</a><?php endif; ?></div>
      <?php if ($state !== 'links'): ?>
        <div class="mp-panel is-info network-topology-empty" role="status"><div class="mp-panel-title"><?= e($message['title']) ?></div><p><?= e($message['body']) ?></p></div>
      <?php endif; ?>
      <?php if ($draw): ?>
        <figure class="network-topology-figure">
          <?php render_snmp_topology_svg(snmp_topology_layout($model, MP_TOPOLOGY_VIEW_WIDE), 'wide', $label); ?>
          <?php render_snmp_topology_svg(snmp_topology_layout($model, MP_TOPOLOGY_VIEW_NARROW), 'narrow', $label); ?>
          <figcaption class="network-topology-legend">
            <span class="is-present">Link</span>
            <span class="is-stale">Not confirmed in 3 hours</span>
            <span class="is-missing">Gone from the latest check</span>
            <?php if ($unmanaged !== []): ?><span class="is-tether">Seen by a saved device, not saved in Milepost</span><?php endif; ?>
          </figcaption>
        </figure>
      <?php endif; ?>
      <div class="network-topology-list">
        <?php if ($edges !== []): ?>
          <h4>Links</h4>
          <ul>
          <?php foreach ($edges as $edge):
            $stateLabel = $edge['state'] === 'missing' ? 'Gone from the latest check' : ($edge['stale'] ? 'Not confirmed in 3 hours' : 'Present');
            $stateClass = $edge['state'] === 'missing' ? 'network-status-muted' : ($edge['stale'] ? 'network-status-warn' : 'network-status-ok');?>
            <li><span class="network-topology-end"><?= $deviceLink((string)$edge['from']) ?> <span class="muted"><?= e((string)$edge['from_port']['label']) ?></span></span><span aria-hidden="true">↔</span><span class="sr-only">linked to</span><span class="network-topology-end"><?= $deviceLink((string)$edge['to']) ?> <span class="muted"><?= e((string)$edge['to_port']['label']) ?></span></span>
              <span class="<?= $stateClass ?>"><?= e($stateLabel) ?></span><span class="muted small"><?= $edge['confirmed_both_ends'] ? 'Reported by both devices' : 'Reported by ' . e($names[(string)($edge['reported_by'][0] ?? '')] ?? 'one device') ?></span></li>
          <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($unmanaged !== []): ?>
          <h4>Unmanaged neighbours</h4>
          <p class="muted small">These answer LLDP but are not saved devices of this client. The diagram shows them with a dotted line to the device that saw them, never as a saved link.</p>
          <ul>
          <?php foreach ($unmanaged as $node): ?>
            <li><strong><?= e((string)$node['name']) ?></strong><?php if ((string)$node['description'] !== ''): ?> <span class="muted small"><?= e((string)$node['description']) ?></span><?php endif; ?>
              <?php foreach ($node['seen_by'] as $seen): ?><span class="network-topology-seen">Seen by <?= $deviceLink((string)$seen['node']) ?> on <?= e((string)$seen['port']) ?><?= (string)$seen['remote_port'] !== '' ? ' (its port: ' . e((string)$seen['remote_port']) . ')' : '' ?><?= $seen['state'] === 'missing' ? ' · gone from the latest check' : ($seen['stale'] ? ' · not confirmed in 3 hours' : '') ?></span><?php endforeach; ?></li>
          <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($state !== 'unavailable') render_snmp_topology_device_checks($model); ?>
        <?php if (($model['truncated'] ?? false) === true): ?><p class="muted small">This diagram shows the first 64 devices, 48 unmanaged neighbours and 128 links.</p><?php endif; ?>
      </div>
    </section>
    <?php
}

/** Each saved device's latest link-mapping check, in words. Shared by the SNMP diagram and the automatic map. */
function render_snmp_topology_device_checks(?array $model): void
{
    $managed = array_values(array_filter(is_array($model['nodes'] ?? null) ? $model['nodes'] : [],
        static fn($n): bool => is_array($n) && ($n['kind'] ?? '') === 'managed'));
    if ($managed === []) return;
    $deviceLink = static fn(array $node): string => '<a href="#network-device-' . (int)$node['device_id'] . '">' . e((string)$node['name']) . '</a>';
    ?>
          <h4>Link mapping on each device</h4>
          <ul>
          <?php foreach ($managed as $node):
            $lldp = $node['lldp']; $note = snmp_topology_node_note($node);
            $observed = snmp_topology_iso_db($lldp['observed_at'] ?? null); $checked = snmp_topology_iso_db($lldp['checked_at'] ?? null);
            $words = match ((string)$lldp['status']) {
                'completed' => 'Checked ' . ($observed !== '' && function_exists('time_ago') ? time_ago($observed) : 'recently') . ' · ' . (int)$lldp['neighbors_present'] . ' ' . ((int)$lldp['neighbors_present'] === 1 ? 'neighbour' : 'neighbours'),
                'failed' => ($lldp['failure_code'] === 'unsupported' ? 'Doesn’t report its LLDP neighbours over SNMP' : 'The latest check did not complete') . ($checked !== '' && function_exists('time_ago') ? ' (' . time_ago($checked) . ')' : ''),
                'running' => 'A check is running now',
                'cancelled' => 'The latest check was cancelled',
                default => 'No link check yet',
            };?>
            <li><?= $deviceLink($node) ?> <span class="<?= $note['tone'] === 'warn' ? 'network-status-warn' : 'muted' ?>"><?= e($words) ?></span><?= ($lldp['collection_on'] ?? false) ? '' : ' <span class="muted small">· link mapping off for this device</span>' ?></li>
          <?php endforeach; ?>
          </ul>
    <?php
}
