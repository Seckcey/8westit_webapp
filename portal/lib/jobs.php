<?php
/**
 * Milepost — Phase 1.6 slice 2: the canonical jobs-row mint helper.
 *
 * `jobs.id` is the portal-minted, canonical end-to-end idempotency key, but the INSERT that mints it
 * was hand-inlined at ~14 call sites across five files, in four column shapes. This lib is the ONE
 * place a jobs row is minted from now on. It is PURE plumbing over an injected PDO — no db(), no
 * cfg(), no bootstrap, no policy: authorization, kill-switches, CSRF, payload validation, and audit
 * all stay at the call sites. The helper only guarantees that the row shape written to `jobs` is one
 * of the four reviewed shapes and nothing else.
 *
 * The four shapes (exactly the pre-existing inline variants — DB behaviour is unchanged):
 *   plain            (status omitted)      → DB defaults: status='queued', queued_at NULL,
 *                                            delivered_via='poll'. The classic polling enqueue.
 *   queued-explicit  (status='queued')     → status='queued', queued_at=NOW(). The svc poll mint.
 *   pre-claimed      (status='running')    → status='running', queued_at=NOW(), picked_at=NOW().
 *                                            The RT-first mint: born claimed so the 60s poller
 *                                            (which only claims status='queued') can never also
 *                                            grab it.
 *   each optionally + delivered_via ('poll'|'realtime') and/or + tool_action_id.
 *
 * DELIBERATELY NOT ROUTED THROUGH HERE (each has its own unconditional repository guard):
 *   - lib/scripts.php  script_run_on_agent() + mp_enqueue_locked_script() — the Phase 4A-reviewed
 *     execution engine; SHA-frozen byte-identical by phase4a2_containment.test.js / phase4a4.
 *   - lib/terminal_panel.php  mp_terminal_enqueue() — live_terminal.test.js pins its INSERT SQL
 *     in-body; converging it (and the wider RT-first orchestration) is tracked follow-up work.
 */
declare(strict_types=1);

/**
 * Mint one jobs row and return its id (the canonical idempotency key). Fail-closed: an invalid
 * target or an option outside the reviewed vocabulary throws — it never silently mints a row in an
 * unreviewed shape.
 *
 * $opts:
 *   status         null (default) | 'queued' | 'running'   — see the shape table above
 *   delivered_via  null (default; DB default 'poll') | 'poll' | 'realtime'
 *   tool_action_id null (default) | non-empty string        — links a Governed Quick Action
 */
function mp_job_insert(PDO $pdo, int $agentId, ?int $createdBy, string $jobType, string $payload, array $opts = []): int
{
    if ($agentId <= 0) {
        throw new InvalidArgumentException('mp_job_insert: agent id must be positive');
    }
    $unknown = array_diff(array_keys($opts), ['status', 'delivered_via', 'tool_action_id']);
    if ($unknown) {
        throw new InvalidArgumentException('mp_job_insert: unknown option ' . implode(',', $unknown));
    }

    $cols   = ['agent_id', 'created_by', 'job_type', 'payload'];
    $vals   = ['?', '?', '?', '?'];
    $params = [$agentId, $createdBy, $jobType, $payload];

    $status = $opts['status'] ?? null;
    if ($status === 'running') {
        // Pre-claimed RT mint: born status='running' + picked_at set, so the polling claim
        // (WHERE status='queued') can never double-grab a job the RT channel is delivering.
        array_push($cols, 'status', 'queued_at', 'picked_at');
        array_push($vals, "'running'", 'NOW()', 'NOW()');
    } elseif ($status === 'queued') {
        array_push($cols, 'status', 'queued_at');
        array_push($vals, "'queued'", 'NOW()');
    } elseif ($status !== null) {
        throw new InvalidArgumentException('mp_job_insert: status must be null, queued or running');
    }

    $via = $opts['delivered_via'] ?? null;
    if ($via !== null) {
        if (!in_array($via, ['poll', 'realtime'], true)) {
            throw new InvalidArgumentException('mp_job_insert: delivered_via must be null, poll or realtime');
        }
        $cols[] = 'delivered_via';
        $vals[] = "'" . $via . "'";
    }

    $tool = $opts['tool_action_id'] ?? null;
    if ($tool !== null) {
        if (!is_string($tool) || $tool === '') {
            throw new InvalidArgumentException('mp_job_insert: tool_action_id must be null or a non-empty string');
        }
        $cols[]   = 'tool_action_id';
        $vals[]   = '?';
        $params[] = $tool;
    }

    $sql = 'INSERT INTO jobs (' . implode(', ', $cols) . ') VALUES (' . implode(',', $vals) . ')';
    $pdo->prepare($sql)->execute($params);
    return (int)$pdo->lastInsertId();
}

/**
 * Demote a pre-claimed RT job back to the polling queue after the backend reported non-delivery
 * (agent socket dropped between the online check and the push). The `AND status='running'` guard is
 * LOAD-BEARING: a job that already completed between dispatch and fallback must never be reverted
 * to 'queued' — it would run twice. Never widen this WHERE clause.
 */
function mp_job_demote_to_poll(PDO $pdo, int $jobId): void
{
    $pdo->prepare(
        "UPDATE jobs SET status='queued', picked_at=NULL, delivered_via='poll'
          WHERE id=? AND status='running'"
    )->execute([$jobId]);
}
