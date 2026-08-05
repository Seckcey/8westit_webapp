# Phase 6.1b b3 — Founder-witnessed acceptance drills (2026-08-05)

**Result: the alert chain PASSES end to end on both signals. THREE defects were found (two SEVERE),
and they are serious enough that 6.1b must NOT be enabled beyond this drill device until they are
fixed.**

> **Follow-up: a FOURTH defect (F4, SEVERE) was found while scoping the fix slice** — the velocity
> watchers set no `InternalBufferSize` and subscribe no `Error` handler, so buffer overflow silently
> drops events during a storm (false-negative bias, worst exactly when it matters). The b3 velocity
> drill could not have caught it: any count above the floor still fires. Scope, the corrected
> `alert_lookup_rule()` naming for F3's mechanism, and the founder rulings that govern the fixes are
> in [`PHASE_6_1B_B4_FIX_SLICE.md`](PHASE_6_1B_B4_FIX_SLICE.md).

Drills run 2026-08-05 09:01–09:25 UTC against production, founder-directed (Frankie: "lets run the
drills"), on **8WVFRANKIE_DESKTOP (device id 2)** — the only device the drill policy was ever
scoped to. Measured against the acceptance list in
[`PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md`](PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md) §10.

Every timestamp below was read from the live system (portal UI, agent state file, agent log,
GitHub Actions logs) — none is inferred.

---

## 0. Prerequisite — the b1 portal chain was NOT in production until today

The drills could not have run before this: production sat at `0790a778…`, which predates the b1
merge (`5ea274e…`). Verified with `git merge-base --is-ancestor` → **not an ancestor**.

Protected deploy, founder-authorized, run this session:

| Step | Run | Result |
|---|---|---|
| Audit (read-only) | `30989320194` | `AUDIT OK: live deployable tree matches expected_current baseline` |
| Deploy | `30989450823` | `DEPLOY OK: now at 604f56a1970d93d8c0dfd0119a20ae2c9e016774` |

Backup/receipt: `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260805T083306Z-604f56a…7E0Ocx/`.
No migration (`migration=none`) — 6.1b needs no schema change, as designed. Production is now
`604f56a1970d93d8c0dfd0119a20ae2c9e016774`.

## 1. No-policy baseline (design §10 bullet 2) — PASS

With no policy anywhere enabling the sensor:

- Portal: **zero** `rw_*` alerts across *all* statuses; the strings "canary"/"ransomware" appear
  nowhere in the alert history.
- Endpoint: **no `rwcanary.state` file**, **no canary files**, and **zero** canary/rw/velocity lines
  in `agent.log` (the state directory held only `update/`, `agent.log`, `state.json`).
- NOC capability row read honestly pre-rollout: *Ransomware canary sensor (6.1b) — windows — 2
  advertised — 2 not reported — 1 below 1.12.0*.

Baseline open alerts recorded (4) so any new alert was unambiguous.

## 2. Enable — scoped to one device

Policy document (authoring surface, STRICT validation accepted it):

```json
{"sensor_rw_canary": {"enabled": true, "interval_minutes": 1}}
```

`interval_minutes: 1` (the fastest legal cadence, band 1–60) was chosen so the drills resolve inside
minutes. Audit trail records exactly two writes, and **exactly one** assignment:

```
09:01:51  seckcey  POLICY_SAVE        policy=new name=Ransomware canary — b3 drill (device 2 only)
09:04:40  seckcey  POLICY_ASSIGN_ADD  policy=10 scope=device:2
```

`scope=device:2` — no client, site, group, or global assignment was created at any point.

> **Near-miss worth recording.** The assignment form's defaults are `policy = <first policy>` and
> `scope_type = global`. A bulk form-fill silently failed to apply the intended selections and left
> the form sitting on **"AV sensor — canary test" → Everyone (global)**. Submitting it would have
> enabled AV-posture sensing fleet-wide. It was caught by reading the form's posted values back
> before submitting. **Always verify the hidden `scope_id` value, not just the visible dropdowns.**

## 3. Plant (design §4) — PASS

The plant fired within seconds of the assignment (09:05:02Z), producing `rwcanary.state` and the
canary files. Generation 0 map:

```
V|C:|0|0
C|C:|42709|0cc586cf…|C:\Users\CodexSandboxOffline\Desktop\invoice_old.docx
C|C:|60234|bad92113…|C:\Users\FrankGonzalez\Documents\meeting_notes.pdf
C|C:|53941|a59c73c0…|C:\Users\FrankGonzalez\Desktop\budget_2024.docx
V|D:|0|0
```

| Design promise | Measured | Verdict |
|---|---|---|
| Size 1–64 KB, per-file random | 42,709 / 60,234 / 53,941 bytes | PASS |
| Ordinary extensions | `.docx`, `.pdf`, `.docx` | PASS |
| NOT hidden, NOT system (§4.2) | attributes = `Archive` only | PASS |
| Plausible business names, never a specific real document, no customer/employee names (D5) | `invoice_old.docx`, `meeting_notes.pdf`, `budget_2024.docx` | PASS |
| Map lives only on the endpoint (§4.3) | map found only in the agent state dir | PASS |
| 5 canaries per volume (D1) | **3** | **FAIL — see Finding 2** |

## 4. Canary trip drill (design §10 bullet 3) — PASS

Trip induced by renaming a canary away from its recorded path (`meeting_notes.pdf` →
`meeting_notes.pdf.drill`) — a §4.4 trip condition ("deleted, renamed, or replaced"), chosen over
content-overwrite because it is non-destructive and reversible.

| Time (UTC) | Event | Evidence |
|---|---|---|
| ~09:10 | Canary renamed away from its recorded path | founder-executed |
| **09:11:06** | Agent detects; latch `None → Tripped` | `rwcanary.state` → `V\|C:\|0\|1`, file mtime 09:11:06Z |
| ~09:11 | Portal opens **CRITICAL** alert | `Ransomware canary C: 1 (≥ 1)`, status OPEN |
| **09:13:07** | Agent sees `trip_open=true`; latch `Tripped → Acked` | `V\|C:\|0\|2` |

**Detection landed inside one sensor interval**, as §4 promises.

**The payload leaks nothing.** The alert's rule key is `rw_canary_tripped:C:` and its label is
"Ransomware canary **C:**" — the instance is the **volume root**. Which file tripped, and where it
lived, never reached the portal. This is design §4.3 proven against a live system, not asserted.

Only the scoped device alerted; one alert opened, not one per canary.

## 5. Latch + re-plant discipline (D4, §7) — PASS

- **No auto-resolve.** The latch sat at `Acked` across three samples over 70 s (09:14:51, 09:15:26,
  09:16:01) with the alert open. A canary trip cannot silence itself.
- **No re-plant while open.** Through the entire Tripped/Acked window the map was byte-unchanged —
  generation stayed 0, paths and hashes stayed as planted. A mid-incident re-plant cannot mask an
  incident.
- **Release only after a human resolves.** On operator resolve (09:16:46), the very next pass
  released the latch and re-planted:

```
V|C:|1|0
C|C:|42636|44c714a2…|C:\Users\CodexSandboxOffline\Desktop\receipts_2023.xlsx
C|C:|47497|7cab3bab…|C:\Users\FrankGonzalez\Documents\inventory_list_final.txt
C|C:|39540|6b673238…|C:\Users\FrankGonzalez\Desktop\budget_copy.txt
V|D:|0|0
```

Generation 0 → 1; **every name, size, and hash is new**; the surviving old canaries were deleted
from disk (verified `exists=False`). A re-plant is therefore unpredictable from the previous set.

## 6. Write-velocity drill (design §5) — PASS

Induced a sustained write storm inside the watched set (a dedicated subfolder of
`C:\Users\FrankGonzalez\Documents`; `IncludeSubdirectories=true` means subfolders count):
**30,100 files created over 150 s ≈ 12,028 files/min**, sustained past the 2-minute window.

Result: **CRITICAL — `File-write velocity C: 36106 writes/min (≥ 200 writes/min)`**, opened within
seconds of the sustain window closing.

| Design promise | Measured | Verdict |
|---|---|---|
| Floor 200/min sustained 2 min (D2) | fired at 36,106/min after sustained storm | PASS |
| Critical-only, no warning tier (§5.3) | severity CRITICAL | PASS |
| Instance = volume root, never a path | `C:` | PASS |
| Auto-resolves when the storm passes (unlike the latching canary) | see §7 below | PASS |
| Canary and velocity are independent signals | **canary latch stayed `0` throughout the storm** — no false trip | PASS |

The reported rate (36,106) exceeds the file-creation rate (12,028) because one `Set-Content`
produces several filesystem events. The gauge therefore errs *toward* sensitivity, which is the
safe direction for a floor-based rule.

**Cleanup:** all 30,100 drill files and the renamed decoy were removed; the watched folders were
returned to their pre-drill contents plus the two live generation-1 canaries. Deletes are not
counted by the sensor (it subscribes only to Created/Changed/Renamed), so cleanup produced no
second spike — confirmed.

## 7. Signal asymmetry — PASS (both directions observed)

| | Canary trip | Write velocity |
|---|---|---|
| On stimulus | CRITICAL inside one interval | CRITICAL after the sustain window |
| While stimulus persists | stays open, latched | stays open |
| When stimulus stops | **stays open** — held at `Acked` for 70 s+ with no self-clear | **auto-resolved with no human action** (observed 09:25, ~4 min after the storm ended: `rw_write_velocity:C:` OPEN → RESOLVED) |

Velocity's auto-resolve used the standard hysteresis (`clear_min` defaults to `for_min` = 2 min of
good readings), which is correct for a gauge. The same defaulting is **wrong** for the canary rule —
see Finding B3-F3.

