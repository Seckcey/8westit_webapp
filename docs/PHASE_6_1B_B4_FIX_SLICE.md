# Phase 6.1b b4 — Defect-fix slice — SCOPE, RULINGS, IMPLEMENTATION, RE-DRILL

**Status (2026-08-05, end of day): IMPLEMENTED, SHIPPED, ROLLED OUT, AND RE-DRILLED — PASS.**
All four scoped defects (F1, F2, F3, F4) plus the two found by dogfooding the fixes themselves
(F5, F9) are fixed and verified against the live system; the founder-witnessed re-drill is §5.
Portal side deployed at production `862a0e77…`; agent **1.13.2** on both dogfood devices.
**6.1b remains enabled on device 2 ONLY — widening it is a separate founder decision**, and §5 is
the evidence that decision now rests on. Two findings are carried forward unfixed and recorded:
**F6** (self-update stalls on battery — affects all fleet updates, recommended as the next slice)
and **F7** (staged MSIs accumulate).

> The original header read *"NO IMPLEMENTATION HAS BEGUN — founder-directed stop"*. That was true
> when the slice was scoped and is preserved as history in §2's rulings; it is no longer the status.

Fixes the defects found by the b3 acceptance drills
([`PHASE_6_1B_B3_ACCEPTANCE_DRILLS.md`](PHASE_6_1B_B3_ACCEPTANCE_DRILLS.md)), one further defect
(F4) found while scoping this slice, and two more (F5, F9) found by dogfooding the fixes in
production the same day.

---

## 1. The defect list

| # | Severity | Defect | Blocks wider enablement? |
|---|---|---|---|
| **F1** | SEVERE | `DocumentRoots()` string-builds literal `\Users\<user>\{Documents,Desktop}` and never resolves OneDrive **Known Folder Move**, so on the M365-default configuration the sensor guards leftover shells while real documents sit unwatched | **Yes** |
| **F3** | SEVERE | A canary alert can **auto-resolve with no human action**; D4's promise is enforced only by agent latching, never by the portal | **Yes** |
| **F4** | SEVERE (new — found while scoping b4) | `FileSystemWatcher` sets no `InternalBufferSize` and subscribes no `Error` handler, so buffer overflow **silently drops events during a storm** — the gauge under-reports exactly when it matters (false-negative bias) | **Yes** |
| **F2** | MODERATE | Canary under-planting is silent (3 of 5 planted, failures swallowed, no coverage telemetry); a volume with zero canaries still reports a healthy `rw_canary_tripped = 0` | Ship with the slice |
| **F5** | SEVERE (new — a defect **in the b4 F1 fix itself**, found by dogfood 2026-08-05 within minutes of the 1.13.0 rollout) | `KnownFolders.ResolveUserDocumentRoots()` allow-listed ProfileList keys starting `S-1-5-21` (traditional local/domain accounts). **Entra ID / Azure AD accounts use `S-1-12-1…` SIDs** — the Microsoft 365 default, i.e. exactly the KFM machines F1 exists to protect. The operator's own profile was skipped: no real roots resolved, nothing planted on the real volume, coverage 0. Same practical hole as F1, new cause. | **Yes** |
| **F6** | SEVERE (new — found during the same rollout) | **Agent self-update never completes while a laptop is on battery, and nothing reports the stall.** The updater hands the MSI to a one-shot scheduled task; `schtasks`-created tasks inherit Windows' default *"start only if on AC power"* condition, so the task sits `Queued` indefinitely. The portal shows "update pending" forever. This is the known 6.1c **i5** finding ("the updater never surfaces persistent MSI-engine failures") with a specific, very common trigger. | Own fix — not in b4 |
| **F7** | LOW (housekeeping, same rollout) | Staged update MSIs are never cleaned up — 15 files ≈ 350 MB accumulated in `C:\ProgramData\8WestIT\Agent\update` going back to 1.6.0. | Backlog |
| **F9** | SEVERE (new — a **second** defect in the b4 planting path, found by dogfood 2026-08-05 minutes after 1.13.1 rolled out) | Plant targets were index-bound (`roots[i % roots.Count]`), so canary slots assigned to an unwritable root retried **that same root forever** instead of falling back to a sibling that works. Real coverage was pinned at **2 of 5** on `D:` (and 3 of 5 on `C:`) with no path to recovery. | **Yes** |

