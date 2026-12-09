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
foreach (WESTY_ALLOW_RECIPES as $key) $expect(isset($catalog[$key]), "$key has a reviewed catalog body");
foreach ($catalog as $key=>$entry) {
    $lf = str_replace(["\r\n", "\r"], "\n", $entry['body']);
    $lines = explode("\n", $lf);
    $first = array_shift($lines);
    $mixed = $mixedCR = $first;
    foreach ($lines as $i=>$line) {
        $mixed .= ($i % 2 ? "\n" : "\r\n").$line;
        // With an empty intervening line, a lone CR must never combine with the next LF.
        $mixedCR .= ["\r\n", "\n", "\r"][$i % 3].$line;
    }
    $expect(str_replace(["\r\n", "\r"], "\n", $mixedCR) === $lf
        && westy_recipe_allow_key_for_payload($mixedCR) === westy_recipe_allow_key_for_payload($lf),
        "$key mixed line endings preserve every line and the original payload identity");
    if (!in_array($key, WESTY_ALLOW_RECIPES, true)) continue;
    $script = standing_test_script($entry);
    foreach ([
        'LF'=>[$lf, true, true], 'CRLF'=>[str_replace("\n", "\r\n", $lf), true, true],
        'mixed LF+CRLF'=>[$mixed, true, true], 'lone CR'=>[str_replace("\n", "\r", $lf), true, false],
        'mixed with CR'=>[$mixedCR, true, false], 'BOM'=>["\xEF\xBB\xBF".$lf, false, false],
        'trailing LF'=>[$lf."\n", false, false], 'changed byte'=>[substr_replace($lf, '!', 0, 1), false, false],
    ] as $label=>[$payload, $match, $covered]) {
        $found = westy_recipe_allow_key_for_payload($payload);
        $expect($found === ($match ? $key : null), "$key $label payload identity");
        $standing = automation_standing_covers_script(['body'=>$payload] + $script, $policy, $catalog);
        $expect($standing === $covered, "$key $label expected standing coverage");
        $expect(!$standing || $found === $key, "$key $label standing approval never covers a body the matcher misses");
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
$expect(!westy_recipe_allowed($pdo, 1, $key), 'missing audit storage refuses');
$pdo->exec('CREATE TABLE audit_log(id INTEGER PRIMARY KEY, tenant_id INTEGER, action TEXT, detail TEXT)');
$expect(!westy_recipe_allowed($pdo, 1, $key), 'missing audit actor columns refuse');
$pdo->exec('DROP TABLE audit_log');
$unavailable = new class('sqlite::memory:') extends PDO {
    public PDOException $failure;
    public function prepare(string $query, array $options = []): PDOStatement|false { throw $this->failure; }
};
foreach ([['40001',1213], ['HY000',1205], ['08S01',2013]] as [$state,$code]) {
    $unavailable->failure = new PDOException('Synthetic retryable database failure');
    $unavailable->failure->errorInfo = [$state,$code,'Synthetic failure'];
    $propagated = false;
    try { westy_recipe_allowed($unavailable, 1, $key); }
    catch (PDOException $e) { $propagated = $e === $unavailable->failure; }
    $expect($propagated, "retryable database error $code reaches the transaction owner");
}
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
$expect(westy_recipe_allow_delivery_ok($pdo, [], [], []), 'an absent payload has no pin');
foreach ([false, 0, [], new stdClass()] as $invalid) {
    $expect(!westy_recipe_allow_delivery_ok($pdo, [], ['payload'=>$invalid], []), 'non-string non-null payload refused');
}
westy_recipe_allow_guard($pdo, 1, $customer, []);
$record->execute([1, 'user', null, $prefix.'allowed']);
$record->execute([1, 'user', null, str_replace('_', 'X', $prefix).'stopped']);
$expect(westy_recipe_allowed($pdo, 1, $key), 'underscores in a recipe key are literal in the audit prefix');
foreach ([['ai_staff', 1, 9], ['system', null, null]] as [$actor, $user, $staff]) {
    $record->execute([1, 'user', null, $prefix.'allowed']);
    $expect(westy_recipe_allowed($pdo, 1, $key), "human allowed before $actor Stop");
    $record->execute([$user, $actor, $staff, $prefix.'stopped']);
    $expect(!westy_recipe_allowed($pdo, 1, $key), "$actor Stop supersedes human allow");
}
exit($failures ? 1 : 0);
