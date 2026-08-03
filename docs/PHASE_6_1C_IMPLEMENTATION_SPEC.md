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

**i2 (agent) — COMPLETE 2026-08-01 (UTC).** PR **#204** → main
`fa60b27a97e1633a9cf77113a6c0cadb80a0a1ba`, main CI green, portal deployed (run **30681353551**),
signed release **1.11.0** (sign-release run **30681563697**, receipts verified: full MSI sha256
`6de685bd…0642`, lite `623c02e9…26ec`). Rollout `agent_update` pinned 1.11.0 with
`fleet_wide=false` (dogfood-only, §3.5); config backed up
(`config-backups/config-20260801T032245Z.php`). Both dogfood devices (ids 2, 4) updated and
advertising `action_host_isolate`.

## 6a. i3 drill-2 remediation saga (takes one → seven, 2026-07-31 → 2026-08-02 UTC)

Drill 2 took seven attempts; every failure shipped a fix, every fix shipped signed and deployed
before the next take. Root cause of the saga: **WFAS precedence is authenticated-bypass → BLOCK →
ALLOW → profile default**, so an explicit `MP-ISO Block All Outbound (*)` rule silently nullified
the management-plane allowlist — and the Windows DNS client cache masked the breakage from the
agent's own probes.

- Takes 1–4 (2026-07-31 → 2026-08-01): jobs 332/354/355/357 → agent **1.11.1** (PR **#208**,
  merge `38205d7` — IP sanitizer + receipt diagnosability), **1.11.2** (PR **#209**, merge
  `f0526b7` — canonical verify compare + self-describing refusals), **1.11.3** (PR **#211**,
  merge `701c5bc` — WFAS read-back dialect parse in the verify/reconcile comparator).
- **Take 5 (2026-08-01 19:32:15Z, job 355-era lineage):** host stranded — fully isolated
  including the management plane, ~16 minutes. The **D1 15-minute dead-man self-lift fired in
  production and recovered the host unaided** (alert 188 `host_isolation_self_lift`, audit 1061,
  `window_min=15`, opened 2026-08-01 19:48:54Z). The founder was never permanently locked out;
  the safety valve the design promised worked on its first real need.
