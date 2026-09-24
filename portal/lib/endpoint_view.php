<?php
/** Pure presentation helpers shared by endpoint workspaces. No dispatch or authorization. */
declare(strict_types=1);

function mp_endpoint_icon(string $name): string
{
    $paths = [
        'restart' => '<path d="M3 11a9 9 0 1 1 2.6 7M3 4v7h7"/>',
        'updates' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/>',
        'alerts' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
        'health' => '<path d="M2 12h5l3-8 4 16 3-8h5"/>',
        'chevron' => '<path d="m7 10 5 5 5-5"/>',
        'close' => '<path d="m6 6 12 12M6 18 18 6"/>',
        'warning' => '<path d="m12 3 10 18H2L12 3Z M12 9v5m0 3v.1"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['health']) . '</svg>';
}

function mp_endpoint_bytes(mixed $bytes): string
{
    if (!is_numeric($bytes) || $bytes < 0) return 'Not reported';
    return number_format((float)$bytes / 1073741824, 1) . ' GiB';
}

function mp_endpoint_time(?string $utc): string
{
    if (!$utc || !($epoch = strtotime($utc . ' UTC'))) return 'Time not reported';
    return '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $epoch) . '" title="' . e($utc . ' UTC') . '" data-ep-time>' . e(gmdate('M j, H:i', $epoch) . ' UTC') . '</time>';
}

function mp_endpoint_status(array $job): array
{
    $status = (string)($job['status'] ?? '');
    if ($status === 'done' && isset($job['exit_code']) && (int)$job['exit_code'] !== 0) return ['Failed', 'error'];
    return match ($status) {
        'queued' => ['Waiting for device', 'pending'],
        'running' => ['In progress', 'pending'],
        'done', 'succeeded' => ['Completed', 'ok'],
        'error', 'failed' => ['Failed', 'error'],
        'expired' => ['Timed out — result unconfirmed', 'warning'],
        'canceled', 'cancelled' => ['Canceled', 'muted'],
        default => ['Result not confirmed', 'muted'],
    };
}

function mp_endpoint_operation_label(string $operation): string
{
    return [
        'diagnostics' => 'Health check', 'services' => 'Service check', 'processes' => 'Process check',
        'logs' => 'Recent logs', 'package_scan' => 'Software check', 'command' => 'Script run',
        'service_control' => 'Service action', 'package_install' => 'Software update',
        'reboot' => 'Device restart', 'agent_update' => 'Milepost agent update',
    ][$operation] ?? 'Device action';
}

/** Old agents returned installed packages for package_scan. Never call those available updates. */
function mp_endpoint_alert_message(array $alert): string
{
    $message = (string)($alert['message'] ?? '');
    $metric = (string)($alert['metric_key'] ?? '');
    $label = ['native_swap'=>'Swap used (%)', 'native_load'=>'Processor load per core',
        'native_failed_services'=>'Failed services', 'native_reboot_required'=>'Restart required',
        'native_containers_unhealthy'=>'Unhealthy containers', 'native_pending_updates'=>'Available updates',
        'native_processes'=>'Running processes'][$metric] ?? null;
    return $label !== null && str_starts_with($message, $metric . ' ') ? $label . substr($message, strlen($metric)) : $message;
}

function mp_endpoint_result(array $job): array
{
    $output = (string)($job['output'] ?? '');
    $operation = (string)($job['operation'] ?? '');
    $result = ['title' => mp_endpoint_operation_label($operation), 'description' => '', 'columns' => [], 'rows' => [], 'kind' => 'text'];
    if (($job['status'] ?? '') !== 'done' || (int)($job['exit_code'] ?? -1) !== 0) return $result;
    $json = json_decode($output, true);
    if ($operation === 'package_scan' && is_array($json) && ($json['schema'] ?? '') === 'milepost.package_scan.v1') {
        $result['title'] = 'Available updates checked';
        $result['kind'] = 'updates';
        $result['description'] = 'Available versions from the package information saved on this device. This check does not install anything.';
        $result['columns'] = ['Package', 'Installed', 'Available'];
        $complete = ($json['complete'] ?? false) === true && is_array($json['updates'] ?? null) && array_is_list($json['updates']) && count($json['updates']) <= 500;
        foreach (array_slice(is_array($json['updates'] ?? null) ? $json['updates'] : [], 0, 500) as $row) {
            if (!is_array($row) || !is_string($row['name'] ?? null) || !is_string($row['available'] ?? null) || $row['name'] === '' || $row['available'] === '') { $complete = false; continue; }
            $result['rows'][] = [$row['name'], is_string($row['installed'] ?? null) ? $row['installed'] : 'Not installed', $row['available']];
        }
        if (!$complete) { $result['kind'] = 'partial_updates'; $result['description'] = 'The update list is incomplete. Run another check before choosing updates.'; }
        return $result;
    }
    if ($operation === 'package_scan' && (str_contains($output, '* Label:') || str_contains($output, 'No new software available.'))) {
        $result['title'] = 'Mac updates checked'; $result['kind'] = 'updates';
        $result['description'] = 'Updates reported by Apple. Installing an update may require someone at the Mac to authorize it.';
        $result['columns'] = ['Update name', 'Title', 'Available version'];
        preg_match_all('/^\s*\* Label: ([^\r\n]+)\r?\n\s*Title: (.*?), Version: ([^,\r\n]+)/m', $output, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) $result['rows'][] = [trim($match[1]),trim($match[2]),trim($match[3])];
        if (!$matches && !str_contains($output, 'No new software available.')) { $result['kind']='partial_updates'; $result['description']='Open the device response to review this software check.'; }
        return $result;
    }
    if ($operation === 'package_scan' && preg_match('/^[^\t\r\n]+\t[^\t\r\n]+\t(?:ii|rc|hi)/m', $output)) {
        $result['title'] = 'Software inventory collected';
        $result['kind'] = 'installed';
        $result['description'] = 'This agent returned installed software, not available updates. Update the Milepost agent to collect an update list.';
        $result['columns'] = ['Package', 'Installed version', 'State'];
        foreach (array_slice(preg_split('/\r?\n/', trim($output)), 0, 600) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) < 3) continue;
            $state = trim($parts[2]);
            $result['rows'][] = [$parts[0], $parts[1], str_starts_with($state, 'ii') ? 'Installed' : (str_starts_with($state, 'rc') ? 'Removed; settings retained' : $state)];
        }
    } elseif ($operation === 'services' && !str_contains($output, 'LoadState=')) {
        $result['columns'] = ['Service', 'State', 'Description'];
        foreach (array_slice(preg_split('/\r?\n/', trim($output)), 0, 500) as $line) {
            if (!preg_match('/^\s*(?:●\s*)?([\w.@:-]+\.service)\s+\S+\s+(\S+)\s+(\S+)\s*(.*)$/u', $line, $m)) continue;
            $result['rows'][] = [$m[1], ucfirst($m[3] === 'running' ? 'running' : $m[2] . ' · ' . $m[3]), $m[4]];
        }
        if (!$result['rows']) foreach (array_slice(preg_split('/\r?\n/',trim($output)),0,500) as $line) {
            if (preg_match('/^\s*(\d+|-)\s+(-?\d+)\s+([A-Za-z0-9][A-Za-z0-9_.@-]+)\s*$/D',$line,$m)) $result['rows'][]=[$m[3],$m[1]==='-'?'Not running':'Running',$m[2]==='0'?'Last exit: 0':'Last exit: '.$m[2]];
        }
        $result['kind'] = $result['rows'] ? 'services' : 'text';
    } elseif ($operation === 'processes') {
        $result['columns'] = ['Process', 'CPU', 'Memory', 'User', 'Process ID'];
        foreach (array_slice(preg_split('/\r?\n/', trim($output)), 0, 100) as $line) {
            $p = preg_split('/\s+/', trim($line), 8);
            if (count($p) !== 8 || !ctype_digit($p[0])) {
                $p=preg_split('/\s+/',trim($line),6);
                if(count($p)===6&&ctype_digit($p[0])&&is_numeric($p[2])&&is_numeric($p[3])) $result['rows'][]=[$p[5],$p[2].'%',$p[3].'%',$p[1],$p[0]];
                continue;
            }
            $result['rows'][] = [$p[7], $p[5] . '%', $p[6] . '%', $p[2], $p[0]];
        }
        $result['kind'] = $result['rows'] ? 'processes' : 'text';
    } elseif ($operation === 'diagnostics' && is_array($json)) {
        $result['description'] = 'Readings returned by this device. Collection details are available in the technical output.';
        $result['columns'] = ['Check', 'Result'];
        $uptime = 'Not available';
        if (is_string($json['uptime']??null) && preg_match('/^([0-9]{1,12})(?:\.[0-9]+)?\s/', $json['uptime'], $m)) { $seconds=(int)$m[1]; $days=intdiv($seconds,86400); $hours=intdiv($seconds%86400,3600); $uptime=$days.($days===1?' day, ':' days, ').$hours.($hours===1?' hour':' hours'); }
        $result['rows'][]=['Time since restart',$uptime];
        $loads=is_string($json['loadavg']??null)?preg_split('/\s+/',trim($json['loadavg'])):[];
        $result['rows'][]=['Processor load (1 / 5 / 15 minutes)',count($loads)>=3&&is_numeric($loads[0])&&is_numeric($loads[1])&&is_numeric($loads[2])?implode(' / ',array_slice($loads,0,3)):'Not available'];
        $memory=is_string($json['memory']??null)?$json['memory']:'';
        $total=preg_match('/^MemTotal:\s+(\d{1,15}) kB/m',$memory,$m)?(float)$m[1]*1024:null;
        $available=preg_match('/^MemAvailable:\s+(\d{1,15}) kB/m',$memory,$m)?(float)$m[1]*1024:null;
        $result['rows'][]=['Memory available',$available!==null&&$total!==null?mp_endpoint_bytes($available).' of '.mp_endpoint_bytes($total):'Not available'];
        foreach (['pressure_cpu'=>'Processor waiting','pressure_memory'=>'Memory waiting','pressure_io'=>'Disk waiting'] as $key=>$label) {
            $pressure=is_string($json[$key]??null)?$json[$key]:'';
            $value=preg_match('/^some avg10=([0-9.]+)/m',$pressure,$m)&&is_numeric($m[1])?round((float)$m[1],2).'% over the last 10 seconds':'Not available';
            $result['rows'][]=[$label,$value];
        }
        $result['kind'] = 'diagnostics';
    }
    return $result;
}

