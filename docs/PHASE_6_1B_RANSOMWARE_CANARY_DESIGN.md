# Phase 6.1b — Ransomware canary + write-velocity sensing — DESIGN (design + threat model only)

Status: **DESIGN — awaiting founder review.** No code, no schema, no implementation in this slice.
This is the design + threat-model record the implementation slice will be measured against. Kickoff
row: `docs/PHASE_6_KICKOFF.md` §3 6.1b — "canary file layout, entropy/velocity signals, and what
the agent may sample without false-positive storms. Design + threat model; implementation follows
as its own slice."

The template and every doctrine reference is the slice that just shipped:
`docs/PHASE_6_1A_AV_POSTURE_SENSOR.md` (sensing only; the Phase 2.1 chain end to end; DEFAULT-OFF
by omission; honest blanks; founder-enabled).

## 1. Intent

Give the NOC the earliest credible warning that an endpoint is being **mass-encrypted by
ransomware**. Not prevention, not response — detection early enough that a human (or, one day, a
governed action) can still matter. Two signals, deliberately asymmetric in fidelity:

1. **Canary trips** — near-zero-false-positive "a canary file was touched" events.
2. **Write velocity** — a coarse gauge of file-write churn in user directories that only fires at
   rates humans and ordinary software do not produce.

**Sensing only: no isolation, no process killing, no network blocking, no file restoration, ever,
in this design.** Response is 6.1c's governed-isolation design, not this slice.

## 2. Threat model

### 2.1 What this detects

- Mass-encryption in progress (any ransomware family, known or unknown — the signals are
  behavioral, not signatures).
- Encryption that walks user document trees (Documents/Desktop/Shares), which is where canaries
  sit and where velocity is measured.
- Fast encryptors (seconds-to-minutes) — canary trips land inside one sensor interval by
  construction (§4), and velocity sustains long enough for the short sustain window (§5).

### 2.2 What this deliberately does NOT detect

- Single-file sabotage, slow "drip" encryption below the velocity floor, exfiltration-only
  attacks, hands-on-keyboard deletion at human speed.
- Encryption confined to paths outside the watched set (a deliberate v1 scope line, §6).

### 2.3 Adversary considerations (recorded honestly, not hand-waved)

- **Canary-aware ransomware** skips tiny files, hidden folders, or files that look like traps.
  Counter: canary names/sizes are per-device random-but-plausible (§4.2); there is no global
  canary signature to skip. We accept that a sufficiently patient adversary defeats any canary —
  the design's job is to make skipping cost more than it saves, not to be unbeatable.
- **Canary-map theft**: if the canary list is stored centrally, a portal breach hands the
  adversary the skip-list. Counter: **the portal never stores the canary map** (§4.3). The map
  lives only on the endpoint.
- **Telemetry suppression**: an adversary that kills the agent kills the signal. Counter: a dead
  agent is itself a signal — the platform already alerts on devices dark 72h, and the offline
  floor is tunable per scope (2.3). A ransomware-speed compromise also trips the canary *before*
  it can hunt the agent in the realistic ordering (user trees first, system later).
- **Alert fatigue as an attack**: an adversary who can trigger many low-severity velocity events
  trains the operator to ignore the feed. Counter: velocity has no warning tier (§5.3) — it is
  critical-only, exactly so it can never become background noise.

## 3. The two signals, side by side

| | Canary trip | Write velocity |
|---|---|---|
| Fidelity | Near-certain malicious | Strong but circumstantial |
| False positives | ~zero by construction (users never see canaries) | Possible (backup, sync, builds) — managed by floor + sustain |
| Default rule | critical, `for_min 0` | critical, high floor, short sustain |
| Speed | one sensor interval | the sustain window (minutes) |
| Cost | trivial (hash small files) | modest (event counting) |

The asymmetry is the design: the **canary is the alarm**, the **velocity gauge is the
corroboration** that gives the NOC incident shape ("is it still spreading?"). Each is useful
alone; together they answer both "did it start?" and "is it ongoing?".

## 4. Canary file layout

### 4.1 Placement (per fixed volume)

A small set of canary files in locations ransomware actually walks:

- Each fixed volume's **user document roots** (`C:\Users\*\Documents`, `Desktop` equivalents as
  resolvable), plus the volume root's most-convincing decoy directory (design decision D1).
- 3–7 canaries per volume (design decision D1 — enough coverage that a walker hits one early,
  few enough to stay invisible).

### 4.2 Identity