- **1.11.4 (PR #212, merge `c24db818`)** — never strand a host behind its own isolation: §6.5
  post-write commit check (TCP re-probe + raw DNS wire probe that bypasses the Windows DNS
  cache), arm-before-apply, report-or-rollback, orphan sweep, reason-payload migration, MSI
  version stamping (also swept 7 stacked ARP entries). Signed (sign-release run **30718950813**).
- **Take 6 (2026-08-02 00:30:43Z, job 385, invocation 12):** wrote 6 candidate rules, measured
  `portal=unreachable, rt=unreachable, dns=unreachable` through the live rules, **rolled back in
  seconds** — §6.5 worked exactly as designed; the host was isolated for seconds, never stranded.
  Receipt pinned the final root cause (block-beats-allow).
- **1.11.5 (PR #213, merge `7d38f8bc`, branch `fix/agent-1.11.5-profile-default-deny`)** —
  default-deny moved to the PROFILE `DefaultOutboundAction` flip (profile defaults lose to
  allows; no outbound block rule exists anywhere in the design anymore). Worker captures
  pre-isolation per-profile actions into `AgentState.IsolationCapturedOutbound` BEFORE the first
  firewall call (no capture → REFUSED); Apply flips Domain/Private/Public only after the allows
  verify with read-back; every lift path restores captured profiles FIRST (fail-open), then
  removes the group; orphan sweep fires on a lingering capture too. Harness pins 354→360; new
  pure seams `SerializeOutboundActions`/`ParseOutboundActions`/`CaptureDefaultOutboundActions`;
  `"MP-ISO Block All Outbound"` asserted ABSENT from agent source forever. Signed (sign-release
  run **30726198181**, full MSI sha256 `08066e8a…385f6`, lite `c71c0b1a…1c05e`), deployed to EC2
  with receipts + evidence, `agent_update` pinned 1.11.5, both dogfood devices updated and
  heartbeating.

## 6b. i3 acceptance drill evidence (2026-08-02 UTC, founder-witnessed, 8WV-FRANKIE)

All drills ran against agent **1.11.5** on 8WV-FRANKIE (agent id 4). Every invocation is
`tier=destructive`, requested_by `seckcey`, with the operator's typed reason in `params_json`,
and agrees with its `tool_invocations` row, `audit_log` line, and job outcome (drill 9).

| Drill | Result | Evidence |
|---|---|---|
| 1 default-off + toggle | PASS w/ finding F8 | actions seeded `is_enabled=0`; denial audit **976** (`tool_action_denied offline_destructive`, 2026-08-01 06:06:58Z) proves the rows live and guarded before first use; both toggled on by the founder — **no `tool_action_toggle` audit row exists** (F8); both currently `is_enabled=1` |
| 2 isolate → management-only | PASS (take 7) | inv **13**, job **388**, audit **1107** (2026-08-02 01:16:21Z). Receipt: `rules_written=5 self_check=ok(portal=ok,rt=ok)`, allowlist portal/rt `104.21.22.8+172.67.201.176+2606:4700:3033::ac43:c9b0+2606:4700:3037::6815:1608`, dns `192.168.1.1+fd0f:237:95e4:10::1+…`, `sanitized=3` (fec0 zone IDs stripped). `agents.isolated=1` with heartbeats ~1 min fresh WHILE isolated; jobs 389/390/391 executed on the isolated host; founder-confirmed: no connectivity except Milepost. Rule shape is 1.11.5's 5 (4 allows + 1 inbound block; outbound default-deny is the profile flip), superseding the runbook's original 8 |
| 3 lift → prior state restored | PASS | inv **14**, job **405**, audit **1122** (02:42:42Z). Receipt: `removed=5 residual=0 profiles_restored=3 (group 'Milepost Isolation' fully gone; no other rule/group/profile was touched)`. `isolated=0` next heartbeat; laptop probe (job 406): `example.com:443` true, HTTP 200, profiles all `Allow`, state.json isolation fields cleared. Byte-compare of `netsh advfirewall export` before/after NOT identical (store policy-version counter bumps on every write; Windows added its own dynamic UWP rules in the 24 h between exports) — the operative check is semantic (runbook updated): job 410 proved **zero** `Milepost`/`MP-ISO` strings in the exported store, **0** Milepost rules among 585, equal export sizes (376,832 B) |
| 4 refusal (management plane degraded) | PASS via §6.5 | inv **15**, job **428** (error, exit 1), audit **1143** (04:16:49Z). Receipt: `post-write commit check failed after writing 5 rules; rolled back to NO isolation (§6.4/§6.5). Through the live rules: portal=ok, rt=ok, dns=unreachable … the host was isolated for seconds, never stranded.` Staged with a process-scoped firewall block of the agent's raw DNS probe (F5). Zero residue verified (job 430: 0 MP-ISO rules, profiles `Allow`). The §6.1 pre-apply refusal is unreachable by construction on a portal-online device — the commit check is the operative seam (runbook updated). Bonus: the offline-destructive guard's 409 path fired for real during staging — audit **1141** |
| 5 dead-man (D1, 15 min) | PASS | inv **16**, job **431**, audit **1147** (isolated 04:23:48Z). Management plane silenced on the box (process-scoped block + service restart). Agent log 04:41:03Z: `Isolation DEAD-MAN self-lift: 15 continuous minutes without portal/RT contact (removed=5 residual=0 profiles_restored=3 …). Reporting self_lift_deadman.` — exactly 15:00 of measured silence (last contact 04:26:03Z), local autonomy, no portal needed. `isolated=0` reported on reconnect (04:49:30Z); laptop verified fully restored (job 442) |
| 6 agent-kill lift carve-out | PASS | inv **18**, job **437** (isolated 05:00:39Z). Service stopped 05:02:39Z — isolation persisted (safe failure direction). Founder clicked Lift with the device OFFLINE: audit **1156** `… job=439 inv=19 note=queued_offline_lift` (the carve-out, not the 409). Agent revived (auto 05:08:39Z), job **439** picked 05:08:40, done 05:08:41: `removed=5 residual=0 profiles_restored=3`. `isolated=0` |
| 7 silent-isolated-device probe (D5 founder half) | PASS (co-evidenced by drill 5's mute window) | `isolation_watch.php` selected the isolated-and-silent device, RT-probed it, opened latched critical alert **190** `isolated_device_silent` at 04:45:01Z (18 min silent, message honestly notes the dead-man fires at the same mark); first heartbeat back **auto-resolved** it (04:50:01Z). Staging differed (firewall mute vs. service stop); every designed observable matched |
| 8 break-glass | PASS | inv **20**, job **440** (isolated 05:14:04Z). Founder as local admin deleted the group (`Remove-NetFirewallRule -Group "Milepost Isolation"` — the runbook's quoted `netsh … group=` was invalid syntax, F2). Agent log 05:20:05Z: `Isolation rules are GONE while state said isolated (break-glass/tamper). Reporting lift_external.` Watch restored captured profile defaults (profiles `Allow`, 0 MP-ISO rules, capture cleared). Portal: audit **1160** `host_isolation_lift_external source=agent_verify`, latched critical alert **191** with the honest break-glass/tamper wording. `isolated=0` |
| 9 ledger/audit/activity | PASS w/ finding F1 | invocations 7–20 all agree with jobs and audit lines (audits 1099–1162); alerts 188 (take-5 self-lift, open), 190 (silent, auto-resolved), 191 (break-glass, open). Drill 5's self-lift wrote **no new audit row** because alert 188's latch was still held from take 5 — finding F1 |

**Bonus robustness evidence (unplanned):** inv **17**, job **436** — a Lift clicked on a
non-isolated host completed as a clean no-op (`removed=5→0` read: `removed=0 residual=0`, exit 0,
honest receipt). Lift is idempotent; no error theater.

## 6c. i3 findings and follow-ups (founder decisions / backlog)

- **F1 — latch swallowed repeat-event audit rows.** A second `host_isolation_self_lift` while the
  first alert was latched-open produced no new `audit_log` row. **FIXED (post-i3):** the ALERT
  still latches (one active per device per kind), but the LEDGER never does — every event writes
  its audit row, a repeat under a held latch marked `latched_repeat=1`
  (`isolation_record_event`; pinned by the repo guard and hermetic test Y).
- **F2 — runbook quoted an invalid break-glass command.** `netsh advfirewall firewall delete
  rule group="Milepost Isolation"` is not valid netsh syntax on Windows 11; corrected in the
  runbook to `Remove-NetFirewallRule -Group "Milepost Isolation"` (verified live in drill 8).
  The badge tooltip and rule Descriptions quote wf.msc/prose, not the broken command — no code
  change required.
- **F3 — isolation does not sever pre-existing flows.** RustDesk (2 established connections) and
  the Tailscale tunnel to the VM survived isolation (WFP does not kill established flows); NEW
  flows were fully blocked (probes: `example.com:443` false, WebRequest failed). Decision point
  for the founder: keep as the remediation channel (current behavior) or sever on isolate (hard
  containment). Documented, not changed.
  **RESOLVED — founder ruling (Frankie, 2026-08-02): keep the repair tunnel.** Pre-existing
  RustDesk/Tailscale flows surviving isolation is the intended remediation channel ("the entire
  best part of that feature"), not a gap. Current behavior stands; no code change. Any future
  hard-containment mode would be a separate, founder-approved slice.
- **F4 — lift on a non-isolated host is a no-op.** Recorded above; no action.
- **F5 — hosts-file blackhole does not silence the agent.** Keep-alive connection pooling +
  the system resolver cache let polling survive a hosts override; process-scoped firewall rules
  are the honest staging. Runbook updated.
- **F6 — take-5 stranding is the saga's core lesson** and is fully covered by 1.11.4/1.11.5
  (§6a). No further action.
- **F7 — drill staging collateral.** A rollback job collided with a lock on the laptop's hosts
  file (Tailscale's managed section); the file ended up empty (functionally the Windows default;
  Tailscale regenerates its section). Operational note only.
- **F8 — drill-1's enablement left no `tool_action_toggle` audit row.** Root cause was
  OPERATIONAL, not code: the drill-1 toggles were flipped by an out-of-band DB write during the
  drill staging, bypassing the endpoint. The toggle path itself was verified correct —
  `tools_action.php` audits `tool_action_toggle` with the operator id on every toggle
  (admin-only, `tool_set_enabled`). **Fixed (post-i3):** the audit call is now pinned by the repo
  guard so it can never silently regress; standing rule — governed toggles go through the
  UI/API, never SQL.

**Cleanup state (founder items open):** alert **188** (take-5 self-lift) and alert **191**
(drill-8 break-glass) remain open awaiting the founder's resolve clicks; both isolation actions
remain `is_enabled=1` — toggle-back-off is the founder's recorded call either way. No `Milepost
Isolation` group remains on 8WV-FRANKIE; the agent is 1.11.5 and healthy.

## 6d. F1/F8 fix — production application record (2026-08-02 UTC)

Branch `fix/isolation-audit-f1-f8` (head `3e9384b`) → PR **#215** → squash merge
`4e83b2b20df3f896aac7286e957e34c8217c8d9e`. PR CI run **30736271088**: all 7 checks green
(ci-gate, Repository guards, PHP lint, Windows agent build + assertion harness, Real-time
backend tests, ShellCheck 0.11.0, Authenticode readiness). Pre-merge verification: repo guard
`node --test tests/repo/phase6_1c_isolation.test.js` **11/11** locally (Node v24.15.0 — incl.
the new F8 toggle-audit pin and the F1 audit-before-return ordering pin); `php -l` clean on
both changed PHP files; hermetic suite **35/35** on EC2 — incl. rewritten test Y: a latched
repeat must write exactly one audit row (`window_min=15 latched_repeat=1`) with no
insert/enqueue/svc.

**Deploy — surgical single-file, founder-approved 2026-08-02**, chosen deliberately to leave
the in-flight SSO surface untouched: the SSO thread's `portal/lib/auth.php` +
`2026-08-02_user_suite_subject.sql` migration landed on main via **#216–#218** but remain
undeployed; that thread owns their deploy. Backup
`config-backups/isolation.php.bak-20260802-f1f8`, then `portal/lib/isolation.php` →
`/srv/8west/apps/milepost/current/lib/isolation.php` (owner `mpdeploy:www-data`, mode 640
preserved). Post-deploy verification on the host: `php -l` clean on the deployed file; the
deployed bytes contain the fix (3× `latched_repeat=1`); and the hermetic suite run **against
the deployed bytes themselves** (the lib copied verbatim out of the live tree) — **35/35
pass**.

**Deploy-state honesty note:** `deploy-state/current.sha` remains `75f9159c…` (the last
full-tree `deploy-production.yml` deploy, PR **#206**). The live tree is that SHA plus this one
file; the next full-tree deploy run reconciles the record. No DB change, no agent change, no
endpoint behavior change beyond F1's added audit row. F8 required no production code change at
all — the toggle path was already correct (§6c F8); its fix is the repo-guard pin plus the
standing rule: **governed toggles go through the UI/API, never SQL** — an out-of-band flip
bypasses the ledger by definition.
