<?php
/** Exercise the hub and form endpoint with two MSPs and only synthetic session/database state. */
declare(strict_types=1);
require_once __DIR__.'/help_route_fixture.php';

$checks = 0;
function queue_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    $checks++;
}

$app = sys_get_temp_dir().'/mp-runbook-queue-'.bin2hex(random_bytes(8));
mkdir($app);
$otherPanels = ['westy_hub','westy_opportunities_render','westy_feedback','westy_feedback_render','westy_help_health','westy_help_health_render',
    'native_management','activity_events','westy_alert_queue','westy_workflow'];
$routeFiles=['public/westy.php','public/api/westy_runbook_action.php','lib/westy_runbook_queue.php','lib/westy_intake_notice.php','lib/westy_stop.php'];
try {
    help_fixture_install($app, $app.'/catalog', <<<'PHP'
function db(): PDO {
    static $pdo;
    return $pdo ??= new PDO('sqlite:'.__DIR__.'/../queue.sqlite');
}
function audit(?int $user, ?int $agent, string $action, string $detail): void {
    db()->prepare('INSERT INTO audit_log VALUES (?,?,?,?)')->execute([tenant_require(),$user,$action,$detail]);
}
PHP);
    foreach ($otherPanels as $file) file_put_contents($app.'/lib/'.$file.'.php', '<?php');
    foreach ($routeFiles as $file) {
        copy(dirname(__DIR__).'/'.$file, $app.'/'.$file);
    }
    // CLI does not retain response headers. Record Location and carry the synthetic session across the redirect.
    $route = $app.'/public/api/westy_runbook_action.php';
    file_put_contents($route, str_replace('header(', 'queue_fixture_header(', file_get_contents($route)));
    file_put_contents($app.'/lib/auth.php', <<<'PHP'
$_SERVER['HTTP_ACCEPT'] = $fixture['accept'] ?? '';
$_SESSION = $fixture['session'] ?? ['csrf'=>csrf_token()];
function queue_fixture_header(string $header, bool $replace = true, int $code = 0): void {
    if (str_starts_with($header,'Location: ')) $GLOBALS['queue_location'] = substr($header,10);
    header($header,$replace,$code);
}
if (!empty($fixture['capture'])) register_shutdown_function(static function (): void {
    echo "\nFIXTURE ".json_encode([$GLOBALS['queue_location'] ?? null,$_SESSION],JSON_THROW_ON_ERROR);
});
PHP, FILE_APPEND);
    file_put_contents($app.'/lib/render.php', <<<'PHP'
<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/tenancy.php';
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function require_login(): array { return current_user(); }
function mp_westy_hub_devices(): array { return []; }
function alerts_list(): array { return []; }
function mp_westy_hub_alerts(): array { return []; }
function mp_westy_hub_opportunities(): array { return []; }
function mp_westy_hub_sessions(): array { return []; }
function mp_westy_hub_jobs(): array { return []; }
function mp_feedback_query(): array { return []; }
function mp_westy_hub_waiting(): ?array { return null; }
function mp_westy_hub_queue_open(): ?string { return null; }
function westy_intake_block(PDO $pdo,?int $now=null): ?array { return null; }
function layout_header(): void { echo '<main>'; }
function mp_page_head(): void {}
function mp_tab_family(): array { return []; }
function mp_tabs(): string { return ''; }
function mp_westy_opportunities_render(): void {}
function mp_feedback_render(): void {}
function mp_help_health_controls(): array { return [7,1]; }
function mp_help_health_view(...$args): array { return []; }
function mp_help_health_link(int $days, int $page): string { return 'westy.php?hh_days='.$days.'&hh_page='.$page.'#westy-help-health'; }
function mp_help_health_render(): void {}
function layout_footer(): void { echo '</main>'; }
PHP);
    $pdo = new PDO('sqlite:'.$app.'/queue.sqlite');
    $hub = static function (string $role, int $tenant = 1) use ($app): string {
        [$status,$html,$log] = help_fixture_request($app, 'westy.php', ['method'=>'GET','role'=>$role,'tenantId'=>$tenant]);
        queue_check($status === 200 && $log === '' && str_contains($html, '</main>'), 'the whole hub renders for '.$role);
        return $html;
    };
    $html = $hub('tech');
    queue_check(str_contains($html, 'href="#westy-runbooks">Lessons and runbooks</a>')
        && str_contains($html, 'Lessons and runbooks are not set up yet.'), 'the section remains reachable before migration');
    $pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,status TEXT);
        INSERT INTO tenants VALUES(1,'active'),(2,'active');
        CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INT,role TEXT,is_active INT);
        INSERT INTO users VALUES(11,1,'admin',1),(12,1,'tech',1),(21,2,'admin',1);
        CREATE TABLE audit_log(tenant_id INT,user_id INT,action TEXT,detail TEXT);
        CREATE TABLE westy_lessons(tenant_id INT,client_id INT,cause_code TEXT,successes INT,last_success_at TEXT);
        CREATE TABLE westy_runbooks(id INTEGER PRIMARY KEY,tenant_id INT,title TEXT,body TEXT,status TEXT,approved_by TEXT,
            approved_at TEXT,successes INT,client_count INT,updated_at TEXT,withdrawn_by INT,withdrawn_at TEXT,allow_again INT DEFAULT 0,
            review_attempts INT NOT NULL DEFAULT 0);
        CREATE TABLE westy_recipe_requests(tenant_id INT,cause_code TEXT,cases INT,clients INT,last_seen_at TEXT)");
    $html = $hub('admin');
    foreach (['No lessons have been recorded yet.', 'No runbooks have been drafted yet.', 'No recipe requests are waiting.'] as $empty) {
        queue_check(str_contains($html, $empty), $empty);
    }
    $pdo->exec("INSERT INTO westy_lessons VALUES(1,7,'spooler',2,'2026-11-20'),(1,8,'spooler',3,'2026-11-22'),
        (1,7,'spooler',1,'2026-11-21'),(2,7,'foreign-cause',99,'2026-11-23');
        INSERT INTO westy_recipe_requests VALUES(1,'request-local',3,2,'2026-11-20'),(2,'foreign-request',99,50,'2026-11-23')");
    $title = '<img src=x onerror="fixture"> & printing';
    $body = "<script>fixture()</script>\n</details>";
    $seed = $pdo->prepare('INSERT INTO westy_runbooks(id,tenant_id,title,body,status,approved_by,approved_at,successes,client_count,updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)');
    $statuses = ['approved'=>'Approved','draft'=>'Draft','needs_reviewer'=>'Waiting for a reviewer','reviewing'=>'Being reviewed',
        'withdrawn'=>'Withdrawn','refused'=>'Refused','refused_scrub'=>'Refused: names found','stale'=>'Out of date'];
    $id = 0;
    foreach ($statuses as $status => $label) {
        $seed->execute([++$id,1,$title,$body,$status,$id===1 ? 'provider:model' : null,$id===1 ? '2026-11-22' : null,6,2]);
    }
    $seed->execute([21,2,'Foreign runbook','Foreign body','approved','other:reviewer','2026-11-23',99,50]);
    $html = $hub('tech');
    $dom = new DOMDocument();
    $pdo->exec("INSERT INTO westy_recipe_requests VALUES(1,'broad-request',5,4,'2026-11-18'),
        (1,'recent-request',5,2,'2026-11-29'),(1,'older-request',5,2,'2026-11-19'),
        (1,'also-older-request',5,2,'2026-11-19')");
    $ranked = $hub('tech');
    $positions = array_map(static fn($name) => strpos($ranked,'>'.$name.'<'),
        ['broad-request','recent-request','also-older-request','older-request','request-local']);
    $ordered = $positions;
    sort($ordered,SORT_NUMERIC);
    queue_check(!in_array(false,$positions,true) && $ordered === $positions,'recipe requests rank by cases, clients, recency and cause');
    $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $section = '//section[@id="westy-runbooks"]';
    queue_check($xpath->evaluate('string('.$section.'//details/summary)') === $title
        && !str_contains($html,'<script>fixture') && !str_contains($html,'<img src=x')
        && str_contains($html, htmlspecialchars('</details>', ENT_QUOTES, 'UTF-8')), 'hostile titles and bodies remain text inside details');
    queue_check($xpath->evaluate('string('.$section."//td[@data-label='Lessons'])") === '3'
        && $xpath->evaluate('string('.$section."//td[@data-label='Total successes'])") === '6'
        && $xpath->evaluate('string('.$section."//td[@data-label='Clients'])") === '2'
        && $xpath->evaluate('string('.$section."//td[@data-label='Newest success (UTC)'])") === '2026-11-22',
        'lessons aggregate successes, distinct clients and the newest success by cause');
    foreach ($statuses as $label) queue_check(str_contains($html, '>'.$label.'</td>'), $label);
    queue_check(str_contains($html, 'Worked 6 times at 2 clients.') && str_contains($html, 'provider:model')
        && str_contains($html, "A reviewed fix doesn't exist for this yet. Ask 8 West IT to review one.")
        && str_contains($html, 'request-local') && !str_contains(strtolower($html), 'foreign'), 'all three lists use the signed-in MSP');
    queue_check(!str_contains($html, 'westy_runbook_action.php') && str_contains($hub('tech',2),'Foreign runbook'), 'technicians get their own read-only queue');
    $html = $hub('admin');
    queue_check(substr_count($html, 'value="withdraw"') === 4 && substr_count($html, 'value="allow_again"') === 1,
        'administrator controls follow each runbook status');
    $act = static function (string $raw, array $request = []) use ($app): int {
        parse_str($raw, $post);
        [$status,,$log] = help_fixture_request($app, 'api/westy_runbook_action.php', $request + [
            'role'=>'admin','method'=>'POST','accept'=>'application/json','type'=>'application/x-www-form-urlencoded','post'=>$post], $raw);
        queue_check($log === '', 'route emitted no error log');
        return $status;
    };
    $withdraw = 'csrf=test-session-token&id=1&action=withdraw';
    foreach ([
        [$withdraw, ['role'=>'tech'], 403, 'Only administrators can change runbooks.'],
        [$withdraw, ['userId'=>12], 403, 'Only administrators can change runbooks.'],
        [str_replace('test-session-token','wrong',$withdraw), [], 403, 'Your form expired. Reload Westy and try again.'],
        [str_replace('id=1','id=21',$withdraw), [], 404, 'Runbook not found.'],
        [str_replace('id=1','id=6',$withdraw), [], 409, 'The runbook has changed. Reload the Westy page.'],
    ] as [$raw,$actor,$expectedStatus,$message]) {
        parse_str($raw,$post);
        $request = $actor + ['role'=>'admin','method'=>'POST','type'=>'application/x-www-form-urlencoded','post'=>$post];
        [$status,$body,$log] = help_fixture_request($app,'api/westy_runbook_action.php',$request + ['capture'=>true,'accept'=>'text/html'], $raw);
        [$page,$meta] = explode("\nFIXTURE ",$body);
        [$location,$session] = json_decode($meta,true,16,JSON_THROW_ON_ERROR);
        queue_check($status===303 && $location==='../westy.php#westy-runbooks' && $page==='' && $log==='',
            'the normal form redirects back to the queue for '.$expectedStatus);
        [, $next] = help_fixture_request($app,'westy.php',['method'=>'GET','role'=>'tech','session'=>$session,'capture'=>true]);
        [$html,$meta] = explode("\nFIXTURE ",$next);
        [, $after] = json_decode($meta,true,16,JSON_THROW_ON_ERROR);
        queue_check(str_contains($html,$message) && !isset($after['westy_runbook_flash']),'the hub shows the form error once');
        [$status,$json,$log] = help_fixture_request($app,'api/westy_runbook_action.php',$request + ['accept'=>'application/json'], $raw);
        queue_check($status===$expectedStatus && json_decode($json,true,16,JSON_THROW_ON_ERROR)===['ok'=>false,'error'=>$message] && $log==='',
            'JSON clients receive the original HTTP status and error message');
    }
    queue_check($act($withdraw, ['method'=>'GET']) === 405 && $act($withdraw, ['role'=>'tech']) === 403, 'method and administrator checks');
    queue_check($act($withdraw, ['userId'=>12]) === 403 && $act($withdraw, ['userId'=>21]) === 403,
        'a stale administrator session cannot write after a role or MSP change');
    queue_check($act(str_replace('test-session-token','wrong',$withdraw)) === 403, 'wrong CSRF token');
    queue_check($act($withdraw, ['type'=>'application/json']) === 400 && $act($withdraw.'&role=admin') === 400
        && $act($withdraw.'&id=1') === 400 && $act(str_replace('withdraw','approve',$withdraw)) === 400, 'only the exact form contract is accepted');
    queue_check($act(str_replace('id=1','id=21',$withdraw)) === 404 && $act(str_replace('id=1','id=99',$withdraw)) === 404,
        'foreign and nonexistent runbooks have the same response');
    queue_check($act(str_replace('id=1','id=6',$withdraw)) === 409 && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0,
        'a refused runbook cannot be withdrawn and refused requests have no action audit');
    queue_check($act($withdraw, ['accept'=>'text/html']) === 303 && $pdo->query("SELECT COUNT(*) FROM westy_runbooks WHERE id=1 AND status='withdrawn'
        AND withdrawn_by=11 AND withdrawn_at IS NOT NULL AND allow_again=0")->fetchColumn() == 1, 'successful withdrawal records actor and time');
    $pdo->exec('UPDATE westy_runbooks SET review_attempts=3 WHERE id=1');
    queue_check($act(str_replace('action=withdraw','action=allow_again',$withdraw)) === 200
        && $pdo->query("SELECT COUNT(*) FROM westy_runbooks WHERE id=1 AND status='withdrawn' AND allow_again=1 AND review_attempts=0")->fetchColumn() == 1,
        'Allow again clears three failed attempts and leaves the runbook withdrawn until cron redrafts it');
    queue_check($act(str_replace('action=withdraw','action=allow_again',$withdraw)) === 409
        && str_contains($hub('admin'), 'Waiting to be drafted again.'), 'an already queued redraft is shown and never audited twice');
    queue_check($pdo->query('SELECT detail FROM audit_log WHERE tenant_id=1 AND user_id=11 AND action=\'westy_runbook_action\' ORDER BY rowid')
        ->fetchAll(PDO::FETCH_COLUMN) === ['id=1 action=withdraw','id=1 action=allow_again'], 'the audit contains only the id and action');
} finally {
    $seed = $pdo = null;
    foreach ($otherPanels as $file) @unlink($app.'/lib/'.$file.'.php');
    foreach ([...$routeFiles,'queue.sqlite'] as $file) @unlink($app.'/'.$file);
    help_fixture_cleanup($app);
    rmdir($app);
}
echo "PASS $checks runbook queue checks.\n";