- **Names**: per-device random draw from a plausible-name pool (`invoice_2024.xlsx`,
  `Q3_budget.xlsx`, `resume_final.docx` …) seeded from the agent's own identity, so **no two
  devices in the fleet share a canary name**. A global skip-list is impossible by construction.
- **Extensions**: ordinary (`.docx`, `.xlsx`, `.txt`, `.pdf`) — the formats encryptors
  prioritize.
- **Size**: 1–64 KB, per-file random in range (tiny files are a known skip heuristic).
- **Contents**: cryptographically random bytes at plant time. The agent records the planted hash.
- **Attributes**: NOT hidden, NOT system — hidden files are both a skip heuristic and a tell.
  They hide by being boring, not by flags. (A "do not browse here" parent folder is design
  decision D1 — see §9.)

### 4.3 The canary map never leaves the endpoint

The agent stores path + planted hash + size **locally only** (its existing protected state
directory). The portal holds **no** canary map, no per-device file list, nothing to breach.
What reaches the portal is only the trip *event* (§7) — never the layout. This mirrors the
RustDesk credential doctrine: the portal learns outcomes, not secrets.

### 4.4 What counts as a trip (any of, fail-closed)

- Content changed (hash mismatch against the planted hash).
- Deleted, renamed, or replaced (path missing or re-pointed).
- Attributes changed to hidden/system/encrypted (ransomware often sets these mid-pass).

A trip is a **state the agent confirms twice within one sample** (read-hash-read) to kill the
one-in-a-billion transient — then it latches for the report. Users never legitimately touch these
files; any confirmed touch is treated as malicious.

## 5. Write-velocity signal

### 5.1 What the agent may sample (v1)

- A **count of file-write/create/rename events per minute** inside the watched user-directory
  set (§6), observed via `FileSystemWatcher` event counting (user-mode, no kernel anything).
- NOT file contents. NOT per-file paths at scale (the count rides up, not the list — privacy and
  payload both). NOT USN journal parsing (deferred — see §9, D3).

### 5.2 The floor (the storm breaker)

- v1 fixed floor: **200 write events/minute sustained for 2 consecutive minutes** (design
  decision D2). Real interactive use produces tens per minute at most; backup/sync bursts
  typically finish inside the sustain window or stay below the floor; mass encryption produces
  hundreds-to-thousands per minute for many minutes.
- Per-device learned baselines are explicitly **deferred** (§9, D3): v1's fixed floor is
  conservative on purpose, and "we tuned it down because it was noisy" is a better place to start
  than "it cried wolf and got muted."

### 5.3 No warning tier

Velocity is **critical-only**. A gauge that can be noisy must never occupy the warning band —
warnings train operators to ignore the feed. If it fires, it matters; if it can't meet the
critical bar, it stays silent.

### 5.4 Known-benign coexistence (recorded, not solved by detection)

OneDrive/SharePoint sync, VSS snapshots, backup agents, and developer build loops can each
approach the floor on abnormal days. The v1 mitigations are the floor height, the sustain window,
and the engine's existing one-active-alert-per-rule (a long incident is ONE alert, not a feed).
A per-scope threshold override already exists (standard engine) for the one client whose backup
software is genuinely that hot.

## 6. Watched set (v1 scope line)

Watched: user `Documents`/`Desktop` trees on each fixed volume, plus the canary paths themselves.
NOT watched in v1: system paths, program directories, network shares (agent-local visibility
only), removable media. Every exclusion is recorded here so "why didn't it see X?" has an honest
answer instead of an implied one.

## 7. The portal chain (the 2.1 template, third walk)

Exactly the 6.1a chain, every seam copied:

```
policy key sensor_rw_canary {enabled, interval_minutes}     (STRICT authoring / TOLERANT serve)
  → effective-policy resolution (1F engine)
  → heartbeat directive (omitted unless enabled — DEFAULT-OFF by omission)
  → agent fail-closed parse; plant-once + watch loop
  → existing metrics series channel:
        rw_canary_tripped   (1/0, instance = volume root, e.g. "C:" — never the file path)
        rw_write_velocity   (gauge: events/min, instance = volume root)
  → standard alert engine + default rules
  → Safe Harbor tickets via the existing 8.1 pipeline (auto-open/auto-close)
```

- **No new tables, no new endpoints, no new channels** — same as 6.1a.
- Default rules beside the `av_*` rows: `rw_canary_tripped` → critical at ≥1, `for_min 0` (the
  one zero-sustain rule in the platform — justified in §3); `rw_write_velocity` → critical at
  ≥200 for 2 min, no warning tier (§5.3).
