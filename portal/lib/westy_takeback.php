<?php
declare(strict_types=1);

const WESTY_TAKEBACK_REFUSALS = ['ticket_touched','too_soon','limit_reached','not_needs_human','version_conflict','binding_changed'];
const WESTY_TAKEBACK_FINAL = ['ticket_touched','limit_reached','binding_changed'];
const WESTY_TAKEBACK_CONFLICTS = ['version_conflict','not_needs_human'];
const WESTY_TAKEBACK_REFUSAL_LIMIT = 3;

final class WestyTakebackPaused extends RuntimeException {}
final class WestyTakebackUnbound extends RuntimeException {}

function westy_takeback_enabled(): bool
{
    $retry = cfg('westy_queue', [])['retry'] ?? [];
    return is_array($retry) && (!array_key_exists('takeback_enabled', $retry) || $retry['takeback_enabled'] === true);
}

function westy_takeback_request(array $w, int $expectedVersion, string $grantKey, int $attempt): array
{
    return array_replace(westy_continuation_request($w), [
        'action'=>'takeback', 'expected_version'=>$expectedVersion, 'grant_key'=>$grantKey, 'attempt'=>$attempt,
    ]);
}

function westy_takeback_request_valid(array $r): bool
{
    return westy_continuation_keys($r, ['schema_version','action','event_key','workflow_key','tenant_slug','customer_id',
        'alert_key','expected_version','grant_key','continuation_key','summary','occurred_at','attempt'])
        && westy_continuation_request_identity_valid($r) && $r['action'] === 'takeback'
        && is_int($r['expected_version']) && $r['expected_version'] > 0 && westy_workflow_uuid_valid($r['grant_key'])
        && $r['continuation_key'] === null && $r['summary'] === '' && in_array($r['attempt'], [1,2], true);
}

function westy_takeback_http_refusal(int $code, mixed $request, mixed $data): ?string
{
    return $code === 409 && is_array($request) && westy_takeback_request_valid($request)
        && is_array($data) && westy_continuation_keys($data, ['ok','error']) && $data['ok'] === false
        && in_array($data['error'], WESTY_TAKEBACK_REFUSALS, true) ? $data['error'] : null;
}

/** The sender exposes only protocol refusals from a 409, or a successful response body. */
function westy_takeback_reply(array $request, array $reply, int $ticket): array
{
    $refusal = westy_takeback_http_refusal(409, $request, $reply);
    if ($refusal !== null) return ['result'=>$refusal, 'status'=>null];
    if (westy_takeback_request_valid($request) && westy_continuation_status_body_valid($request, $reply, $ticket)
        && $reply['state'] === 'needs_human' && ($reply['pending_grant']['issuer'] ?? null) === 'system'
        && $reply['pending_grant']['grant_key'] === $request['grant_key'] && $reply['version'] === $request['expected_version']) {
        return ['result'=>'granted', 'status'=>$reply];
    }
    return ['result'=>'unavailable', 'status'=>null];
}

function westy_takeback_note(PDO $pdo, array $w, string $grantKey, int $attempt, string $result): void
{
    $tid = tenant_require();
    if ((int)$w['tenant_id'] !== $tid || !westy_workflow_uuid_valid($w['id']) || (int)$w['session_id'] < 1
        || !westy_workflow_uuid_valid($grantKey) || !in_array($attempt, [1,2], true)
        || !in_array($result, [...WESTY_TAKEBACK_REFUSALS,'granted','unavailable','sending'], true)) {
        throw new LogicException('Invalid take-back note');
    }
    $detail = sprintf('workflow=%s session=%d grant=%s attempt=%d result=%s', $w['id'], $w['session_id'], $grantKey, $attempt, $result);
    mp_active_tenant_write($pdo, $tid, static function () use ($pdo,$tid,$w,$detail): void {
        mp_audit_write($pdo, $tid, null, (int)$w['agent_id'], 'westy_takeback', $detail, '', true);
    });
}

