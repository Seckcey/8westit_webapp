# 6.1b b4 piece 2 — agent 1.13.0: F1 (KFM known folders), F4 (watcher overflow), F2 (coverage + top-up) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Agent 1.13.0 watches the REAL (OneDrive-KFM-resolved) user document roots, never goes silently deaf during an event storm, and never hides canary under-planting — plus the small portal surface those signals need.

**Architecture:** Per founder ruling B4-R1(a): known-folder resolution lives in a NEW file `KnownFolders.cs` (per-user registry reads: `HKLM ProfileList` SIDs → `HKU\<SID>\…\User Shell Folders`), so `RwCanary.cs` stays syscall-clean and its existing closed-world guard is UNMODIFIED; a matching closed-world pin lands over `KnownFolders.cs` (same forbidden list minus `/Registry/` + `/advapi/i`, read-only-registry asserts, exception named in a comment). `RwCanary` re-resolves roots every sample pass (repeatable resolution), buckets them by RESOLVED volume, refuses UNC. F4: `InternalBufferSize` 64 KB + an `Error` handler counting overflows; a window that overflowed emits `rw_watch_overflow` and deliberately NO velocity sample (an honest blank — a knowingly-undercounted rate must never exist, and must never auto-clear a live velocity alert). F2: `rw_canary_count` per volume (informational, no default rule), latch-safe top-up planting, and `rw_canary_tripped` OMITTED when zero canaries exist (6.1a honest-blank doctrine). One pure assembly seam (`AssembleVolumeSamples`) carries all per-volume metric decisions so the harness pins them without a filesystem.

**Tech Stack:** C# / .NET Framework 4.8 (agent + harness exe), PHP 8.3 portal, node:test guards.

## Global Constraints

