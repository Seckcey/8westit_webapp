<?php
/** Two independent PHP requests contend at the first InnoDB lock, in a private CI database. */
declare(strict_types=1);

final class StandingRaceStatement extends PDOStatement
{
    protected function __construct(private Closure $before, private Closure $after) {}

    public function execute(?array $params = null): bool
    {
        ($this->before)($this->queryString);
        try {
            $ok = parent::execute($params);
        } catch (PDOException $error) {
            if (automation_standing_transient_error($error)) ++$GLOBALS['race_lock_errors'];
            throw $error;
        }
        ($this->after)($this->queryString);
        return $ok;
    }
}

function standing_race_participant(PDO $pdo, bool $first, callable $action): void
{
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=8');
    $GLOBALS['race_lock_errors'] = 0;
    $observed = false;
    $before = static function (string $sql) use (&$observed, $first): void {
        if ($observed || !preg_match('/\bFOR (UPDATE|SHARE)\b/i', $sql)) return;
        if (!preg_match('/SELECT (id|status) FROM tenants WHERE id\s*=\s*\? FOR UPDATE/i', $sql)) {
            throw new LogicException('First locking read must be the tenant');
        }
        $observed = true;
        if (!$first) { echo "WAITING\n"; fflush(STDOUT); }
    };
    $after = static function (string $sql) use ($first): void {
        static $held = false;
        if ($held || !$first || !str_contains($sql, 'FROM tenants') || !str_contains($sql, 'FOR UPDATE')) return;
        $held = true;
        echo "HELD\n"; fflush(STDOUT);
        stream_set_timeout(STDIN, 12);
        if (trim((string)fgets(STDIN)) !== 'release') throw new RuntimeException('Race barrier closed');
    };
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [StandingRaceStatement::class, [$before, $after]]);
    $ok = $action();
    if (!$observed || $GLOBALS['race_lock_errors'] !== 0) throw new RuntimeException('Missing tenant lock or retried lock failure');
    echo json_encode(['ok'=>$ok], JSON_THROW_ON_ERROR), "\n";
}

function standing_race_request(PDO $pdo, string $action, int $id, bool $first): void
{
    standing_test_application($pdo);
    $GLOBALS['CONFIG']['automation']['enabled'] = true;
    $fp = automation_approval_current_fingerprint('automation', $id);
    if ($action === 'reject') {
        $request = static fn() => automation_approval_record('automation', $id, 'rejected', 'Synthetic operator rejection', 1, $fp)['ok'];
    } elseif ($action === 'toggle') {
        $request = static fn() => automation_set_enabled($id, true)['ok'];
    } elseif ($action === 'claim') {
        $request = static function () use ($pdo, $id, $fp): bool {
            // The device poll's tenant and queued-row locks surround the real managed approval gate.
            $pdo->beginTransaction();
            $tenant = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
            $tenant->execute([1]);
            if ($tenant->fetchColumn() !== 'active') throw new LogicException('Fixture tenant missing');
            $job = $pdo->prepare("SELECT id FROM jobs WHERE id=? AND status='queued' FOR UPDATE");
            $job->execute([$id]);
            if (!$job->fetchColumn()) throw new LogicException('Fixture job is not queued');
            $ok = automation_approval_claim_gates_locked($pdo, $id, $fp)['approval_current'];
            $pdo->prepare("UPDATE jobs SET status=? WHERE id=? AND status='queued'")->execute([$ok ? 'running' : 'expired', $id]);
            $pdo->commit();
            return $ok;
        };
    } else {
        throw new InvalidArgumentException('Unknown fixture action');
    }
    standing_race_participant($pdo, $first, $request);
}

