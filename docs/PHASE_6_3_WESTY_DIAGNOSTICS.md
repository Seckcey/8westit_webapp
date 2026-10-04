# Phase 6.3 — Westy Remote Diagnostics + Permission Levels

**Status: SPEC, implementation-ready. Supersedes one recorded founder directive (see §0).**

The reference session for this design happened manually on 2026-09-01: a technician diagnosed
PTSERVER (Soft Tissue) entirely through the Milepost jobs channel — queued read-only PowerShell
probes, read results, formed the next hypothesis, iterated to a root cause (duplicate SQL Server
instances + mechanical disk + prior RAM starvation) without ever opening a remote session. This
phase makes Westy run that loop itself.

## 0. Founder directives changed by this phase (recorded, dated)

| Prior directive (2026-07-29) | Change (2026-09-02, founder) |
| --- | --- |
| "Westy ADVISES, it never ACTS" (`assistant_chat.php:7`) | Westy may now **execute diagnostic probes** on managed devices under the permission model in §3. Remediation (any mutating action) still requires a human, except under the explicit `yolo` level (§3). |
| Typed-phrase confirmations removed everywhere | Not reintroduced. Mutation approval uses the existing browser-confirm pattern plus the per-action card (§4), consistent with the current Approvals UI. |

If either prior directive is reinstated, this entire phase fails closed: the diagnostics endpoint
gate (`ai_assistant_gate`) already fails closed on any non-approved state.

## 1. Scope

**In scope**
- Westy diagnostic sessions: user describes a problem, picks a device, Westy iterates
  (generate probe → classify → run/prompt → ingest → repeat, capped) → final plain-English
  report with findings + recommended fix.
- Per-user permission level: `ask` (default), `auto`, `yolo` (§3).
- A pure, hermetically testable PowerShell read-only classifier (§2).
- Full audit trail: every probe, its classification, its result, and Westy's stated hypothesis.

**Out of scope (this phase)**
- The real-time ConPTY terminal (Phase 6.4). Diagnostics run over the existing jobs channel
  (RT-first via `mp_job_dispatch_rt`, poll fallback).
- Westy remediation beyond the diagnostic loop's final recommendation card.
- Linux/macOS agents (no PowerShell job type on those platforms today).

## 2. The read-only classifier (`portal/lib/westy_probe_policy.php`)

Pure function: `westy_probe_classify(string $script): array` →
`['class' => 'read_only'|'mutating'|'unknown', 'hits' => [...matched constructs...]]`.

Rule: **fail closed.** A script is `read_only` only when it contains no mutating constructs;
anything unrecognized is `unknown`, which is treated exactly like `mutating` for permission
purposes.

Mutating/unknown-inducing constructs (pattern list, applied case-insensitively):
- Verb allowlist approach on cmdlets: any `Verb-Noun` token whose verb is not in
  {Get, Resolve, Test, Measure, Select, Sort, Group, Compare, Format, Out, Write, ConvertTo,
  ConvertFrom, Where, ForEach, New (allowed ONLY for known-inert objects: Object, Guid, Random,
  Diagnostics.Stopwatch), Start (Start-Sleep only), Read, Find} is mutating.
