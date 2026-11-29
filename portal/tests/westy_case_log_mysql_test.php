<?php
/** MySQL 8.0 only; dedicated synthetic database, no configured application database is opened. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
$host=getenv('MILEPOST_TEST_DB_HOST');$base=getenv('MILEPOST_TEST_DB_NAME');
if (getenv('CI')!=='true' || !in_array($host,['127.0.0.1','localhost'],true)
    || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/',(string)$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES') {
    fwrite(STDERR,"S5 requires the explicitly enabled disposable loopback MySQL test database.\n");exit(2);
}
require __DIR__.'/westy_case_log_fixture.php';
require __DIR__.'/westy_case_log_cases.php';
require_once __DIR__.'/sql_file.php';
$dsn='mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT')?:3306).';charset=utf8mb4';
$dbUser=getenv('MILEPOST_TEST_DB_USER');$dbPass=getenv('MILEPOST_TEST_DB_PASS')?:'';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];

/** Each caller owns a different workflow and holds a compatible lock on the same empty index gap. */
function s5_deadlock_caller(PDO $p, string $case, string $ready, string $peerReady): string
{
    $p->exec('SET SESSION innodb_lock_wait_timeout=3');
    $p->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $p->beginTransaction();
    try {
        $tid = tenant_require();
        tenant_query($p, "UPDATE westy_alert_workflows SET last_error='caller_before' WHERE tenant_id=? AND id=?", [$tid,$case]);
        $key = 'deadlock:append';
        // Both new case IDs sort beyond the last entry. Their first INSERTs need this same gap.
        $gap = tenant_query($p, 'SELECT seq FROM westy_case_log_entries FORCE INDEX (uq_westy_case_log_step)
            WHERE tenant_id=? AND case_id=? AND step_key=? FOR UPDATE', [$tid,$case,$key]);
        if ($gap->fetchColumn() !== false) throw new RuntimeException('M11 expected an empty step-key gap');
        if (!touch($ready)) throw new RuntimeException('M11 could not publish lock readiness');
        $deadline = microtime(true) + 5;
        while (!is_file($peerReady) && microtime(true) < $deadline) usleep(10000);
        if (!is_file($peerReady)) return 'barrier_timeout';

        $row = westy_case_log_step($p, $case, $key, 'note', 'Concurrent case update.', ['system'=>true]);
        // Deliberately follow the normal caller path. A swallowed deadlock would autocommit this marker.
        tenant_query($p, 'UPDATE westy_alert_workflows SET attempts=1 WHERE tenant_id=? AND id=?', [$tid,$case]);
        if (!$p->inTransaction()) throw new RuntimeException('M11 the hook returned to a caller outside its transaction');
        $p->commit();
        return $row === null ? 'caller_only' : 'committed';
    } catch (WestyCaseLogTransactionLost $lost) {
        $cause = $lost->getPrevious();
        if ($cause instanceof PDOException) {
            if ((int)($cause->errorInfo[1] ?? 0) === 1213) {
                // Observe the engine's rollback before the caller's finally can clean anything up.
                $w = westy_case_log_case($p, $case);
                if (!$w || $w['last_error'] !== null || (int)$w['attempts'] !== 0 || $p->inTransaction()) {
                    throw new RuntimeException('M11 the deadlock victim retained caller state');
                }
                return 'victim';
            }
            if ((int)($cause->errorInfo[1] ?? 0) === 1205) return 'timeout_rollback';
        }
        throw $lost;
    } finally {
        if ($p->inTransaction()) $p->rollBack();
    }
}

$mode = $argv[1] ?? null;
if (in_array($mode, ['writer','deadlock'], true)) {
    $schema=$argv[2]??'';
    if (!preg_match('/^'.preg_quote($base,'/').'_s5_[a-f0-9]{6}$/D',$schema)) exit(2);
    $p=new PDO($dsn.';dbname='.$schema,$dbUser,$dbPass,$options);
    $p->exec("SET time_zone='+00:00'");
    if ($mode === 'deadlock') {
        echo tenant_scope(1, static fn() => s5_deadlock_caller($p, $argv[3], $argv[4], $argv[5]));
        exit(0);
    }
    $deadline=microtime(true)+10;
    while (!is_file($argv[5]) && microtime(true)<$deadline) usleep(10000);
    if (!is_file($argv[5])) exit(3);
    $r=tenant_scope(1,static fn()=>westy_case_log_step($p,$argv[3],$argv[4],'note','Concurrent synthetic writer.',['system'=>true]));
    exit($r===null?4:0);
}
$admin=new PDO($dsn,$dbUser,$dbPass,$options);
$schema=$base.'_s5_'.bin2hex(random_bytes(3));
$admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
try {
    $p=new PDO($dsn.';dbname='.$schema,$dbUser,$dbPass,$options);$p->exec("SET time_zone='+00:00'");
    s5_fixture($p);
    // Only CREATE TABLE statements claim rerunnability; ALTER and triggers are once-only.
    $statements=mp_test_sql_statements(file_get_contents(mp_test_migration('2026-11-20_westy_case_log.sql')));
    foreach ($statements as $statement) if (preg_match('/CREATE TABLE IF NOT EXISTS westy_case_log_/',$statement)) $p->exec($statement);
    s5_check(true,'M1 table statements apply twice without touching rows');
    tenant_scope(1,static function()use($p,$dsn,$schema,$dbUser,$dbPass,$options):void {
        $case=s5_case($p,22)['id'];
        $other=new PDO($dsn.';dbname='.$schema,$dbUser,$dbPass,$options);
        $p->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $p->beginTransaction();
        try {
            // A keeps this read view. The writer's FOR UPDATE and the trigger's FOR SHARE
            // must both see the step that B commits after this first plain SELECT.
            $read=tenant_query($p,'SELECT seq FROM westy_case_log_entries WHERE tenant_id=? AND case_id=?',[1,$case]);
            s5_check($read->fetchAll(PDO::FETCH_COLUMN)===[],'M3 A starts with an empty consistent read');
            $first=westy_case_log_step($other,$case,'snapshot:b','note','Committed by B.',['system'=>true]);
            s5_check(($first['seq']??0)===1 && !$other->inTransaction(),'M3 B commits the first step while A stays open');
            $read->execute([1,$case]);
            s5_check($read->fetchAll(PDO::FETCH_COLUMN)===[],'M3 A still sees its old snapshot on a plain read');
            $inserts=static fn()=>(int)$p->query("SHOW SESSION STATUS LIKE 'Com_insert'")->fetch(PDO::FETCH_NUM)[1];
            $before=$inserts();
            $duplicate=westy_case_log_step($p,$case,'snapshot:b','note','Duplicate from A.',['system'=>true]);
            s5_check($duplicate===null && $inserts()===$before,'M3 A recognizes B’s duplicate without attempting an INSERT');
            $next=westy_case_log_step($p,$case,'snapshot:a','note','Appended by A.',['system'=>true]);
            s5_check(($next['seq']??0)===2 && $p->inTransaction(),'M3 the trigger accepts sequence two despite A’s older snapshot');
            $p->commit();
        } finally {
            if ($p->inTransaction()) $p->rollBack();
        }
        $rows=westy_case_log_rows($other,$case);
        s5_check(array_column($rows,'step_key')===['snapshot:b','snapshot:a'] && westy_case_log_verify($case,$rows),
            'M3 both committed steps form one valid chain');
    });
    s5_cases($p);
    tenant_scope(1,static function()use($p,$dsn,$schema,$dbUser,$dbPass,$options):void {
        $w=s5_case($p,20);$row=westy_case_log_step($p,$w['id'],'control:1','note','Positive insert.',['system'=>true]);
        s5_check(($row['seq']??0)===1,'M1 first INSERT VALUES succeeds with a shared read of its own table');
        $denied=static function(callable $fn,string $message):bool {try{$fn();return false;}catch(PDOException $e){return $e->getCode()==='45000' && str_contains($e->getMessage(),$message);}};
        s5_check($denied(static fn()=>$p->prepare('UPDATE westy_case_log_entries SET summary=? WHERE case_id=?')->execute(['Altered',$w['id']]),'case_log_append_only'),'M1 UPDATE refused with exact trigger reason');
        s5_check($denied(static fn()=>$p->prepare('DELETE FROM westy_case_log_entries WHERE case_id=?')->execute([$w['id']]),'case_log_retained'),'M1 DELETE refused with exact trigger reason');
        $insert=static function(int $seq,int $tenant,string $type='system',string $key='system:milepost',?int $member=null,?int $user=null)use($p,$w):void {
            $p->prepare("INSERT INTO westy_case_log_entries(tenant_id,case_id,seq,step_key,occurred_at,actor_type,actor_key,ai_staff_id,user_id,kind,summary,cause_code,customer_visible,entry_sha256)
                VALUES(?,?,?,'raw:probe','2026-11-17 12:00:00',?,?,?,?,'note','Synthetic.','unknown',0,?)")
                ->execute([$tenant,$w['id'],$seq,$type,$key,$member,$user,str_repeat('a',64)]);
        };
        s5_check($denied(static fn()=>$insert(3,1),'case_log_sequence'),'M1 wrong sequence refused');
        s5_check($denied(static fn()=>$insert(2,2),'case_log_tenant'),'M1 wrong tenant refused with correct sequence');
        foreach ([['system','system:milepost ',null,null],['user','safeharbor-user:1',null,1],['user','milepost-user:2',null,2],
            ['ai_staff','system:milepost',3,null],['ai_staff','ai-staff:8west:scribe:1',2,null],
            ['ai_staff','ai-staff:other:scribe:1',4,null]] as $actor) {
            s5_check($denied(static fn()=>$insert(2,1,...$actor),'case_log_actor_key'),'M1/M6 raw insert refused for invalid actor');
        }
        s5_check(westy_case_log_step($p,$w['id'],'control:2','note','Second valid insertion.')!==null,'M1 positive control after refusals');
        $p->prepare("UPDATE westy_alert_workflows SET remote_state='resolved' WHERE id=?")->execute([$w['id']]);
        s5_check(westy_case_log_seal($p,$w)===true,'M8 forward seal control');
        s5_check($denied(static fn()=>$p->prepare('UPDATE westy_alert_workflows SET log_sealed_seq=1 WHERE id=?')->execute([$w['id']]),'case_log_seal_backward'),'M8 trigger refuses backwards seal');
        s5_check($denied(static fn()=>$p->prepare('UPDATE westy_alert_workflows SET log_sha256=? WHERE id=?')->execute([str_repeat('f',64),$w['id']]),'case_log_seal_backward'),'M8 same sequence cannot change hash');
        // A corrupt historical chain must be observable, never silently re-sealed.
        $p->exec('DROP TRIGGER westy_case_log_no_update');
        $probe=new PDO($dsn.';dbname='.$schema,$dbUser,$dbPass,$options);
        s5_check(westy_case_log_available($probe),'M7 fresh runtime probe needs only the installed tables and columns');
        $p->prepare('UPDATE westy_case_log_entries SET summary=? WHERE case_id=? AND seq=1')->execute(['Tampered.',$w['id']]);
        s5_check(westy_case_log_seal($p,$w)===null && westy_case_log_timeline($p,20)['matches']===false,'M8/M14 mismatch refuses seal and displays mismatch');
        $p->exec("CREATE TRIGGER westy_case_log_no_update BEFORE UPDATE ON westy_case_log_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_append_only'");
    });
    $concurrent=tenant_scope(1,static fn()=>s5_case($p,21));$barrier=tempnam(sys_get_temp_dir(),'s5-barrier-');unlink($barrier);
    $processes=[];
    try {
        foreach ([1,2] as $n) {
            $pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,'writer',$schema,$concurrent['id'],'race:'.$n,$barrier],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($proc)) throw new RuntimeException('M3 child could not start');
            fclose($pipes[0]);$processes[]=[$proc,$pipes];
        }
        touch($barrier);
        foreach ($processes as [$proc,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            s5_check(proc_close($proc)===0,'M3 concurrent child successfully appended');
        }
    } finally { if (is_file($barrier)) unlink($barrier); }
    tenant_scope(1,static function()use($p,$concurrent):void {
        $rows=westy_case_log_rows($p,$concurrent['id']);
        s5_check(array_map('intval',array_column($rows,'seq'))===[1,2] && westy_case_log_verify($concurrent['id'],$rows),'M3 two concurrent writers form a consecutive valid chain');
    });
    tenant_scope(1, static function () use ($p, $schema, $s5Root): void {
        if (!(int)$p->query('SELECT @@GLOBAL.innodb_deadlock_detect')->fetchColumn()) {
            echo "SKIP M11 log deadlock: InnoDB deadlock detection is disabled\n";
            return;
        }
        // s5_case pads the session ID into the case key, so the next two IDs sort above every seeded case.
        $lastId = (int)tenant_query($p, 'SELECT MAX(session_id) FROM westy_alert_workflows WHERE tenant_id=?', [tenant_require()])->fetchColumn();
        $cases = [s5_case($p, $lastId + 1)['id'], s5_case($p, $lastId + 2)['id']];
        $tail = tenant_query($p, 'SELECT COUNT(*) FROM westy_case_log_entries WHERE tenant_id=? AND case_id>=?', [1,$cases[0]]);
        s5_check((int)$tail->fetchColumn() === 0, 'M11 both new keys share the upper index gap');
        $a = $s5Root.'/caller-a.ready';
        $b = $s5Root.'/caller-b.ready';
        $proc = proc_open([PHP_BINARY,__FILE__,'deadlock',$schema,$cases[1],$b,$a],
            [1=>['pipe','w'],2=>['pipe','w']], $pipes);
        if (!is_resource($proc)) throw new RuntimeException('M11 could not start the peer caller');
        try {
            $first = s5_deadlock_caller($p, $cases[0], $a, $b);
            $deadline = microtime(true) + 10;
            while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) usleep(10000);
            if ($status['running']) {
                echo "SKIP M11 log deadlock: peer exceeded the bounded rendezvous and lock wait\n";
                return;
            }
            $second = trim(stream_get_contents($pipes[1]));
            s5_check($status['exitcode'] === 0, 'M11 peer caller finished without an unhandled error');
        } finally {
            if (proc_get_status($proc)['running']) proc_terminate($proc);
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($proc);
            foreach ([$a,$b] as $file) if (is_file($file)) unlink($file);
        }
        $outcomes = [$first, $second];
        foreach ($outcomes as $i => $outcome) {
            s5_check(in_array($outcome, ['victim','committed','caller_only','barrier_timeout','timeout_rollback'], true),
                'M11 caller returned a recognized transaction outcome');
            $w = westy_case_log_case($p, $cases[$i]);
            $rows = westy_case_log_rows($p, $cases[$i]);
            $committed = in_array($outcome, ['committed','caller_only'], true);
            s5_check($w['last_error'] === ($committed ? 'caller_before' : null) && (int)$w['attempts'] === (int)$committed,
                'M11 '.$outcome.' has the expected durable before and after writes');
            s5_check(array_column($rows,'step_key') === ($outcome === 'committed' ? ['deadlock:append'] : [])
                && westy_case_log_verify($cases[$i], $rows), 'M11 '.$outcome.' has the expected committed log');
        }
        sort($outcomes);
        if (!in_array('victim', $outcomes, true)) {
            echo 'SKIP M11 log deadlock: no MySQL 1213, caller outcomes '.implode(', ', $outcomes)."\n";
            return;
        }
        s5_check($outcomes === ['committed','victim'], 'M11 one caller sees the real 1213 and the survivor commits');
    });
    echo $s5Checks." S5 MySQL checks passed\n";
} finally { $admin->exec('DROP DATABASE `'.$schema.'`'); }