---

## FINDINGS

### Finding B3-F1 — OneDrive Known Folder Move makes the sensor watch the wrong folders (SEVERE)

`RwCanary.DocumentRoots()` enumerates **literal** `<volume>\Users\<user>\Documents` and
`…\Desktop` paths. It does not resolve Windows known folders. When OneDrive **Known Folder Move**
is enabled — the default posture in most Microsoft 365 businesses — the user's real Documents and
Desktop are redirected elsewhere, and the literal paths survive as near-empty leftovers.

Measured on the drill device:

| | Path | Watched? |
|---|---|---|
| Canaries planted + velocity watched | `C:\Users\FrankGonzalez\{Documents,Desktop}` (leftover shells) | YES |
| **The user's actual documents** | `D:\…\OneDrive - GG IT Security\…\Documents` | **NO** |

The agent's own state file corroborates it: `V|D:|0|0` — volume D: got **zero** canaries, because
`D:\Users\Frank\Documents` does not exist, so `DocumentRoots("D:\")` returned nothing.

**Impact.** On any KFM machine, ransomware encrypting the user's real documents would trip **no
canary** and generate **no velocity events**. The NOC would see silence and read it as safety. This
is worse than no sensor, because it manufactures false confidence — and it would affect most future
customers, not an edge case.

