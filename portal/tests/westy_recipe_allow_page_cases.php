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
PHP);
$page=static function(int $uid,array $post=[]) use($root): string {
    $env=base64_encode(json_encode(['method'=>$post?'POST':'GET','get'=>['id'=>'1'],'post'=>$post,
        'session'=>['user_id'=>$uid]],JSON_THROW_ON_ERROR));
    $child=proc_open([PHP_BINARY,'-d','auto_prepend_file='.$root.'/recipe-request.php',__DIR__.'/run_page.php',
        $root.'/public/client_autonomy.php',$env],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,
        ['RECIPE_FIXTURE_USER'=>(string)$uid]+getenv());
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
