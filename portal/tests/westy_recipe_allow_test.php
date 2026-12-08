<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/automation_standing_fixture.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$root = standing_test_application($pdo);
require_once $root.'/lib/westy_recipe_allow.php';
$failures = 0;
$expect = static function (bool $ok, string $name) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if (!$ok) $failures++;
};
$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
$policy = ['enabled'=>1, 'max_risk'=>'medium', 'revision'=>1, 'tenant_id'=>1];
$expect(WESTY_ALLOW_RECIPES === ['maint_clear_temp', 'fix_compact_os'], 'only the two reviewed fixes may be allowed');
foreach (WESTY_ALLOW_RECIPES as $key) {
    $entry = $catalog[$key] ?? null;
    $expect($entry !== null, "$key has a reviewed catalog body");
    if ($entry === null) continue;
    $script = standing_test_script($entry);
    $lf = str_replace(["\r\n", "\r"], "\n", $entry['body']);
    $lines = explode("\n", $lf);
    $mixed = array_shift($lines);
    foreach ($lines as $i=>$line) $mixed .= ["\r\n", "\r", "\n"][$i % 3].$line;
    foreach ([
        'LF'=>[$lf, true], 'CRLF'=>[str_replace("\n", "\r\n", $lf), true],
        'CR'=>[str_replace("\n", "\r", $lf), true], 'mixed'=>[$mixed, true],
        'BOM'=>["\xEF\xBB\xBF".$lf, false], 'trailing LF'=>[$lf."\n", false],
        'changed byte'=>[substr_replace($lf, '!', 0, 1), false],
    ] as $label=>[$payload, $match]) {
        $found = westy_recipe_allow_key_for_payload($payload);
        $expect($found === ($match ? $key : null), "$key $label payload identity");
        $standing = automation_standing_covers_script(['body'=>$payload] + $script, $policy, $catalog);
        $expect($standing === ($found === $key), "$key $label standing approval covers the same bytes");
    }
}
$customer = file_get_contents(__DIR__.'/../resources/customer_system_temp.ps1');
$expect(is_string($customer) && westy_recipe_allow_key_for_payload($customer) === null, 'customer cleanup matches no allow pin');
$undo = $catalog['undo_compact_os']['body'] ?? null;
$expect(is_string($undo) && westy_recipe_allow_key_for_payload($undo) === null, 'manual CompactOS undo matches no allow pin');

$key = 'maint_clear_temp';
$pin = MP_SCRIPT_CATALOG_PINS[$key];
$prefix = "client=1 recipe=$key pin=$pin state=";
$expect(function_exists('westy_recipe_allow_detail')
    && westy_recipe_allow_detail(1, $key, $pin, 'allowed') === $prefix.'allowed'
    && westy_recipe_allow_detail(1, $key, $pin, 'stopped') === $prefix.'stopped', 'canonical audit detail');
$pdo->exec('CREATE TABLE audit_log(id INTEGER PRIMARY KEY, tenant_id INTEGER, action TEXT, user_id INTEGER, actor_type TEXT, ai_staff_id INTEGER, detail TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE clients(id INTEGER PRIMARY KEY, tenant_id INTEGER); INSERT INTO clients VALUES(1,1);
    CREATE TABLE agents(id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, is_archived INTEGER); INSERT INTO agents VALUES(1,1,1,0)');
$record = $pdo->prepare("INSERT INTO audit_log(tenant_id,action,user_id,actor_type,ai_staff_id,detail) VALUES(1,'client_recipe_allow',?,?,?,?)");
$body = $catalog[$key]['body'];
$expect(!westy_recipe_allowed($pdo, 1, $key), 'absent decision refuses');
$refused = false;
try { westy_recipe_allow_guard($pdo, 1, $body, []); }
catch (WestyRecipeNotAllowed $e) { $refused = $e->getMessage() === 'An administrator has not allowed this fix to run by itself for this client.'; }
$expect($refused, 'unmarked unattended mint with no allow receives the typed refusal');
$expect(westy_recipe_allow_skip($pdo, 1, $body), 'an unallowed pinned body is skipped');
$expect(!westy_recipe_allow_delivery_ok($pdo, ['owner_kind'=>'schedule'], ['payload'=>$body], ['client_id'=>1]), 'unallowed scheduled delivery refuses');
$expect(westy_recipe_allow_delivery_ok($pdo, [], ['payload'=>$customer], [])
    && !westy_recipe_allow_skip($pdo, 1, $customer), 'unrelated customer body passes both filters');
$expect(westy_recipe_allow_delivery_ok($pdo, [], ['payload'=>null], []), 'a job with no script has no allow pin');
westy_recipe_allow_guard($pdo, 1, $customer, []);
foreach ([['ai_staff', 1, 9], ['system', null, null]] as [$actor, $user, $staff]) {
    $record->execute([1, 'user', null, $prefix.'allowed']);
    $expect(westy_recipe_allowed($pdo, 1, $key), "human allowed before $actor Stop");
    $record->execute([$user, $actor, $staff, $prefix.'stopped']);
    $expect(!westy_recipe_allowed($pdo, 1, $key), "$actor Stop supersedes human allow");
}
exit($failures ? 1 : 0);
