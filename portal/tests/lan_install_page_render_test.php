<?php
/** DB-free tests of the actual HTML fragments, including the legacy fixture's hostile names. */
declare(strict_types=1);
require_once __DIR__ . '/lan_install_page_test_support.php';
require_once __DIR__ . '/agent_update_core_fixture.php';
require_once __DIR__ . '/page_head_standin.php';
// The legacy fixture supplies both the real encoder and its exact table of hostile strings.
$hostileNames = (static function (): array {
    $argv = []; // The legacy fixture accepts an optional alternate source file.
    ob_start();
    try {
        require __DIR__ . '/network_deploy_confirmation_fixture.php';
        return $cases;
    } finally { ob_end_clean(); }
})();
$root = core_test_root();
core_test_put("$root/lib/bootstrap.php", "<?php\n" . render_functions_source(['time_ago']));
foreach (['lan_install_page', 'lan_install', 'lan', 'windows_package', 'installer_delivery',
    'capabilities', 'endpoint_shell_policy', 'asset_version'] as $lib) {
    p3_check(copy(__DIR__ . "/../lib/$lib.php", "$root/lib/$lib.php"), 'copy render dependencies');
}
require_once "$root/lib/asset_version.php";
require_once "$root/lib/lan.php";
require_once "$root/lib/lan_install_page.php";

function p3_dom(string $html): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadHTML('<!doctype html><meta http-equiv="Content-Type" content="text/html; charset=UTF-8">' . $html,
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $xpath = new DOMXPath($dom);
    p3_check($xpath->query('//img | //script | //meta[translate(@http-equiv, "REFSH", "refsh")="refresh"]')->length === 0,
        'no injected elements or page refresh');
    foreach ($xpath->query('//@*') as $attribute) {
        p3_check(!str_starts_with(strtolower($attribute->name), 'on'), 'no inline event handler');
    }
    return $xpath;
}

function p3_fields(DOMXPath $xpath, array $expected): void
{
    $names = [];
    foreach ($xpath->query('//input[@name] | //select[@name] | //button[@name] | //textarea[@name]') as $field) {
        $names[] = $field->getAttribute('name');
    }
    sort($names);
    sort($expected);
    p3_check($names === $expected, 'only the authorized fields would be submitted');
}

function p3_text(DOMXPath $xpath): string
{
    return preg_replace('/\s+/u', ' ', $xpath->document->textContent);
}

