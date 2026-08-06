# Phase 6 Kickoff — readiness gate + first Security & Compliance slices

**Status: planning spec for founder review (2026-07-29).** This document sequences the start of Phase 6
(Security & Compliance). It builds nothing, approves nothing, and changes nothing. It operationalizes
`docs/PHASE_6_9_PLATFORM_FIT.md` §4 (the Phase-6-readiness critical path) now that Phase 8.1 has shipped,
and names the first Phase 6 slices that may start only after the gate closes. Classifications follow
`docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md`: **6.1 UNBUILT, 6.2 UNBUILT, 6.3 PARTIAL** (audit-trail
slice done; CIS baselines, report packs, framework mappings unbuilt).

## 1. Where we stand tonight

- **Phase 8.1 (the Safe Harbor integration) is DONE and LIVE** (2026-07-29, sprints 8.1.1–8.1.3): Safe
  Harbor's signed service intake (HMAC-SHA256, per-service identity, replay window, rate limit,
  idempotent on `external_key`) receives Milepost alert open/resolve events and turns them into tickets.
  Verified end-to-end in production: open → ticket created; resolve → provenance line; re-fire → new
  ticket; replayed delivery → dedupe, no duplicate. **Amended 2026-07-30 (Safeharbor PR #3):** a resolve now
  also auto-closes the ticket when no human has touched it — the loop's "ticket closes" span is live. The platform-fit doc's "in parallel, Phase 8.1
  begins" note is superseded — the critical path below is now the only thing between us and Phase 6.
- **The 4A approval machinery is DONE** (2026-07-27: 4A.7/4A.8/4A.9, migration applied) and **now
  exercised** — R1 closed 2026-07-29 with the full approve → run → revoke → refuse cycle in production
  (see §2). The posture is armed and proven, and two founder UX directives shipped the same night
  (popup confirmations; collapsible hub).
- Every load-bearing foundation Phase 6 consumes already exists: governed job model + RT-first dispatch,
  version-bound approval gate, policy engine, unified activity-event shape, alert lifecycle that now
  reaches Safe Harbor, governed quick-action registry with kill switches, signed agent delivery.

## 2. The readiness gate — four items, in dependency order

The gate is the platform-fit doc's §4 items 2–5. All four complete = the honest "ready to begin Phase 6"
state. Each is bounded; none may expand.

### R1 — First supervised approval (OPERATIONAL, founder; no code)

**CLOSED 2026-07-29 (UTC, production, founder account).** The human half works; the full cycle was
exercised live:

- **Approvals recorded** (append-only `automation_approval_decisions`): assistant/1 approved 05:51:44;
  script/13 ("Diagnostics — Pending reboot check") approved 05:52:26; schedule/1 approved 07:35:41.
- **Enable + run**: schedule "Test" (script 13, device agent 4 "8WV-FRANKIE", 15-min interval) enabled
  ~07:38; the dispatcher ran it **08:00:01** → job #66 picked up **08:00:18**, exit 0, output
  `REBOOT PENDING. Reasons: Component Based Servicing; Pending file renames` — a true finding on the
  founder workstation, visible in the device Console.
- **Revoke + refuse**: script/13 **rejected 09:20:08** → the schedule became On-but-blocked
  (fail-closed); the founder deleted it. Separately, two pre-approval enable attempts earlier that
  night were refused by the server-side gate with the production-approval banner — fail-closed in
  both directions.
- **UX fallout (founder directives, shipped same night):** type-to-confirm removed everywhere → plain
  "Are you sure?" popups (main `9d88b82`); Automatic Fixes hub sections collapse-by-default with a
  section-nav row (main `075492b`). Full evidence: `docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`
  evidence section.

**Accepts when:** approve → run → revoke → refuse is demonstrated in production and recorded. **Met.**

### R1b — Script-signal alerts (CODE; founder-requested first build; not a gate item)

*The detailed row lives in §3 as build 6.0a; it depends on nothing below and starts immediately.*

### R2 — Activity-event convergence (CODE; completes 1.6)

The shared activity backbone (`lib/activity_events.php`, one event shape for jobs/alerts/
automation_runs/audit keep-list) is consumed by the device Timeline only. Two surfaces still hand-merge
their own per-source reads: the **Work Queue** (`lib/work_queue.php` queries `jobs`/alerts/updates
directly, ranks with its own `mp_work_item_rank`) and the **Workspace summary** (`agent.php` hand-reads
alert rows inline; `mp_workspace_summary()` consumes the hand-assembled shape). Phase 6/8/9 surfaces
must never grow a third dialect.

**Scope:** route both consumers through the shared normalization so Timeline, Work Queue, and Workspace
summary render the same event from the same row. Output stays byte-identical; the pure builders keep
their injection seams; repo guards renegotiate pins the way prior 1.6 slices did (slices 2–4 are the
template: one shared helper, call sites delegate, guards follow).

**Accepts when:** hermetic suites pass byte-identical, the repo guard proves no new hand-merge of the
four sources exists, and the 1.6 baseline row can honestly read COMPLETE.

### R3 — Agent capability fleet-visibility ~~(CODE)~~ **SHIPPED 2026-07-30 (portal + agent code)**; completes the 1.3 remainder

Phase 6 sensors (6.1/6.2) ship as agent capabilities. Before any sensor exists, the fleet must be able
to *prove coverage*: which agents report which capabilities, at which agent version.

**Scope:** agents advertise a capability set in the existing heartbeat/policy channel (version-pinned,
sanitized the way Phase 2.1's ServiceWatch list is); the portal stores the latest set per agent; a
read-only NOC capability card shows the coverage matrix (capability × fleet, not-reported count, below-
target count under `version_compare` semantics — the `noc_version_snapshot()` pattern, honestly labeled).
No rollout, no enablement, no enforcement — visibility only.

**Accepts when:** every online dogfood agent reports its capability set, the NOC card renders it, and a
capability that zero agents support displays honestly rather than being hidden. **Status 2026-07-30:**
code shipped (advertise → sanitize → store → render, hermetic suite + repo guard;
`docs/PHASE_6_R3_CAPABILITY_VISIBILITY.md`). Fleet acceptance awaits the founder-gated Windows 1.9.0 /
Mac 0.2.6 agent rollout — until then the card honestly shows "not reported".

### R4 — Scoped-token design for `/api/v1` ~~(DESIGN + security review; approval-gated; no implementation)~~ **DESIGN APPROVED + MERGED 2026-07-30 (#183)**

Phase 8's Mission Control integration (and any future external consumer) needs a scoped-token surface.
The control-plane contract (`docs/contracts/CONTROL_PLANE_API_V1.md`, 54 endpoints, seven auth classes,
machine-guarded) is the inventory this design builds on.

**Scope:** a design document only — token schema (hash-at-rest, expiry, rotation), scope taxonomy
(read-only fleet/report scopes first; never a write scope in v1), issuance/revocation UX, audit lines,
threat model (token theft, scope creep, replay), and the explicit list of `/api/v1` routes the first
token class may call (read models only: NOC snapshot, readiness, client report). Security review by a
second founder pass before any implementation sprint is scheduled.

**Design draft:** `docs/PHASE_6_R4_SCOPED_TOKEN_DESIGN.md` — **approved and merged 2026-07-30
(#183)**. Per the scope above, the *implementation* sprint still requires the second founder security
pass before it is scheduled; the design row itself is done.

**Accepts when:** the design doc is founder-approved. Implementation is its own later sprint.

## 3. Phase 6 proper — first slices, only after the gate

Ordered. Every slice ships OFF; every action path is approval-bound; sensing before control, always.

### 6.0a — Script-signal alerts: scheduled findings become Safe Harbor tickets (FIRST BUILD; founder-requested 2026-07-29)

The loop the founder reached for tonight and could not find — because it did not exist: **a scheduled
script finds a problem → an alert opens → the 8.1 pipeline turns it into a Safe Harbor ticket → a
later clean run resolves the alert and the ticket closes.** 8.1 already carries open/resolve events to
Safe Harbor (verified: open → ticket; resolve → provenance line), and the 4A gate is now exercised
(R1). The only missing span is Milepost-side: turning a script's finding into an alert. This slice is
the reference loop every 6.1/6.2 sensor later rides ("agent samples → signals → alerts → tickets").

**Scope (bounded):**

- **Marker convention:** a script signals a finding by printing a line beginning `MP-ALERT:` (the rest
  of the line is the alert message). A completed run with no marker line means healthy. One marker,
  no severity grammar in v1 (findings open as `warning`; mapping to script risk metadata is a later
  slice).
- **Attribution:** the scheduled-script dispatcher records which (schedule, script, agent) each
  dispatched job serves, so a completed job's output is attributed without parsing or guessing.
- **Pure evaluator** `script_signal_eval(output) → finding|null` with a hermetic suite; the completion
  hook opens via `alert_insert` / resolves via `alert_resolve` (rule_key `script_signal`, instance
  bound to the schedule id) — the only alert writers, per the 2.3.2 guard.
- **Dedupe + auto-close:** while the alert is open, repeat findings refresh it rather than duplicating
  (existing `alert_insert` semantics; the 8.1 intake keys idempotency on it). A clean completion
  resolves, which 8.1 carries to Safe Harbor as the ticket's provenance/close line.
- **First signal source:** the ready-made "Diagnostics — Pending reboot check" script gains the marker
  line (its edit bumps the version; one-click re-approval under the post-R1 popup flow).
- **Out of scope:** event-driven fixes as signal sources, severity grammar, per-script thresholds,
  customer-facing wording in Safe Harbor (8.2 scope).

**Accepts when:** in production, the reboot diagnostic on a dogfood device (8WV-FRANKIE) opens an
alert that becomes a Safe Harbor ticket, and a clean run after reboot resolves it with the ticket's
provenance line — hermetic suite + repo guards green throughout.

### 6.1a — AV/EDR posture telemetry (sensing only)

Defender/third-party AV posture as ordinary metric samples via the proven ServiceWatch template
(policy-driven directive → agent samples → thresholds → alerts → Safe Harbor tickets): real-time
protection on/off, signature age, tamper state, AV product identity, recent detections count. Read-only;
no remediation, no isolation. Delivers the 6.1 visibility floor and exercises R3's capability
advertising with a real sensor.

**Slice spec:** `docs/PHASE_6_1A_AV_POSTURE_SENSOR.md` (2026-07-30) — awaiting founder review.
The spec defers the recent-detections count (noisy source) to a follow-up and keeps v1 to the three
quiet signals + product identity; everything else rides existing channels with no schema change.

### 6.1b — Ransomware canary design (design slice)

Canary file layout, entropy/velocity signals, and what the agent may sample without false-positive
storms. Design + threat model; implementation follows as its own slice.

**Design doc:** `docs/PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md` (2026-07-30) — awaiting founder review.
The design picks canary-trip (near-zero false positives, critical at once) + write-velocity
(corroboration gauge, high floor, critical-only) and defers entropy sampling to a later slice;
the canary map never leaves the endpoint, so a portal breach can never hand out the skip-list.

### 6.1c — Governed host isolation (action design, never autonomous at first)

A governed quick action (`tools.enabled` + version-bound approval + audit) that tells the agent to
lock down a host (firewall: portal/RT/RustDesk only) and its reversal. Design first: exact rules,
failure modes (agent offline mid-isolation, portal unreachable), operator UX, evidence capture. The
first production use requires R1's exercised approval gate and runs on a dogfood device.

**Design doc:** `docs/PHASE_6_1C_GOVERNED_HOST_ISOLATION.md` (2026-07-31) — founder ruled on all
five design decisions (D1–D5) 2026-07-31; merged #198.
**Implementation spec:** `docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md` (2026-07-31) — awaiting founder
approval; three sub-slices (portal chain → agent → founder-witnessed dogfood drills), with the
no-autonomous-trigger promise pinned as a CI guard, not just prose.
The design ships two destructive-tier governed actions (`host_isolate` / `host_isolate_lift`) on the
existing quick-action gate, a dedicated `Milepost Isolation` firewall group (allow = portal/RT/RustDesk
+ DNS only; lift = delete the group, so byte-identical restore is provable), and an agent-side dead-man
switch that self-LIFTS if the control channel stays lost — self-reversal reduces control, never adds it.

### 6.2 starter — vulnerability and USB visibility (sensing only)

Inventory-driven visibility, honestly labeled: installed-update/CVE mapping from the existing software
inventory (no scanner claims), and USB storage device presence as a sampled signal. Control (block/
encrypt/enforce) is a later, separately approved slice.

### 6.3 — Compliance report packs

Framework-mapped report packs (HIPAA/PCI/CMMC/SOC 2) built on the existing audit-trail export and the
`client_report.php` pattern: read-only, print-friendly, aggregate-first, with every mapping labeled as
evidence-for-review rather than a compliance claim. CIS baseline *checks* start as sampled posture
sensors (6.1a template) feeding the same reports.

## 4. Hard boundaries (unchanged, restated for this phase)

- **No autonomous security action.** Sensing may be always-on; every action (isolate, remediate,
  enforce) is a governed quick action bound to the versioned approval gate, exercised first under R1.
- **Sensors ship as agent capabilities** (R3) — version-visible, policy-driven, sanitized.
- **Milepost never gains customer logins.** Safe Harbor stays a separate product; Mission Control's
  read-only Milepost contract is unchanged; the 8.2 customer portal lives in Mission Control (founder
  decision 2026-07-28).
- **No new event dialects** (R2) — Phase 6 surfaces consume `lib/activity_events.php`.
- **Compliance outputs are evidence, not claims** — packs map telemetry to framework controls for human
  review; they never assert certification.
- Phases 1–5 remaining PARTIAL scope continues in the roadmap's priority order **in parallel**; Phase 7
  greenfield (Linux agents, MDM) stays out of the Phase-6 critical path.

> **Where Phase 6 ENDS is a different document.** This section defines only when Phase 6 *began*.
> The completion boundary, its acceptance criteria, and the measured status against them live in
> [`PHASE_6_COMPLETION_BOUNDARY.md`](PHASE_6_COMPLETION_BOUNDARY.md) (written 2026-08-06 at founder
> request, pending founder ratification). Phase 6 must not be described as complete until that
> document's §6 is signed.

## 5. Definition of "Phase 6 has begun"

~~R1 evidence recorded~~ **(done 2026-07-29)** + ~~R2 merged and deployed~~ **(done 2026-07-30)** +
~~R3 code merged and deployed~~ **(done 2026-07-30; fleet acceptance awaits the 1.9.0/0.2.6 agent
rollout)** + ~~R4 design approved~~ **(done 2026-07-30 — #183 merged)**.

**✅ THE READINESS GATE IS COMPLETE (2026-07-30) — Phase 6 has begun.** At
that point 6.1a schedules itself as the first security-sensor sprint, and this document's §3 rows
convert into per-slice specs in the usual way (one bounded PR each: doc + code + hermetic suite +
repo guard, ships OFF, founder acceptance to enable). **Build 6.0a (script-signal alerts) runs ahead
of R2–R4 by founder directive** — it rides already-proven foundations (exercised 4A gate, 8.1
pipeline, alert lifecycle) and is the reference loop the later sensors copy.