- **Threshold unchanged:** velocity stays `gte 200 / for_min 2` (probe data shows 0 events/min idle — no raise justified; B4-R2 constraints stand). The trip rule stays the ONE zero-sustain rw_ rule (D4) — `rw_watch_overflow` uses `for_min 2`, so the rw_canary_test.php D4 zero-sustain-count check stays green untouched.
- **`tests/repo/phase6_1b_rw_canary.test.js` sensing-only forbidden-token test over `RwCanary.cs` stays byte-unmodified.** Only two deliberate pin moves inside that file: the agent metric-key closed-world set (2 → 4 keys) and nothing else. `RwCanary.cs` itself must never mention `Registry` (calls `KnownFolders.*` only).
- **Pin moves, each named in the PR:** csproj `1.12.0 → 1.13.0` (+ guards phase6_1a:126, phase6_1c:273, phase6_r3:148); harness count `ALL 391 …` → new actual count (ci.yml comment+2 lines, phase2_1:76, phase6_1a:144, ci_workflow:722); agent metric keys 2 → 4; `westy_alert_rule_metric_keys()` + westy_drafts_test.php:164 gain `rw_watch_overflow` (forced by the 6.2c parity guard once the default rule exists); rw_canary_test.php gains new D-checks.
- **NOT moved:** capability count (14) and registry `min_version 1.12.0` (the sensor's floor — 1.13.0 adds telemetry, no new capability); `Interlocked.Increment(ref vs.EventCount)` pin; never-overwrite guard line; the F3 fix from piece 1.
- **No schema, no config, no switch flip.** New metrics ride the generic samples channel. `rw_canary_count` gets NO default alert rule (keeps it out of the Westy parity list). Templates/signing/rollout are founder-executed post-merge, not in this PR.
- Agent runs as LOCAL SYSTEM: NEVER `Environment.GetFolderPath` for user folders; expand `%USERPROFILE%` etc. against the TARGET profile path (pure seam), never `Environment.ExpandEnvironmentVariables` on per-user raw values.
- Build: `dotnet build agent/EightWestAgent/EightWestAgent.csproj -c Release`; harness: build `agent/EightWestAgent.Tests` and run the exe (exit 0 = pass). Repo guards: `node --test "tests/repo/*.test.js"` (quoted glob). The marketing-root + isolation-shell guard failures are known Windows-local artifacts; CI is the arbiter.
- Commit per task; push at the end; PR body names every pin move.

---

### Task 1: `KnownFolders.cs` — pure seams first, then the registry shell

**Files:**
- Create: `agent/EightWestAgent/KnownFolders.cs`
- Modify: `agent/EightWestAgent.Tests/Program.cs` (new section before the 6.1c isolation section)
- Modify: `agent/EightWestAgent/EightWestAgent.csproj` only if files aren't globbed (they are — SDK-style; no edit)

**Interfaces:**
- Produces (pure, harness-pinned):
  - `public static string ExpandAgainstProfile(string raw, string profilePath)` — expands `%USERPROFILE%` (case-insensitive) against `profilePath`; other `%VARS%` make the value unusable → return `null` (never machine-expand a per-user value).
  - `public static bool IsAcceptableLocalRoot(string path)` — true only for an absolute `X:\…` local path: rejects null/empty, UNC (`\\…`), relative, device (`\\?\`), and non-drive-rooted shapes.
  - `public static string VolumeKeyOf(string path)` — `"D:"` for `D:\Users\…`; null when unrooted.
- Produces (impure, registry shell — consumed by RwCanary in Task 2):
  - `public static List<string> ResolveUserDocumentRoots()` — for each `HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\<SID>` where SID starts `S-1-5-21`: read `ProfileImagePath`; try `HKEY_USERS\<SID>\Software\Microsoft\Windows\CurrentVersion\Explorer\User Shell Folders` values `Personal` + `Desktop` with `RegistryValueOptions.DoNotExpandEnvironmentNames`, expand via `ExpandAgainstProfile`; hive not loaded → fallback `<profile>\{Documents,Desktop}` plus a bounded `<profile>\OneDrive*\{Documents,Desktop}` directory-name probe (Directory.GetDirectories with pattern `OneDrive*` — names only, never file enumeration); every candidate passes `Directory.Exists` + `IsAcceptableLocalRoot` before inclusion; all failures swallow to fewer roots. All registry access READ-ONLY (`OpenSubKey(name)` one-arg / `(name, false)` only).

- [ ] **Step 1: Write failing harness assertions** (new section in `Program.cs`, after the 6.1b b2 RwCanary section; keep the existing style):

```csharp
Console.WriteLine("== Phase 6.1b b4 F1: known-folder resolution (pure seams) ==");
Assert(KnownFolders.ExpandAgainstProfile(@"%USERPROFILE%\Documents", @"D:\Users\frank") == @"D:\Users\frank\Documents",
    "USERPROFILE expands against the TARGET profile, never the service's own");
Assert(KnownFolders.ExpandAgainstProfile(@"%userprofile%\Desktop", @"C:\Users\a") == @"C:\Users\a\Desktop",
    "expansion is case-insensitive");
Assert(KnownFolders.ExpandAgainstProfile(@"D:\Data\Docs", @"C:\Users\a") == @"D:\Data\Docs",
    "an absolute redirected value passes through untouched");
Assert(KnownFolders.ExpandAgainstProfile(@"%OTHERVAR%\Docs", @"C:\Users\a") == null,
    "a foreign env var is NEVER machine-expanded — unusable, not guessed");
Assert(KnownFolders.ExpandAgainstProfile(null, @"C:\Users\a") == null, "null raw value is unusable");
Assert(KnownFolders.IsAcceptableLocalRoot(@"D:\Users\frank\OneDrive - X\Documents"), "a local OneDrive KFM path is acceptable");
Assert(!KnownFolders.IsAcceptableLocalRoot(@"\\server\share\Documents"), "a UNC (GPO folder redirection) root is REFUSED — design §6");
Assert(!KnownFolders.IsAcceptableLocalRoot(@"\\?\C:\Users\a\Documents"), "a device-namespace path is refused");
Assert(!KnownFolders.IsAcceptableLocalRoot(@"Documents"), "a relative path is refused");
Assert(!KnownFolders.IsAcceptableLocalRoot(""), "empty is refused");
Assert(KnownFolders.VolumeKeyOf(@"D:\Users\frank\Documents") == "D:", "the volume key comes from the RESOLVED path (F1: don't lie about the volume)");
Assert(KnownFolders.VolumeKeyOf(@"relative\path") == null, "no volume for an unrooted path");
```

- [ ] **Step 2: Build the harness; confirm it FAILS to compile (KnownFolders absent).**

Run: `dotnet build agent/EightWestAgent.Tests -c Release` → compile error referencing `KnownFolders`.

- [ ] **Step 3: Write `agent/EightWestAgent/KnownFolders.cs`** — header comment MUST state: created by founder ruling B4-R1(a); registry access is READ-ONLY and is THE authorized exception to the 6.1b sensing-only forbidden list; the matching closed-world pin lives in `tests/repo/phase6_1b_b4_agent_fixes.test.js`. Implement the three pure seams + `ResolveUserDocumentRoots()` per the interface block above (`using Microsoft.Win32;` — this file only).

- [ ] **Step 4: Build agent + harness, run harness — new section passes, count printed rises.** Record the new total N₁.

- [ ] **Step 5: Commit** `feat: 6.1b b4 F1 — KnownFolders.cs per-user KFM resolution (read-only registry, new file per ruling B4-R1a)`.

### Task 2: RwCanary F1 rewiring — resolved roots, repeatable, volume-true

**Files:**
- Modify: `agent/EightWestAgent/RwCanary.cs`
- Modify: `agent/EightWestAgent.Tests/Program.cs`

**Interfaces:**
- Produces (pure): `public static Dictionary<string, List<string>> BucketRootsByVolume(IEnumerable<string> roots)` — groups acceptable roots by `KnownFolders.VolumeKeyOf`, dropping unacceptable/unrooted entries (case-insensitive volume keys).
- Changes (impure): `DocumentRoots(volumeRoot)` is DELETED. `LoadOrInit`/`SamplePass` resolve via `KnownFolders.ResolveUserDocumentRoots()` each pass; volumes = union(persisted volumes, volumes with resolved roots); `PlantVolume(vs, List<string> roots, seed)` and `StartWatchers(vs, List<string> roots)` take the resolved root list; a volume whose root set changed (ordinal-insensitive set compare vs `vs.WatchedRoots`) tears down and recreates its watchers. A volume with persisted canaries but no roots this pass still VERIFIES its canaries (an attacker deleting the folder tree must still trip).

- [ ] **Step 1: Failing pure-seam assertions:**

```csharp
Console.WriteLine("== Phase 6.1b b4 F1: volume bucketing (pure) ==");
var buckets = RwCanary.BucketRootsByVolume(new[] {
    @"D:\Users\f\OneDrive - X\Documents", @"D:\Users\f\OneDrive - X\Desktop",
    @"C:\Users\g\Documents", @"\\server\share\Docs", @"relative" });
Assert(buckets.Count == 2 && buckets.ContainsKey("D:") && buckets.ContainsKey("C:"),
    "roots bucket by their RESOLVED volume — a D:-redirected Documents watches D:, labels D:");
Assert(buckets["D:"].Count == 2 && buckets["C:"].Count == 1, "each volume carries exactly its own roots");
Assert(!buckets.Values.SelectMany(r => r).Any(r => r.StartsWith(@"\\")), "UNC and unrooted candidates are dropped, never watched");
```

- [ ] **Step 2: Build harness → compile fail (`BucketRootsByVolume` absent).**
- [ ] **Step 3: Implement.** `BucketRootsByVolume` (pure; uses `KnownFolders.IsAcceptableLocalRoot` + `VolumeKeyOf`). Rewire the impure shell: add `List<string> WatchedRoots` + set-compare helper to `VolumeState`; `SamplePass` starts with `var rootMap = BucketRootsByVolume(KnownFolders.ResolveUserDocumentRoots());`, ensures a `VolumeState` per rootMap key (new volume appearing later — e.g. first login after boot — gets planted + watched on THAT pass: the repeatable-resolution requirement), refreshes watchers on root-set change, keeps verifying volumes whose roots vanished. `ReplantVolume` and plant paths use the CURRENT resolved roots for the volume (no roots → plant nothing this pass; top-up in Task 3 retries next pass). Update the class-header doc comment (roots come from KnownFolders; volume = resolved path's volume).
- [ ] **Step 4: Build agent + harness; run; all pass (N₂). `git grep -n "Registry" agent/EightWestAgent/RwCanary.cs` → empty.**
- [ ] **Step 5: Commit** `fix: 6.1b b4 F1 — RwCanary watches KFM-resolved roots, bucketed by real volume, repeatable per pass`.

### Task 3: F4 overflow honesty + F2 coverage & top-up — one pure assembly seam

**Files:**
- Modify: `agent/EightWestAgent/RwCanary.cs`
- Modify: `agent/EightWestAgent.Tests/Program.cs`

**Interfaces:**
- Produces (pure, THE seam): `public static List<KeyValuePair<string, double>> AssembleVolumeSamples(bool latchTripped, int canaryCount, long eventCount, long overflowCount, double elapsedSeconds)` returning (metricKey → value):
  - `rw_canary_count` → always (even 0 — the honest coverage gauge);
  - `rw_canary_tripped` → ONLY when `canaryCount > 0` (zero canaries = pure omission, never a fabricated healthy 0; 6.1a honest-blanks doctrine) — value from `latchTripped`;
  - `overflowCount > 0` → `rw_watch_overflow` = overflowCount and NO velocity sample (a knowingly-undercounted rate must never exist — it could read "calm" during the storm and auto-clear a live velocity alert);
  - else velocity via the existing `VelocityPerMinute` (null window → omitted).
- Produces (pure): `public static List<string> TopUpNames(List<string> planNames, IEnumerable<string> trackedFileNames)` — plan entries whose file NAME isn't already tracked (ordinal-insensitive).
- Changes (impure): `VolumeState` gains `long OverflowCount` (Interlocked). `StartWatchers`: `InternalBufferSize = 65536` and `w.Error += (s, e) => Interlocked.Increment(ref vs.OverflowCount);`. `SamplePass` per volume: after latch handling, top-up ONLY when `Latch == LatchState.None` (NEVER while an incident is open — a mid-incident plant could mask it) and `Canaries.Count < CanariesPerVolume` and roots exist: plant `TopUpNames(PlanNames(seed, vol, Generation, CanariesPerVolume), tracked)` via the existing never-overwrite plant path, persist on change; then exchange both counters and emit `AssembleVolumeSamples(...)` results.

- [ ] **Step 1: Failing assertions:**

```csharp
Console.WriteLine("== Phase 6.1b b4 F4+F2: sample assembly (overflow honesty, coverage, honest blanks) ==");
Func<List<KeyValuePair<string, double>>, string, double?> get = (l, k) =>
    { foreach (var kv in l) if (kv.Key == k) return kv.Value; return null; };
var healthy = RwCanary.AssembleVolumeSamples(false, 5, 300, 0, 150);
Assert(get(healthy, "rw_canary_count") == 5 && get(healthy, "rw_canary_tripped") == 0
    && get(healthy, "rw_write_velocity") == 120 && get(healthy, "rw_watch_overflow") == null,
    "a healthy window: count 5, tripped 0, velocity 120/min, no overflow key");
var tripped = RwCanary.AssembleVolumeSamples(true, 3, 0, 0, 150);
Assert(get(tripped, "rw_canary_tripped") == 1 && get(tripped, "rw_canary_count") == 3,
    "a tripped latch reports 1 and the count reports the real 3-of-5 (F2: never silent)");
var storm = RwCanary.AssembleVolumeSamples(false, 5, 30100, 4, 150);
Assert(get(storm, "rw_watch_overflow") == 4 && get(storm, "rw_write_velocity") == null,
    "an overflowed window emits the overflow count and NO velocity — an undercount must never exist (F4)");
Assert(get(storm, "rw_canary_count") == 5, "coverage still reports through a storm");
var bare = RwCanary.AssembleVolumeSamples(false, 0, 10, 0, 150);
Assert(get(bare, "rw_canary_tripped") == null && get(bare, "rw_canary_count") == 0,
    "ZERO canaries => rw_canary_tripped is OMITTED (honest blank), count says 0 honestly");
var shortWin = RwCanary.AssembleVolumeSamples(false, 5, 10, 0, 10);
Assert(get(shortWin, "rw_write_velocity") == null && get(shortWin, "rw_canary_count") == 5,
    "a too-short window still emits no fabricated rate (existing rule preserved through the seam)");
Assert(RwCanary.TopUpNames(new List<string> { "a.docx", "b.txt", "c.pdf" }, new[] { "B.TXT" })
    .SequenceEqual(new[] { "a.docx", "c.pdf" }),
    "top-up plants exactly the missing plan names (case-insensitive vs tracked)");
```

- [ ] **Step 2: Build → compile fail.**
- [ ] **Step 3: Implement** the two pure seams and rewire `SamplePass`/`StartWatchers`/`VolumeState` per the interface block. Update the class-header metric list comment (two metrics → four, with the overflow/honest-blank rules stated).
- [ ] **Step 4: Build agent + harness; run; ALL pass. Record final count N₃.**
- [ ] **Step 5: Commit** `fix: 6.1b b4 F4+F2 — 64KB watcher buffer + Error handler; overflow suppresses velocity honestly; canary coverage + latch-safe top-up`.

### Task 4: Portal — overflow rule, labels, Westy parity, hermetic checks

**Files:**
- Modify: `portal/lib/alerts.php` (default rule + labels)
- Modify: `portal/lib/westy.php` (metric allowlist)
- Modify: `portal/tests/rw_canary_test.php` (new D-checks)
- Modify: `portal/tests/westy_drafts_test.php` (line ~164 verbatim list)

- [ ] **Step 1: Failing checks first** — append to `rw_canary_test.php` section D:

```php
check(($defs['rw_watch_overflow'] ?? null) === ['op' => 'gte', 'critical' => 1, 'for_min' => 2],
      'D8 the b4 overflow rule ships critical-only, velocity-shaped sustain (never zero-sustain — D4 keeps ONE)');
check(!isset($defs['rw_canary_count']),
      'D9 the coverage gauge has NO default alert rule (informational telemetry, stays out of the Westy vocabulary)');
check(alert_metric_label('rw_watch_overflow', 'C:') === 'File-activity overflow C:'
      && alert_metric_label('rw_canary_count', 'C:') === 'Ransomware canaries C:',
      'D10 the two b4 metrics carry human labels (volume instance, never a path)');
```

Run `php portal/tests/rw_canary_test.php` → D8/D10 FAIL.

- [ ] **Step 2: Implement:** in `alert_default_thresholds()` after the velocity entry (comment: b4 F4 — the watcher reported MORE activity than it could count; critical-only, velocity-shaped sustain; auto-resolve correct — same asymmetry as velocity):
`'rw_watch_overflow' => ['op' => 'gte', 'critical' => 1, 'for_min' => 2],`
Labels: `'rw_watch_overflow' => 'File-activity overflow', 'rw_canary_count' => 'Ransomware canaries'`. No unit entries. In `westy.php` append `'rw_watch_overflow'` to `westy_alert_rule_metric_keys()` (comment: parity-forced by the 6.2c guard). Update `westy_drafts_test.php:164` verbatim list to match.
- [ ] **Step 3: Run** `php portal/tests/rw_canary_test.php`, `php portal/tests/westy_drafts_test.php`, `php portal/tests/alert_state_machine_test.php`, `php -l` both libs → all green.
- [ ] **Step 4: Commit** `feat: 6.1b b4 portal — rw_watch_overflow default rule + labels; Westy vocabulary parity (pin move named)`.

### Task 5: Guard + pin moves + CI

**Files:**
- Create: `tests/repo/phase6_1b_b4_agent_fixes.test.js`
- Modify: `tests/repo/phase6_1b_rw_canary.test.js` (metric-key set 2 → 4 ONLY)
- Modify: `.github/workflows/ci.yml` (harness count comment + `ALL N ASSERTIONS PASSED` ×2)
- Modify: `tests/repo/phase2_1_service_monitoring.test.js:76`, `tests/repo/phase6_1a_av_posture.test.js:126+144`, `tests/repo/phase6_1c_isolation.test.js:273`, `tests/repo/phase6_r3_capabilities.test.js:148`, `tests/repo/ci_workflow.test.js:722`
- Modify: `agent/EightWestAgent/EightWestAgent.csproj` (`<Version>1.13.0</Version>`)

- [ ] **Step 1: New guard** — sections: (a) KnownFolders closed-world: read the file comment-stripped; forbidden list = the RwCanary list MINUS `/Registry/` + `/advapi/i` (each still asserted absent from RwCanary.cs by the untouched existing test), with a comment block naming B4-R1(a) as the authorization; assert read-only registry (`/\.SetValue\(|\.CreateSubKey\(|\.DeleteSubKey|\.DeleteValue\(|OpenSubKey\([^)]*,\s*true\)/` all absent), `DoNotExpandEnvironmentNames` present, `IsAcceptableLocalRoot` rejects `\\\\` (the UNC refusal exists), and `RwCanary.cs` still contains no `Registry` token. (b) F4 pins: `InternalBufferSize = 65536`, `w.Error +=`, `AssembleVolumeSamples` used by `SamplePass`. (c) F2 pins: `rw_canary_tripped` emission conditional on count (match the seam's omission branch), top-up gated on `LatchState.None`. (d) version: csproj `1.13.0`.
- [ ] **Step 2: Move the named pins** (metric-key set in the rw guard → `['"rw_canary_count"','"rw_canary_tripped"','"rw_watch_overflow"','"rw_write_velocity"']` sorted; version pins → 1.13.0 with "moved deliberately with 6.1b b4" wording; count pins → N₃ with the lineage comment extended `… -> 391 6.1b b2 -> N₃ 6.1b b4`).
- [ ] **Step 3: Full verification:** `dotnet build` agent + tests, run harness (`ALL N₃ ASSERTIONS PASSED`); all four PHP suites; `node --test "tests/repo/*.test.js"` — only the two known Windows-local failures remain.
- [ ] **Step 4: Commit** `test+ci: 6.1b b4 agent-fix guard; pin moves — version 1.13.0, harness count, metric closed-world 2->4 (all named)`.

### Task 6: Docs, push, PR

- [ ] **Step 1:** Update `docs/PHASE_6_1B_B4_FIX_SLICE.md` §4: F1/F2/F4 IMPLEMENTED (agent 1.13.0, this PR, pending signed release + dogfood rollout + re-drill); record the two design decisions (overflow honest-blank velocity suppression + rule shape `gte 1 / for_min 2`; `rw_canary_count` informational) and that the velocity floor did NOT move (probe: 0/min idle — B4-R2 evidence bar not met for any raise). Note the remaining operational steps for the founder: sign-release, thumbprint re-pin (Phase 1D §9 standing rule), config `agent_update` pins, doctrine-order dogfood (id 4 then id 2), re-drill.
- [ ] **Step 2:** Push branch `fix/6.1b-b4-agent-1.13.0`; PR titled `fix: 6.1b b4 — agent 1.13.0: KFM known-folder roots (F1), watcher overflow honesty (F4), canary coverage + top-up (F2)`. Body: the B4-R1(a) relocation + new pin OVER KnownFolders.cs stated explicitly (a reviewer must never discover a guard's blast radius moved); every pin move listed; threshold explicitly unchanged with the probe evidence; no schema/config/capability change; rollout NOT in this PR. Attribution line.
- [ ] **Step 3:** Watch PR CI to green; STOP (merge, signing, rollout, re-drill are founder steps).

## Self-Review Notes

- Every §3 investigation bullet mapped: LOCAL SYSTEM/per-user registry ✓ (Task 1), unloaded hives fallback ✓ (Task 1), volume truth ✓ (Task 2), UNC refusal ✓ (Tasks 1–2), repeatable resolution ✓ (Task 2), F2 top-up + honest blank ✓ (Task 3), vocabulary pin move ✓ (Task 5), pin lattice enumerated ✓ (Task 5). F3 bullets were piece 1.
- Type check: `AssembleVolumeSamples` returns key→value pairs; `SamplePass` wraps them with the volume instance (existing `Sample()` helper) — signatures consistent across Tasks 3 and 5 pins.
- The b3-passing behaviors that must survive: trip zero-sustain, latch machine, never-overwrite, count-only watchers, velocity math — none of their code paths are deleted, and the harness keeps every existing assertion.