$csrf = 'fixture-&"-csrf';
$baseFields = ['csrf', 'client', 'action', 'client_id', 's24', 'deployment_id', 'account', 'node_ids[]'];
$modes = ['machine', 'once', 'stored:23'];
if (($argv[1] ?? '') === '--screenshot-fixture') {
    $nodes = [
        ['id'=>31, 'hostname'=>'Reception', 'ip'=>'192.0.2.31', 'mac'=>'02:00:00:00:00:31'],
        ['id'=>32, 'hostname'=>'Office desk', 'ip'=>'192.0.2.32', 'mac'=>'02:00:00:00:00:32'],
    ];
    $view = ['nodes'=>$nodes, 'client'=>7, 'client_id'=>7, 's24'=>'192.0.2', 'deployment'=>['id'=>17,'label'=>'Office setup','site'=>'West'],
        'sender'=>['id'=>42,'hostname'=>'Office server'], 'account'=>'once', 'account_label'=>'An account for this install only',
        'version'=>'1.30.0', 'token'=>bin2hex(random_bytes(16)), 'notice'=>''];
    $targets = [];
    foreach ($nodes as $i=>$node) {
        $targets[] = ['ip'=>$node['ip'], 'host_name'=>$node['hostname'], 'state'=>$i === 0 ? 'installed' : 'copying',
            'finished_at'=>$i === 0 ? '2026-12-01 09:01:00' : null, 'enrolled_at'=>$i === 0 ? '2026-12-01 09:02:00' : null,
            'job_status'=>'running', 'cleanup'=>'done'];
    }
    $screens = ['review'=>lan_install_review_html($view,$csrf), 'progress'=>'<section class="card"><h3>West office</h3>'
        . '<div class="lan-net"><h4>192.0.2.x</h4>' . lan_install_progress_html(['id'=>91,'status'=>'running','targets'=>$targets],1800000000)
        . '</div></section>'];
    foreach ($screens as &$content) {
        $content = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<link rel="stylesheet" href="/assets/css/app.css"><title>Network</title></head><body><main class="container">'
            . $content . '</main></body></html>';
    }
    unset($content);
    echo json_encode($screens, JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === '--browser-fixture') {
    $html = '<!doctype html><meta charset="UTF-8"><input id="draft" aria-label="Draft">';
    foreach (['first'=>'192.0.2', 'second'=>'198.51.100'] as $group=>$s24) {
        $form = "pick-$group";
        $html .= '<section id="' . $group . '">' . lan_install_pick_html(['path'=>'v2','sender'=>['id'=>42,'hostname'=>'Office']],
            $form,7,$s24,[['id'=>17,'label'=>'Office setup','site'=>'West','bundle_rustdesk'=>1]],[],$csrf,7,true);
        foreach (['first'=>[31,32], 'second'=>[41,42]][$group] as $id) {
            $html .= lan_install_checkbox_html($form,['id'=>$id,'ip'=>"$s24.$id",'hostname'=>"Office $id",
                'is_online'=>1,'os_guess'=>'windows','matched_agent_id'=>null]);
        }
        $html .= '</section>';
    }
    foreach ([91=>'checking',92=>'failed'] as $id=>$state) {
        $row = ['ip'=>'192.0.2.31','host_name'=>'Office 31','state'=>$state,'reason_code'=>null,'msi_exit'=>null,
            'cleanup'=>'none','job_status'=>'running','enrolled_at'=>null];
        $html .= lan_install_progress_html(['id'=>$id,'status'=>'running','targets'=>[$row]],1800000000);
    }
    echo $html . lan_install_script_html();
    exit;
}
foreach ($hostileNames as $case => $name) {
    $sender = ['id' => 42, 'hostname' => $name === '' ? '' : 'Sender ' . $name];
    $route = ['path' => 'v2', 'sender' => $sender];
    $deployment = ['id' => 17, 'label' => 'Office ' . $name, 'site' => 'West ' . $name, 'bundle_rustdesk' => 1];
    $account = ['id' => 23, 'client_id' => 7, 'label' => 'Help ' . $name, 'username' => 'Fixture ' . $name];
    $node = ['id' => 31, 'ip' => '192.0.2.31', 'mac' => '02:00:00:00:00:31', 'hostname' => $name === '' ? '' : 'Desk ' . $name,
        'is_online' => 1, 'os_guess' => 'windows', 'matched_agent_id' => null];
    p3_case("pick form / $case", static function () use ($route, $deployment, $account, $node, $baseFields, $modes, $csrf): void {
        $formId = 'pick-7-192022';
        $html = lan_install_pick_html($route, $formId, 7, '192.0.2', [$deployment], [$account], $csrf, 7, true);
        $html .= lan_install_checkbox_html($formId, $node);
        foreach ([['is_online' => 0], ['os_guess' => 'linux'], ['matched_agent_id' => 9]] as $change) {
            p3_check(lan_install_checkbox_html($formId, $change + $node) === '', 'only eligible computers can be picked');
        }
        $x = p3_dom($html);
        p3_fields($x, $baseFields);
        p3_check($x->query('//form[@method="post" and @id="pick-7-192022"]')->length === 1
            && $x->query('//form//input[@name="action" and @value="lan_install_review"]')->length === 1
            && $x->query('//input[@type="checkbox" and @name="node_ids[]" and @value="31" and @form="pick-7-192022"]')->length === 1,
            'one pick form and its separately placed node-ID checkbox');
        p3_check($x->query('//form//button[not(@type) or @type="submit"] | //form//input[@type="submit"]')->length === 1
            && stripos($html, 'select all') !== false, 'one submit and a select-all control');
        $values = [];
        foreach ($x->query('//select[@name="account"]/option') as $option) $values[] = $option->getAttribute('value');
        p3_check($values === $modes, 'machine, one-time and client-specific saved accounts');
        p3_check($x->query('//select[@name="account"]/option[@selected and @value="once"]')->length === 1,
            'using the sending computer account requires an explicit choice');
        p3_check(preg_match('/sending computer.*own account/is',$x->evaluate('string(//option[@value="machine"])'))
            && preg_match('/this install only|one.time|once/i',$x->evaluate('string(//option[@value="once"])')), 'scope of each account choice is named');
        p3_check($x->evaluate('string(//input[@name="csrf"]/@value)') === $csrf
            && str_contains($x->evaluate('string(//option[@value="17"])'), $deployment['label'])
            && str_contains($x->evaluate('string(//option[@value="17"])'), $deployment['site'])
            && str_contains($x->evaluate('string(//option[@value="stored:23"])'), $account['label']), 'literal choices and labels');
    });

    foreach ($modes as $choice) {
        p3_case("review form / $case / $choice", static function () use ($sender, $node, $deployment, $account, $choice, $baseFields, $csrf): void {
            $view = ['client' => 7, 'client_id' => 7, 's24' => '192.0.2', 'nodes' => [$node], 'sender' => $sender,
                'deployment' => $deployment, 'account' => $choice, 'account_label' => $account['label'],
                'version' => '1.30.0', 'token' => bin2hex(random_bytes(16)), 'notice' => 'Check the selection again.'];
            $canary = 'private-' . bin2hex(random_bytes(12));
            // Even an unexpected key in the view must never repopulate either credential input.
            $x = p3_dom($html = lan_install_review_html($view + ['once_password' => $canary, 'once_username' => $canary], $csrf));
            p3_check(!str_contains($html, $canary), 'private field values absent from all markup');
            $once = $choice === 'once';
            p3_fields($x, array_merge($baseFields, ['token'], $once ? ['once_username', 'once_password'] : []));
            p3_check($x->query('//form[@method="post" and @autocomplete="off"]')->length === 1
                && $x->query('//input[@name="action" and @value="lan_install_confirm"]')->length === 1
                && $x->evaluate('string(//input[@name="token"]/@value)') === $view['token']
                && $x->query('//input[@name="node_ids[]" and @value="31"]')->length === 1
                && $x->query('//input[@type="password" and @name="once_password" and @autocomplete="new-password" and not(@value)]')->length === (int)$once,
                'confirm shape and password autofill rules');
            foreach (['client' => '7', 'client_id' => '7', 's24' => '192.0.2', 'deployment_id' => '17',
                'account' => $choice, 'csrf' => $csrf] as $field => $value) {
                p3_check($x->evaluate('string(//input[@name="' . $field . '"]/@value)') === $value, 'confirm preserves reviewed field');
            }
            $words = $x->document->textContent;
            foreach ([$node['ip'], $node['mac'], $deployment['label'], $deployment['site'], $account['label'],
                '1.30.0', $view['notice']] as $literal) p3_check(str_contains($words, $literal), 'review shows literal selected facts');
            if ($node['hostname'] !== '') p3_check(str_contains($words,$node['hostname']) && str_contains($words,$sender['hostname']),
                'the selected and sending computers are separately identified');
            p3_check($x->query('//a[contains(@href,"network.php")]')->length >= 1
                && preg_match('/install on 1 computer/i', $words) && preg_match('/cop(?:y|ies).*installer/is', $words)
                && preg_match('/one-time task/i', $words) && preg_match('/remov|clean.?up/i', $words), 'review explains the work and offers Back');
        });
    }
    p3_case("progress panel / $case", static function () use ($name): void {
        $row = ['ip' => '192.0.2.31', 'host_name' => $name, 'state' => 'failed', 'reason_code' => 'msi_exit',
            'msi_exit' => 1603, 'cleanup' => 'left', 'job_status' => 'running', 'enrolled_at' => null];
        $second = ['ip' => '192.0.2.32', 'host_name' => '', 'state' => 'copying', 'cleanup' => 'none'] + $row;
        $job = ['id' => 91, 'status' => 'running', 'targets' => [$row, $second]];
        $panel = p3_dom(lan_install_progress_html($job, 1800000000));
        $words = $panel->document->textContent;
        p3_check(str_contains($words, $name ?: $row['ip']) && str_contains($words, $second['ip'])
            && str_contains($words, li_reason_text('msi_exit', 1603))
            && stripos($words, 'installer folder left on the computer') !== false, 'names, failure, cleanup and IP fallback');
        p3_check($panel->query('//*[@data-li-status="91" and @data-li-done="0"]')->length === 1, 'unfinished panel supplies its job to the poller');
        $job['targets'] = [$row];
        $finished = p3_dom(lan_install_progress_html($job, 1800000000));
        p3_check($finished->query('//*[@data-li-done="0"]')->length === 0, 'finished panel never starts a poll');
    });
}

p3_case('empty and zero names use the same fallbacks in every install view', static function () use ($csrf): void {
    foreach (['', '0', null] as $name) {
        $sender = ['id'=>42, 'hostname'=>$name];
        $node = ['id'=>31, 'ip'=>'192.0.2.31', 'mac'=>'', 'hostname'=>$name, 'is_online'=>1, 'os_guess'=>'windows', 'matched_agent_id'=>null];
        $dep = ['id'=>17, 'label'=>'Office setup', 'site'=>'West'];
        $view = ['nodes'=>[$node], 'client'=>7, 'client_id'=>7, 's24'=>'192.0.2', 'sender'=>$sender, 'deployment'=>$dep,
            'account'=>'machine', 'account_label'=>'Computer account', 'version'=>'1.30.0', 'token'=>'fixture'];
        $pick = p3_dom(lan_install_pick_html(['path'=>'v2','sender'=>$sender], 'pick', 7, '192.0.2', [$dep], [], $csrf, 7, true)
            . lan_install_checkbox_html('pick', $node));
        $review = p3_dom(lan_install_review_html($view, $csrf));
        $row = ['ip'=>$node['ip'], 'host_name'=>$name, 'state'=>'checking', 'job_status'=>'running'];
        $panel = p3_dom(lan_install_progress_html(['id'=>91,'targets'=>[$row]],1800000000));
        p3_check($pick->evaluate('string(//input[@name="node_ids[]"]/@aria-label)') === 'Select ' . $node['ip']
            && $review->evaluate('string(//tbody/tr/td[1])') === 'Unknown name' && $review->evaluate('string(//tbody/tr/td[2])') === $node['ip']
            && $panel->evaluate('string(//li/strong)') === $node['ip'], 'unnamed computers use the address or the name-column placeholder');
        p3_check(str_contains(p3_text($pick), 'sending computer #42')
            && $review->evaluate('string(//dt[.="Sending computer"]/following-sibling::dd[1])') === 'sending computer #42',
            'the sending computer has the same fallback on pick and review');
    }
});

p3_case('older and unavailable network paths', static function () use ($csrf): void {
    foreach (['legacy' => '/older.*install.*newer/is', 'none' => '/no online computer.*install/is'] as $path => $words) {
        $route = ['path' => $path, 'sender' => null];
        $x = p3_dom(lan_install_pick_html($route, 'pick', 7, '192.0.2', [], [], $csrf, 7, true));
        p3_check($x->query('//form | //input | //button')->length === 0 && preg_match($words, p3_text($x)), 'path notice without a new form');
        p3_check(lan_install_pick_html($route, 'pick', 7, '192.0.2', [], [], $csrf, 7, false) === '',
            'networks with no deployable computer omit the path notice');
    }
});

p3_case('account card shows last use and Windows account restrictions', static function () use ($csrf): void {
    $rows = [7 => [
        ['id' => 1, 'label' => 'Front <desk>', 'username' => 'A&B', 'last_used_at' => null],
        ['id' => 2, 'label' => 'Workshop', 'username' => 'Other', 'last_used_at' => '2026-12-01 09:30:00'],
    ]];
    $x = p3_dom(lan_install_accounts_html([['id' => 7, 'name' => 'Office & Co']], $rows, $csrf, 7));
    $words = p3_text($x);
    foreach (['Last used', 'Never', 'domain', 'local', 'administrator', 'Windows', 'Front <desk>'] as $term) {
        p3_check(stripos($words, $term) !== false, 'account use and guidance shown in plain words');
    }
    p3_check(preg_match('/restrict|block/i', $words) && preg_match('/2026-12-01|Dec(?:ember)?\s+1\b/i',$x->document->saveHTML()),
        'the last-use date and local-account limitation are visible');
    $stamp = $rows[7][1]['last_used_at'];
    p3_check($x->evaluate('string(//tbody/tr[2]/td[4])') === time_ago($stamp)
        && $x->evaluate('string(//tbody/tr[2]/td[4]/descendant-or-self::*/@title)') === $stamp . ' UTC'
        && strtolower($x->evaluate('string(//tbody/tr[1]/td[4])')) === 'never', 'relative last use with exact UTC title, or never');
    foreach (['cred_add'=>['action','csrf','client','client_id','label','username','password'],
        'cred_delete'=>['action','csrf','client','cred_id']] as $action=>$names) {
        $forms = $x->query('//form[input[@name="action" and @value="' . $action . '"]]');
        p3_check($forms->length === ($action === 'cred_add' ? 1 : 2), 'one add form and one delete form per account');
        foreach ($forms as $form) {
            p3_fields(p3_dom($x->document->saveHTML($form)), $names);
            p3_check($form->getAttribute('method') === 'post' && $x->evaluate('string(input[@name="csrf"]/@value)', $form) === $csrf
                && $x->evaluate('string(input[@name="client"]/@value)', $form) === '7', 'saved account actions preserve CSRF and client navigation');
        }
    }
    p3_check($x->query('//input[@name="password" and @type="password" and not(@value)]')->length === 1, 'saved password is never repopulated');
});

exit(empty($GLOBALS['p3_failed']) ? 0 : 1);
