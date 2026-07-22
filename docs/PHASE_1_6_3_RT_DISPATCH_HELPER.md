# Phase 1.6 slice 3 — the shared RT-first dispatch orchestration

**Scope:** the orchestration half of the 1.6 backlog. Slice 2 unified the *mint*; this slice
unifies the *sequence* around it — mint pre-claimed → push over RT → guarded demotion or polling
fallback — previously hand-inlined in `agent.php` (queue_job) and `lib/tools.php` (tool_invoke).
Database behaviour unchanged; no schema, no gate, nothing Mission Control reads touched.

## What shipped

- **`portal/lib/job_dispatch.php`** — `mp_job_dispatch_rt(pdo, agentId, createdBy, type, payload,
  opts, rtOnline?, rtDispatch?)`:
  - online → pre-claimed mint (`status='running'`, `delivered_via='realtime'`, optional
    `tool_action_id`) via `mp_job_insert()`, push via `rt_dispatch_command()`; delivered ⇒ path
    `realtime`; not delivered ⇒ the **same row** returns to the polling floor through the guarded
    `mp_job_demote_to_poll()` (path `rt_fallback` — never a second mint, never a lost job);
  - offline → straight polling mint; `offline_explicit_poll` preserves tool_invoke's historical
    explicit `delivered_via='poll'` + tool-link shape, while queue_job keeps its classic bare
    four-column mint (DB defaults, `queued_at` NULL).
  - **Orchestration, not policy:** auth, CSRF, kill-switches, validation, audit lines, and
    operator messaging stay at the call sites, which branch on the returned `path`
    (`realtime` / `rt_fallback` / `poll`).
  - The RT probes are **injectable** (defaulting to the live `rt_enabled()`/`rt_agent_online()`/
    `rt_dispatch_command()`), so the hermetic suite proves the whole decision tree with fakes —
    and `tool_invoke` injects its own earlier presence probe, so the offline-destructive guard and
    the dispatch decision can never disagree within one invocation.
- **Call sites:** `agent.php` queue_job and `tools.php` tool_invoke each collapse to one
  `mp_job_dispatch_rt()` call plus their own messaging/audit branches.

## Slice 4 follow-up (same day): the terminal adopted the dispatcher

`mp_terminal_enqueue()` — the third and last inline copy — now delegates to
`mp_job_dispatch_rt()` too. This was the renegotiation the live-terminal guard's own docblock
tracked: its in-body SQL pins became **delegation pins** (the enqueue must call the shared
dispatcher and may contain no inline transport SQL), while the safety semantics it historically
pinned (pre-claimed RT mint, the `AND status='running'` no-double-run demotion) are asserted where
they now live — the dispatcher and the mint lib, both hermetically proven. `terminal_panel.php`
stays standalone-loadable (no top-level requires): its callers (`terminal_action.php`, `agent.php`)
load `lib/job_dispatch.php`, exactly like every other call-time-resolved helper it uses.

## Deliberately NOT routed

- **`api/svc/job_create.php`** — the RT *backend* is the dispatcher in that flow; the endpoint
  only mints, so there is no orchestration to converge.
- **`lib/scripts.php`** — the Phase 4A-frozen engine remains the ONLY raw `INSERT INTO jobs` in
  the tree, by explicit allowlist.

## Tests

- `portal/tests/job_dispatch_test.php` — hermetic, DB-free (capture-only PDO + fake probes):
  online-delivered (single statement, pre-claimed shape, id/payload passthrough),
  online-undelivered (mint **then** the exact guarded demotion of the same row — never a second
  mint), both offline shapes, tool-link + timeout passthrough to the push, and probe
  authority.
- `tests/repo/phase1_6_job_mint.test.js` (updated in place — this is the same sprint family's
  guard): per-file mint/dispatch call counts for the new topology, the dispatcher as the **only**
  non-frozen home of the pre-claimed mint and the guarded demotion, agent.php/tools.php holding
  neither anymore, and the new hermetic suite running in CI.

## Mission Control

Same INSERTs, same UPDATE, executed from one function instead of two inline copies. No column,
value, or timing change in anything MC reads.
