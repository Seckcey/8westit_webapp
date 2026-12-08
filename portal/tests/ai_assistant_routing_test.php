<?php
/** Assistant approval snapshots against signed, in-process ID answers and a disposable SQLite or MySQL database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/fixtures/ai_role_transports.php';
require_once __DIR__ . '/sql_file.php';

$root = sys_get_temp_dir() . '/mp-assistant-routing-' . bin2hex(random_bytes(8));
mkdir($root . '/lib/tenant_ai', 0700, true);
mkdir($root . '/config', 0700, true);
$files = ['ai.php', 'ai_assistant_routing.php', 'ai_assistant_notice.php', 'tenancy.php', 'automation_approval.php', 'westy_credentials.php',
    'mailer.php', 'tenant_ai/tenant_ai_contract.php', 'tenant_ai/tenant_ai_client.php',
    'tenant_ai/tenant_ai_provider.php', 'tenant_ai/tenant_ai_runner.php'];
register_shutdown_function(static function () use ($root, $files): void {
    foreach ($files as $file) unlink($root . '/lib/' . $file);
    unlink($root . '/lib/bootstrap.php');
    unlink($root . '/config/config.php');
    foreach (['/lib/tenant_ai', '/lib', '/config', ''] as $dir) rmdir($root . $dir);
});
foreach ($files as $file) copy(__DIR__ . '/../lib/' . $file, $root . '/lib/' . $file);
$bootstrap = str_replace('function db(): PDO', 'function unused_routing_fixture_db(): PDO',
    file_get_contents(__DIR__ . '/../lib/bootstrap.php'), $count);
if ($count !== 1) throw new LogicException('Missing fixture database seam');
file_put_contents($root . '/lib/bootstrap.php', $bootstrap);
file_put_contents($root . '/config/config.php', "<?php return ['tenancy'=>['mode'=>'pool']];");
s15_fixture_transports($root . '/lib');
function db(): PDO { return $GLOBALS['routingPdo']; }
function westy_policy_read(PDO $pdo): ?array { return $GLOBALS['routingPolicy']; }
require $root . '/lib/ai_assistant_notice.php';

function routing_check(bool $value, string $case): void
{
    if (!$value) throw new RuntimeException('FAIL ' . $case);
    ++$GLOBALS['routingChecks'];
}
function routing_slot(string $provider, string $model, string $auth = 'api_key', string $effort = 'low'): array
{
    return compact('provider', 'model', 'auth', 'effort');
}
function routing_configure(array $base, array $roles): void
{
    $GLOBALS['routingBase'] = $base;
    $GLOBALS['routingRoles'] = $roles;
    $GLOBALS['s15_ai']['roles'] = array_keys($roles);
    ++$GLOBALS['s15_ai']['revision'];
}
function routing_current(): string { return ai_assistant_fingerprint(ai_assistant_material(), true); }
function routing_decide(string $decision = 'approved'): int
{
    $result = ai_assistant_record_decision($decision, 'Fixture review', null, routing_current());
    routing_check($result['ok'], 'record human ' . $decision);
    return $result['decision_id'];
}
function routing_history(): array { return automation_approval_decisions_for('assistant', MP_ASSISTANT_SUBJECT_ID, db()); }
/** Both gates see the same signed configuration. Select a real route which requires human provenance. */
function routing_expect(string $case, bool $carries, ?string $reason = null, ?string $role = null): void
{
    $selection = ai_resolve_selection([], $role);
    routing_check($selection['_tenant_ai_status'] === 'active' && !ai_assistant_reviewed_route($selection['provider'],
        $selection['model'], $selection['_tenant_ai_auth'] ?? 'api_key'), $case . ' exercises the gated route');
    $fp = routing_current();
    $state = ai_assistant_resolve_decisions(routing_history(), $fp, $activation, $routing);
    routing_check($state === ($carries ? MP_APPROVAL_APPROVED : MP_APPROVAL_STALE), $case . ' resolver: ' . $state);
    routing_check(ai_assistant_selection_cleared($selection, db()) === $carries, $case . ' selection clearance');
    if ($carries) {
        routing_check($activation === ['source' => 'approval_carry', 'revision' => $GLOBALS['s15_ai']['revision'],
            'decision_id' => (int)routing_history()[0]['id']], $case . ' human provenance');
        routing_check(ai_assistant_approval_state()['source'] === 'approval_carry', $case . ' public source');
    } else {
        routing_check($activation === null, $case . ' no provenance');
    }
    if ($reason !== null) {
        routing_check(in_array($reason, $routing['carry_holds'] ?? [], true), $case . ' reason ' . $reason);
        $card = ai_assistant_review_context();
        $phrase = match ($reason) {
            'behavior' => "The Assistant's instructions or the kinds of script it may write changed since the approval.",
            'roles' => 'roles with their own model',
            'model' => 'model or effort setting', 'route' => 'between an API key and a subscription',
            'lab' => 'different model provider', 'roles_unavailable' => 'could not be read',
            'routing_changed' => 'changed while Milepost was checking',
        };
        routing_check(str_contains($card['explanation'], $phrase) && !str_contains($card['explanation'], $fp), $case . ' card reason');
    }
}
function routing_create_table(PDO $p): void
{
    if ($p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        mp_test_execute_sql_file($p, __DIR__ . '/../db/migrations/2026-11-29_assistant_approval_routing.sql');
        return;
    }
    $p->exec('CREATE TABLE IF NOT EXISTS assistant_approval_routing (
        decision_id INTEGER PRIMARY KEY REFERENCES automation_approval_decisions(id) ON DELETE RESTRICT,
        tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE RESTRICT, routing_json TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP);
        CREATE INDEX IF NOT EXISTS idx_assistant_approval_routing_tenant_id ON assistant_approval_routing(tenant_id)');
}

