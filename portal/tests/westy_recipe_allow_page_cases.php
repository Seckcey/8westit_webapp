<?php
/** Real GET and POST in separate requests over the same two-tenant database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($mode ?? '') !== 'page') exit(2);
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once __DIR__.'/help_route_fixture.php';
repair_test_queue_policy($p,$customer);
$p->exec("ALTER TABLE users ADD full_name VARCHAR(120), ADD username VARCHAR(80)");
$p->exec("UPDATE users SET full_name='Test <Signer>' WHERE tenant_id=1 AND id=1");
$p->exec("ALTER TABLE clients ADD name VARCHAR(100)");
$p->exec("UPDATE clients SET name='Fixture client' WHERE id=1");
if (!is_dir($root.'/public')) mkdir($root.'/public',0700);
copy(__DIR__.'/../public/client_autonomy.php',$root.'/public/client_autonomy.php');
help_fixture_copy_vendored_catalog($root);
// Keep the actual route, auth, help links, CSRF, policy readers, forms, writes and redirect.
// The shared dashboard chrome is outside this fixture's database schema.
file_put_contents($root.'/lib/render.php', <<<'PHP'
<?php
require_once __DIR__.'/auth.php';
function layout_header(string $title,array $user):void { echo '<title>'.e($title).'</title>'; }
function layout_footer():void {}
function mp_page_head(string $title,array $opts):void { echo '<h1>'.e($title).'</h1>'; }
function mp_tab_family(...$args):array { return []; }
PHP);
file_put_contents($root.'/recipe-request.php', "<?php\nrequire_once ".var_export(__DIR__.'/westy_s1_fixture.php',true).";\n".<<<'PHP'
require_once __DIR__.'/lib/auth.php';
tenant_bind(1);
$uid=(int)getenv('RECIPE_FIXTURE_USER');
$GLOBALS['s1_fixture_user']=tenant_query(db(),'SELECT * FROM users WHERE tenant_id=? AND id=?',[1,$uid])->fetch(PDO::FETCH_ASSOC);
if (getenv('SWITCH_FIXTURE_MASTER_OFF') === '1') $GLOBALS['CONFIG']['automation']['enabled'] = false;
if (getenv('SWITCH_FIXTURE_FLASH') === '1') {
    register_shutdown_function(static function (): void { echo $_SESSION['mp_flash'][1] ?? ''; });
}
PHP);
$page=static function(int $uid,array $post=[],array $get=['id'=>'1'],bool $flash=false,bool $masterOff=false) use($root): string {
    $env=base64_encode(json_encode(['method'=>$post?'POST':'GET','get'=>$get,'post'=>$post,
        'session'=>['user_id'=>$uid,'csrf'=>'synthetic-s1-csrf']],JSON_THROW_ON_ERROR));
    $child=proc_open([PHP_BINARY,'-d','auto_prepend_file='.$root.'/recipe-request.php',__DIR__.'/run_page.php',
        $root.'/public/client_autonomy.php',$env],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,
        ['RECIPE_FIXTURE_USER'=>(string)$uid,'SWITCH_FIXTURE_FLASH'=>(string)(int)$flash,'SWITCH_FIXTURE_MASTER_OFF'=>(string)(int)$masterOff]+getenv());
    if (!is_resource($child)) throw new RuntimeException('Could not open the fixture page');
    fclose($pipes[0]);$html=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);
    if (proc_close($child)!==0 || trim($error)!=='') throw new RuntimeException('Autonomy page failed: '.$error);
    return $html;
};
$html=$page(71);
$expect(preg_match('/name="revision" value="([0-9]+)"/',$html,$revision)===1,'the form includes the current client policy revision');
$post=['catalog_key'=>$key,'revision'=>$revision[1]??'','reason'=>'A real form decision','csrf'=>'synthetic-s1-csrf'];
$expect(str_contains($html,'Fixes that may run by themselves') && str_contains($html,'Not allowed')
    && str_contains($html,'value="recipe_stop"') && !str_contains($html,'value="recipe_allow"')
    && str_contains($html,'Runs of this fix that are waiting to start will be cancelled, including one you started yourself.'),
    'technician can see the reviewed fix, state, Stop and its confirmation');
$expect(str_contains($page(71,['action'=>'recipe_allow']+$post),'Only a current MSP administrator') && !westy_recipe_allowed($p,1,$key),
    'technician cannot grant by POSTing the hidden admin action');
$expect(str_contains($page(1),'value="recipe_allow"'),'administrator has the allow control');
$page(1,['action'=>'recipe_allow']+$post);
$expect(westy_recipe_allowed($p,1,$key) && str_contains($page(71),'Allowed by Test &lt;Signer&gt; on '),'admin POST shows the escaped decision signer and date');
$expect((int)westy_client_policy_row($p,1)['row']['revision']>(int)$post['revision'],'the original Stop form is stale after Allow');
$page(71,['action'=>'recipe_stop','reason'=>'']+$post);
$expect(westy_client_policy_row($p,1)['row']['reason']==='Stopped by signed-in staff','empty Stop reason records the staff decision');
$expect(!westy_recipe_allowed($p,1,$key) && str_contains($page(71),'Not allowed'),'technician Stop POST works with a stale revision');
$p->prepare("INSERT INTO audit_log(tenant_id,user_id,actor_type,action,detail) VALUES(1,1,'user','client_recipe_allow',?)")
    ->execute([westy_recipe_allow_detail(1,$key,str_repeat('0',64),'allowed')]);
$expect(str_contains($page(71),'Needs a new decision: this fix changed'),'a superseded pin asks for a new decision');
$p->exec('RENAME TABLE client_autonomy_policies TO fixture_uninstalled_policies');
try {
    $html=$page(1);
    $expect(str_contains($html,'Autonomy settings are not installed yet') && !str_contains($html,'Fixes that may run by themselves'),
        'uninstalled settings show the installation notice without an empty recipe section');
} finally { $p->exec('RENAME TABLE fixture_uninstalled_policies TO client_autonomy_policies'); }

// The switch is the first card; all existing forms remain in one native disclosure.
$clientQuery = ['id'=>'12'];
$viewState = static fn() => [
    $p->query('SELECT tenant_id,client_id,revision FROM client_autonomy_policies ORDER BY tenant_id,client_id')->fetchAll(),
    $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
];
$dom = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
};
$advanced = '//details[summary[normalize-space(.)="Advanced"]]';
$firstCard = '(//*[contains(concat(" ",normalize-space(@class)," ")," card ")])[1]';
$before = $viewState();
$html = $page(1, [], $clientQuery);
$xpath = $dom($html);
$expect($xpath->evaluate('string('.$firstCard.'/h2)') === 'Westy fixes alerts automatically'
    && $xpath->query($firstCard.'//*[normalize-space(.)="Custom"]')->length > 0
    && $xpath->query($advanced)->length === 1 && $xpath->query($advanced.'[@open]')->length === 1,
    'new client has the switch above Advanced, open for Custom');
foreach (['Responsibility','Kinds of work','Fixes that may run by themselves','Stop work for this client',
    'Windows and driver updates','Update time zone','Consent records'] as $heading) {
    $expect($xpath->query($advanced.'//h2[.="'.$heading.'"]')->length === 1, 'Advanced contains '.$heading);
}
foreach ([
    'Turn on'=>"Westy will run every tested fix on this client's computers without asking first, and record each one. Windows updates and commands Westy writes itself stay as set under Advanced.",
    'Turn off'=>"Westy will ask a person before any change on this client's computers, including updates and its own commands. Fixes waiting to start are cancelled. Checks that only read still run.",
] as $label=>$body) {
    $button = $firstCard.'//button[normalize-space(.)="'.$label.'" and @data-confirm]';
    $expect($xpath->evaluate('string('.$button.'/@data-confirm-body)') === $body
        && $xpath->query($button.'/ancestor::form[@method="post"]//input[@name="csrf" and @value="synthetic-s1-csrf"]')->length === 1,
        $label.' explains its effects and submits a protected form');
}
$tech = $dom($page(71, [], $clientQuery));
$expect($tech->query($firstCard.'//button[.="Turn on"]')->length === 0 && $tech->query($firstCard.'//button[.="Turn off"]')->length === 1,
    'a technician sees only Turn off for Custom');
$token = ['csrf'=>'synthetic-s1-csrf'];
$switchOn = ['action'=>'westy_on'] + $token;
$switchOff = ['action'=>'westy_off'] + $token;
$expect(str_contains($page(71, $switchOn+['revision'=>'0'], $clientQuery), 'Only a current MSP administrator')
    && str_contains($page(1, $switchOn, $clientQuery), 'Reload') && $viewState() === $before,
    'GET, a forged technician POST and an On POST missing its revision leave the new client untouched');
$refusal = $dom($page(1, $switchOn+['revision'=>'0'], $clientQuery, masterOff: true));
$masterOffAlert = '//*[@role="alert" and contains(., "The automatic-fixes master switch is off for this server.")]';
$expect($refusal->query($masterOffAlert.'/following-sibling::section[h2="Westy fixes alerts automatically"]')->length === 1
    && $viewState() === $before, 'a refused Turn on shows the master switch message before the switch card and leaves the client untouched');
$expect($page(1, $switchOn+['revision'=>'0'], $clientQuery, true) === 'Westy is on for this client.', 'On POST saves and flashes the client-specific result');
$before = $viewState();
$html = $page(1, [], $clientQuery);
$xpath = $dom($html);
$expect($xpath->query($advanced.'[@open]')->length === 0 && $xpath->query($firstCard.'//button[.="Turn off"]')->length === 1
    && $xpath->query($firstCard.'//*[normalize-space(.)="On"]')->length > 0
    && $xpath->query($firstCard.'//button[.="Turn on"]')->length === 0 && str_contains($html,'Fixed 0 this week; nothing needs you.'),
    'On collapses Advanced, offers Turn off and states when no work needs a person');
$expect($dom($page(1, [], $clientQuery + ['preview_zone'=>'UTC']))->query($advanced.'[@open]')->length === 1,
    'a time-zone preview opens Advanced even for an On client');
$bad = $page(1, ['action'=>'levels']+$token, $clientQuery);
$expect(str_contains($bad,'role="alert"') && $dom($bad)->query($advanced.'[@open]')->length === 1
    && $viewState() === $before, 'an Advanced error opens its controls; previews and reads preserve the saved revision');
$expect($page(71, $switchOff+['revision'=>'invalid'], $clientQuery, true) === 'Westy is off for this client.', 'technician Off ignores an unusable revision and flashes success');
$xpath = $dom($page(1, [], $clientQuery));
$expect($xpath->query($firstCard.'//button[.="Turn on"]')->length === 1 && $xpath->query($firstCard.'//button[.="Turn off"]')->length === 0
    && $xpath->query($firstCard.'//*[normalize-space(.)="Off"]')->length > 0
    && $xpath->query($advanced.'[@open]')->length === 0, 'Off offers Turn on to the administrator with Advanced closed');
$p->exec("UPDATE westy_alert_workflows SET remote_state='needs_human' WHERE tenant_id=1 AND agent_id=1 AND alert_id=1");
$expect(str_contains($page(1), 'Fixed 0 this week; 1 needs you because a person needs to review them.'),
    'a handoff without a queue item has a plain-language reason on the page');
$p->exec('RENAME TABLE westy_alert_workflows TO fixture_uninstalled_workflows');
try {
    $html = $page(1, [], $clientQuery);
    $expect(str_contains($html,'Westy fixes alerts automatically') && str_contains($html,'Turn on')
        && !str_contains($html,'this week;') && !str_contains($html,'These settings could not be read'), 'missing workflow storage hides just the status line');
} finally { $p->exec('RENAME TABLE fixture_uninstalled_workflows TO westy_alert_workflows'); }