**Recommended fix (a b4 slice):** resolve Documents/Desktop per user via
`SHGetKnownFolderPath`/the shell folder registry rather than string-building the path, and watch
**both** the resolved location and the literal one. Treat "resolved root differs from literal root"
as the normal case, not the exception. Note the §6 scope line ("network shares are not watched")
needs re-examination too: a KFM OneDrive folder is local, but a redirected-to-share folder is not.

### Finding B3-F2 — Canary under-planting is silent (MODERATE)

`CanariesPerVolume = 5` (D1 ruled), but only **3** were planted on C:. `PlantVolume()` swallows
per-file failures (`catch { /* an unplantable location is skipped, never fatal */ }`) and
`if (File.Exists(path)) continue;`. Nothing reports the shortfall — not the metric stream, not the
capability row, not the log. The NOC cannot distinguish a device with 5 canaries from one with 1,
or from one with **0** (a volume with no usable roots plants nothing and reports nothing but a
healthy `rw_canary_tripped = 0`).

This contradicts the "honest blanks" doctrine the 6.1a slice established, and it interacts badly
with F1: a KFM device can legitimately end up with near-zero effective coverage while reporting a
perfectly healthy `0`.

**Recommended fix (same b4 slice):** report planted-canary count per volume (a coverage gauge, or a
capability-row detail), and treat "enabled but fewer than N planted" as a visible degraded state.
A `0` from a sensor that planted nothing must never look like a `0` from a sensor that is working.

### Finding B3-F3 — a canary alert CAN auto-resolve with no human action (SEVERE)

**Observed, not theorised.** The device timeline shows **two** `rw_canary_tripped:C:` alerts for one
trip, and **both are RESOLVED — the operator clicked Resolve exactly once.**

```
Alert: rw_canary_tripped:C:   RESOLVED   Ransomware canary C: 1 (≥ 1)    ~09:17   <- nobody resolved this
Alert: rw_canary_tripped:C:   RESOLVED   Ransomware canary C: 1 (≥ 1)    ~09:11   <- operator-resolved 09:16:46
```