$routingChecks = 0;
$routingPolicy = [];
if (!isset($routingPdo)) {
    // Only the MySQL locking suffix is translated. The transaction, FK and constraint failures are real.
    $routingPdo = new class('sqlite::memory:') extends PDO {
        public int $transactionsStarted = 0;

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if (!empty($GLOBALS['failRoutingRead']) && str_contains($query, 'SELECT r.routing_json')) {
                throw new PDOException('Fixture snapshot read failure');
            }
            if (!empty($GLOBALS['failRoutingDecisionCheck']) && str_contains($query, 'SELECT id, decision, fingerprint FROM automation_approval_decisions')) {
                throw new PDOException('Fixture decision reread failure');
            }
            return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
        }
        public function beginTransaction(): bool
        {
            ++$this->transactionsStarted;
            $arrived = $GLOBALS['beforeRoutingTransaction'] ?? null;
            unset($GLOBALS['beforeRoutingTransaction']);
            if ($arrived !== null) $arrived();
            return parent::beginTransaction();
        }
    };
    $routingPdo->exec('PRAGMA foreign_keys = ON');
}
$p = $routingPdo;
$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$mysql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
if (!$mysql) {
    $p->exec("CREATE TABLE tenants (id INT UNSIGNED PRIMARY KEY);
        CREATE TABLE automation_approval_decisions (id INTEGER PRIMARY KEY, tenant_id INT UNSIGNED NOT NULL,
            subject_type VARCHAR(16), subject_id INT, fingerprint CHAR(64), decision VARCHAR(16), note TEXT,
            decided_by INT, decided_at DATETIME DEFAULT CURRENT_TIMESTAMP);
        CREATE INDEX idx_subject_tenant ON automation_approval_decisions (subject_type,subject_id,tenant_id,id);
        CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INT, user_id INT, agent_id INT, action VARCHAR(64),
            detail VARCHAR(512), ip VARCHAR(45), created_at DATETIME DEFAULT CURRENT_TIMESTAMP);
        INSERT INTO tenants VALUES (21),(22)");
}
routing_create_table($p);
routing_create_table($p);
s15_reset_ai();
$CONFIG['tenant_ai']['runner'] = ['url' => 'unix:/run/8west-subscription-runner/runner.sock',
    'app' => 'milepost', 'secret' => str_repeat('b', 64)];
$s15_ai['change_reply'] = static function (array $answer, array $request): array {
    if ($answer['status'] !== 'active') return $answer;
    $base = $GLOBALS['routingBase'];
    $role = $request['role'] ?? '';
    $slot = $GLOBALS['routingRoles'][$role] ?? $base;
    $answer = array_replace($answer, $slot);
    if ($role !== '') $answer['base_provider'] = $base['provider'];
    if (isset($slot['auth'])) {
        unset($answer['catalog']);
        $answer['version'] = 2;
        $answer['model_info'] = ['label' => 'Synthetic display name', 'efforts' => [$slot['effort']],
            'default_effort' => $slot['effort'], 'max_input_tokens' => 16000, 'max_output_tokens' => 4000,
            'capabilities' => ['text', 'structured'], 'rates' => null, 'rates_basis' => $slot['auth'] === 'subscription' ? 'subscription' : 'unknown'];
    }
    $change = $GLOBALS['routingChange'] ?? null;
    return $change === null ? $answer : $change($answer, $request);
};

