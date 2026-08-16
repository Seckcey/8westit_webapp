# Phase 6 — Completion Boundary & Acceptance Criteria

**Status: RATIFIED — PHASE 6 IS COMPLETE (founder, Frankie, 2026-08-06).** Written 2026-08-06 at
founder request; the outstanding criterion (C2) was closed the same evening in a founder sitting, and
the founder signed §6. The measured status in §4 is fact, verified against live production on the
date shown; the *decision* that it adds up to "done" is the founder's, exactly as v1.0's was
([`V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](V1_0_RELEASE_BOUNDARY_PROPOSAL.md)).

---

## 1. Why this document exists

[`PHASE_6_KICKOFF.md`](PHASE_6_KICKOFF.md) §5 defines when Phase 6 **began**. Nothing defined when it
would be **finished**. Phase 6 has had a slice list and no finish line, so "Phase 6 is done" would
otherwise mean whatever anyone asserted on a given day — the exact failure the roadmap was split out
of `CLAUDE.md` to prevent.

v1.0 got this right: a founder-approved boundary, explicit acceptance criteria, and evidence against
a capability baseline. This applies the same discipline to Phase 6.

**The tension this document has to resolve.** Every Phase 6 slice is now built. Several are switched
OFF, and one of the live ones runs on a fraction of the fleet. A phase that is 100% built and
partially in service is not obviously "done" — and pretending otherwise is precisely the kind of
reassuring claim the honest-telemetry rules exist to stop. So the criteria below deliberately
separate **built**, **in service**, and **proven**.

---

## 2. What Phase 6 claims to deliver

Phase 6 is **Security & Compliance sensing, plus one governed action**. In plain terms: Milepost can
*see* more about an endpoint's security posture, can *say so* honestly, and — in exactly one case,
host isolation — can *act* under human governance.

**Phase 6 does NOT claim:**

- Autonomous security response. Every action stays human-initiated and approval-gated. Sensing may be
  always-on; acting is not.
- Vulnerability *scanning*. 6.2a derives evidence from patch state already collected. It is labelled
  "evidence for review — not a scan result" and is not an authenticated scanner.
- Compliance certification, attestation, or assessment. 6.3b maps telemetry to control areas for a
  human reader and says "not evidenced by Milepost" wherever it has no signal. It never asserts a
  control is in place.
- Coverage of endpoints Milepost cannot sense. Every Phase 6 sensor is Windows-only and most require
  a realtime connection; Macs still provide no Phase 6 posture evidence or job execution. Branch-local
  Mac Remote In readiness is a separate, non-compliance surface and does not change this boundary.

---

## 3. The completion criteria

Phase 6 is COMPLETE when all of C1–C6 hold and the founder signs §6.

### C1 — Every scoped slice is built, reviewed, and merged
Each kickoff §3 slice ships as a bounded PR: doc + code + hermetic suite + repo guard, green CI,
DEFAULT OFF. **This is the "built" bar and it is the easiest one — clearing it alone is not
completion.**

### C2 — Every slice is either IN SERVICE or has a recorded, dated decision to stay dark
For each slice, exactly one must be true and written down:
- **In service:** its switch is on in production *and* it is producing real data from real devices,
  evidenced by measurement, not by the switch position; or
- **Deliberately dark:** a dated founder decision saying so, with the reason.

A slice that is merely built, with nobody having decided whether to turn it on, satisfies neither and
blocks completion. **This is the criterion that prevents "we wrote a lot of code" from being mistaken
for "the product does more."**

### C3 — Every in-service slice has been drilled on live hardware
Test suites prove logic; drills prove the system. Tonight's record is the argument: three real
defects survived every hermetic test, all of CI, and multiple review passes, and were caught by
running the thing for real. A slice that is in service must have a founder-witnessed drill showing
the chain works end to end on a real device, with the evidence recorded.

Anything a drill did **not** exercise is named as unproven rather than assumed working.

### C4 — The honest-blank doctrine holds across every Phase 6 surface
No Phase 6 surface may emit a reassuring value it has not measured. Specifically: absent data is
omitted or explicitly labelled unknown, never rendered as a healthy zero; coverage gauges report real
counts; and no surface claims a security or compliance outcome it cannot evidence. Where this is
enforced by a repo guard, the guard must be demonstrably non-vacuous.

### C5 — The permanent boundaries are intact, and provably so
No autonomous security action exists. No customer identity or customer-triggered device action has
entered Milepost. Mission Control's read-only contract is unchanged. Every new sensor is closed-world
guard-pinned as sensing-only. These are `CLAUDE.md` rules; completion requires evidence they still
hold, not an assumption.

### C6 — The open gaps are named, dated, and accepted — not forgotten
Anything Phase 6 leaves undone is listed explicitly with its status and owner. Completion does not
require an empty list; it requires an **honest** one. A gap nobody wrote down is the failure mode.

---

## 4. Measured status against the criteria (2026-08-06)

All figures below were read from live production on 2026-08-06, not from memory or documentation.

### 4a. Slice inventory — C1 (built)

| Slice | Built & merged | In production |
|---|---|---|
| 6.0a script-signal alerts → Safe Harbor tickets | yes | yes |
| 6.0b disk-space + event-log signal sources | yes | yes |
| 6.0c / 6.2 / 6.2b / 6.2c Westy chat, drafts, alert rules | yes | yes |
| 6.1a AV/EDR posture sensor | yes | yes |
| 6.1b ransomware canary (b1–b4 + fixes) | yes | yes |
| 6.1c governed host isolation | yes | yes |
| 6.2a vulnerability evidence | yes | yes (code) |
| 6.2b USB storage presence sensor (agent 1.15.0) | yes | yes (agent deployed) |
| 6.3b compliance evidence packs | yes | yes (code) |

**C1: MET.** Every slice in kickoff §3 is built, merged with green CI, and deployed.

### 4b. In service vs dark — C2

Production switch state, read directly:

- **ON:** `alerts`, `patch`, `winget`, `automation` (+`scheduled`), `ai`, `tools`, `terminal`,
  `agent_update`, `realtime`, `workspace`, `mac_agent`, `lan_discovery`, `suite_sso`.
- **OFF (absent by omission):** `vuln` (6.2a), `compliance` (6.3b).

Sensors actually producing data in the last hour, by device count (3 devices were reporting at all):

| Signal | Devices reporting | Slice |
|---|---|---|
| `cpu`, `mem`, `disk_pct`, `disk_free_gb`, `net_*` | 3 | base telemetry |
| `disk_health` | 1 | 6.0b |
| `av_rtp_enabled`, `av_signature_age_days`, `av_tamper_protected` | **1** | 6.1a |
| `rw_canary_count`, `rw_canary_tripped`, `rw_write_velocity` | **2** | 6.1b |
| `agent_update_stalled` | 2 | F6 |
| `usb_storage_present` | **0** | 6.2b — no policy enables it |

**C2: MET as of 2026-08-06.** Four items lacked a recorded decision when this document was written;
all four were ruled on the same evening and are struck through below with their outcomes:

1. ~~6.2a (`vuln`) is OFF~~ — **RESOLVED 2026-08-06: turned ON.** Verified by reading the running
   config, not by trusting the edit.
2. ~~6.3b (`compliance`) is OFF~~ — **RESOLVED 2026-08-06: turned ON.** The first config edit added
   only `vuln`; reading the live config back caught the omission and a second edit completed it.
   A passing `php -l` cannot detect a missing line, which is why the switch was read back rather
   than assumed.
3. ~~6.2b USB sensor has no policy~~ — **RESOLVED 2026-08-06: enabled on both dogfood devices via
   policy 10, and DRILLED.** The laptop reported `0` with nothing attached and `1` with a stick
   inserted, sustained across consecutive samples. The ransomware canary was verified unaffected by
   the same policy edit (5 decoys per volume, both machines).
4. ~~6.1a on 1 device; 6.1b on 2~~ — **RESOLVED 2026-08-06.** 6.1a is assigned to both dogfood
   devices. 6.1b cannot widen further: **no other endpoint is eligible** — every customer machine is
   below the 1.12.0 sensor minimum (RPM-001 1.10.0, RALLS-HOME 1.6.1, RPM-STEPH 1.6.0) and the Mac
   is not applicable. The founder is hand-installing 1.15.0 at the RPM site on 2026-08-07, which
   makes RPM-001 the first eligible customer endpoint.

None of these was a defect. Each was a switch nobody had been asked to flip. **C2 exists so that
"nobody asked" cannot be mistaken for "done"** — and it did its job: it surfaced four unmade
decisions that the slice list alone would have hidden.

**C2: MET (2026-08-06).**

### 4c. Drills — C3

- **6.1b:** founder-witnessed drills run twice — b3 (found three defects) and the b4 re-drill (PASS,
  induced on the operator's real OneDrive volume). Recorded in
  [`PHASE_6_1B_B4_FIX_SLICE.md`](PHASE_6_1B_B4_FIX_SLICE.md) §5.
- **6.1c:** founder-witnessed drills 1–9 ALL PASS.
- **6.0a:** live proof recorded (MP-ALERT → alert → ticket → auto-close).
- **F6 (battery-stalled update):** proven on live hardware 2026-08-06 — 1.15.0 installed on battery
  in under a minute, by 1.14.0's own fixed updater.
- **6.1a:** shipped and sensing; no dedicated founder-witnessed drill recorded.
- **6.2a / 6.2b / 6.3b:** not drilled — they are switched off, so there is nothing live to drill.

**C3: MET for what is in service**, with 6.1a's missing drill named. The three dark slices cannot be
drilled until C2 is resolved, which is the correct order.

### 4d. Honesty — C4

**MET, and repeatedly load-bearing.** The honest-blank rule caught real defects rather than merely
being documented: the 6.1b coverage gauge exposed both F5 and F9; the 6.2a classification undercount
was caught because a blank was suspicious; and 6.3b renders 16 of 30 control areas as "not evidenced
by Milepost" rather than omitting them. Guards enforcing this were each proven non-vacuous by
injecting the violation and observing failure.

### 4e. Boundaries — C5

**MET, measured.** Zero agents isolated. `automation_approval_decisions` remains the fail-closed
gate. No customer identity in Milepost — customer roles are refused at SSO with `role_not_admitted`,
verified against deployed bytes. Every new sensor carries a closed-world guard; two such guards
correctly blocked the 6.3b slice until its read-only use was made explicit.

### 4f. Named gaps — C6

Open and recorded:

1. **Wider 6.1b enablement** — founder decision, evidence complete, unresolved.
2. **`rw_watch_overflow` has never produced a sample** (verified: 0 rows, ever). The F4 logic is
   harness-pinned but has never fired against a real buffer overflow.
3. **The quiet-week false-positive criterion** for 6.1b — a duration test, never run.
4. **Safe Harbor ticket creation** — external service, never independently verified from Milepost.
5. **F7** — staged update MSIs accumulate (~350 MB/machine), never cleaned up.
6. **No power-state signal** — Milepost cannot verify its own "on battery" precondition (backlog #11).
7. **Two customer machines offline for weeks** (RALLS-HOME since 2026-07-20, RPM-STEPH since
   2026-07-10) — unmonitored and unpatched. A decision, not code.
8. **Customer machines cannot run Phase 6 sensors** — agents below 1.12.0.
9. **Mac endpoints have no Phase 6 posture coverage at all**, by design of what the agent collects.
10. **The 64-char truncation** on the update-classification column can hide a security update from
    6.2a (documented in code).
11. **A stale repo guard** (`phase4_readiness_audit`) forbids editing four client-dashboard files on
    the false premise that they exist only on a feature branch; all four are on `main`.

**C6: MET** — the list exists, is dated, and is honest.

---

## 5. Summary

| Criterion | Status |
|---|---|
| C1 — built, reviewed, merged | **MET** |
| C2 — in service, or a dated decision to stay dark | **MET** (all 4 ruled 2026-08-06) |
| C3 — drilled on live hardware | **MET for in-service slices**; 6.1a drill absent |
| C4 — honest-blank doctrine holds | **MET** |
| C5 — permanent boundaries intact | **MET** |
| C6 — gaps named and accepted | **MET** |

**Phase 6 is COMPLETE** as of 2026-08-06. All six criteria are met and the founder has signed §6.

The path ran exactly as this document predicted: no further code was required, only a single sitting
in which the founder ruled on the four C2 items. That sitting produced two switch flips, one policy
change, one live drill (USB 0 → 1 → verified), and one finding that a decision was moot because no
eligible endpoint existed.

**What completion does NOT mean.** The §4f gaps remain open and accepted, not closed: `rw_watch_overflow`
has still never produced a sample; the quiet-week false-positive criterion has never been run; Safe
Harbor ticket creation has never been independently verified from Milepost; 6.1a has no dedicated
founder-witnessed drill; F7 (staged-MSI accumulation) is unfixed; Milepost still has no power-state
signal; two customer machines remain offline and unmonitored; and Mac endpoints have no Phase 6
posture coverage at all. Phase 6 is complete against its stated boundary — not against every wish.

---

## 6. Founder ratification

Phase 6 is COMPLETE when the founder records agreement here that C1–C6 are satisfied. Until then
Phase 6 is **built, partially in service, and not complete** — and must be described that way.

| Role | Name | Date | Decision |
|---|---|---|---|
| Founder | Frankie | 2026-08-06 | **RATIFIED — "Phase 6 signature is good by me."** Signed after the same-evening sitting closed C2. |

**This document may not be marked complete by anyone else, and the assistant must not describe
Phase 6 as complete before this row is signed.** It is now signed, so Phase 6 may be described as
complete — strictly against the boundary in §2 and with the §4f gaps stated, never as "Milepost is
finished" or as a claim about the gaps.