### F9 in full (the second dogfood defect)

The F5 fix worked — `D:` coverage went `0 → 2` the moment 1.13.1 started — but then held at 2 for
five consecutive passes. Measured cause on the dogfood desktop: the OneDrive **Known-Folder-Move
`Documents` folder on `D:`** exists, is **not** a reparse point, and grants
`NT AUTHORITY\SYSTEM` **FullControl** (ACL byte-identical to the sibling `Desktop`) — yet **refuses
every file create** with `"Could not find file …"`, for LOCAL SYSTEM *and* for the interactive user.
The profile carries both `Documents` and `Documents - GG IT Security`: a two-account KFM conflict.

That environment condition is not the agent's to fix; **degrading gracefully is.** With index-bound
placement, three of the five slots were permanently assigned to that folder and retried it every
pass while `Desktop` accepted writes happily.

**Fix (b4.2, agent 1.13.2, PR #234):** `PlantRootOrder(roots, planIndex)` — a pure, harness-tested
seam returning the assigned root FIRST (an all-healthy machine keeps exactly the previous spread,
pinned by tests) then every other root in rotation. Both plant paths run through one
`TryPlantOne()`. A remaining shortfall is stated in the local agent log (volume + counts only,
never a canary path — guard-pinned). The guard also asserts index-bound placement cannot return.

> **Pattern worth keeping:** F5 and F9 were both caught by the **b4 F2 coverage gauge** — F5 because
> it reported `D: = 0` instead of a fabricated healthy `0 tripped`, F9 because it reported a stuck
> `2 of 5`. The honesty telemetry has paid for itself twice inside one evening.

### F5 in full (the dogfood defect)

Measured on the dogfood desktop (`FRANKIE_DESKTOP`, id 2) immediately after it upgraded to 1.13.0:

```
S-1-12-1-…-1190001839  ->  C:\Users\FrankGonzalez        ← the operator — SKIPPED by the allow-list
S-1-5-21-…-1002        ->  C:\Users\CodexSandboxOffline
S-1-5-21-…-1004        ->  C:\Users\WsiAccount
```

The real folders (`HKCU\…\User Shell Folders`: `Personal` and `Desktop` both under
`D:\Users\Frank\OneDrive - …\`) were never resolved. Reported coverage held at
`rw_canary_count C: = 3`, `D: = 0` across consecutive passes, and `rw_canary_tripped` was
correctly **omitted** for `D:`.

**What caught it is itself the b4 result worth recording:** the F2 coverage gauge and the
honest-blank rule. Before b4, a volume with zero canaries reported a healthy
`rw_canary_tripped = 0` — this defect would have looked perfectly fine while guarding nothing.

**Fix (b4.1, agent 1.13.1, PR #232):** profile selection is now **exclusion-based** — refuse the
well-known service SIDs (`S-1-5-18/19/20`), stale `.bak` keys, and any profile under the Windows
directory; accept every other real-user SID form. Two pure harness-pinned seams
(`IsRealUserProfileSid`, `IsServiceProfilePath`), and the guard asserts the `S-1-5-21` allow-list
can never return.

### F4 in full (new)

`StartWatchers()` creates each `FileSystemWatcher` with only `IncludeSubdirectories` and
`NotifyFilter` set — no `InternalBufferSize` (the default is 8 KB) and **no `Error` handler**. When
events arrive faster than the buffer drains, Windows raises `InternalBufferOverflowException` and
**discards the overflow**. Because nothing subscribes `Error`, the loss is invisible. Mass
encryption is precisely the condition that overflows the buffer, so the write-velocity gauge
under-counts hardest during the attack it exists to detect. The b3 velocity drill did not expose
this: it measured 36,106 events/min *after* whatever was already dropped, and any number above the
floor still fires the alert — so a passing drill result is compatible with substantial silent loss.

**Fix shape:** raise `InternalBufferSize` (64 KB is the documented practical maximum benefit),
subscribe `Error`, and treat overflow as a *reportable* condition rather than a swallowed one —
overflow means "more activity than we could count", which is itself evidence and must never be
reported as a low rate.

---

## 2. FOUNDER RULINGS (2026-08-05, Frankie)

### Ruling B4-R1 — guard approach for F1: **Option (a)**

> **"Option A for the first question."**

The 6.1b repo guard (`tests/repo/phase6_1b_rw_canary.test.js:140-143`) is a comment-stripped
closed-world assertion that `RwCanary.cs` contains none of `/Process\.Start/`, `/Kill\(/`,
`/INetFw/`, `/netsh/i`, **`/Registry/`**, **`/advapi/i`**, … — it is the static proof that the
canary sensor is SENSING ONLY. F1's fix requires per-user registry reads, which collides with it
head-on.

**RULED:** take option (a).

- Known-folder resolution goes in a **new file** (`agent/EightWestAgent/KnownFolders.cs`), so
  `RwCanary.cs` stays genuinely syscall-clean and the existing guard keeps its exact present meaning
  and stays green **unmodified**.
- **This must not become guard-evasion by relocation.** The existing guard reads only
  `RwCanary.cs`, so moving code to a sibling file would otherwise sidestep it silently. Therefore
  b4 **must** add a matching closed-world pin over `KnownFolders.cs` asserting the same forbidden
  list **minus** `/Registry/` and `/advapi/i`, with a comment naming exactly why those two are the
  authorized exception and that the access is **read-only**.
- The new pin must also assert the registry access is read-only — no `SetValue`, no
  `CreateSubKey`, no `DeleteSubKey`/`DeleteValue`, no `OpenSubKey(..., true)`.
- The PR must state the relocation and the new pin explicitly in its description. A reviewer must
  never have to discover that a safety guard's blast radius moved.

### Ruling B4-R2 — velocity floor: D2's "never up" is **released, with care**

> **"Decision 2, break the ruling but be careful."**

The 2026-08-02 ruling D2 set the floor at 200 events/min sustained 2 minutes and directed: *"tune
down from field data, never up."* That floor was measured against the **wrong folders** — the
near-empty literal shells F1 leaves behind. Once F1 is fixed the sensor watches the user's real,
actively-syncing document tree, where OneDrive/SharePoint sync, backup agents and build loops all
generate genuine churn (design §5.4 already names them). With ~3 filesystem events per logical file
write, 200 events/min is only ~65-70 real file operations per minute — little headroom.

**RULED:** b4 **is permitted to raise the floor above 200/min**, superseding D2's "never up" to that
extent. The "be careful" condition is binding and is recorded here as five constraints:

1. **Evidence first, never a guess.** Any increase must be justified by *measured* field data from
   a real KFM machine, recorded in this repo with the measurement method. A read-only probe of the
   real OneDrive-redirected Documents/Desktop was started 2026-08-05 for exactly this purpose.
2. **Raise as little as possible.** Pick the smallest floor that clears observed benign peaks with
   margin — not a round number chosen for comfort.
3. **Name the cost honestly.** A higher floor means *less* sensitivity: slower detection, and a
   slow/"drip" encryptor is likelier to stay under it. That cost is already acknowledged in design
   §2.2 and must be restated wherever the new floor is recorded.
4. **Prefer a narrower instrument if the data allows it.** A global raise is the blunt option.
   Better, in order: a per-scope threshold override for genuinely noisy machines (the engine
   already supports this, design §5.4) while the default stays low; or a discriminator that
   separates sync churn from encryption. Only raise the global default if neither suffices.
5. **The floor change is founder-visible.** It is pinned in `portal/lib/alerts.php` and asserted
   verbatim by two guards, so it can never move quietly — keep it that way, and record the new
   value with its evidence here and in the design doc's D2 entry.

---

## 3. Investigation notes that constrain the implementation

Scoped by a four-agent parallel investigation, 2026-08-05. Items that will bite whoever writes
the code:

- **The agent runs as LOCAL SYSTEM** (`ServiceInstaller.cs:17`, `Product.wxs:92`), so
  `Environment.GetFolderPath` / `SHGetKnownFolderPath` for "the current user" resolves the SYSTEM
  profile — useless, and actively dangerous (it would plant canaries into
  `C:\Windows\System32\config\systemprofile`). Per-user resolution must come from
  `HKLM\…\ProfileList` (SID + `ProfileImagePath`) joined to
  `HKU\<SID>\…\Explorer\User Shell Folders` (`Personal`, `Desktop`), read with
  `RegistryValueOptions.DoNotExpandEnvironmentNames` and expanded against **the target user's**
  profile path — never `Environment.ExpandEnvironmentVariables`.
- **Unloaded hives.** A user who is not logged on has no `HKU\<SID>` subtree. Loading their
  `NTUSER.DAT` from a service is invasive and is **out of scope**: fall back to the literal path
  (and, at most, a bounded `<Profile>\OneDrive*\{Documents,Desktop}` directory-name probe), marked
  as lower-confidence.
- **Do not lie about the volume.** The metric instance is the owning `VolumeState.VolumeKey`
  (`RwCanary.cs:254`, `:261`), so a C:-profile user whose real Documents live on D: would have D:
  events labelled `C:`. Roots must be bucketed by the **resolved** path's volume.
- **Refuse non-local roots.** Design §6 and the Non-goals forbid network-share watching. GPO
  folder redirection can point at a UNC path; such a root must be **refused**, not watched.
- **Resolution happens once per process** (`LoadOrInit`, `RwCanary.cs:246`), so an agent that
  starts before any user logs on resolves nothing and never retries. The fix must make resolution
  repeatable.
- **F3's correct fix is a code-level predicate, not a rule field.** `alert_lookup_rule()`
  (`portal/lib/alerts.php:108`; the drill report's `alert_rule_normalize()` was a misnomer — the
  `clear_min = for_min` default is at `:125`) lets a policy document **replace** a default rule
  wholesale (`:113-115`). Any protection stored in the rule's own fields is therefore switchable
  off by an authored threshold — and `rw_canary_tripped` is in Westy's authorable allowlist
  (`westy.php:70`). The protection must be keyed on metric key, in code, unreachable from policy.
- **F3 must ship with duplicate-suppression, or it regresses.** Fixing auto-resolve alone converts
  the phantom duplicate into a *permanently open* alert, and because a duplicate re-asserts
  `trip_open=true` the agent never releases its latch — a resolve→reopen ping-pong.
- **F2 needs a top-up, not just a metric.** Only `C|` lines rebuild the map, so a 3-of-5 plant is
  frozen for the life of the device; a coverage gauge alone would honestly report a permanent `3`.
  Also, per the 6.1a "honest blanks" precedent (pure omission, no sentinel), a volume with zero
  canaries must **omit** `rw_canary_tripped` entirely rather than report a fabricated healthy `0`.
- **The alert state machine has no test coverage today** — no test exercises `alerts_apply()` /
  `alerts_evaluate()` / manual resolve. b4 is editing safety-critical code with no regression net
  beneath it; the slice should add that net.
- **Dense pin lattice.** The C# harness count (391) is pinned in four places outside the harness,
  `caps.Length == 14` in three, and the csproj version in three — several from files whose names
  give no hint (`phase2_1_service_monitoring`, `phase6_1a_av_posture`, `phase6_1c_isolation`,
  `phase6_r3_capabilities`). The agent metric vocabulary is pinned to **exactly**
  `rw_canary_tripped` + `rw_write_velocity`, so F2's coverage gauge moves that pin deliberately.

---

## 4. Status of work

| Item | State |
|---|---|
| Defect scoping + investigation | DONE (2026-08-05) |
| Ruling B4-R1 (guard approach) | RULED — option (a) |
| Ruling B4-R2 (velocity floor) | RULED — raise permitted, under the five constraints above |
| OneDrive velocity field measurement | RUNNING (read-only probe started 2026-08-05; first ~38 idle-machine minutes measured **0 events/min** on the real KFM roots — no evidence yet that the 200/min floor is too low; busy-period data still needed before any raise) |
| **F3 implementation** | **IMPLEMENTED (this slice's first PR, 2026-08-05) — pending re-drill.** Server-side, exactly the §3 prescription: `alert_human_resolve_only()` keyed on `metric_key` in code (policy-unreachable), the cleared branch of `alerts_apply()` never auto-resolves such alerts, the breaching branch suppresses the in-flight-after-resolve duplicate via the deliberately-un-reset `alert_state` latch memory, and `alert_manual_resolve()` preserves that memory. Ships with the previously-missing state-machine regression net (`portal/tests/alert_state_machine_test.php`, 24 checks, DB-free/SQLite) + repo guard `phase6_1b_b4_alert_latch.test.js` + CI wiring; the 6.1b closed-world allowlist gained the new test file (a named pin move). Velocity's auto-resolve asymmetry is preserved and pinned. |
| **F1 / F2 / F4 implementation** | **IMPLEMENTED (agent 1.13.0, this slice's second PR, 2026-08-05) — pending signed release + dogfood rollout + re-drill.** **F1** per ruling B4-R1(a): `KnownFolders.cs` (new file) resolves each real user's Documents/Desktop from `HKLM ProfileList` + `HKU\<SID>\…\User Shell Folders` (read-only registry; `DoNotExpandEnvironmentNames`; expanded against the TARGET profile — never the LOCAL SYSTEM environment; unloaded hive → literal + bounded `OneDrive*` name probe), roots re-resolve **every pass** (repeatable), bucket by the **resolved** volume, UNC refused; the existing RwCanary guard is byte-unmodified and the matching closed-world pin over `KnownFolders.cs` is `tests/repo/phase6_1b_b4_agent_fixes.test.js`. **F4**: 64 KB `InternalBufferSize` + `Error` subscriber; an overflowed window emits the new `rw_watch_overflow` metric **instead of** a knowingly-undercounted velocity (honest blank — an undercount reading "calm" mid-storm could auto-clear a live velocity alert). Portal default rule: `gte 1 / critical / for_min 2` (velocity-shaped sustain, auto-resolve correct; **not** zero-sustain — the trip stays D4's ONE). **F2**: `rw_canary_count` coverage gauge per volume (informational, NO default rule); latch-gated top-up planting every pass (never mid-incident); zero canaries ⇒ `rw_canary_tripped` **omitted** (6.1a honest-blanks doctrine). Harness 391 → 413; agent metric closed-world 2 → 4 keys; Westy vocabulary + parity pins gained `rw_watch_overflow`; csproj 1.13.0 — every pin move named in the PR. |
| **Velocity floor (B4-R2)** | **NOT raised.** The probe's first ~38 minutes measured 0 events/min on the real KFM roots — the constraint-1 evidence bar for any increase is not met. The floor stays `gte 200 / for_min 2`; revisit only if busy-period data shows benign peaks, and prefer a per-scope override first (constraint 4). |
| **Agent 1.13.0 SIGNED + RELEASED + ROLLED OUT 2026-08-05** | **DONE.** `sign-release.yml` run `31034752277` at `9076ffb8…` → `SIGN RELEASE OK`; leaf thumbprint `0AAF4FE5…72B1`, signer `CN="8 West Ventures, LLC"`, RFC3161. Templates placed in the trusted installers directory 18:46Z with `.bak-1.12.0` rollback copies; on-disk SHA-256 verified `full fae90d4c…8597f` / `lite 07429fc7…eb13`. `config.php` re-pinned: `target_version 1.13.0`, both `expected_sha256`, and — per the Phase 1D §9 standing rule — `installer_delivery.allowed_thumbprints → 0AAF4FE5…72B1`; `fleet_wide` stays `false`, `mode` stays `immutable`; portal healthy after the edit. Both dogfood devices reached **1.13.0** and their opt-ins consumed themselves correctly (id 4 19:54Z, **manually**, see F6; id 2 20:04Z, automatically). |
| **F5 fix (agent 1.13.1)** | **SHIPPED + ROLLED OUT 2026-08-05.** Merged (#232); signing run `31044916089` at `f5dfc138…` → `SIGN RELEASE OK` (leaf `0AAF4FE5…72B1` unchanged — same ~3-day cert); templates placed with `.bak-1.13.0` rollbacks, on-disk hashes `full 28914363…f862` / `lite 6701b74d…662d` verified equal to the config pins; both devices reached **1.13.1**. **Proven on live hardware:** `D:` coverage moved `0 → 2` — the Entra ID profile now resolves and canaries sit in the operator's real OneDrive Desktop. |
| **F9 fix (agent 1.13.2)** | **SHIPPED + ROLLED OUT + VERIFIED ON LIVE HARDWARE 2026-08-05.** Merged (#234); signing run `31051282802` at `f8ce20cb…` → `SIGN RELEASE OK`, MSI `ProductVersion 1.13.2.0`, signature Valid, leaf `0AAF4FE5…72B1` (unchanged — same ~3-day cert, so no thumbprint re-pin was due this round); templates placed with `.bak-1.13.1` rollbacks, on-disk hashes `full a7ba58ad…997e` / `lite 50114a26…1892` verified equal to the config pins; both dogfood devices reached **1.13.2**. **Result: coverage is 5 of 5 on BOTH volumes**, held across consecutive passes, with **no shortfall warning in the agent log**. The three canaries that had been starving against the unwritable `Documents` root now sit in the operator's real OneDrive **Desktop** — the fallback working exactly as designed. |
| **b4 outcome** | **The slice is FUNCTIONALLY COMPLETE on live hardware.** Device 2 guards 5 canaries per volume, including the operator's real OneDrive Desktop; the alert chain is human-resolve-only server-side; overflow is reported instead of an undercounted rate; coverage is honest. **The re-drill is the remaining gate before wider enablement.** |
| **F6 / F7** | **F6 FIXED (2026-08-06): PR #236, agent 1.14.0** — the one-shot update task runs on battery, and a staged update unconsumed for 30 minutes reports `agent_update_stalled = 1` (portal WARNING rule, auto-resolving). Released, deployed (`e86351fc…`) and rolled to both dogfood devices 2026-08-06 — full record in the roadmap's F6 bullet. **Honest limit: delivered BY the old 1.13.2 updater, so the battery path itself is unproven until the next release is installed with the laptop deliberately on battery.** F7 (staged-MSI accumulation) remains open housekeeping. |
| **Re-drill after fixes** | **RUN 2026-08-05, founder-witnessed — PASS. Full record in §5 below.** Every b4 fix verified against the live system on the REAL (KFM/Entra-resolved) volume. One item honestly not provoked: `rw_watch_overflow` (see §5). |

**6.1b remains enabled on device 2 only, and wider enablement stays BLOCKED until the re-drill passes.**
**Current real coverage on device 2 (agent 1.13.2, measured 2026-08-05 22:19Z): 5 canaries on `C:`
and 5 on `D:`, all present on disk, no shortfall.** The five on `D:` live in the operator's REAL
OneDrive Desktop, so the real document volume is genuinely guarded.

**Environment note (NOT a Milepost defect, worth chasing independently):** that machine's OneDrive
KFM `Documents` folder on `D:` refuses every file create — for LOCAL SYSTEM and for the interactive
user — while granting SYSTEM FullControl and reporting as an ordinary directory. The profile carries
both `Documents` and `Documents - GG IT Security` (a two-account known-folder conflict). Milepost now
routes around it; other software will not.

### Remaining operational steps (founder-executed, outside these PRs)

1. Merge the two b4 PRs (F3 server slice; agent 1.13.0 slice) and run the protected deploy (the portal-side changes are application code).
2. Signed agent release: `sign-release.yml` at the merged SHA; place templates + evidence; **re-pin `installer_delivery.allowed_thumbprints` to the fresh leaf** (the Phase 1D §9 standing rule) and the `agent_update` `target_version`/`expected_sha256` pins.
3. Dogfood rollout in doctrine order (id 4 first, then id 2 after id 4 reports healthy).
4. b4 re-drill on device 2 (the acceptance list above), then the founder decision on wider 6.1b enablement.

---

## 5. b4 re-drill — founder-witnessed, 2026-08-05 — PASS

Run against production (`862a0e77…`) with agent **1.13.2** on both dogfood devices. Policy
`sensor_rw_canary {enabled: true, interval_minutes: 1}`, still scoped to **device 2 only**
(`policy=10 scope=device:2`). Pre-drill state: coverage 5/5 on both volumes, latches `None`, zero
open alerts.

**What makes this re-drill different from b3:** the trip was induced on **`D:`** — the operator's
real OneDrive Known-Folder-Move volume. Under b3 that volume held *zero* canaries and was
completely unwatched (finding B3-F1). Everything below is therefore the first live proof that the
sensor guards the documents that actually matter on an Entra ID / M365 machine.

### 5.1 Canary trip on the REAL volume — PASS

Trip induced by renaming a canary away from its recorded path (`budget_v2.txt` →
`budget_v2.txt.drill`), the same non-destructive §4.4 condition b3 used.

| Time (UTC) | Event | Evidence |
|---|---|---|
| 22:31:20 | Canary renamed away | drill-executed |
| **22:32:05** | Agent latch `None → Tripped` | `V\|D:\|0\|1` — **45 s, inside one interval** |
| **22:32:56** | Portal opens **CRITICAL** | alert #206, `Ransomware canary D: 1 (≥ 1)` |
| 22:34:05 | Latch `Tripped → Acked` | `V\|D:\|0\|2` — the D4 portal-must-know handshake |

Rename → operator-visible alert: **96 seconds.**

**No leakage.** The stored alert row was checked programmatically for any drive-letter path,
`OneDrive`/`Desktop`/`Documents` fragment, or canary file extension: **none**. The instance is the
volume root `D:` and nothing else. `C:` did not false-trip — the volumes are independent.

### 5.2 F3 — the alert cannot silence itself, and cannot duplicate — PASS

Held open for six sensor passes (22:32:56 → 22:38:29) with the agent latching `1` every pass:

- **Alert stayed OPEN** the whole time — no self-clear.
- **Canary map byte-unchanged** apart from the latch advancing `1 → 2`: generation stayed `0`,
  every path and hash identical. **No re-plant while the incident was open.**
- **Exactly ONE alert row** for the episode.

Then the decisive sequence — the very one that produced the b3 phantom:

```
22:43:56  rw_canary_tripped D: = 1
22:44:14  ← OPERATOR RESOLVED (founder click in the portal)
22:44:56  rw_canary_tripped D: = 1   ← in-flight LATCHED sample, arriving AFTER the resolve
22:45:56  rw_canary_tripped D: = 0   ← agent saw trip_open=false, released, re-planted
```

In b3 that post-resolve `1` minted a second alert which then **auto-resolved itself** (finding
B3-F3). Here it minted **nothing**: the episode ends with one alert row, resolved by a human at
22:44:14. Duplicate suppression proven against the exact failing sequence.

> The *server-side* never-auto-resolve predicate (`alert_human_resolve_only()`) cannot be provoked
> live, because the agent correctly latches `1` and never reports a clean `0` while the alert is
> open. Its guarantee — including refusal to close under a hostile policy-authored `clear_min = 0`
> rule — is proven by the hermetic suite (`portal/tests/alert_state_machine_test.php`). The live
> drill proves the observable consequences. Recorded as the honest distinction it is.

### 5.3 Release + re-plant discipline — PASS

Release came **only** after the human resolve (22:46:18, the first pass to see `trip_open=false`):

| | Generation 0 (before) | Generation 1 (after) |
|---|---|---|
| | `tax_worksheet_old.docx` 42,297 | `project_plan_backup.pdf` 51,517 |
| | `contract_draft.pdf` 18,476 | `quarterly_report_2025.xlsx` 13,960 |
| | `budget_v2.txt` 62,521 | `renewal_quote_2024.docx` 50,523 |
| | `expenses_final.xlsx` 55,755 | `payroll_summary_final.pdf` 55,694 |
| | `quarterly_report_final.xlsx` 54,774 | `contract_draft_final.txt` 43,786 |

**Every name, size and hash is new**; all five generation-0 files verified **deleted from disk**;
all five generation-1 files verified **present**. A re-plant is unpredictable from the previous set.

### 5.4 Write-velocity storm on `D:` — PASS (both directions)

8,880 files created over 170 s (≈3,134 files/min) in a subfolder of the watched Desktop
(`IncludeSubdirectories=true`).

| Promise | Measured | Verdict |
|---|---|---|
| Floor 200/min sustained 2 min | **CRITICAL 22:50:56 — `File-write velocity D: 8984 writes/min (≥ 200)`** | PASS |
| Critical-only, no warning tier | severity CRITICAL | PASS |
| Instance = volume root, never a path | `D:` | PASS |
| Canary independent of velocity | canary latch stayed `0` through all 8,880 writes — **no false trip** | PASS |
| **Auto-resolves unattended** (unlike the latching canary) | **resolved 22:55:56 with no human action** | PASS |

Event-per-write ratio 8,984 / 3,134 ≈ **2.9**, matching b3's 3.0 — the gauge errs toward
sensitivity, the safe direction for a floor rule. Cleanup removed all 8,880 files and produced
**no second spike** (the sensor subscribes only to Created/Changed/Renamed; deletes are not
counted) — confirmed again.

**The asymmetry, observed in one sitting:** the canary trip needed a human click 12 minutes later;
the velocity alert cleared itself 5 minutes after the storm stopped. Exactly as designed.

### 5.5 Coverage honesty — PASS

`rw_canary_count` reported **5 on `C:` and 5 on `D:`** before, during and after the incident,
including through the storm. No shortfall warning in the agent log.

### 5.6 NOT verified in this re-drill (recorded honestly)

- **`rw_watch_overflow` was never provoked.** Zero samples of that metric have ever been recorded
  on this device: the 64 KB buffer coped with ~52 files/sec. The F4 logic (overflow suppresses the
  undercounted velocity rather than reporting a falsely calm rate) is pinned by the agent harness,
  but it has **not** been demonstrated against a live buffer overflow. Provoking one needs a
  faster/denser storm than this drill produced.
- **Safe Harbor ticket creation** — external service, not independently verified here (unchanged
  from b3).
- **The quiet-week false-positive criterion** — a duration test, still not run.
- **The operator's real `D:\…\Documents` folder still holds no canary**, because that folder
  refuses all file creation (the machine-local OneDrive two-account conflict recorded in §4). The
  five `D:` canaries all live in the real Desktop. Coverage of the volume is honest and complete at
  5; coverage of that one *folder* is not achievable until the environment issue is fixed.

### 5.7 Verdict

**All four b4 defects are verified fixed against the live system**, plus both dogfood-found
follow-ups:

| Defect | Verified by |
|---|---|
| **F1 / F5** — wrong folders, Entra ID profiles skipped | the trip fired on `D:`, the real KFM volume, from an Entra ID profile |
| **F3** — self-closing alert, phantom duplicate | held open six passes; exactly one alert row across the post-resolve latched sample |
| **F2** — silent under-planting | honest 5/5 throughout, no shortfall warning |
| **F9** — starved canary slots | 5/5 sustained, all five placed on a working root |
| **F4** — deaf counter | velocity fired and auto-cleared correctly; **overflow path not provoked** (§5.6) |

Cleanup complete: drill decoy removed, all 8,880 storm files removed, latches `None`, zero open
alerts, coverage 5/5. **6.1b remains enabled on device 2 only — widening it is a separate founder
decision, and this re-drill is the evidence that decision now rests on.**