$foreign = tenant_scope(22, static function (): int {
    routing_configure(routing_slot('openai', 'gpt-6-luna'), []);
    return routing_decide();
});
tenant_scope(21, static function () use ($p, $mysql, $foreign): void {
    $base = routing_slot('openai', 'gpt-tenant-model', 'subscription');
    $opus = routing_slot('anthropic', 'claude-opus-5-5');
    $sonnet = routing_slot('anthropic', 'claude-sonnet-5-5');
    $luna = routing_slot('openai', 'gpt-6-luna');
    $sol = routing_slot('openai', 'gpt-6.1-sol');
    $plan = ['auth' => 'subscription'] + $opus;
    $custom = routing_slot('anthropic', 'claude-tenant-model');
    routing_configure($base, ['reviewer' => $opus]);
    $expected = ['v' => 1, 'material' => ['provider' => $base['provider'], 'model' => $base['model'],
        'tenant_ai_effort' => 'low', 'tenant_ai_auth' => 'subscription', 'tenant_ai_role_revision' => $GLOBALS['s15_ai']['revision']],
        'roles' => ['reviewer' => $opus]];
    $status = ai_tenant_context();
    $material = ai_assistant_role_material(ai_assistant_material(), $status);
    $models = ai_assistant_role_models($status);
    routing_check($models['reviewer']['effort'] === 'low', 'signed role effort survives the memo');
    routing_check(ai_assistant_routing_snapshot($material + ['connection' => 'private'], $models) == $expected,
        'snapshot admits only the routing fields from the same base and role reads');
    routing_check(ai_assistant_routing_snapshot(['provider' => 'openai', 'model' => 'local'], []) === null,
        'local configuration has no snapshot');
    routing_check(ai_assistant_routing_valid($expected), 'well-formed snapshot');
    foreach (['v', 'material', 'roles'] as $key) {
        $bad = $expected;
        unset($bad[$key]);
        routing_check(!ai_assistant_routing_valid($bad), 'missing ' . $key);
    }
    foreach ([null, [], 1, ['v' => '1'] + $expected, ['v' => 2] + $expected, ['other' => 1] + $expected,
        ['roles' => null] + $expected, ['roles' => []] + $expected, ['roles' => ['bogus' => $opus]] + $expected,
        ['roles' => ['l1_tech' => $opus]] + $expected] as $bad) {
        routing_check(!ai_assistant_routing_valid($bad), 'malformed top-level or role map');
    }
    foreach (['provider' => [null, 'unknown'], 'model' => ['', [], str_repeat('x', 129)],
        'tenant_ai_effort' => [null, 1, str_repeat('e', 25)], 'tenant_ai_auth' => ['unknown', null],
        'tenant_ai_role_revision' => [null, 0, -1, '8', 1.5], 'extra' => ['private']] as $key => $values) {
        foreach ($values as $value) {
            $bad = $expected;
            $bad['material'][$key] = $value;
            routing_check(!ai_assistant_routing_valid($bad), 'malformed material ' . $key);
        }
    }
    foreach (array_keys($opus) as $key) {
        $bad = $expected;
        unset($bad['roles']['reviewer'][$key]);
        routing_check(!ai_assistant_routing_valid($bad), 'missing slot ' . $key);
        $bad['roles']['reviewer'][$key] = 5;
        routing_check(!ai_assistant_routing_valid($bad), 'ill-typed slot ' . $key);
    }
    $bad = $expected;
    $bad['roles']['reviewer']['label'] = 'extra';
    routing_check(!ai_assistant_routing_valid($bad), 'extra slot field');
    foreach (['provider', 'model', 'tenant_ai_effort'] as $key) {
        $bad = $expected;
        unset($bad['material'][$key]);
        routing_check(!ai_assistant_routing_valid($bad), 'missing base ' . $key);
    }
    $bad = $expected;
    unset($bad['material']['tenant_ai_role_revision']);
    routing_check(!ai_assistant_routing_valid($bad), 'roles without their signed revision');
    $approved = routing_decide();
    routing_check(ai_assistant_routing_read($p, $approved) == $expected, 'record and snapshot round trip');
    routing_check(ai_assistant_routing_read($p, $foreign) === null, 'foreign decision is invisible');
    $p->prepare('DELETE FROM assistant_approval_routing WHERE decision_id=? AND tenant_id=22')->execute([$foreign]);
    $denied = false;
    try { ai_assistant_routing_write($p, $foreign, $expected); } catch (RuntimeException) { $denied = true; }
    routing_check($denied && ai_assistant_routing_read($p, $foreign) === null, 'a tenant cannot write a snapshot against another tenant’s approval');
    routing_check(ai_assistant_routing_compare($expected, $status, $models) === [], 'identical slots including an unreviewed base');
    $haiku = routing_slot('anthropic', 'claude-haiku-4-5-20251001', 'api_key', '');
    routing_check(ai_assistant_routing_compare($expected, $status, ['reviewer' => $haiku]) === []
        && ai_assistant_routing_compare($expected, $status, ['reviewer' => ['effort' => 'high'] + $haiku]) === ['model'],
        'a reviewed model without effort controls accepts only empty effort');
    routing_configure($base, ['reviewer' => $sonnet]);
    routing_expect('unchanged unreviewed subscription base and new reviewed reviewer', true);
    $card = ai_assistant_review_context();
    routing_check(str_contains($card['explanation'], substr(routing_history()[0]['decided_at'], 0, 10))
        && !str_contains($card['explanation'], routing_current()), 'card names the human approval date');
    routing_check($card['roles'][0]['effort'] === $sonnet['effort'], 'card shows the effort from the compared role read');
    if (!$mysql) {
        $GLOBALS['failRoutingRead'] = true;
        routing_expect('snapshot read failure leaves both gates at their ordinary refusal', false);
        unset($GLOBALS['failRoutingRead']);
        $otherStore = new PDO('sqlite::memory:');
        routing_check(ai_assistant_resolve_decisions(routing_history(), routing_current(), $provenance, $routing, $otherStore) === MP_APPROVAL_STALE,
            'injected decision connection cannot borrow a snapshot from the default connection');
    }
    $fpB = routing_current();
    routing_configure($base, ['reviewer' => ['effort' => 'high'] + $sonnet]);
    routing_expect('second change still traces to the original human', true);
    routing_check(count(routing_history()) === 1 && routing_history()[0]['fingerprint'] !== $fpB, 'carry creates no decision');
    $remove = $p->prepare('DELETE FROM assistant_approval_routing WHERE decision_id=? AND tenant_id=?');
    $remove->execute([$approved, 21]);
    routing_expect('a previous carried configuration cannot stand in for the human snapshot', false);

    $reset = static function () use ($p): void {
        $p->exec('DELETE FROM assistant_approval_routing WHERE tenant_id IN (21,22)');
        $p->exec('DELETE FROM automation_approval_decisions WHERE tenant_id IN (21,22)');
    };
    foreach (['resolver', 'selection'] as $caller) {
        $reset();
        routing_configure($base, ['reviewer' => $opus]);
        routing_decide();
        routing_configure($base, ['reviewer' => $sonnet]);
        $fp = routing_current();
        $sel = ai_resolve_selection([]);
        $GLOBALS['routingChange'] = static function (array $answer, array $request) use ($p, $fp): array {
            if (isset($request['role'])) {
                unset($GLOBALS['routingChange']);
                $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision,note)
                    VALUES (21,'assistant',1,?,'rejected','review changed while ID answered')")->execute([$fp]);
            }
            return $answer;
        };
        $refused = $caller === 'resolver'
            ? ai_assistant_resolve_decisions(routing_history(), $fp, $provenance, $routing) !== MP_APPROVAL_APPROVED
            : !ai_assistant_selection_cleared($sel, $p);
        routing_check($refused && routing_history()[0]['decision'] === 'rejected', $caller . ' sees a new human rejection during the role read');
        unset($GLOBALS['routingChange']);
    }
    $reset();
    routing_configure($base, []);
    routing_decide();
    routing_configure($base, []);
    routing_check(ai_assistant_resolve_decisions(routing_history(), routing_current(), $provenance) === MP_APPROVAL_APPROVED
        && $provenance === null && ai_assistant_selection_cleared(ai_resolve_selection([]), $p),
        'without overrides a revision bump retains the exact human approval for an unreviewed subscription');
    foreach ([
        ['credential rotation with identical slots', $base, ['reviewer' => $custom], $base, ['reviewer' => $custom], null],
        ['reviewed API key change across labs', $base, ['scribe' => $luna], $base, ['scribe' => $sonnet], null],
        ['unreviewed role moves to a reviewed API key model', $base, ['reviewer' => $custom], $base, ['reviewer' => $sonnet], null],
        ['reviewed subscription change within one lab', $base, ['scribe' => $plan], $base, ['scribe' => ['auth' => 'subscription'] + $sonnet], null],
        ['subscription changes lab', $base, ['scribe' => $plan], $base, ['scribe' => ['auth' => 'subscription'] + $luna], 'lab'],
        ['API key to subscription', $base, ['reviewer' => $opus], $base, ['reviewer' => $plan], 'route'],
        ['subscription to API key', $base, ['reviewer' => $plan], $base, ['reviewer' => $opus], 'route'],
        ['role changes to an unreviewed model', $base, ['reviewer' => $opus], $base, ['reviewer' => $custom], 'model'],
        ['unreviewed role changes effort', $base, ['reviewer' => $custom], $base, ['reviewer' => ['effort' => 'high'] + $custom], 'model'],
        ['reviewed model with unreviewed effort', $base, ['reviewer' => $opus], $base, ['reviewer' => ['effort' => 'custom'] + $opus], 'model'],
        ['unreviewed base changes model', $base, [], ['model' => 'other-private'] + $base, [], 'model'],
        ['unreviewed base changes effort', $base, [], ['effort' => 'high'] + $base, [], 'model'],
        ['reviewed base changes effort', ['auth' => 'subscription'] + $luna, [], ['effort' => 'high', 'auth' => 'subscription'] + $luna, [], null],
        ['base changes route', $luna, [], ['auth' => 'subscription'] + $luna, [], 'route'],
        ['base subscription changes lab', ['auth' => 'subscription'] + $luna, [], $plan, [], 'lab'],
        ['role added', $base, [], $base, ['reviewer' => $opus], 'roles'],
        ['role removed', $base, ['reviewer' => $opus], $base, [], 'roles'],
    ] as [$case, $before, $oldRoles, $after, $newRoles, $reason]) {
        $reset();
        routing_configure($before, $oldRoles);
        routing_decide();
        routing_configure($after, $newRoles);
        routing_expect($case, $reason === null, $reason);
    }
    $mailReview = ai_assistant_notice_message(ai_assistant_review_context(forNotice: true), '');
    routing_check(str_contains(ai_assistant_review_context()['explanation'], 'roles with their own model has changed'),
        'approval card names the changed role set');
    $p->exec('DROP TABLE assistant_approval_routing');
    routing_check($mailReview === ai_assistant_notice_message(ai_assistant_review_context(), ''),
        'snapshot refusal keeps exactly the pre-migration notice subject and body');
    routing_create_table($p);
    // A v1 base has no auth field. Rebuilding its fingerprint must preserve that absence.
    $reset();
    $v1 = $luna;
    unset($v1['auth']);
    routing_configure($v1, ['reviewer' => $plan]);
    $v1Decision = routing_decide();
    routing_check(!array_key_exists('tenant_ai_auth', ai_assistant_routing_read($p, $v1Decision)['material']), 'v1 keeps absent auth');
    routing_configure($sol, ['reviewer' => $plan]);
    routing_expect('v1 API key to v2 reviewed API key', true, null, 'reviewer');
    routing_decide();
    routing_configure($v1, ['reviewer' => $plan]);
    routing_expect('v2 API key to reviewed v1 API key', true, null, 'reviewer');

    foreach (['system_prompt', 'diag_prompt', 'script_types'] as $field) {
        $reset();
        routing_configure($base, ['reviewer' => $opus]);
        $id = routing_decide();
        $old = ai_assistant_role_material(ai_assistant_material(), ai_tenant_context());
        if ($field === 'script_types') $old[$field][] = 'historical_type';
        else $old[$field] .= ' historical';
        $p->prepare('UPDATE automation_approval_decisions SET fingerprint=? WHERE id=? AND tenant_id=?')
            ->execute([ai_assistant_fingerprint($old), $id, 21]);
        routing_configure($base, ['reviewer' => $sonnet]);
        routing_expect('changed ' . $field, false, 'behavior');
    }
    $reset();
    routing_configure($base, ['reviewer' => $opus]);
    $id = routing_decide();
    $snapshot = ai_assistant_routing_read($p, $id);
    $json = static fn(array $v): string => json_encode($v, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR);
    $update = $p->prepare('UPDATE assistant_approval_routing SET routing_json=? WHERE decision_id=? AND tenant_id=?');
    routing_configure($base, ['reviewer' => $sonnet]);
    $bad = $snapshot;
    $bad['material']['model'] = 'forged-model';
    $update->execute([$json($bad), $id, 21]);
    routing_expect('snapshot material not bound to the decision', false, 'behavior');
    foreach (['bad json' => '{', 'extra field' => $json(['extra' => 1] + $snapshot),
        'duplicate member' => str_replace('"v":1', '"v":2,"v":1', $json($snapshot)),
        'unknown role' => $json(['roles' => ['other' => $opus]] + $snapshot), 'oversized' => str_repeat(' ', 4001) . $json($snapshot)] as $case => $raw) {
        $update->execute([$raw, $id, 21]);
        routing_check(ai_assistant_routing_read($p, $id) === null, $case . ' fails strict read');
        routing_expect($case, false);
    }
    $update->execute([$json($snapshot), $id, 21]);
    $p->prepare('UPDATE assistant_approval_routing SET tenant_id=22 WHERE decision_id=? AND tenant_id=21')->execute([$id]);
    routing_expect('another tenant owns the snapshot row', false);
    $p->prepare('UPDATE assistant_approval_routing SET tenant_id=21 WHERE decision_id=? AND tenant_id=22')->execute([$id]);
    $rejected = routing_decide('rejected');
    routing_check(ai_assistant_routing_read($p, $rejected) === null, 'rejection writes no snapshot');
    routing_configure($base, ['reviewer' => $opus]);
    routing_expect('newest human decision rejected', false);

    $reset();
    routing_configure($base, ['reviewer' => $opus]);
    routing_decide();
    routing_configure($base, ['reviewer' => $opus, 'scribe' => $sonnet]);
    $GLOBALS['routingChange'] = static fn(array $a, array $q): array => isset($q['role']) ? ['effort' => null] + $a : $a;
    routing_expect('added role is visible on the signed base even when its model is unreadable', false, 'roles');
    unset($GLOBALS['routingChange']);

    $reset();
    routing_configure($base, ['reviewer' => $opus]);
    routing_decide();
    routing_configure($base, ['reviewer' => $sonnet]);
    $GLOBALS['routingChange'] = static function (array $answer, array $request): array {
        if (($request['role'] ?? null) === 'reviewer') $answer['effort'] = 7;
        return $answer;
    };
    routing_expect('unreadable role effort', false, 'roles_unavailable');
    $GLOBALS['routingChange'] = static function (array $answer, array $request): array {
        if (($request['role'] ?? null) === null && ($request['expected_revision'] ?? null) !== null) ++$answer['credential_version'];
        return $answer;
    };
    routing_expect('fresh base differs after comparing roles', false, 'routing_changed');
    unset($GLOBALS['routingChange']);
    $GLOBALS['routingPolicy'] = null;
    routing_expect('missing policy', false);
    $GLOBALS['routingPolicy'] = [];
    $selection = ai_resolve_selection([]);
    routing_check(!ai_assistant_selection_cleared(['model' => 'different-selection'] + $selection, $p)
        && !ai_assistant_selection_cleared(['effort' => 'high'] + $selection, $p)
        && !ai_assistant_selection_cleared(['_tenant_ai_revision' => 1] + $selection, $p), 'only the actual compared slot clears');
    $why = null;
    routing_check(ai_assistant_routing_carry(routing_history(), str_repeat('a', 64), ai_tenant_context(), $p, $why) === null
        && $why === ['routing_changed'], 'caller fingerprint must describe the compared configuration');
    $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision,note)
        VALUES (21,'assistant',1,?,'approved','newest has no snapshot')")->execute([hash('sha256', 'another historical approval')]);
    routing_expect('only the newest human approval can supply the snapshot', false);

    $reset();
    $p->exec('DROP TABLE assistant_approval_routing');
    routing_check(!ai_assistant_routing_table($p) && ai_assistant_routing_read($p, 1) === null
        && !ai_assistant_routing_backfill($p), 'pre-migration storage');
    routing_configure($luna, []);
    $activationState = ai_assistant_approval_state();
    $unreviewed = ['_tenant_ai_status' => 'active'] + $base;
    $byPlan = ['_tenant_ai_auth' => 'subscription', '_tenant_ai_status' => 'active'] + $luna;
    routing_check($activationState['source'] === 'tenant_ai_activation' && !ai_assistant_selection_cleared($unreviewed, $p)
        && !ai_assistant_selection_cleared($byPlan, $p), 'activation cannot clear restricted selections');
    routing_configure($plan, []);
    $legacy = routing_decide();
    routing_check(ai_assistant_selection_cleared(ai_resolve_selection([]), $p), 'exact human decision works before migration');
    routing_configure(['auth' => 'subscription'] + $sonnet, []);
    foreach ([false, true] as $migrated) {
        if ($migrated) routing_create_table($p);
        $fp = routing_current();
        routing_check(ai_assistant_resolve_decisions(routing_history(), $fp, $provenance) === MP_APPROVAL_APPROVED
            && $provenance['source'] === 'tenant_ai_activation', 'no snapshot leaves legacy hash carry in force');
        routing_check(!ai_assistant_selection_cleared(ai_resolve_selection([]), $p) && !ai_assistant_selection_cleared($unreviewed, $p),
            'legacy carry cannot clear a subscription or an unreviewed route');
    }
    $transactionsBefore = $mysql ? null : $p->transactionsStarted;
    routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_routing_read($p, $legacy) === null, 'stale approval is never backfilled');
    if (!$mysql) routing_check($p->transactionsStarted === $transactionsBefore, 'stale pre-snapshot approval never begins a transaction');
    routing_configure($plan, []);
    $rejected = routing_decide('rejected');
    routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_routing_read($p, $legacy) === null
        && ai_assistant_routing_read($p, $rejected) === null, 'an exact older approval cannot be backfilled past a rejection');

    $reset();
    $absentApproval = static function (array $base, array $roles) use ($p): int {
        $p->exec('DROP TABLE assistant_approval_routing');
        routing_configure($base, $roles);
        $id = routing_decide();
        routing_create_table($p);
        $memo = &ai_assistant_role_memo();
        $memo = []; // a later cron request must read the roles
        return $id;
    };
    $old = $absentApproval($base, ['reviewer' => $opus]);
    $insertDecision = $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision,note)
        VALUES (21,'assistant',1,?,?,'fixture history')");
    $insertDecision->execute([hash('sha256', 'a newer different approval'), 'approved']);
    routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_routing_read($p, $old) === null,
        'an older exact approval never receives a snapshot past a newer stale approval');
    if (!$mysql) {
        $old = $absentApproval($base, ['reviewer' => $opus]);
        $fp = routing_current();
        // An administrator can reject after the cron's eligibility read and before its decision lock.
        $GLOBALS['beforeRoutingTransaction'] = static fn() => $insertDecision->execute([$fp, 'rejected']);
        routing_check(!ai_assistant_routing_backfill($p) && routing_history()[0]['decision'] === 'rejected'
            && ai_assistant_routing_read($p, $old) === null, 'locked reread observes a newer rejection');
        $old = $absentApproval($base, ['reviewer' => $opus]);
        $GLOBALS['beforeRoutingTransaction'] = static fn() => routing_configure($base, ['reviewer' => $sonnet]);
        routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_routing_read($p, $old) === null,
            'a fingerprint match before the transaction is checked again under the lock');
    }
    $reset();
    // The legacy rule recognizes this earlier model, so these cases distinguish an authoritative
    // snapshot refusal from a missing or unreadable snapshot.
    routing_configure($plan, []);
    $id = routing_decide();
    routing_configure(['auth' => 'subscription', 'effort' => 'custom'] + $sonnet, []);
    $fp = routing_current();
    routing_check(ai_assistant_routing_carry(routing_history(), $fp, ai_tenant_context(), $p, $why) === null && $why === ['model'],
        'the snapshot refuses the off-catalog effort with the model reason');
    routing_expect('valid snapshot refuses an off-catalog effort even on a legacy-eligible subscription', false, 'model');
    if (!$mysql) {
        $GLOBALS['failRoutingRead'] = true;
        routing_check(ai_assistant_resolve_decisions(routing_history(), $fp, $provenance) === MP_APPROVAL_APPROVED
            && $provenance['source'] === 'tenant_ai_activation', 'snapshot read error preserves legacy gate behavior');
        unset($GLOBALS['failRoutingRead']);
        routing_configure(['auth' => 'subscription'] + $sonnet, []);
        $GLOBALS['failRoutingDecisionCheck'] = true;
        routing_expect('exception after loading a valid snapshot keeps the gate stale', false);
        unset($GLOBALS['failRoutingDecisionCheck']);
        routing_configure(['auth' => 'subscription', 'effort' => 'custom'] + $sonnet, []);
    }
    $bad = ai_assistant_routing_read($p, $id);
    $bad['material']['model'] = 'different-model';
    $update->execute([$json($bad), $id, 21]);
    routing_expect('valid snapshot with material that does not match the approval prevents legacy carry', false, 'behavior');
    $update->execute(['{}', $id, 21]);
    routing_check(ai_assistant_resolve_decisions(routing_history(), routing_current(), $provenance) === MP_APPROVAL_APPROVED
        && $provenance['source'] === 'tenant_ai_activation' && !ai_assistant_selection_cleared(ai_resolve_selection([]), $p),
        'invalid snapshot preserves legacy gate behavior without clearing the subscription');
    $id = $absentApproval($base, ['reviewer' => $opus]);
    $GLOBALS['routingChange'] = static fn(array $a, array $q): array => isset($q['role']) ? ['effort' => null] + $a : $a;
    routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_routing_read($p, $id) === null, 'unreadable roles cannot be backfilled');
    $GLOBALS['routingChange'] = static function (array $a, array $q): array {
        if (isset($q['role'])) ++$GLOBALS['s15_ai']['revision'];
        return $a;
    };
    routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_routing_read($p, $id) === null, 'revision changes during the backfill role read');
    unset($GLOBALS['routingChange']);
    $id = $absentApproval($base, ['reviewer' => $opus]);
    $p->beginTransaction();
    routing_check(!ai_assistant_routing_backfill($p) && $p->inTransaction(), 'backfill preserves the caller transaction');
    $p->rollBack();
    routing_check(ai_assistant_routing_backfill($p) && !ai_assistant_routing_backfill($p), 'exact approval backfills once');
    routing_check(ai_assistant_routing_read($p, $id)['roles']['reviewer'] == $opus, 'backfill captures the signed role');
    $update->execute(['{', $id, 21]);
    routing_check(!ai_assistant_routing_backfill($p), 'even a malformed existing row is never replaced');
    $remove->execute([$id, 21]);
    $p->prepare('INSERT INTO assistant_approval_routing(decision_id,tenant_id,routing_json) VALUES (?,22,?)')->execute([$id, '{}']);
    routing_check(!ai_assistant_routing_backfill($p) && !$p->inTransaction() && ai_assistant_routing_read($p, $id) === null,
        'duplicate primary key during backfill is a quiet no-op');
    $remove->execute([$id, 22]);

    $p->exec($mysql ? "CREATE TRIGGER refuse_snapshot BEFORE INSERT ON assistant_approval_routing FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture insert failure'"
        : "CREATE TRIGGER refuse_snapshot BEFORE INSERT ON assistant_approval_routing BEGIN SELECT RAISE(ABORT, 'fixture insert failure'); END");
    $before = routing_history();
    $failed = ai_assistant_record_decision('approved', '', null, routing_current());
    routing_check(!$failed['ok'] && !$p->inTransaction() && routing_history() === $before
        && ai_assistant_routing_read($p, $id) === null, 'failed snapshot insert rolls back the real decision');
    $mailCalls = 0;
    $mail = static function () use (&$mailCalls): bool { ++$mailCalls; return true; };
    routing_check(!ai_assistant_routing_backfill($p) && ai_assistant_notice_tick($p, $mail) === 'not_due'
        && routing_history() === $before, 'failed backfill never changes the outcome of a tick');
    $p->exec('DROP TRIGGER refuse_snapshot');
    $GLOBALS['CONFIG']['ai']['enabled'] = false;
    routing_check(ai_assistant_notice_tick($p, $mail) === 'not_due' && ai_assistant_routing_read($p, $id) !== null,
        'tick backfills an exact active central approval even before its disabled/not-due return');
    $GLOBALS['CONFIG']['ai']['enabled'] = true;
    routing_configure($base, ['reviewer' => $sonnet]);
    routing_expect('reviewed model change after backfill', true);
    $now = time();
    $ref = ai_assistant_notice_ref(routing_current());
    $receipt = 'ref=' . $ref . ' decision=' . $id;
    $otherReceipt = $p->prepare('INSERT INTO audit_log(tenant_id,action,detail) VALUES (?,?,?)');
    $otherReceipt->execute([22, 'assistant_approval_carried', $receipt]);
    $otherReceipt->execute([21, 'assistant_approval_notice', $receipt]);
    $receipts = static fn(): array => $p->query("SELECT detail FROM audit_log WHERE tenant_id=21
        AND action='assistant_approval_carried' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    routing_check(ai_assistant_notice_tick($p, $mail, $now) === 'not_due' && ai_assistant_notice_tick($p, $mail, $now) === 'not_due'
        && $receipts() === [$receipt] && $mailCalls === 0, 'one tenant-scoped carry audit per configuration and no mail');
    routing_configure($base, ['reviewer' => ['effort' => 'high'] + $sonnet]);
    $second = 'ref=' . ai_assistant_notice_ref(routing_current()) . ' decision=' . $id;
    routing_check(ai_assistant_notice_tick($p, $mail, $now) === 'not_due' && $receipts() === [$receipt, $second]
        && $mailCalls === 0, 'a new configuration gets its own audit row');
    $p->prepare("UPDATE audit_log SET created_at=? WHERE tenant_id=21 AND action='assistant_approval_carried' AND detail=?")
        ->execute([gmdate('Y-m-d H:i:s', $now - MP_ASSISTANT_NOTICE_LOOKBACK_S), $second]);
    routing_check(ai_assistant_notice_tick($p, $mail, $now) === 'not_due' && $receipts() === [$receipt, $second, $second]
        && $mailCalls === 0, 'carry uses the same seven-day lookback as the notice');

    $reset();
    routing_configure($base, ['reviewer' => $opus]);
    $fp = routing_current();
    $GLOBALS['routingChange'] = static function (array $answer, array $request): array {
        if (isset($request['role'])) ++$GLOBALS['s15_ai']['revision'];
        return $answer;
    };
    $changed = ai_assistant_record_decision('approved', '', null, $fp);
    unset($GLOBALS['routingChange']);
    routing_check(!$changed['ok'] && routing_history() === [] && !$p->inTransaction()
        && (int)$p->query('SELECT COUNT(*) FROM assistant_approval_routing WHERE tenant_id=21')->fetchColumn() === 0,
        'routing changes during record: the final fingerprint check rolls the snapshot and decision back together');
    routing_configure($luna, []);
    $id = routing_decide();
    $raw = $p->prepare('SELECT routing_json FROM assistant_approval_routing WHERE decision_id=? AND tenant_id=?');
    $raw->execute([$id, 21]);
    $empty = json_decode($raw->fetchColumn(), false, 8, JSON_THROW_ON_ERROR);
    routing_check($empty->roles instanceof stdClass && (array)$empty->roles === []
        && !property_exists($empty->material, 'tenant_ai_role_revision'), 'empty role map stored as a JSON object with no revision');
    $empty->roles = [];
    $update->execute([json_encode($empty, JSON_THROW_ON_ERROR), $id, 21]);
    routing_check(ai_assistant_routing_read($p, $id) === null, 'JSON list cannot stand in for empty object');
    $GLOBALS['s15_ai']['status'] = 'unavailable';
    $local = routing_decide();
    routing_check(ai_assistant_routing_read($p, $local) === null && !ai_assistant_routing_backfill($p), 'non-central approval has no snapshot');
});
echo "$routingChecks Assistant routing checks passed.\n";