**Mechanism.** The default rule is `['op' => 'gte', 'critical' => 1, 'for_min' => 0]`, and
`alert_rule_normalize()` defaults `clear_min` to `for_min` — so **`clear_min = 0` for the canary
rule: zero hysteresis on clear.** The D4 promise ("a canary trip stays open until human-resolved;
auto-resolve is wrong for a trip — the canary does not heal") is therefore enforced *only* by the
agent continuing to latch a `1`. The portal enforces nothing.

The observed race:

1. 09:11 — alert A opens (agent latched `1`).
2. 09:16:46 — operator resolves A. `alert_canary_trip_open()` now returns false.
3. ~09:17 — an in-flight sample of `1` (the agent is still `Acked`; it has not yet polled and
   learned `trip_open=false`) reaches the engine. No active alert exists, `for_min=0`, so the engine
   **opens alert B**.
4. 09:17:18 — the agent learns `trip_open=false`, releases the latch, re-plants, reports `0`.
5. Alert B **auto-resolves immediately** (`clear_min=0`) — no human ever acknowledged it.

**Impact.** Two problems, the second serious:

- *Noise:* an operator who resolves a genuine ransomware alert sees a fresh CRITICAL for the same
  device seconds later, then watches it vanish. During an incident that is exactly the wrong moment
  for phantom alerts.
- *A silent close:* an alert for the platform's highest-fidelity malicious signal opened and closed
  itself inside ~1 minute. Any future gap in agent latching (crash, tampering, an agent that stops
  reporting, a version that does not latch) converts a live canary trip into an alert that
  auto-clears and leaves a clean-looking board. The whole point of D4 is that this cannot happen.

**Recommended fix (b4):** enforce no-auto-resolve for `rw_canary_tripped` **in the portal**, not
just in the agent — e.g. an explicit large/None `clear_min` for that rule, or a rule flag meaning
"human-resolve only", so the guarantee survives an agent that stops latching. Additionally,
suppress re-open of the same rule for a short window after an operator resolve so the in-flight
sample cannot mint a duplicate. Defense in depth: the agent should not be the only thing standing
between a real trip and a self-clearing alert.

### Not verified in this drill (recorded honestly)

- **Safe Harbor ticket creation.** The Milepost half of the 8.1 chain is proven (sample → alert),
  but the ticket itself lives in the external Safe Harbor service and was not independently
  confirmed from inside Milepost. The §10 acceptance line "…→ Safe Harbor ticket within one sensor
  interval" is therefore **partially** verified. Confirming it requires the Safeharbor side.
- **The quiet-week acceptance** ("a quiet machine for a week: zero velocity pages", §10) is a
  duration test that cannot be completed in a session. The clock starts now if the drill policy is
  left enabled on device 2 — see the open decision below.
- **A second device / multi-volume-with-real-roots case.** Only device 2 was drilled.

---

## Verdict and the open founder decision

**The implemented chain does what it claims:** plant → detect → CRITICAL → latch → operator resolve
→ re-plant with fresh identities, plus an independent velocity gauge with the correct asymmetry, no
false trips, and **no path or canary-map leakage to the portal**. On the design's own §10 list,
every item that could be tested in a session passed.

**But 6.1b must not be enabled beyond the drill device until F1 and F3 are fixed.** A ransomware
sensor that watches empty folders on the most common enterprise configuration is not a partial win —
it is a false assurance — and an alert for the highest-fidelity malicious signal in the platform
must not be able to close itself. The wider-rollout doctrine exists precisely to stop that shipping.

Severity summary:

| Finding | Severity | Blocks wider enablement? |
|---|---|---|
| **F1** — KFM/OneDrive: watches the wrong folders | SEVERE | **Yes** |
| **F3** — a canary alert can auto-resolve unattended | SEVERE | **Yes** |
| **F2** — silent under-planting (3 of 5, unreported) | MODERATE | Should ship with the same slice |

**Open decision (Frankie):**

1. **Leave the drill policy enabled on device 2** (starts the quiet-week clock, keeps field data
   flowing), or **remove the assignment** and return device 2 to the pre-drill state. The assignment
   is `policy=10 scope=device:2`; removing it is one click on the Assignments tab and the agent
   tears down its watchers on the next pass (planted files deliberately remain — OFF stays cheap).
   Note the quiet-week result is only meaningful for the *velocity* half; with F1 unfixed, a quiet
   week on a KFM machine partly measures the folders nobody uses.
2. **Approve a b4 slice** for F1 + F3 (+ F2) before any further enablement.

## Appendix — drill hygiene

Everything created for these drills was removed: 30,100 velocity-drill files, the drill subfolder,
and the renamed decoy leftover. The watched folders were confirmed returned to their pre-drill
contents plus the two live generation-1 canaries. The generation-0 canaries were deleted by the
agent's own re-plant, as designed. What remains changed in production: the deploy to `604f56a…`
(intended), the policy document (id 10) and its single device-scoped assignment (subject to
decision 1 above), and the resolved alert history, which is evidence and should be kept.