- Direct .NET mutation calls: `[IO.File]::Create/Write/Delete/Append`, `Remove-Item`,
  `Set-Item*`, `New-Item*`, registry `SetValue/New-Item` under `HKLM:`/`HKCU:`,
  `Stop-Process`, `Stop-Service`, `Set-Service`, `Restart-*`, `Disable-*`, `Enable-*`,
  `Clear-*`, `Remove-*`, `Uninstall-*`, `Install-*`, `Invoke-Expression`, `iex`, `& <variable>`,
  `Start-Process` (except `-NoNewWindow` query tools — treated mutating; diagnostics don't need it),
  `shutdown`, `msg`, `msiexec`, `winget`, `netsh`, `net user`, `Set-Content`, `Add-Content`,
  `Out-File`, `Set-ExecutionPolicy`, `Set-MpPreference`, `reg add|delete`, `sc.exe`, `schtasks`.
- Download cradle patterns: `Invoke-WebRequest`, `Invoke-RestMethod`, `DownloadString`,
  `DownloadFile`, `curl`, `wget`, `Start-BitsTransfer` → mutating (a diagnostic probe has no
  legitimate download need; Westy reads device state, it never fetches remote content).
- `-EncodedCommand` / `FromBase64String` inside a script body → mutating (obfuscation; note this
  matches the existing `script_audit.php:99` convention — the runner's own transport encoding
  is agent-side and not part of the script body).

The classifier NEVER parses-and-executes; it is conservative string/token analysis. Its test
suite (`portal/tests/westy_probe_policy_test.php`) pins: every probe actually used in the
2026-09-01 PTSERVER session classifies `read_only`; `Set-Service`, `Stop-Process`,
`Remove-Item`, download cradles, encoded payloads, and `Invoke-Expression` all classify
`mutating`; empty/malformed input → `unknown`.

## 3. Permission levels (per user)

`users.westy_permission ENUM('ask','auto','yolo') NOT NULL DEFAULT 'ask'` (new pinned migration,
following the protected-migration mechanism; the jobs/users ENUM-and-column precedent is
`2026-08-01_phase6_1c_jobs_enum.sql`).

| Level | Read-only probes | Mutating scripts |
| --- | --- | --- |
| `ask` (explicit personal choice) | per-action approval card (§4) | per-action approval card (§4) |
| `auto` | run immediately | per-action approval card (§4) |
| `yolo` (legacy value) | run immediately | per-action approval card (§4) |

The current capability policy narrows these levels; automatic probes use the exact reviewed script catalog after that policy is installed:
- `ask`: Westy asks before EVERY probe, including read-only ones ("May I check the disk health?").
- `auto`: read-only probes run without asking; mutations still prompt.
- `yolo`: legacy automatic preference with the same exact-approval boundary as `auto`. Changing or unknown scripts never run on that preference alone.

With the capability migration installed, an unaudited seeded `ask` value resolves to automatic reviewed checks. A real personal `Ask first` audit remains effective. See [Westy capability policy](westy-capability-policy.md).

Level is settable in the user's Settings page and inline in the session header; only the user
themselves (or an admin) can change it. The level is read **fresh from the DB at every probe
execution** — a user who flips from `yolo` to `ask` mid-session gets `ask` semantics on the
very next probe.

## 4. Session flow

New endpoints/pages:
- `portal/public/westy_diag.php` — session UI: device picker (tenant-scoped agents only),
  problem statement box, live probe/result feed, final report card, per-action approval cards
  for mutating proposals (approve/deny + the exact script body shown, syntax highlighted).
- `portal/public/api/assistant_diag.php` — the loop driver (POST+CSRF, admin/tech roles,
  `ai_enabled()` + `ai_assistant_gate()` first, before any provider call or audit row — same
  ordering as `assistant_chat.php`).

Loop (max 8 probes per session, hard cap; each probe ≤ 60s agent-side expectation, under the
agent's 5-minute cap and 1 MB portal output cap):

1. `action=start`: validate device (tenant scope, Windows, online check via
   `rt_agent_online($tenant)`), create `westy_diag_sessions` row, build the system prompt with
   tenant-bounded device context (inventory, recent alerts, open incidents — same grounding
   pattern as `assistant_chat.php:91-109`, capped).
2. Provider returns (schema): `{hypothesis, probe_script|null, explanation, done, report?}`.
3. `westy_probe_classify(probe_script)`. If `done`, store report, close session.
4. Permission check against the user's CURRENT level (§3). If approval required: emit a
   pending-action card, wait for `action=approve|deny` (each decision re-validates the exact
   script hash — approving a mutated script is impossible).
5. Execute via `mp_job_dispatch_rt(db(), $agentId, $userId, 'powershell', $script)` — the
   existing RT-first orchestration (`portal/lib/job_dispatch.php:44`); poll fallback automatic.
   No new job_type: this is a normal `powershell` job (closed-world vocabulary untouched),
   linked to the session via `westy_diag_probes.job_id`.
6. Poll the job row for terminal status (existing result ingest in `api/jobs.php` /
   `svc/job_result.php` fires all normal post-hooks), append output (truncated 8 KB) to the
   session transcript, loop to 2.
7. Final: report stored; the session page renders findings + a recommendation card. Any fix
   buttons on the card are links into existing human-gated flows (script library run, schedule,
   update push) — Westy never mutates outside the loop.

## 5. Schema (one pinned migration `2026-09-02_westy_diagnostics.sql`)

- `users.westy_permission` column (§3).
- `westy_diag_sessions`: `id, tenant_id, user_id, agent_id, problem TEXT, status
  ENUM('active','awaiting_approval','done','aborted','error'), permission_snapshot CHAR(4),
  created_at, closed_at`. Tenant-scoped; the house tenant behaves as usual.
- `westy_diag_probes`: `id, session_id FK, seq, hypothesis VARCHAR(500), script MEDIUMTEXT,
  script_sha256 CHAR(64), class ENUM('read_only','mutating','unknown'), decision
  ENUM('auto','approved','denied','pending'), job_id NULL FK jobs, result_excerpt TEXT,
  created_at, decided_at`. Append-only (no UPDATE except `decision`/`decided_at`/`job_id`
  resolution, guarded).

## 6. Approval-fingerprint interaction (planned, accepted)

`ai_assistant_fingerprint()` binds `system_prompt_sha256`. Phase 6.3 changes the system prompt
(adds the diagnostics persona + probe contract). This **stales the existing assistant approval
by design** — the Approvals page will show the assistant as `stale` until re-approved at the new
fingerprint, and `ai_assistant_gate` fails closed until then. This is the intended fail-closed
behavior, not a bug; the deploy runbook notes the re-approval step.

## 7. Safety rails inherited (unchanged)

- Provider keys stay server-side; budget/rate limits (`ai_rate_ok`) count diag turns the same as
  chat turns (add `assistant_diag` to the rate-counted actions).
- Output truncation: probes self-cap; portal enforces 8 KB into the transcript (the 1 MB job
  output cap remains the outer bound).
- Single-flight agent execution (`JobRunner.ExecGate`) means a diagnostic probe never overlaps
  another job on the same machine.
- Every probe is a normal audited job: it appears in the device's job history like any
  technician-run script, with `created_by` = the session's user.
- Session abort: any participant can `action=abort`; pending probes are cancelled (jobs already
  running finish and are ignored — honestly reported as such).

## 8. Tests

- `portal/tests/westy_probe_policy_test.php` — classifier (§2), hermetic.
- Extend `portal/tests/lan_deploy_test.php`-style hermetic harness pattern for permission logic:
  level matrix (`ask/auto/yolo` × `read_only/mutating/unknown` → run/prompt), mid-session level
  flip honored, approval hash mismatch → refusal.
- Session loop driver tested with the `allow_stub` provider (dev-gated stub already exists):
  deterministic 3-probe session → done.
- `php -l` on all touched files; existing suites (`capabilities_test`, `tenancy_db_test` where
  applicable) stay green.

## 9. Non-goals / explicit punts

- No new job type, no agent change required (1.23.0's EncodedCommand fix is the only agent-side
  dependency, and it only affects script *fidelity*, not the contract).
- No typed phrases.
- No autonomous remediation in this phase, `yolo` included: `yolo` relaxes the per-action prompt
  *within a diagnostic session the user started*; it does not let Westy start sessions or run
  actions unprompted.

## 10. Follow-up Q&A on a closed session (added 2026-09-04)

Numbered §10 so the §1–§9 references above stay stable. Founder requirement, stated the day the
first live diagnostic session completed on PTSERVER: "we need to be able to ask follow up
questions after the diagnostics is complete."

- **What it is.** After a session closes `done`, the session page opens a follow-up composer. Each
  ask is ONE provider turn: the follow-up system prompt + a fold of the session's own evidence
  (problem statement, device grounding, the byte-identical probe transcript via
  `westy_diag_transcript_fold()`, the delivered report, and the prior Q&A) plus the question.
  The provider answers; question and answer are INSERTed into `westy_diag_followups`
  (migration `2026-09-04_westy_diag_followups.sql`, the 27th protected migration) and ride every
  session snapshot, so a refresh over `?session=NNN` restores the conversation.
- **Answers, never probes.** The follow-up response schema carries a single `answer` string —
  there is NO `probe_script` field, so a follow-up can never dispatch work. A closed session never
  re-opens the 8-probe budget or the §3 permission matrix; more checks mean a NEW session (with
  its own budget, approvals, and audit trail). The UI says this plainly next to the composer.
- **Bounds.** 20 follow-ups per session (`WESTY_DIAG_MAX_FOLLOWUPS`); questions ≤ 2000 chars (the
  problem-statement bound); answers ≤ 8192 chars (the report bound, truncated as prose at
  normalize). The `UNIQUE(session_id, seq)` key turns a double-submit race into a loud 409, never
  a doubled provider charge.
- **Failure honesty.** A provider/normalize failure on a follow-up NEVER scars the closed
  session: no status change, no report touch — the error sentence rides the snapshot and the
  session stays `done`.
- **Gates.** Session owner or admin (same as poll); status must be `done`; the session's tenant
  predicate is the tenancy gate (followups inherits tenancy through the session row, exactly like
  probes). Every follow-up is a rate-counted provider turn under audit action `assistant_diag`,
  counting against the shared per-user assistant budget exactly like a §4 loop turn.
- **Deploy order.** Code and migration may land in either order: while the table is absent the
  composer stays hidden (`westy_diag_followups_available()` probe) and the endpoint refuses
  follow-ups with an honest 503.