function westy_takeback_state(PDO $pdo, array $w): array
{
    if ((int)$w['tenant_id'] !== tenant_require() || !westy_workflow_uuid_valid($w['id'])) throw new LogicException('Invalid take-back scope');
    $records = westy_continuation_records($pdo, $w['id'], 'takeback');
    $state = ['open'=>null,'granted'=>0,'granted_keys'=>[],'last_granted_at'=>null,'final'=>null,
        'last_result'=>null,'last_send_at'=>null,'conflicts'=>0];
    $latest = null;
    // Headers are newest first. A superseded key never becomes the open request again.
    foreach ($records as $key=>$record) {
        if ($record['session_id'] === (int)$w['session_id']) {
            $latest = $key;
            $state['open'] = $record;
            $state['last_send_at'] = strtotime($record['created_at']);
            break;
        }
    }
    $notes = $pdo->prepare("SELECT detail,created_at FROM audit_log WHERE tenant_id=? AND action='westy_takeback'
        AND detail LIKE ? ORDER BY id");
    $notes->execute([tenant_require(), 'workflow='.$w['id'].' %']);
    foreach ($notes as $note) {
        if (!preg_match('/^workflow=([a-f0-9-]+) session=([0-9]+) grant=([a-f0-9-]+) attempt=([12]) result=([a-z_]+)$/D', $note['detail'], $m)
            || $m[1] !== $w['id'] || !isset($records[$m[3]]) || $records[$m[3]]['session_id'] !== (int)$m[2]
            || $records[$m[3]]['attempt'] !== (int)$m[4] || ($at = westy_workflow_utc($note['created_at'])) === null) {
            throw new RuntimeException('continuation_archive_corrupt');
        }
        [,,$session,$key,,$result] = $m;
        if ($result === 'granted' && !isset($state['granted_keys'][$key])) {
            $state['granted_keys'][$key] = true;
            ++$state['granted'];
            $state['last_granted_at'] = max($state['last_granted_at'] ?? 0, $at);
        }
        if ((int)$session !== (int)$w['session_id']) continue;
        if (in_array($result, WESTY_TAKEBACK_FINAL, true)) $state['final'] = $result;
        if ($result === 'granted') $state['conflicts'] = 0;
        if (in_array($result, WESTY_TAKEBACK_CONFLICTS, true)) ++$state['conflicts'];
        if ($key !== $latest) continue;
        $state['last_result'] = $result;
        $state['last_send_at'] = $at;
        if ($result !== 'unavailable' && $result !== 'sending') $state['open'] = null;
    }
    return $state;
}

function westy_takeback_decide(array $state, ?string $eligible, ?int $retryAt, array $policy, int $now): array
{
    if (!$policy['takeback_enabled']) return ['action'=>'stop','reason'=>'disabled'];
    if ($eligible !== null) return ['action'=>$eligible === 'waiting' ? 'wait' : 'stop','reason'=>$eligible];
    if ($state['final'] !== null) return ['action'=>'stop','reason'=>$state['final']];
    if ($state['conflicts'] >= WESTY_TAKEBACK_REFUSAL_LIMIT) return ['action'=>'stop','reason'=>'refusal_limit'];
    $granted = $state['granted'];
    if ($granted >= $policy['max_attempts']) return ['action'=>'stop','reason'=>'limit_reached'];
    if (($retryAt !== null && $now < $retryAt) || ($granted > 0 && $now < $state['last_granted_at'] + 60*$policy['backoff_minutes'][$granted])) {
        return ['action'=>'wait','reason'=>'waiting'];
    }
    $result = $state['last_result'];
    if ($result === 'too_soon' || in_array($result, WESTY_TAKEBACK_CONFLICTS, true)) {
        $wait = $now < $state['last_send_at'] + 3600;
        return ['action'=>$wait ? 'wait' : 'send_new','reason'=>$result];
    }
    if ($state['open'] !== null && $now < strtotime($state['open']['created_at']) + 86400) {
        return ['action'=>$now < $state['last_send_at'] + 21600 ? 'wait' : 'resend','reason'=>'pending'];
    }
    return ['action'=>'send_new','reason'=>'eligible'];
}

function westy_takeback_bound(PDO $pdo, array $w, array $grant): bool
{
    if ((int)$w['tenant_id'] !== tenant_require() || ($grant['issuer'] ?? null) !== 'system'
        || !westy_workflow_uuid_valid($grant['grant_key'] ?? null)) return false;
    $record = westy_continuation_record($pdo, $w['id'], $grant['grant_key'], 'takeback');
    if (!$record || $record['session_id'] !== (int)$w['session_id'] || $record['expected_version'] !== $grant['expected_version']
        || $record['grant_key'] !== $grant['grant_key'] || !hash_equals($record['request_sha256'], hash('sha256', $record['body']))) return false;
    $r = westy_continuation_json($record['body']);
    return $r !== null && westy_takeback_request_valid($r) && $r['workflow_key'] === $w['id']
        && $r['customer_id'] === $w['customer_id'] && $r['tenant_slug'] === $w['tenant_slug']
        && $r['alert_key'] === 'alert:'.(int)$w['alert_id'] && $r['grant_key'] === $record['grant_key']
        && $r['expected_version'] === $record['expected_version'] && $r['attempt'] === $record['attempt'];
}

function westy_takeback_counts(?string $increment = null): array
{
    static $counts = ['sent'=>0,'granted'=>0,'final'=>0,'waiting'=>0,'held'=>0,'unbound'=>0,'expired'=>0];
    if ($increment !== null) ++$counts[$increment];
    return $counts;
}

/** Return true on the first sighting. The tenant row lock serializes the audit check and insert. */
function westy_takeback_unbound_seen(PDO $pdo, string $workflowId): bool
{
    $tid = tenant_require();
    if (!westy_workflow_uuid_valid($workflowId)) throw new InvalidArgumentException('Invalid take-back workflow');
    $detail = 'workflow='.$workflowId;
    return mp_active_tenant_write($pdo, $tid, static function () use ($pdo,$tid,$detail): bool {
        $seen = $pdo->prepare("SELECT 1 FROM audit_log WHERE tenant_id=? AND action='westy_takeback_unbound' AND detail=? LIMIT 1");
        $seen->execute([$tid,$detail]);
        if ($seen->fetchColumn() !== false) return false;
        mp_audit_write($pdo, $tid, null, null, 'westy_takeback_unbound', $detail, '', true);
        return true;
    });
}

/** Called under the queue, start-agent and session mutexes, after a fresh status exchange. */
function westy_takeback_step(PDO $pdo, array $w, array $status, callable $sender, ?int $now = null): array
{
    if ($pdo->inTransaction()) throw new LogicException('Take-back must own its commit');
    if ((int)$w['tenant_id'] !== tenant_require() || $w['remote_state'] !== 'needs_human' || $w['pending_payload'] !== null) return ['state'=>'ineligible'];
    if (!westy_takeback_enabled()) return ['state'=>'ineligible','reason'=>'disabled'];
    $identity = westy_continuation_request($w);
    $identity['event_key'] = $status['event_key'] ?? null;
    if (!westy_continuation_status_valid($identity, $status, (int)$w['ticket_id']) || $status['state'] !== 'needs_human'
        || $status['pending_grant'] !== null || $status['ticket']['assignee_id'] === null
        || $status['ticket']['merged_into_id'] !== null || $status['ticket']['resolved_at'] !== null
        || !in_array($status['ticket']['status'], ['open','in_progress','waiting'], true)) return ['state'=>'ineligible'];
    require_once __DIR__.'/westy_automatic_retry.php';
    $now ??= time();
    $conflicts = 0;
    try {
        $prepared = mp_active_tenant_write($pdo, tenant_require(), static function () use ($pdo,$w,$status,$now,&$conflicts): array {
            $current = tenant_query($pdo, 'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? FOR UPDATE',
                [tenant_require(),$w['id']])->fetch(PDO::FETCH_ASSOC);
            if (!$current || (int)$current['session_id'] !== (int)$w['session_id'] || $current['remote_state'] !== 'needs_human'
                || $current['pending_payload'] !== null || (int)$current['attempts'] >= 10
                || (int)$current['remote_version'] !== (int)$w['remote_version'] || (int)$current['ticket_id'] !== $status['ticket_id']
                || $current['customer_id'] !== $status['customer_id'] || $current['tenant_slug'] !== $status['tenant_slug']
                || $status['alert_key'] !== 'alert:'.(int)$current['alert_id']) return ['state'=>'ineligible'];
            $item = westy_queue_item_for_session($pdo, (int)$current['session_id']);
            if (!$item) return ['state'=>'ineligible'];
            $eligible = westy_retry_eligible($pdo, $current, $item, $now, $retryAt);
            $state = westy_takeback_state($pdo, $current);
            $conflicts = $state['conflicts'];
            $decision = westy_takeback_decide($state, $eligible, $retryAt, westy_retry_policy()+['takeback_enabled'=>true], $now);
            if ($decision['action'] === 'wait') {
                westy_takeback_counts('waiting');
                return ['state'=>'waiting','reason'=>$decision['reason']];
            }
            if ($decision['action'] === 'stop') return ['state'=>'ineligible','reason'=>$decision['reason']];
            $history = westy_continuation_history($pdo, $current);
            westy_continuation_ready($pdo, $current, $history);
            // An uncertain send may reuse its exact bytes only while the fresh status has the same version.
            if ($decision['action'] === 'resend' && $state['open']['expected_version'] === $status['version']) {
                $record = $state['open'];
                // Reserve this resend before I/O so a crash cannot cause a resend on every minute tick.
                westy_takeback_note($pdo, $current, $record['grant_key'], $record['attempt'], 'sending');
                return $record;
            }
            $grant = westy_workflow_uuid();
            $attempt = $state['granted'] + 1;
            $request = westy_takeback_request($current, $status['version'], $grant, $attempt);
            $request['occurred_at'] = gmdate('Y-m-d\TH:i:s\Z', $now);
            if (!westy_takeback_request_valid($request)) throw new LogicException('Invalid take-back request');
            $body = json_encode($request, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            return westy_continuation_record($pdo, $current['id'], $grant, 'takeback', [
                'grant_key'=>$grant,'attempt'=>$attempt,'session_id'=>(int)$current['session_id'],'item_id'=>$history['item_id'],
                'expected_version'=>$status['version'],'body'=>$body,'request_sha256'=>hash('sha256',$body),'created_at'=>$request['occurred_at'],
            ], null, (int)$current['agent_id']);
        });
    } catch (Throwable $e) {
        if (westy_continuation_refusal($e)) return ['state'=>'not_ready','reason'=>$e->getMessage()];
        throw $e;
    }
    if (isset($prepared['state'])) return $prepared;
    $request = westy_continuation_json($prepared['body']);
    if (!$request || !westy_takeback_request_valid($request) || $request['grant_key'] !== $prepared['grant_key']
        || !hash_equals($prepared['request_sha256'], hash('sha256',$prepared['body']))) throw new RuntimeException('continuation_archive_corrupt');
    westy_takeback_counts('sent');
    try { $reply = $sender($prepared['body']); }
    catch (Throwable $e) {
        westy_takeback_note($pdo,$w,$prepared['grant_key'],$prepared['attempt'],'unavailable');
        throw $e;
    }
    $result = westy_takeback_reply($request, is_array($reply) ? $reply : [], (int)$w['ticket_id'])['result'];
    westy_takeback_note($pdo, $w, $prepared['grant_key'], $prepared['attempt'], $result);
    if ($result === 'granted') westy_takeback_counts('granted');
    $refusalLimit = in_array($result, WESTY_TAKEBACK_CONFLICTS, true) && $conflicts + 1 >= WESTY_TAKEBACK_REFUSAL_LIMIT;
    if ($refusalLimit || in_array($result, WESTY_TAKEBACK_FINAL, true)) westy_takeback_counts('final');
    if ($refusalLimit) {
        fwrite(STDERR, 'Westy take-back '.$w['id'].' stopped after repeated refusals: '.$result.'.'.PHP_EOL);
    }
    return ['state'=>'takeback','result'=>$result];
}
