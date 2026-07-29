# Phase 6 Build 6.0a — Script-Signal Alerts

**Status: implemented; production loop FULLY PROVEN (2026-07-29, both halves).** Founder-requested, specced in
`docs/PHASE_6_KICKOFF.md` §3 (build 6.0a). The loop: **a scheduled script finds a problem → an alert
opens → the Phase 8.1 pipeline turns it into a Safeharbor ticket → a later clean run resolves the
alert and the ticket gets its resolved-at-source provenance line** (8.1's contract appends the line;
closing the ticket itself stays a human triage decision — see §6). 8.1 already carries open/resolve to Safeharbor; the 4A approval gate
was exercised in R1 the same night. This build adds only the Milepost-side span: turning a script's
finding into an alert.

## 1. The marker convention

A script signals a finding by printing a line beginning `MP-ALERT:` — the rest of the line is the
alert message (trimmed, bounded at 500 chars; an empty message falls back to a fixed literal). A
completed run with **no marker line means healthy**. Leading whitespace is tolerated; every other
line is ignored, so human-readable output is unchanged. One marker, no severity grammar in v1 —
findings open as `warning`. The first signal source is the ready-made **Diagnostics — Pending reboot
check** (`diag_pending_reboot` in `portal/lib/script_catalog.php`), which prints the marker next to
its existing human line when a reboot is pending.

## 2. Attribution

`cron/script_dispatch.php` writes one row into **`script_dispatch_links`** (job_id → schedule_id,
script_id, agent_id) per dispatched job, inside the same guarded transaction as the job insert
(Phase 4A.4 approval context). The link is advisory: a missing pre-migration table is caught and
never breaks dispatch. `tool_action_id` is NOT used — it stays the governed quick-action link.
Migration: `portal/db/migrations/2026-07-29_phase6a_script_signal.sql` (additive, `IF NOT EXISTS`,
no foreign keys — the svc_outbox precedent; applied manually per its header, not via the protected
migration harness, which stays reserved for non-additive changes).

## 3. The completion hook

Both job-result endpoints — `portal/public/api/jobs.php` (poll) and
`portal/public/api/svc/job_result.php` (realtime) — call
`script_signal_handle_completion($pdo, $jobId, $agentId, $status, $output)` **after** the result
write, inside a defensive `is_file` + try/catch wrapper (the tool_invocations precedent): signal
evaluation can never break the result write, in either path.

The handler (`portal/lib/script_signal.php`):

- **No attribution row → no-op** (manual "Run saved script" jobs and quick actions are unaffected).
- **Errored run → inert.** An error is neither a finding nor an all-clear; alert state is untouched.
- **Finding, nothing open → open**, mirroring the threshold engine exactly:
  `alert_insert` (rule_key `script_signal`, metric_key `script#<id>`, instance `schedule#<id>`,
  severity `warning`) → `alert_enqueue('open')` → `svc_notify_alert_event('opened')`.
- **Finding, already open (or acked) → refresh only**: message + last_val update. A refresh is NOT a
  genuine lifecycle transition — no re-page, no svc event (the threshold engine's steady-state
  branch). No duplicate alerts, no duplicate Safeharbor tickets.
- **Clean run, alert open → resolve**: `alert_resolve` → `alert_enqueue('resolve')` →
  `svc_notify_alert_event('resolved')` — which 8.1 carries to Safeharbor as the ticket's
  provenance/close line.
- Only `alert_insert`/`alert_resolve` write alerts (Phase 2.3.2 guard); the library contains no
  direct `INSERT INTO alerts`. svc emission stays DEFAULT OFF (`svc.enabled`) everywhere else.

## 4. Version-bound approval interaction (unchanged)

Scripts remain version-bound: adding the marker line to a saved script bumps its version and makes
its approval stale — the schedule it feeds cannot run until the new revision is approved (one click
under the post-R1 popup flow). Schedules still require the master gate + their own approval. This
build adds no page, form, POST action, or enablement path.

## 5. Tests and guards

- Hermetic PHP suite `portal/tests/script_signal_test.php` (CI-wired): marker contract, attribution
  gating, error-run inertness, open-once/refresh/resolve choreography, and a throwing-PDO case
  proving the hook can never break the result write. DB-free: stubs + capture double.
- Repo guard `tests/repo/phase6a_script_signal.test.js` pins every contract above.

## 6. Production application record

- Migration applied: **2026-07-29** (manual, per the file header; the release archive excludes
  `db/migrations/` by construction, so the SQL was copied to the host and applied with `mysql`).
  Verified: `script_dispatch_links` present with the pinned shape.
- Live proof: **COMPLETE (open half), 2026-07-29 17:07–17:08Z**, schedule 2 "Reboot check — Frankie"
  (script 13 v2, interval 15 min, device agent 4 = 8WV-FRANKIE):
  1. dispatcher wrote attribution `script_dispatch_links` (job 72 → schedule 2 / script 13 / agent 4);
  2. job 72 finished `done` exit 0 with the `MP-ALERT:` marker in output;
  3. alert **#181** opened (`rule_key=script_signal`, `instance=schedule#2`, warning,
     "Reboot pending — Component Based Servicing; Pending file renames");
  4. `svc_outbox` id 7 (`opened`) delivered 3 s later;
  5. Safeharbor ticket **#144** open (`[warning] script_signal on 8WV-FRANKIE`, `external_key=alert:181`).
- Field-found defect, fixed same night: the first live run (job 71) exposed that `'ge'` is not a valid
  `alerts.compare_op` enum value; the strict-mode INSERT failed and the defensive catch swallowed the
  open exactly as designed (job-result write never at risk; logged). Hotfix `ceb437a` (`'gte'` in the
  library + hermetic expectation + repo-guard regression assertion). This is the value of proving on
  production data instead of declaring victory from hermetic tests.
- Auto-close half: **COMPLETE 2026-07-29 17:51–17:52Z.** After the workstation reboot, the next clean
  run printed no marker, so the hook resolved alert **#181** (`resolved_at` 17:51:04, 43 min after
  open) and emitted `resolved`; `svc_outbox` id **8** delivered at 17:52:01; Safeharbor ticket **#144**
  gained system line **#216096** ("Resolved at source at 2026-07-29 17:51:04 UTC."). Note: the ticket
  itself stays `open` **by design** — 8.1's resolve contract is the provenance system line
  (`svc_intake.php`, pinned by `resolve_appends_system_line`); closing the ticket is a human triage
  decision, not an automation. The doc's earlier "the ticket closes" phrasing predicted more than the
  implemented contract and is corrected here.
