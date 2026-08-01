# Phase 6.1c — Governed host isolation — IMPLEMENTATION SPEC (sprint plan, no code)

Status: **SPEC — awaiting founder approval.** No code, no schema, no migration in this slice.
This is the build plan for the design the founder already ruled on:
`docs/PHASE_6_1C_GOVERNED_HOST_ISOLATION.md` (merged #198, D1–D5 ruled 2026-07-31). Where this
spec and the design disagree, the design + rulings win and this spec is wrong — say so.

Nothing here is built until the founder approves this spec. Every sub-slice below still ships
through the full doctrine: branch → PR → CI → merge → main CI green → backup-first exact-SHA
deploy → structured acceptance record.

## 1. Build order (three sub-slices)

| Slice | What ships | Why this order |
|---|---|---|
| **6.1c-i1 — portal chain** | Registry seed (both actions DEFAULT-disabled), the lift carve-out, heartbeat `isolated` boolean + storage, `ISOLATED` badge, silent-isolated-device probe cron, self-lift/external-lift visibility, guards, hermetic tests | Everything is inert until an agent advertises the capability AND the founder toggles the actions on. The portal learns to *tell the truth* about isolation before any device can isolate. |
| **6.1c-i2 — agent** | `IsolationManager` (native firewall API), Worker job branch, heartbeat fields, capability advertisement, harness pins, signed release | Capability-gated dispatch (i1) means old agents simply never receive the job type. Ships via the signed-release pipeline, dogfood first. |
| **6.1c-i3 — dogfood drills** | Founder-witnessed acceptance on 8WV-FRANKIE per design §11, structured acceptance record | The gate the design named. |

## 2. 6.1c-i1 — portal chain, seam by seam

### 2.1 Registry seed (the two governed actions)

New migration `portal/db/migrations/2026-08-01_phase6_1c_isolation_seed.sql`, exactly the
2026-07-05 Phase 5 seed pattern (idempotent `INSERT ... ON DUPLICATE KEY UPDATE`, cPanel
phpMyAdmin runbook in the header — DB migrations stay a deliberate founder-run step):

| Column | `host_isolate` | `host_isolate_lift` |
|---|---|---|
| display_name | Isolate host | Lift isolation |
| job_type | `host_isolate` | `host_isolate_lift` |
| payload_tmpl | `{"reason":"{{reason}}"}` | `{"reason":"{{reason}}"}` |
| params_schema | optional `reason`, string, maxLength 200 | same |
| tier | `destructive` | `destructive` |
| max_blast_radius | 1 | 1 |
| requires_approval | 1 | 1 |
| **is_enabled** | **0** | **0** |

Two deliberate notes:

- **Dedicated job types, not `powershell` templates.** The firewall logic is compiled C# in the
  agent, not a shell string in the DB. That is what lets the agent harness pin the hard
  boundaries statically (§3.4) — a template would put containment logic outside the guard's
  reach.
- **`is_enabled=0` in the seed itself.** The design's DEFAULT-disabled promise is enforced at
  birth, not by someone remembering to toggle. Enabling stays the founder's explicit admin
  `toggle` click (existing `tools_action.php` path, audited `tool_action_toggle`).

### 2.2 Capability-gated dispatch

`tool_invoke()` gains one check before the ledger row: for job types in a small
capability-required map (`host_isolate*` → `action_host_isolate`), the target agent's stored
`agents.capabilities_json` (read via the existing `mp_capabilities_from_stored()` sanitizer)
must contain the capability — else denial `capability_missing`, audited, 409. This is the
design §9 "refuses to dispatch to an agent that doesn't advertise it" line, and it is what
makes i1-before-i2 safe.

### 2.3 The lift carve-out (design §5.2, ruled)

The offline-destructive guard in `tool_invoke()` gains exactly one exemption: action id
`host_isolate_lift` skips the queue-block and dispatches with `offline_explicit_poll` (already
the default in `mp_job_dispatch_rt`). The audit line gains the distinguishing reason
`queued_offline_lift` so a queued lift is never mistaken for a live dispatch. `host_isolate`
keeps the block — queueing an isolation to a dark machine stays refused, exactly as designed.

### 2.4 Heartbeat boolean + storage (D5, ruled Option B)

- Migration adds `agents.isolated TINYINT(1) NOT NULL DEFAULT 0`.
- `api/heartbeat.php` writes it CASE-guarded, the `capabilities_json` shape:
  `isolated = CASE WHEN ? IS NOT NULL THEN ? ELSE isolated END` — agents that don't send the
  key never disturb the value; old portals ignore the unknown key (both directions of the R3
  compatibility doctrine).
- The badge (device page + NOC device list, internal roles only) reads **only** this column —
  measured state, never job history. Tooltip: latest `host_isolate` invocation for the device
  (operator, timestamp, reason) + the break-glass one-liner. Never the words "safe"/"clean".

### 2.5 Self-lift and break-glass visibility

The agent reports transitions (§3.3); the portal turns them into facts at heartbeat time:

- `isolation_event=self_lift_deadman` → standard alert (critical, latch until human-resolved —
  same latch doctrine as the 6.1b canary trip) + audit line `host_isolation_self_lift` with the
  dead-man window and last-contact timestamp.
- `isolation_event=lift_external` (rules gone but no lift job and no dead-man — i.e., someone
  used break-glass, or tampered) → same alert shape, audit `host_isolation_lift_external`.
  Tamper and break-glass share a signal honestly; the alert text says so.
- No new event dialect: alerts, jobs, and audit rows already flow through
  `mp_event_from_alert` / `mp_event_from_job` / `mp_event_from_audit`.

### 2.6 Silent-isolated-device probe (D5's founder-added half)

New `portal/cron/isolation_watch.php` (the `patch_rollout.php` cron shape, registered beside
the existing five crons), every 5 minutes:

1. Select `isolated=1 AND last_seen_at < NOW() - INTERVAL 15 MINUTE` (three 5-minute windows,
   founder's rule; ~15 missed 60-second heartbeats, far past the ordinary 2.5× "offline"
   judgment in `lib/alerts.php`).
2. Probe each hit: `rt_agent_online()` presence check (the same probe `tool_invoke` uses).
3. Raise a latched alert `isolated_device_silent` (critical) with the probe result; auto-resolve
   when the device heartbeats again or isolation ends. Latch so a flap never pages twice.

### 2.7 Guards + hermetic tests (i1)

- New static guard `tests/repo/phase6_1c_isolation.test.js` pinning: seed rows exactly as §2.1
  (tier/approval/**disabled**); the carve-out present with its audit string and confined to the
  lift id; the capability-gate check present in `tool_invoke`; heartbeat write CASE-guarded;
  cron file registered.
- **The no-autonomous-action pin (the one that matters most):** the guard asserts
  `host_isolate` appears *only* in the whitelisted files (seed migration, `lib/tools.php`,
  `tools_action.php` display path, cron probe, tests, docs). Any future PR that wires an alert
  rule, automation, or schedule to fire it fails CI on the spot.
- Hermetic PHP (the `portal/tests/capabilities_test.php` shape, no DB): capability-gate decision
  fold; carve-out decision table (isolate-offline refused / lift-offline queued / both-online
  normal); probe row-selection predicate (isolated × silence threshold × latch state).

## 3. 6.1c-i2 — agent, seam by seam

### 3.1 `IsolationManager.cs` (new, mirrors `AvPosture.cs`/`PatchManager.cs`)

Native Windows Firewall COM API (`INetFwPolicy2`), not shelling `netsh` — typed rules, atomic
group ops, no parsing. Owns the `Milepost Isolation` group and nothing else:

- `Apply(IPEndpoint[] managementPlane)` — add allows → add blocks → `Verify()` → report;
  all-or-nothing rollback to *no isolation* on any failure (design §6.4).
- `Remove()` — delete the group, nothing else (the provable byte-identical lift, design §4).
- `Verify()` — the group exists, blocks are in force, and the allow entries match the current
  resolved management-plane set.
- Pre-apply self-check (design §6.1, founder-ruled absolute): confirm portal-or-RT reachability
  through the candidate allowlist *before* writing blocks; refuse and report if unreachable.
- Resolve-and-pin with 5-minute re-resolve while isolated (D4, ruled); allow entries rewritten
  only when an answer actually moves.
- Dead-man: 15 minutes (D1, ruled) of continuous portal+RT unreachability while isolated →
  `Remove()` + set `isolation_event=self_lift_deadman` for the next heartbeat.
- External-removal watch: while state says isolated, if `Verify()` finds the group gone without
  a portal lift job → `isolation_event=lift_external` (break-glass/tamper signal, §2.5).
- State persisted in `AgentState` (isolated flag, last successful portal/RT contact) so a
  reboot mid-isolation resumes correctly — rules are machine state; the agent's *understanding*
  must survive too.

### 3.2 Worker job branch

Dedicated `host_isolate` / `host_isolate_lift` branch in `DrainJobs()` beside the patch-job
pattern: `MarkJobSeen` idempotency first (the RT/poll double-execution guard is load-bearing
here — a twice-applied isolation must be a no-op, and `Apply` is written idempotent so it is),
then `IsolationManager`, then the result post carrying the **apply receipt**: rules written
(count), resolved allowlist IPs, self-check outcome, and for lifts confirmation the group is
fully gone. Job payloads carry only `reason` (≤200 chars, server-validated before mint) — the
agent never takes firewall instructions from the payload.

### 3.3 Heartbeat fields + capability

- Heartbeat dict (beside the existing `"capabilities"` key): `"isolated"` (0/1, always sent by
  capable agents) and `"isolation_event"` (omitted when none — the portal only acts on present
  events).
- `Worker.AdvertisedCapabilities` gains `action_host_isolate` (12 → 13). The harness assertion
  at `EightWestAgent.Tests/Program.cs:756` moves deliberately to 13 in the same PR.
- Portal registry `mp_capabilities_registry()` gains the row (windows, min version = the i2
  release version); the NOC capability matrix then tells the truth pre-rollout ("not reported").

### 3.4 Harness pins (agent assertion harness)

`IsolationManager`'s decisions extracted pure — the rule-set builder (allowlist → ordered rule
list), the dead-man predicate (contact history × now → lift?), the re-resolve differ (old set ×
new answers → rewrite?) — and asserted in the harness: apply order is allows-before-blocks;
block covers all profiles; allow set contains exactly the management plane + DNS; dead-man
fires at the 15-minute boundary and not at 14; self-lift never leaves residue. The static repo
guard (§2.7's sibling pin) asserts `INetFwPolicy2`/`netsh` appear **only** inside
`IsolationManager.cs` — no other agent code may touch the firewall, ever.

### 3.5 Release path

Signed release via the existing pipeline (`sign-release.yml`, Azure Trusted Signing), dogfood
self-update first per the 1.8 doctrine — wider fleet rollout stays a separate founder decision,
recorded at that time.

## 4. 6.1c-i3 — acceptance drills (design §11, mapped)

Every drill on 8WV-FRANKIE, founder-witnessed, with the structured acceptance record (the
r1/r2/r3 pattern: evidence, SHAs, run IDs) opened as its own docs PR:

1. DEFAULT-off proof: byte-identical agent behavior, rows invisible to techs, direct POST inert.
2. Isolate → verify management-only (portal/RT/RustDesk alive; browser/sync/ping dead) → badge
   shows ISOLATED from the heartbeat boolean.
3. Lift → `netsh advfirewall export` before/after diffed byte-identical.
4. Refusal drill: management plane blocked pre-apply → refusal, zero rules written, audited.
5. Dead-man drill: 15-minute control-channel blackout → self-lift + latched critical alert +
   distinct activity line.
6. Agent-kill drill: kill the service mid-isolation → isolation persists → queued lift (the
   carve-out) fires on revival.
7. Probe drill: silence the isolated agent → `isolation_watch.php` probes at the 15-minute mark
   and the operator alert opens; timeline corroborates drill 5's self-lift.
8. Break-glass drill: local-admin group deletion → `lift_external` alert, honest wording.
9. Audit/ledger/activity events verified for every path above, including every refusal.

## 5. What this spec deliberately does NOT schedule

No auto-trigger from 6.1b (or any sensor) — the §2.7 guard pin makes that CI-enforceable, not
just promised. No suggested-action deep links. No Mac slice. No customer-visible surface. The
6.1b implementation remains separately parked pending its own approval; this spec does not
queue it.

## 6. Production application record

**i1 (portal chain) — COMPLETE 2026-08-01 (UTC).** Branch `feat/phase-6-1c-i1-portal-chain` → PR
**#200** (head `d04c26c` + CI-caught lint fix `483cb9a` — a `*/5` cron line inside a PHP docblock
closed the comment; moved to a `//` comment) → merged `65d1ecf33401721760f0624fa4f0b2ceff4487c6` →
main CI all checks green → `deploy-production.yml` run **30666121724** (deploy mode, exact-SHA gate,
no migration — the migration ships in the repo but applies only through the protected mechanism) →
verified: `deploy-state/current.sha` = `65d1ecf3…`, `cron/isolation_watch.php` + `lib/isolation.php`
present on the host and `php -l` clean, `login.php` → 200, alerts-dispatch log healthy.

**Protected migration `phase6_1c_isolation` — APPLIED 2026-08-01 (UTC), after one tooling-sync
refusal and one honest mid-apply failure, both fail-closed as designed.** Tooling PR **#201**
(merge `31151ce5217dadcc2bbb9322e49efd4b1f03c874`, three-id catalog + dedicated applier + guards)
→ repair PR **#202** (merge `0e37fba07c0cd511efdc86be19c65dac403f2e2c`, migration revision 2).
Server-side tooling synced backup-first both times (`deploy.bak-20260731`, `deploy.bak-20260731-r2`),
every installed file SHA-256-verified byte-identical to the git blob. Protected run history:

- Run **30668214877** — REFUSED at archive inspection: the server-side catalog pre-dated the third
  id (fail-closed; no backup taken, no DB contact). Server tooling synced; re-dispatched.
- Run **30668426490** — FAILED mid-apply after a verified backup (`…-20260731T215926Z-31151ce5….sql`,
  20,381,807 B, sha256 `5a41e5d6…a647`, preserved). Root cause: migration v1 assumed the Phase 5
  quick-actions seed (never applied to the EC2 database), so live `tool_actions` had no `description`
  column and a narrow `job_type` ENUM. The agents ALTER landed exactly; the seed refused. The run's
  own introspection proved the clean partial state (`column_exists: true`, seed rows absent).
  Repaired by #202 (v2 matches the live schema; the applier became partial-state aware — skips only
  the agents ADD COLUMN when the column is already exact, refuses any other shape as drift).
- Run **30676366079** — SUCCESS. Verified backup `…-20260801T004702Z-0e37fba0….sql` (20,361,092 B,
  sha256 `f8d818a1…4141`), then `MIGRATION APPLIED: agents.isolated added and tool_actions seeded
  disabled`, receipt `milepost-migration-receipt-20260801T004702Z-0e37fba0….json`
  (`verification: ok`; exec checksum `d870b1d3…72c1` matches the repository pin).
- Post-application verification (read-only, on the host): introspection `column_ok: true,
  schema_ok: true, row_count: 2, mismatches: []`; `tool_actions` rows `host_isolate` /
  `host_isolate_lift` present with `job_type` matching their ids, tier `destructive`,
  `requires_approval=1`, **`is_enabled=0`** (default-off at birth, as designed); portal deploy then
  landed `0e37fba0…` (`DEPLOY OK`), `login.php` → 200.

**Isolation-watch cron — LIVE.** `/etc/cron.d/milepost` backed up (`milepost.bak-20260801`), the
`*/5` line registered in the house pattern (www-data, house error/log paths). First fire
`2026-08-01 00:55:01Z`: `isolation watch: isolated=0 probed=0 opened=0 resolved=0` — truthful: no
device has ever reported isolated (no shipped agent can yet; i2 ships the capability).

**Pending by design:** both actions remain DISABLED until the founder's audited admin toggle
(`tools_action.php` → `tool_action_toggle`); i2 (agent) and i3 (founder-witnessed drills) follow
this record. The drills' i3 acceptance evidence lands here when captured.
