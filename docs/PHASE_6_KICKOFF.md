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
  ticket; replayed delivery → dedupe, no duplicate. The platform-fit doc's "in parallel, Phase 8.1
  begins" note is superseded — the critical path below is now the only thing between us and Phase 6.
- **The 4A approval machinery is DONE** (2026-07-27: 4A.7/4A.8/4A.9, migration applied) with **zero
  approvals granted** — the posture is armed, not active. No security automation may run until the gate
  is exercised for real (R1).
- Every load-bearing foundation Phase 6 consumes already exists: governed job model + RT-first dispatch,
  version-bound approval gate, policy engine, unified activity-event shape, alert lifecycle that now
  reaches Safe Harbor, governed quick-action registry with kill switches, signed agent delivery.

## 2. The readiness gate — four items, in dependency order

The gate is the platform-fit doc's §4 items 2–5. All four complete = the honest "ready to begin Phase 6"
state. Each is bounded; none may expand.

### R1 — First supervised approval (OPERATIONAL, founder; no code)

The gate machinery has never been exercised end-to-end. Before any Phase 6 code exists, prove the human
half works:

1. In the admin UI, approve **one script revision** and **the assistant revision** (version-bound).
2. Enable **one approved schedule** on a dogfood device; watch it run under the approval.
3. Revoke one approval; watch the schedule refuse (fail-closed).
4. Capture evidence (approval rows, run rows, refusal line) into the Phase 4A doc's evidence section.

**Accepts when:** approve → run → revoke → refuse is demonstrated in production and recorded. No code
change is permitted in this item; if the machinery misbehaves, that is a 4A bug sprint, not Phase 6 scope.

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

### R3 — Agent capability fleet-visibility (CODE; completes the 1.3 remainder)

Phase 6 sensors (6.1/6.2) ship as agent capabilities. Before any sensor exists, the fleet must be able
to *prove coverage*: which agents report which capabilities, at which agent version.

**Scope:** agents advertise a capability set in the existing heartbeat/policy channel (version-pinned,
sanitized the way Phase 2.1's ServiceWatch list is); the portal stores the latest set per agent; a
read-only NOC capability card shows the coverage matrix (capability × fleet, not-reported count, below-
target count under `version_compare` semantics — the `noc_version_snapshot()` pattern, honestly labeled).
No rollout, no enablement, no enforcement — visibility only.

**Accepts when:** every online dogfood agent reports its capability set, the NOC card renders it, and a
capability that zero agents support displays honestly rather than being hidden.

### R4 — Scoped-token design for `/api/v1` (DESIGN + security review; approval-gated; no implementation)

Phase 8's Mission Control integration (and any future external consumer) needs a scoped-token surface.
The control-plane contract (`docs/contracts/CONTROL_PLANE_API_V1.md`, 54 endpoints, seven auth classes,
machine-guarded) is the inventory this design builds on.

**Scope:** a design document only — token schema (hash-at-rest, expiry, rotation), scope taxonomy
(read-only fleet/report scopes first; never a write scope in v1), issuance/revocation UX, audit lines,
threat model (token theft, scope creep, replay), and the explicit list of `/api/v1` routes the first
token class may call (read models only: NOC snapshot, readiness, client report). Security review by a
second founder pass before any implementation sprint is scheduled.

**Accepts when:** the design doc is founder-approved. Implementation is its own later sprint.

## 3. Phase 6 proper — first slices, only after the gate

Ordered. Every slice ships OFF; every action path is approval-bound; sensing before control, always.

### 6.1a — AV/EDR posture telemetry (sensing only)

Defender/third-party AV posture as ordinary metric samples via the proven ServiceWatch template
(policy-driven directive → agent samples → thresholds → alerts → Safe Harbor tickets): real-time
protection on/off, signature age, tamper state, AV product identity, recent detections count. Read-only;
no remediation, no isolation. Delivers the 6.1 visibility floor and exercises R3's capability
advertising with a real sensor.

### 6.1b — Ransomware canary design (design slice)

Canary file layout, entropy/velocity signals, and what the agent may sample without false-positive
storms. Design + threat model; implementation follows as its own slice.

### 6.1c — Governed host isolation (action design, never autonomous at first)

A governed quick action (`tools.enabled` + version-bound approval + audit) that tells the agent to
lock down a host (firewall: portal/RT/RustDesk only) and its reversal. Design first: exact rules,
failure modes (agent offline mid-isolation, portal unreachable), operator UX, evidence capture. The
first production use requires R1's exercised approval gate and runs on a dogfood device.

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

## 5. Definition of "Phase 6 has begun"

R1 evidence recorded + R2/R3 merged and deployed + R4 design approved. At that point 6.1a schedules
itself as the first Phase 6 code sprint, and this document's §3 rows convert into per-slice specs in
the usual way (one bounded PR each: doc + code + hermetic suite + repo guard, ships OFF, founder
acceptance to enable).
