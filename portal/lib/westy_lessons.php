<?php
/** Learn from sealed case evidence. This worker never dispatches a repair or calls a model. */
declare(strict_types=1);
require_once __DIR__.'/tenancy.php';
require_once __DIR__.'/westy_workflow_learning.php';
require_once __DIR__.'/repair_recipes.php';
require_once __DIR__.'/automation_approval.php';

function westy_lesson_recallable(array $lesson): bool
{
    return (int)$lesson['didnt_work_count'] < (int)$lesson['successes'];
}

function westy_lessons_for_recall(PDO $pdo, int $tenantId, int $clientId, string $causeCode, int $limit = 3): array
{
    $limit = min(3, max(0, $limit));
    if ($limit === 0) return [];
    try {
        // Filter before LIMIT. The length check keeps MySQL's space-padded ASCII collation an exact match.
        return tenant_query($pdo, "SELECT cause_code,fix_kind,fix_key,catalog_key,successes,didnt_work_count,
                last_success_at,last_failed_at,summaries,failed_attempts
            FROM westy_lessons WHERE tenant_id=? AND client_id=? AND cause_code=? AND LENGTH(cause_code)=LENGTH(?)
                AND didnt_work_count<successes
            ORDER BY last_success_at DESC,id DESC LIMIT $limit", [$tenantId, $clientId, $causeCode, $causeCode], $tenantId)
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02' || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            && str_contains($e->getMessage(), 'no such table'))) return [];
        throw $e;
    }
}

/** A stored newline or heading stays inside its JSON string when the planner reads the array. */
function westy_lesson_recall_text(array $lesson): string
{
    $fix = $lesson['fix_kind'] === 'recipe' ? 'recipe '.$lesson['fix_key'] : 'catalog '.$lesson['catalog_key'];
    $summaries = json_decode($lesson['summaries'], false, 16, JSON_THROW_ON_ERROR);
    $attempts = json_decode($lesson['failed_attempts'], false, 16, JSON_THROW_ON_ERROR);
    if (!is_array($summaries) || !is_array($attempts)) throw new UnexpectedValueException('Invalid stored lesson lists');
    $tried = [];
    foreach ($attempts as $attempt) {
        if (in_array($attempt->fix_kind ?? null, ['recipe', 'catalog'], true) && is_string($attempt->fix_key ?? null)) {
            $tried[] = $attempt->fix_kind.' '.$attempt->fix_key;
        }
    }
    $json = json_encode([
        'cause' => $lesson['cause_code'], 'fix' => $fix, 'worked' => (int)$lesson['successes'],
        'last_success' => substr($lesson['last_success_at'], 0, 10), 'later_failed' => (int)$lesson['didnt_work_count'],
        'last_failed' => $lesson['last_failed_at'] === null ? null : substr($lesson['last_failed_at'], 0, 10),
        'summaries' => array_values(array_filter($summaries, 'is_string')), 'tried_without_success' => $tried,
    ], JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP);
    // Preserve even a verbatim copy of the heading as data, with just one literal heading on the wire.
    $heading = trim(WESTY_LESSON_RECALL_SEPARATOR);
    return str_replace($heading, '\u0056'.substr($heading, 1), $json);
}

/** Both passes exclude marked cases. A terminal finding can be actionable before QA finishes. */
function westy_lessons_candidates(PDO $pdo, int $tenantId, bool $failures, int $limit, ?array $after = null): array
{
    $condition = $failures
        ? "(r.verdict IN ('void','fault_zero') OR EXISTS (
            SELECT 1 FROM westy_case_log_entries e WHERE e.tenant_id=w.tenant_id AND e.case_id=w.id
            AND e.seq<=w.log_sealed_seq AND e.kind='finding' AND e.step_key LIKE 'outcome:%'))"
        : "(w.remote_state='resolved' AND r.verdict='passed')";
    $params = [$tenantId];
    $cursor = '';
    if ($after !== null) {
        $cursor = ' AND (w.log_sealed_at>? OR (w.log_sealed_at=? AND w.id>?))';
        array_push($params, $after['log_sealed_at'], $after['log_sealed_at'], $after['id']);
    }
    $limit = max(0, $limit);
    return tenant_query($pdo, "SELECT w.id,w.log_sealed_at FROM westy_alert_workflows w
        LEFT JOIN ai_supervisor_reviews r ON r.tenant_id=w.tenant_id AND r.case_id=w.id
        LEFT JOIN westy_lesson_case_marks m ON m.tenant_id=w.tenant_id AND m.case_id=w.id
        WHERE w.tenant_id=? AND w.log_sealed_at IS NOT NULL AND m.case_id IS NULL AND $condition $cursor
        ORDER BY w.log_sealed_at,w.id LIMIT $limit", $params, $tenantId)->fetchAll(PDO::FETCH_ASSOC);
}