/** Install the material the normal policy preview and the locking races both read. */
function standing_test_automation_schema(PDO $pdo): void
{
    mp_test_execute_sql($pdo, "ALTER TABLE automation_approval_decisions MODIFY id INT NOT NULL AUTO_INCREMENT,
        ADD subject_type VARCHAR(16), ADD subject_id INT, ADD fingerprint CHAR(64), ADD note VARCHAR(500),
        ADD decided_by INT UNSIGNED, ADD decided_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        ADD INDEX decision_range(tenant_id,subject_type,subject_id), MODIFY tenant_id INT UNSIGNED,
        ADD FOREIGN KEY (tenant_id) REFERENCES tenants(id), ADD FOREIGN KEY (decided_by) REFERENCES users(id);
        CREATE TABLE scripts(id INT PRIMARY KEY, tenant_id INT, version INT, catalog_key VARCHAR(64), catalog_revision CHAR(64),
            catalog_imported_at DATETIME, name VARCHAR(200), description TEXT, language VARCHAR(32), platform VARCHAR(32),
            body TEXT, risk_level VARCHAR(16), review_required INT, generated_by_ai INT, ai_review_status VARCHAR(16)) ENGINE=InnoDB;
        CREATE TABLE automations(id INT PRIMARY KEY, tenant_id INT, script_id INT, name VARCHAR(128), match_rule VARCHAR(100),
            cooldown_min INT, max_per_day INT, is_enabled INT) ENGINE=InnoDB;
        CREATE TABLE automation_v2_policies(automation_id INT PRIMARY KEY, match_rule_key VARCHAR(100), match_metric_key VARCHAR(96),
            match_instance VARCHAR(100), verification_timeout_min INT, circuit_failure_limit INT, circuit_window_min INT,
            tenant_hourly_cap INT, eligible_seen_within_min INT) ENGINE=InnoDB;
        CREATE TABLE script_schedules(id INT PRIMARY KEY, tenant_id INT, script_id INT, name VARCHAR(128),
            recurrence VARCHAR(16), interval_min INT, is_enabled INT) ENGINE=InnoDB;
        CREATE TABLE jobs(id INT PRIMARY KEY, status VARCHAR(16)) ENGINE=InnoDB;");
}

/** Both child commands use the given disposable schema. Confirm InnoDB sees a tenant-row wait before releasing the first. */
function standing_race_pair(PDO $pdo, string $schema, array $firstCommand, array $secondCommand, callable $check): array
{
    $start = static function (array $command, string $position): array {
        $process = proc_open([...$command, $position], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start race participant');
        stream_set_timeout($pipes[1], 12);
        return [$process, $pipes];
    };
    $finish = static function (array $worker): bool {
        [$proc, $pipes] = $worker;
        fclose($pipes[0]);
        $out = fgets($pipes[1]); fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        if (proc_close($proc) !== 0 || $err !== '') throw new RuntimeException('Race worker failed: ' . $err);
        return json_decode((string)$out, true, 4, JSON_THROW_ON_ERROR)['ok'];
    };
    $leader = $start($firstCommand, 'first');
    $check(trim((string)fgets($leader[1][1])) === 'HELD', 'first request holds the tenant lock');
    $other = $start($secondCommand, 'second');
    $check(trim((string)fgets($other[1][1])) === 'WAITING', 'second request attempts the tenant lock');
    $wait = $pdo->prepare("SELECT COUNT(*) FROM performance_schema.data_lock_waits w
        JOIN performance_schema.data_locks requested ON requested.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
        WHERE requested.OBJECT_SCHEMA=? AND requested.OBJECT_NAME='tenants'");
    $deadline = microtime(true) + 4;
    do {
        $wait->execute([$schema]);
        $waiting = (int)$wait->fetchColumn() > 0;
        if (!$waiting) usleep(10000);
    } while (!$waiting && microtime(true) < $deadline);
    fwrite($leader[1][0], "release\n"); fflush($leader[1][0]);
    $outcomes = [$finish($leader), $finish($other)];
    $check($waiting, 'InnoDB observed contention on the tenant row');
    return $outcomes;
}

function standing_race_cases(PDO $pdo, PDO $otherConnection, string $schema): void
{
    $insert = static function (string $table, array $row) use ($pdo): void {
        $sql = 'INSERT INTO ' . $table . '(' . implode(',', array_keys($row)) . ') VALUES(' . implode(',', array_fill(0, count($row), '?')) . ')';
        $pdo->prepare($sql)->execute(array_values($row));
    };
    $entry = array_column(mp_builtin_script_catalog(), null, 'key')['fix_restart_spooler'];
    $script = standing_test_script($entry);
    $insert('scripts', $script);
    wa_check(automation_standing_set_by_admin($pdo, 'medium', 3)['ok'], 'race fixture enabled revision four');
    foreach ([['reject','claim'], ['claim','reject'], ['reject','toggle'], ['toggle','reject']] as $i => [$first, $second]) {
        $id = 20 + $i;
        $jobCase = in_array('claim', [$first,$second], true);
        $profile = $entry['self_heal'];
        $rule = $profile['triggers'][0]['rule_key'];
        $insert('automations', ['id'=>$id,'tenant_id'=>1,'script_id'=>7,'name'=>'Synthetic repair','match_rule'=>$rule,
            'cooldown_min'=>$profile['cooldown_min'],'max_per_day'=>$profile['max_per_day'],'is_enabled'=>(int)$jobCase]);
        $insert('automation_v2_policies', self_healing_v2_profile_bind($id, $profile, $rule)['policy']);
        $insert('jobs', ['id'=>$id,'status'=>'queued']);
        $command = static fn(string $action) => [PHP_BINARY, __DIR__.'/automation_standing_mysql_test.php', 'request', $schema, $action, (string)$id];
        [$firstOk, $secondOk] = standing_race_pair($pdo, $schema, $command($first), $command($second), 'wa_check');
        wa_check($firstOk, "$first commits successfully");
        wa_check($secondOk === ($second === 'reject'), "$second observes the serialized state with no deadlock");
        $state = automation_approval_state('automation', $id);
        wa_check($state['state'] === MP_APPROVAL_REJECTED && count(automation_approval_decisions_for('automation', $id)) === 1,
            'one rejection is current and no later claim or enable can pass');
        $row = automation_approval_fetch_subject('automation', $id);
        wa_check((bool)$row['is_enabled'] === ($jobCase || $first === 'toggle'), 'switch reflects the committed order');
        if ($jobCase) {
            $job = $pdo->prepare('SELECT status FROM jobs WHERE id=?'); $job->execute([$id]);
            wa_check($job->fetchColumn() === ($first === 'claim' ? 'running' : 'expired'), 'queued job reflects which request won');
        }
    }

    wa_check(automation_standing_set_by_admin($pdo, 'off', 4)['ok'], 'withdraw the policy before previewing live blocked fixes');
    $profile = $entry['self_heal'];
    $rule = $profile['triggers'][0]['rule_key'];
    $ids = range(1000000001, 1000000199);
    foreach ($ids as $id) {
        $insert('automations', ['id'=>$id, 'tenant_id'=>1, 'script_id'=>7, 'name'=>'Live fix ' . $id,
            'match_rule'=>$rule, 'cooldown_min'=>$profile['cooldown_min'], 'max_per_day'=>$profile['max_per_day'],
            'is_enabled'=>(int)($id === $ids[0])]);
        $insert('automation_v2_policies', self_healing_v2_profile_bind($id, $profile, $rule)['policy']);
    }
    $scheduleId = $ids[0];
    $insert('script_schedules', ['id'=>$scheduleId, 'tenant_id'=>1, 'script_id'=>7, 'name'=>'Nightly check',
        'recurrence'=>'interval', 'interval_min'=>60, 'is_enabled'=>0]);
    $fp = automation_approval_current_fingerprint('schedule', $scheduleId);
    wa_check(automation_approval_record('schedule', $scheduleId, 'approved', '', 1, $fp)['ok'], 'the administrator approves the Off schedule while its script needs approval');
    $preview = static fn(): array => automation_standing_starting_items($pdo, automation_standing_read($pdo), ['low', 'medium']);
    $rendered = $preview();
    wa_check($rendered['low'] === [] && array_keys($rendered['medium']) === ['a' . $ids[0]], 'initial MySQL preview contains exactly one live fix');
    mp_active_tenant_write($otherConnection, 1, static function (PDO $connection) use ($ids, $scheduleId): void {
        tenant_query($connection, 'UPDATE automations SET is_enabled=1 WHERE tenant_id=? AND id>=?', [1, $ids[0]]);
        tenant_query($connection, 'UPDATE script_schedules SET is_enabled=1 WHERE tenant_id=? AND id=?', [1, $scheduleId]);
    });
    $state = static fn(): array => [automation_standing_read($pdo),
        $pdo->query('SELECT * FROM automation_standing_policy_history ORDER BY revision')->fetchAll(),
        $pdo->query('SELECT * FROM audit_log ORDER BY id')->fetchAll()];
    $before = $state();
    wa_check(automation_standing_set_by_admin($pdo, 'medium', 5, true, 'a' . $ids[0])['reason'] === 'confirm_running'
        && $state() === $before, 'the setter sees switches committed by the second connection since render and writes nothing');
    $refreshed = array_keys($preview()['medium']);
    $keys = [...array_map(static fn(int $id): string => 'a' . $id, $ids), 's' . $scheduleId];
    wa_check($refreshed === $keys && automation_standing_set_by_admin($pdo, 'medium', 5, false, implode(',', $refreshed))['reason'] === 'confirm_running'
        && $state() === $before, 'a fresh list still needs its tick and refusal leaves all three tables unchanged');
    // A material-only writer can hold these locks. The policy setter must not wait for them.
    $otherConnection->beginTransaction();
    try {
        $otherConnection->query('SELECT id FROM automations WHERE tenant_id=1 FOR UPDATE')->fetchAll();
        $otherConnection->query('SELECT id FROM script_schedules WHERE tenant_id=1 FOR UPDATE')->fetchAll();
        $otherConnection->query('SELECT p.automation_id FROM automation_v2_policies p JOIN automations a ON a.id=p.automation_id
            WHERE a.tenant_id=1 FOR UPDATE')->fetchAll();
        $otherConnection->query('SELECT id FROM scripts WHERE tenant_id=1 FOR UPDATE')->fetchAll();
        $otherConnection->query('SELECT id FROM automation_approval_decisions WHERE tenant_id=1 FOR UPDATE')->fetchAll();
        wa_check(automation_standing_set_by_admin($pdo, 'medium', 5, true, implode(',', $refreshed))['ok'],
            'the confirmed policy commits while the material rows and decision ranges are locked on the second connection');
    } finally {
        $otherConnection->rollBack();
    }
    $detail = $otherConnection->query("SELECT detail FROM audit_log WHERE action='standing_approval_set' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $prefix = 'old_enabled=0 old_max_risk=low old_revision=5 new_enabled=1 new_max_risk=medium new_revision=6 starts_count=200 starts=';
    wa_check(strlen($detail) <= 512 && str_starts_with($detail, $prefix) && str_ends_with($detail, '+more'),
        'the existing MySQL column stores the total for 200 starting items and the overflow marker');
    $shown = explode(',', substr($detail, strlen($prefix), -strlen('+more')));
    wa_check($shown === array_slice($keys, 0, count($shown)) && count($shown) < count($keys)
        && strlen($detail . ',' . $keys[count($shown)]) > 512, 'the receipt fits as many whole typed keys as the actual policy text allows');
}
