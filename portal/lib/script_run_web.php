<?php
declare(strict_types=1);
require_once __DIR__ . '/render.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/realtime.php';
require_once __DIR__ . '/script_run_view.php';

function script_run_web_user(): array
{
    enforce_https();
    $user = require_login();
    if (!script_run_can_execute($user, tenant_require())) {
        http_response_code(403); exit('This page is for administrators only.');
    }
    security_headers();
    header('Cache-Control: private, no-store');
    return $user;
}

function script_run_presence(array $ids): array
{
    // This advisory network read always finishes before any run transaction begins.
    return rt_enabled() ? rt_presence($ids, tenant_effective()) : [];
}

function script_run_web_head(string $title, array $user, string $description = '', bool $allowApiRequests = false, ?callable $actions = null): void
{
    // Creation and results opt in to their API; history and output use the plain sensitive shell.
    if ($allowApiRequests) {
        layout_header($title, $user, false, true, '', 'api/script_runs.php');
    } else {
        layout_header($title, $user, false, true);
    }
    echo '<link rel="stylesheet" href="assets/css/script-runs.css?v=' . e(MP_ASSET_VER) . '-sr1">';
    mp_page_head($title, ['summary'=>$description, 'actions'=>$actions]);
    echo mp_tabs('Scripts and fixes', mp_tab_family('scripts', $user), 'script_runs.php');
}

function script_run_script_details(array $s, string $label = 'Script and approval details'): void
{
    $approval = json_decode($s['approval_snapshot_json'],true) ?: [];
    echo '<details class="sr-details"><summary>' . e($label) . '</summary><dl class="sr-facts">';
    foreach (['Version'=>(string)$s['script_version'],'Language'=>$s['script_language'] === 'cmd' ? 'Command Prompt' : 'Windows PowerShell',
        'Risk'=>$s['script_risk'],'Approved by'=>$approval['approver_name'] ?: 'Administrator',
        'Approved at (UTC)'=>$approval['approved_at'] ?? '', 'SHA-256'=>$s['script_sha256']] as $key=>$value) {
        echo '<div><dt>'.e($key).'</dt><dd>'.e((string)$value).'</dd></div>';
    }
    echo '</dl><p>'.e($s['script_description']).'</p><pre class="sr-output">'.e($s['script_body']).'</pre></details>';
}

function script_run_rows(array $rows, int $id): void
{
    foreach ($rows as $row) {
        echo '<tr data-sr-result data-agent="'.$row['agent_id'].'" data-category="'.e($row['category']).'" data-search="'.e($row['name'].' '.$row['client']).'">';
        echo '<td data-label="Computer"><b>'.e($row['name'] ?: 'Computer').'</b></td><td data-label="Client">'.e($row['client']).'</td>';
        echo '<td data-label="Result"><span class="sr-state sr-'.e($row['category']).'">'.e($row['label']).'</span><span class="sr-reason">'.e($row['reason']).'</span></td>';
        echo '<td data-label="Exit">'.($row['exit'] === null ? '—' : (string)$row['exit']).'</td><td data-label="Output">';
        if ($row['output_available']) echo '<a class="btn-sm btn-ghost" data-sr-output href="script_run_output.php?id='.$id.'&amp;computer='.$row['agent_id'].'">View output</a>';
        elseif ($row['sent_at']) echo 'Output no longer available';
        else echo '—';
        echo '</td></tr>';
    }
}
