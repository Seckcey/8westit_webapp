<?php
/** CSV download: patch-compliance report (session-authed; read-only).
 *
 * Phase 3.3 slice — the client/site compliance rollup (patch_compliance_report()) as a CSV an MSP
 * can hand to a customer or drop into a spreadsheet: one row per client site plus a client total
 * row, with the same numbers the Updates page shows. No device names, no KB lists, no payloads —
 * aggregate counts only. Standard session-JSON auth contract (401 without a session); the body is
 * `text/csv` on success. Emitting is fputcsv-only, so a client/site name containing commas,
 * quotes, or newlines can never break the row structure.
 *
 * GET  patches_export.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/csv_export.php';
require_once __DIR__ . '/../lib/patch.php';
enforce_https();
if (!current_user()) json_err('Unauthorized', 401);

$report = patch_compliance_report();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="milepost-patch-compliance-' . gmdate('Ymd-His') . 'Z.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
mp_csv_export_row($out, ['client', 'site', 'devices', 'reporting', 'compliant', 'avg_compliance_pct',
               'pending_updates', 'critical_updates', 'reboots_pending', 'app_updates']);
foreach ($report as $c) {
    foreach ($c['sites'] as $s) {
        mp_csv_export_row($out, [
            $c['name'], $s['site'], $s['devices'], $s['reporting'], $s['compliant'],
            $s['avg_compliance'] ?? '', $s['pending'], $s['critical'], $s['reboots'], $s['app_updates'],
        ]);
    }
    mp_csv_export_row($out, [
        $c['name'], '(all sites)', $c['devices'], $c['reporting'], $c['compliant'],
        $c['avg_compliance'] ?? '', $c['pending'], $c['critical'], $c['reboots'], $c['app_updates'],
    ]);
}
// Honesty note as a trailing comment row: an empty report is ambiguous (no fleet OR reader unavailable).
if ($report === []) {
    mp_csv_export_row($out, ['# no data: no devices enrolled, patch reporting off, or the reader was unavailable']);
}
fclose($out);