/** The case lock in S5 protects the seal. This projection stops at its recorded sequence. */
function westy_lessons_log(PDO $pdo, int $tenantId, array $case): array
{
    $entries = tenant_query($pdo, 'SELECT seq,step_key,kind,cause_code,summary,evidence_sha256
        FROM westy_case_log_entries WHERE tenant_id=? AND case_id=? AND seq<=? ORDER BY seq',
        [$tenantId, $case['id'], $case['log_sealed_seq']], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    $actions = $outcomes = $summaries = [];
    $cause = 'unknown';
    foreach ($entries as $entry) {
        if ($entry['cause_code'] !== 'unknown') $cause = $entry['cause_code'];
        if (count($summaries) < 6 && in_array($entry['kind'], ['hypothesis','probe','finding'], true)) {
            $summaries[] = $entry;
        }
        if ($entry['kind'] === 'action' && preg_match('/\Arepair_attempt:([1-9][0-9]*)\z/', $entry['step_key'], $match)) {
            $actions[$match[1]] = $entry;
        } elseif (in_array($entry['kind'], ['verify','finding'], true)
            && preg_match('/\Aoutcome:([1-9][0-9]*)\z/', $entry['step_key'], $match)) {
            $outcomes[$match[1]] = $entry['kind'];
        }
    }
    // Action and outcome may have the same timestamp and be appended in either order.
    $outcomes = array_intersect_key($outcomes, $actions);
    $healed = array_keys($outcomes, 'verify', true);
    $run = $healed ? end($healed) : (array_key_last($outcomes) ?? array_key_last($actions));
    if ($run !== null && $actions[$run]['cause_code'] !== 'unknown') $cause = $actions[$run]['cause_code'];
    return compact('actions','outcomes','summaries','cause','run');
}

/**
 * The action and attempt carry the dispatched body hash. The outcome's dispatch-time approval
 * fingerprint also binds the script ID and catalog provenance, even if two scripts have identical bytes.
 */
function westy_lessons_fix(PDO $pdo, int $tenantId, array $case, int $run, array $action): ?array
{
    $automation = tenant_query($pdo, 'SELECT a.*,t.script_sha256,o.trigger_rule_key,o.approval_fingerprint,
            p.automation_id,p.match_rule_key,p.match_metric_key,p.match_instance,p.verification_timeout_min,
            p.circuit_failure_limit,p.circuit_window_min,p.tenant_hourly_cap,p.eligible_seen_within_min
        FROM westy_repair_attempts t
        JOIN automation_runs ar ON ar.id=t.automation_run_id AND ar.agent_id=? AND ar.alert_id=?
        JOIN automations a ON a.id=ar.automation_id AND a.tenant_id=t.tenant_id
        JOIN automation_run_outcomes o ON o.automation_run_id=ar.id
        LEFT JOIN automation_v2_policies p ON p.automation_id=a.id
        WHERE t.tenant_id=? AND t.workflow_id=? AND t.automation_run_id=?',
        [$case['agent_id'], $case['alert_id'], $tenantId, $case['id'], $run], $tenantId)->fetch(PDO::FETCH_ASSOC);
    if (!$automation || !hash_equals($automation['script_sha256'], (string)$action['evidence_sha256'])) return null;
    $script = tenant_query($pdo, "SELECT * FROM scripts WHERE tenant_id=? AND id=?
        AND catalog_key IS NOT NULL AND catalog_key<>''", [$tenantId, $automation['script_id']], $tenantId)->fetch(PDO::FETCH_ASSOC);
    if (!$script || !hash_equals($automation['script_sha256'], hash('sha256', $script['body']))) return null;
    $automation['v2_policy'] = $automation['automation_id'] === null ? null : $automation;
    $approved = automation_approval_automation_fingerprint($automation, automation_approval_script_fingerprint($script));
    if ($approved === '' || !hash_equals($approved, $automation['approval_fingerprint'])) return null;
    $rule = $automation['trigger_rule_key'];
    $key = $script['catalog_key'];
    $recipe = (westy_repair_recipe($rule)['catalog_key'] ?? null) === $key;
    return ['fix_kind' => $recipe ? 'recipe' : 'catalog', 'fix_key' => $recipe ? $rule : $key,
        'catalog_key' => $key, 'script_sha256' => $automation['script_sha256']];
}

/** Names are only used in memory to scrub summaries, once per tenant batch. */
function westy_lessons_name_patterns(PDO $pdo, int $tenantId, bool $includeEmails = false): array
{
    $names = [];
    $email = $includeEmails ? 'email' : 'NULL';
    $rows = tenant_query($pdo, "SELECT hostname,display_name,NULL FROM agents WHERE agents.tenant_id=?
        UNION ALL SELECT name,NULL,NULL FROM clients WHERE clients.tenant_id=?
        UNION ALL SELECT full_name,username,$email FROM users WHERE users.tenant_id=?", array_fill(0, 3, $tenantId), $tenantId);
    while ($row = $rows->fetch(PDO::FETCH_NUM)) {
        foreach ($row as $name) {
            $name = trim((string)$name);
            if ($name !== '') $names[$name] = preg_quote($name, '~');
        }
    }
    uksort($names, static fn($a, $b) => strlen((string)$b) <=> strlen((string)$a));
    $patterns = [];
    foreach (array_chunk($names, 48) as $chunk) {
        $patterns[] = '~(?<![\pL\pN])(?:'.implode('|', $chunk).')(?![\pL\pN])~iu';
    }
    return $patterns;
}

function westy_lessons_summaries(PDO $pdo, int $tenantId, array $case, array $entries, array $names): array
{
    $summaries = [];
    foreach ($entries as $entry) {
        $text = $entry['summary'];
        if ($entry['kind'] === 'probe' && preg_match('/\Aprobe:([1-9][0-9]*)\z/', $entry['step_key'], $match)) {
            // S5 appends the output/excerpt after the hypothesis. Only keep a confirmed hypothesis prefix.
            $hypothesis = tenant_query($pdo, 'SELECT p.hypothesis FROM westy_diag_sessions s
                JOIN westy_diag_probes p ON p.session_id=s.id
                WHERE s.tenant_id=? AND s.workflow_key=? AND s.agent_id=? AND p.id=?',
                [$tenantId, $case['id'], $case['agent_id'], $match[1]], $tenantId)->fetchColumn();
            $prefix = westy_case_text((string)$hypothesis, 4000);
            $text = $prefix !== '' && ($text === $prefix || str_starts_with($text, $prefix.' '))
                ? $prefix : 'A diagnostic probe was recorded.';
        } elseif ($entry['kind'] === 'finding' && str_starts_with($entry['step_key'], 'event:')) {
            // Adaptive progress events can contain strings from the device.
            $text = 'Diagnostic progress was recorded.';
        }
        $text = preg_replace($names, '[redacted name]', $text) ?? '[details removed]';
        $text = westy_case_text($text, 300);
        if ($text !== '') $summaries[] = $text;
    }
    return $summaries;
}

/** JSON objects may be returned with a different field order by MySQL. Compare the two key values. */
function westy_lessons_failed_attempts(array $first, array $second): array
{
    $unique = [];
    foreach (array_merge($first, $second) as $fix) {
        $unique[$fix['fix_kind'].'/'.$fix['fix_key']] = ['fix_kind' => $fix['fix_kind'], 'fix_key' => $fix['fix_key']];
        if (count($unique) === 6) break;
    }
    return array_values($unique);
}

/** mp_active_tenant_write serializes this read/modify/write and the case mark in one transaction. */
function westy_lessons_success(PDO $pdo, int $tenantId, array $case, array $log, array $fix, ?array $lesson, array $names): int
{
    $at = $case['log_sealed_at'];
    $newest = !$lesson || $at >= $lesson['last_success_at'];
    $failures = [];
    foreach ($log['outcomes'] as $run => $kind) {
        if ($kind !== 'finding') continue;
        $failed = westy_lessons_fix($pdo, $tenantId, $case, $run, $log['actions'][$run]);
        if ($failed) $failures[] = $failed;
    }
    $prior = $lesson ? json_decode($lesson['failed_attempts'], true, 16, JSON_THROW_ON_ERROR) : [];
    $failedJson = json_encode($newest ? westy_lessons_failed_attempts($failures, $prior)
        : westy_lessons_failed_attempts($prior, $failures), JSON_THROW_ON_ERROR);
    $summaries = $newest ? json_encode(westy_lessons_summaries($pdo, $tenantId, $case, $log['summaries'], $names), JSON_THROW_ON_ERROR)
        : $lesson['summaries'];
    if (!$lesson) {
        tenant_query($pdo, "INSERT INTO westy_lessons
            (tenant_id,client_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,verify_outcome,
             summaries,failed_attempts,successes,first_success_at,last_success_at)
            VALUES (?,?,?,?,?,?,?,'healed',?,?,1,?,?)",
            [$tenantId, $case['client_id'], $log['cause'], $fix['fix_kind'], $fix['fix_key'], $fix['catalog_key'],
             $fix['script_sha256'], $summaries, $failedJson, $at, $at], $tenantId);
        return (int)$pdo->lastInsertId();
    }
    tenant_query($pdo, 'UPDATE westy_lessons SET successes=successes+1,catalog_key=?,script_sha256=?,summaries=?,
        failed_attempts=?,first_success_at=?,last_success_at=? WHERE tenant_id=? AND id=?',
        [$newest ? $fix['catalog_key'] : $lesson['catalog_key'], $newest ? $fix['script_sha256'] : $lesson['script_sha256'],
         $summaries, $failedJson, min($at, $lesson['first_success_at']), max($at, $lesson['last_success_at']),
         $tenantId, $lesson['id']], $tenantId);
    return (int)$lesson['id'];
}

function westy_lessons_process(PDO $pdo, int $tenantId, string $caseId, bool $failures, ?array &$names): ?string
{
    // Re-read the review, owner, seal and mark after acquiring the tenant write lock.
    $case = tenant_query($pdo, 'SELECT w.id,w.agent_id,w.alert_id,w.remote_state,w.log_sealed_at,w.log_sealed_seq,
            c.id AS client_id,r.verdict,r.state AS review_state,s.finding
        FROM westy_alert_workflows w
        LEFT JOIN agents ag ON ag.id=w.agent_id AND ag.tenant_id=w.tenant_id
        LEFT JOIN clients c ON c.id=ag.client_id AND c.tenant_id=w.tenant_id AND c.suite_customer_id=w.customer_id
        LEFT JOIN ai_supervisor_reviews r ON r.tenant_id=w.tenant_id AND r.case_id=w.id
        LEFT JOIN ai_supervisor_samples s ON s.tenant_id=w.tenant_id AND s.case_id=w.id
        LEFT JOIN westy_lesson_case_marks m ON m.tenant_id=w.tenant_id AND m.case_id=w.id
        WHERE w.tenant_id=? AND w.id=? AND w.log_sealed_at IS NOT NULL AND m.case_id IS NULL',
        [$tenantId, $caseId], $tenantId)->fetch(PDO::FETCH_ASSOC);
    if (!$case) return null;
    $passed = $case['verdict'] === 'passed' && $case['remote_state'] === 'resolved';
    if (!$failures && !$passed) return null;
    $log = westy_lessons_log($pdo, $tenantId, $case);
    $run = $log['run'];
    $outcome = $log['outcomes'][$run] ?? null;
    $negative = in_array($case['verdict'], ['void','fault_zero'], true) || $outcome === 'finding';
    $lessonId = null;
    if ($passed && $case['finding'] === 'needs_person') {
        if ($failures) return null;
        $result = 'needs_person';
    } else {
        if ($failures !== $negative) return null;
        $fix = $run !== null && $case['client_id'] !== null && $log['cause'] !== 'unknown'
            ? westy_lessons_fix($pdo, $tenantId, $case, $run, $log['actions'][$run]) : null;
        $lesson = null;
        if ($fix) {
            $lesson = tenant_query($pdo, 'SELECT * FROM westy_lessons WHERE tenant_id=? AND client_id=?
                AND cause_code=? AND fix_kind=? AND fix_key=?',
                [$tenantId, $case['client_id'], $log['cause'], $fix['fix_kind'], $fix['fix_key']], $tenantId)->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if ($negative) {
            if ($lesson && $case['log_sealed_at'] >= $lesson['first_success_at']) {
                $lessonId = (int)$lesson['id'];
                tenant_query($pdo, 'UPDATE westy_lessons SET didnt_work_count=didnt_work_count+1,last_failed_at=?
                    WHERE tenant_id=? AND id=?',
                    [max($case['log_sealed_at'], $lesson['last_failed_at'] ?? ''), $tenantId, $lessonId], $tenantId);
                $result = 'failed_note';
            } elseif ($case['review_state'] === null || $case['review_state'] === 'enqueued') {
                return null;
            } else {
                $result = 'not_eligible';
            }
        } elseif ($case['client_id'] === null || $log['cause'] === 'unknown') {
            $result = 'not_eligible';
        } elseif (!$fix || $outcome !== 'verify') {
            $result = 'no_fix';
        } else {
            $names ??= westy_lessons_name_patterns($pdo, $tenantId);
            $lessonId = westy_lessons_success($pdo, $tenantId, $case, $log, $fix, $lesson, $names);
            $result = 'lesson';
        }
    }
    tenant_query($pdo, 'INSERT INTO westy_lesson_case_marks (tenant_id,case_id,client_id,cause_code,result,lesson_id)
        VALUES (?,?,?,?,?,?)', [$tenantId, $caseId, $case['client_id'], $log['cause'], $result, $lessonId], $tenantId);
    return $result;
}

function westy_lessons_batch(PDO $pdo, int $tenantId, int $limit, bool $failures): array
{
    if ($pdo->inTransaction()) throw new LogicException('Lesson maintenance must own the transaction for each case.');
    $counts = array_fill_keys(['lesson','no_fix','needs_person','failed_note','not_eligible'], 0);
    $after = $names = null;
    while ($limit > 0) {
        $size = min(200, $limit);
        $rows = westy_lessons_candidates($pdo, $tenantId, $failures, $size, $after);
        foreach ($rows as $row) {
            $result = mp_active_tenant_write($pdo, $tenantId, static function () use ($pdo, $tenantId, $row, $failures, &$names) {
                return westy_lessons_process($pdo, $tenantId, $row['id'], $failures, $names);
            });
            if ($result !== null) {
                $counts[$result]++;
                $limit--;
            }
        }
        if (count($rows) < $size) break;
        // Deferred cases stay unmarked, but cannot starve newer cases behind a full page.
        $after = end($rows);
    }
    return $counts;
}

function westy_lessons_build(PDO $pdo, int $tenantId, int $limit = 200): array
{
    return westy_lessons_batch($pdo, $tenantId, $limit, false);
}

function westy_lessons_fail_notes(PDO $pdo, int $tenantId, int $limit = 200): int
{
    return westy_lessons_batch($pdo, $tenantId, $limit, true)['failed_note'];
}

function westy_lessons_expired(PDO $pdo, int $tenantId, string $cutoff): array
{
    return tenant_query($pdo, 'SELECT id FROM westy_lessons WHERE tenant_id=? AND last_success_at<?
        ORDER BY last_success_at,id LIMIT 500', [$tenantId, $cutoff], $tenantId)->fetchAll(PDO::FETCH_COLUMN);
}

function westy_lessons_retention(PDO $pdo, int $tenantId): int
{
    return mp_active_tenant_write($pdo, $tenantId, static function () use ($pdo, $tenantId): int {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 365 * 86400);
        $ids = westy_lessons_expired($pdo, $tenantId, $cutoff);
        if (!$ids) return 0;
        $slots = implode(',', array_fill(0, count($ids), '?'));
        return tenant_query($pdo, "DELETE FROM westy_lessons WHERE tenant_id=? AND last_success_at<? AND id IN ($slots)",
            [$tenantId, $cutoff, ...$ids], $tenantId)->rowCount();
    });
}

function westy_lessons_preview(PDO $pdo, int $tenantId, int $limit = 200): array
{
    return [
        'passed_candidates' => count(westy_lessons_candidates($pdo, $tenantId, false, $limit)),
        'failure_candidates' => count(westy_lessons_candidates($pdo, $tenantId, true, $limit)),
        'expired_lessons' => count(westy_lessons_expired($pdo, $tenantId, gmdate('Y-m-d H:i:s', time() - 365 * 86400))),
    ];
}