function mp_endpoint_table(array $columns, array $rows, string $empty = 'No results reported.', bool $search = false): void
{
    static $sequence = 0;
    $tableId = 'ep-table-' . ++$sequence;
    ?>
    <div class="ep-table-block"<?= $search ? ' data-ep-filter' : '' ?>>
      <?php if ($search): ?><label class="ep-search">Search this list<input type="search" placeholder="Filter by name or version" aria-controls="<?= $tableId ?>" data-ep-search></label><p class="ep-muted ep-filter-status" data-ep-filter-status aria-live="polite"></p><?php endif; ?>
      <div class="ep-table-scroll" tabindex="0" role="region" aria-label="<?= e(implode(', ', $columns)) ?>">
        <table class="ep-table" id="<?= $tableId ?>"><thead><tr><?php foreach ($columns as $column): ?><th scope="col"><?= e((string)$column) ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><?php foreach ($row as $cell): ?><td><?= e(is_scalar($cell) ? (string)$cell : 'Not reported') ?></td><?php endforeach; ?></tr><?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="<?= count($columns) ?>" class="ep-muted"><?= e($empty) ?></td></tr><?php endif; ?>
        </tbody></table>
      </div>
    </div>
    <?php
}

function mp_endpoint_meter(string $label, ?float $percent, string $value, string $detail, string $tone = ''): void
{
    ?><div class="ep-meter <?= e($tone) ?>"><h3><?= e($label) ?></h3>
    <?php if ($percent !== null): ?><meter min="0" max="100" value="<?= max(0, min(100, $percent)) ?>" aria-label="<?= e($label) ?>"></meter><?php else: ?><div class="ep-meter-empty" aria-hidden="true"></div><?php endif; ?>
    <p><?= e($value) ?></p><span class="ep-muted"><?= e($detail) ?></span></div><?php
}

function mp_endpoint_attention(string $icon, string $title, string $detail, string $label, string $target, bool $dialog = false): void
{
    ?><div class="ep-attention-row"><span class="ep-attention-icon"><?= mp_endpoint_icon($icon) ?></span><div><h3><?= e($title) ?></h3><p><?= e($detail) ?></p></div>
    <?php if ($dialog): ?><button type="button" class="ep-button" data-ep-open="<?= e($target) ?>"><?= e($label) ?></button><?php else: ?><a class="ep-button" href="<?= e($target) ?>"><?= e($label) ?></a><?php endif; ?></div><?php
}