- Capability registry row `sensor_rw_canary` (windows; min version recorded at ship, per the R3
  doctrine). The NOC card keeps telling the truth pre-rollout ("not reported").
- **Latch semantics**: a canary trip reports 1 until a human resolves the alert in the portal —
  auto-resolve is wrong for a trip (the canary does not "heal"). The velocity gauge auto-resolves
  normally. (Design decision D4 — see §9.)
- Re-planting: tripped/missing canaries are re-planted with NEW random identities only after the
  alert resolves, so a mid-incident re-plant can never mask the incident.

## 8. What the agent may do (hard boundaries)

May: plant/delete its OWN canary files; hash its own canaries; count write events in the watched
set; report the two metrics. May NOT: read user file contents; enumerate user files beyond the
watched-set event count; touch any file it did not plant; invoke any kernel component, minifilter,
or ETW session (v1); take ANY response action. These boundaries are implementation-guard pins, not
intentions — the 6.1b implementation guard will statically pin them exactly as 6.1a's did.

## 9. Open design decisions for the founder (the review asks)

- **D1 — Canary count + parent placement.** 3–7 per volume; either loose in real document roots
  (max realism, tiny chance a user tidies one away) or under one boring decoy folder
  (`.\_Archive\` — zero user exposure, slightly more skippable). Recommendation: loose placement,
  5 per volume.
- **D2 — Velocity floor.** 200/min sustained 2 min. Recommendation: ship conservative; tune down
  from real data, never up.
- **D3 — Deferred signals.** Entropy-of-written-content sampling and USN-journal parsing are
  slice-2 candidates; both cost more and buy marginal fidelity over canary+velocity. Recommendation:
  defer both; revisit after v1 field data.
- **D4 — Trip latch.** Canary trip stays open until human-resolved (no auto-resolve). Recommendation:
  as written.
- **D5 — Deception naming policy.** Canary names imitate business documents but never claim to BE
  a specific real document, and never use customer/employee names. Recommendation: adopt as the
  standing deception policy for all future canary types.

> **b3 DRILLS RUN 2026-08-05 — see [`PHASE_6_1B_B3_ACCEPTANCE_DRILLS.md`](PHASE_6_1B_B3_ACCEPTANCE_DRILLS.md).**
> The §10 acceptance list passes on every item testable in a session, but the drills found three
> defects, two of them SEVERE and blocking wider enablement:
> **F1** — §4.1/§6's "user document roots" are resolved as *literal* `\Users\<user>\{Documents,
> Desktop}` paths, so OneDrive **Known Folder Move** (the M365 default) leaves the real documents
> unwatched; **F3** — the §7/D4 "no auto-resolve" guarantee is enforced only by agent latching
> (the rule's `clear_min` defaults to `for_min = 0`), and a canary alert was observed
> auto-resolving with no human action; **F2** — §4.1's "5 per volume" silently degraded to 3 with
> no coverage telemetry. §6's scope line needs revisiting alongside F1.

**RESOLVED — founder ruling (Frankie, 2026-08-02): "approve 6.1b, D1–D5 as recommended."**
All five decisions adopt the recommendations above verbatim: D1 loose placement, 5 per volume;
D2 200/min sustained 2 min (tune down from field data, never up); D3 defer entropy + USN to a
possible slice 2; D4 trip latches until human-resolved; D5 adopted as the standing deception
naming policy. The implementation sprint (b1 portal chain → b2 agent → b3 founder-witnessed
acceptance drills, the 6.1a/6.1c shape) is APPROVED and begins with b1.

## 10. Acceptance (what the implementation slice must prove)

- Hermetic suite + static guard green; C# harness at its moved count; CI count pins moved
  deliberately (the 6.1a shape).
- With no policy anywhere: byte-identical agent behavior, zero `rw_*` samples, zero canary files
  planted.
- On a sacrificial test box with the policy on: a simulated mass-encryption (safe script, founder-
  witnessed) trips a canary → critical alert → Safe Harbor ticket within one sensor interval;
  velocity corroborates; the trip latches until human-resolved; re-plant waits for resolution.
- A quiet machine for a week: zero velocity pages (the storm-breaker acceptance).
- The NOC capability row reflects reality at every step.

## Non-goals (explicit)

No isolation, kill, network-block, snapshot, or restore (6.1c territory, governed). No file-content
inspection. No kernel components, minifilters, or ETW. No network-share or removable-media watching.
No Mac slice. No per-device learned baselines (v1). No central canary map — ever. No customer-
visible surface (Safe Harbor remains the boundary).
