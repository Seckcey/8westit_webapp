# Agent install overhaul S6: updater without scripts, signer pin, refused keys

Date: 2026-12-02. Owner: Fable design-and-review lead (S6). Builder: Astra. Releases: coordinator.
Context: [diagnosis](AGENT_INSTALL_OVERHAUL_DIAGNOSIS.md), [slice map](AGENT_INSTALL_OVERHAUL_SLICES.md).
Security-sensitive: this slice decides which MSI the SYSTEM service installs over itself.

## 1. What changes, in plain words

1. The agent updates itself without writing a `.cmd` file and without starting `schtasks.exe` or
   `cmd.exe`. It registers a one-shot task through the Task Scheduler API whose action is
   `msiexec.exe` itself.
2. An update package is accepted only if it is signed by 8 West, judged by rules compiled into the
   agent. The portal can no longer name the publisher it wants trusted, and no MSI is installed on a
   hash alone.
3. Downloading a package no longer holds the heartbeat or blocks jobs.
4. Packages that failed to download, verify or install are deleted from the installer cache.
5. A computer whose enrollment key is deleted, turned off or expired is told to stop. New agents wait
   days before asking again. Old agents cannot be told, so the portal quiets them itself and counts
   refusals instead of writing an audit row for each one.
6. The module fetcher keeps a bounded number of failure rows for old plans.

Not in S6: the 2-second terminal poll (section 9), the version bump, WiX, packaging and signing
scripts (S3 owns them), a portal view of refusal counts, reporting the MSI exit code to the portal.

## 2. Facts this design rests on (verified 2026-12-02)

- `Updater.cs` writes `run-update.cmd` and `upgrade-task.xml` and runs `schtasks.exe`; its fallback
  starts `cmd.exe`. `SelfHeal.cs` writes `self-heal-restart.cmd` and runs `schtasks.exe` too.
- The directive without `package` (four fields) is installed on SHA-256 alone
  (`Updater.DownloadVerifyAndLaunch`). `portal/lib/update.php` sends it only when no package catalog
  is configured; with a catalog every directive carries `package` and `authenticode`.
- The package path takes `expected_publisher` and `allowed_thumbprints` from the directive it is
  checking (`WindowsPackageUpdate.VerifySignature`).
- Two 8 West leaf certificates 12 days apart (thumbprints `8216C546…`, 2026-11-03, and `81EB8410…`,
  2026-11-15) have different issuing CAs ("AOC CA 04", "EOC CA 03") and the same:
  subject `CN="8 West Ventures, LLC", O="8 West Ventures, LLC", L=El Cajon, S=California, C=US`;
  EKUs `1.3.6.1.5.5.7.3.3`, `1.3.6.1.4.1.311.97.1.0` and the identity EKU
  `1.3.6.1.4.1.311.97.54029777.674671753.350979685.720445093`; second intermediate "Microsoft ID
  Verified Code Signing PCA 2021"; root "Microsoft Identity Verification Root Certificate Authority
  2020", thumbprint `F40042E2E5F7E8EF8189FED15519AECE42C3BFA2`. Leaf certificates live 72 hours.
- `enroll.php` answers an unknown, deleted or turned-off key with 403 and one `audit_log` row
  (`enroll`, `rejected bad key host=…`) per attempt. Its per-address limit (10 refusals in 600 s)
  counts those audit rows. The agent retries every 2 minutes for ever (`Worker.ScheduleRetry`).
- Agent 1.24.0 (read from the source at a357b0e9~1): after an `ok:true` enrollment answer it stores
  the token as given, takes `heartbeat_secs` from the answer with no upper limit, and its main loop
  waits that long between cycles; a 401 heartbeat makes it enroll again inside the same cycle. So an
  answer of `{"ok":true,"token":"","heartbeat_secs":N}` makes it ask twice every N seconds and
  nothing else. `ApiClient` throws away the body of any 4xx answer, so only the status code and
  headers can carry a signal to an agent.
- The macOS agent posts to the same `enroll.php`.
- No CI step runs the real self-update path today.

## 3. Agent: the update path

### 3.1 One accepted directive shape

A directive without a `package` object is ignored (one log line per target, no download). The
method `DownloadVerifyAndLaunch` and the `ProgramData\8WestIT\Agent\update\agent-<v>.msi` path are
removed. `WindowsPackageUpdate.Validate`, `CoreModules` and `VerifyCoreSeal` keep their rules
unchanged (S3 builds its MSI seal to them). The directive's `authenticode` object keeps its shape
and is still required; `expected_publisher` is no longer used for trust.

### 3.2 Signer policy (new file `PackageSignerPolicy.cs`)

Compiled-in constants, each asserted by a repo guard with the exact value:

| Constant | Value |
|---|---|
| Subject common name | `8 West Ventures, LLC` |
| Subject organisation | `8 West Ventures, LLC` |
| Identity EKU | `1.3.6.1.4.1.311.97.54029777.674671753.350979685.720445093` |
| Root thumbprint | `F40042E2E5F7E8EF8189FED15519AECE42C3BFA2` |

A file is accepted when **all** of these hold:

1. `WinVerifyTrust` succeeds on the file, with the flags the package path uses today.
2. One of three routes matches the signer's leaf certificate:
   - **identity**: subject CN and O each equal the constants exactly (parsed from the distinguished
     name, ordinal comparison, no substring search), the leaf carries the identity EKU, and the leaf
     chains to the pinned root;
   - **release thumbprint** (fallback for one release only, Frank 2026-12-01: it is removed in the
     S7 cleanup, one release after the first release that carries S6): subject CN and O equal
     the constants, the leaf chains to the pinned root, and the leaf thumbprint is in the
     directive's `allowed_thumbprints`;
   - **same signer**: the leaf thumbprint equals the thumbprint of the certificate that signed the
     running agent executable, and that executable itself passes `WinVerifyTrust`. This is what lets
     a CI build signed with one disposable certificate update itself; in production it can only
     match a file signed with the very certificate that signed the installed agent.

"Chains to the pinned root" means: an `X509Chain` built for the leaf (extra store: the certificates
embedded in the file's signature; no revocation fetch; time validity ignored because step 1 already
judged the signature at its timestamp) ends in a certificate with the pinned thumbprint, and the
chain reports no error other than time validity and unknown revocation.

Interfaces (signatures are the contract; bodies are Astra's):

- `enum SignerRoute { None, Identity, ReleaseThumbprint, SameSigner }`
- `static SignerRoute Decide(X509Certificate2 leaf, X509Certificate2 chainRoot, IEnumerable<string> directiveThumbprints, string agentSignerThumbprint)`:
  pure, no I/O. `chainRoot` is null when the chain did not build cleanly.
- `static SignerRoute VerifyFile(string path, IEnumerable<string> directiveThumbprints)`: steps 1 and
  2 on a file; throws on `None`. The accepted route is logged (route name and leaf thumbprint only).
- The agent's own signer thumbprint is read once per process and is null for an unsigned build.

`WindowsPackageUpdate.VerifySignature` calls `VerifyFile`. No other code path may decide that an
update package is trusted. `LanDeployer`, `DesktopCompanionTrust`, `RustDeskInstallerTrust` and
`BitdefenderInstallerTrust` are not changed.

### 3.3 Download off the heartbeat (the update session)

`Worker.MainLoop` calls the updater once per cycle that the portal answered, **with or without** a
directive, passing whether restarts are held. That call does no network I/O and no hashing and
returns at once. One background session at a time does the work:

| State | Leaves it when |
|---|---|
| Idle | a valid, allowed, not-backed-off directive arrives (and, for a core package, its modules are ready): start preparing |
| Preparing | prepared, failed, cancelled (service stopping, or the portal answered without the same directive) |
| Ready | launched; or discarded because the portal answered without the same directive, the local switch is off, or the package has waited 24 h |

- "The same directive" is the triple target version, core MSI SHA-256, catalog SHA-256.
- Preparing never holds `JobRunner.ExecGate`. Launch takes it without waiting (`Wait(0)`); when a
  job holds it, the package stays Ready and nothing is downloaded again.
- Launch, in this order, with the gate held: restarts not held; modules still ready (core); the MSI
  is opened with a handle that denies writers and deleters and stays open until the task has
  started; size, SHA-256, signer policy and seal are checked again through that state; the attempt
  is recorded (`RecordUpdateAttempt`, as today, before the launch); the task is registered and
  run; the gate is released.
- Download limits: no redirect, bearer token only to the pinned portal host, per-read timeout as
  today, 45 minutes for the whole package, size capped by the directive as today, and at least
  twice the package size plus 200 MB free on the volume before starting. A stopping service cancels
  the download.
- Every end before launch (a failed download or check, a withdrawn or changed directive, a Ready
  package that expired, a launch that was refused) deletes that attempt's directory and feeds one
  escalating back-off that does **not** depend on the target version, so alternating targets
  cannot keep downloads running. Three things change nothing: "a job is running", "restarts are
  held", and a download cancelled because the service is stopping.
- The agent accepts a core MSI under 60,000,000 bytes (coordinator, 2026-12-02; it was 30,000,000
  in agent 1.28.0, which is why the build and catalog gates stay at 30,000,000 for the first core
  release). The modular limit of 25,000,000 does not change.
- The existing guards stay: local switch, version increase only, URL on the portal host, 6-hour
  back-off per launched target, escalating verify back-off, never throws into the main loop.

### 3.4 Launch without scripts (new file `SystemTask.cs`)

A small wrapper over the Task Scheduler COM service (`Schedule.Service`), with no new package
reference. It accepts only the two task names `EightWestAgentUpdate` and `EightWestAgentSelfHeal`.

- `static bool TryRegisterAndRun(string name, string xml, out string error)`: registers the
  definition in the root folder (create or replace, SYSTEM service account, security descriptor
  that lets only SYSTEM and Administrators read, run or change it), then runs it. Refuses when a
  task of that name is currently running. It waits at most 2 minutes for Task Scheduler to
  confirm the start; a task still queued then is stopped and deleted and the launch has failed.
- `static TaskInfo Query(string name)`: exists, running, last result, last run time (UTC).
- `static string ReadDefinition(string name)`; `static bool TryDelete(string name)` (never while running).

The update task: one `Exec` action, command `<System32>\msiexec.exe` by full path, arguments
`/i "<msi>" /qn /norestart`; principal SYSTEM, highest run level; no trigger; start on demand;
`DisallowStartIfOnBatteries`, `StopIfGoingOnBatteries`, `RunOnlyIfIdle` and
`RunOnlyIfNetworkAvailable` all false; one hour execution limit. `Updater.BuildUpgradeTaskXml`
keeps its name and takes the MSI path. The path is refused if it contains a double quote or is not
inside the verified installer cache.

The self-heal task (`SelfHeal.cs`): two `Exec` actions in order, `<System32>\net.exe stop
EightWestAgent` then `<System32>\net.exe start EightWestAgent`, same principal and settings.

No file is written to hold a command or a task definition. Nothing under `agent/EightWestAgent/`
starts `schtasks.exe`, and the update and self-heal paths never start `cmd.exe`. **There is no
fallback launch.** If the task cannot be registered or started, the attempt is logged, the 6-hour
back-off applies, and the existing `agent_update_stalled` metric shows it. (The old fallback only
covered a broken Task Scheduler service, which `schtasks.exe` needs too; a child of the service
driving its own replacement was never proven.)

### 3.5 Result and cleanup

- The installer's exit code comes from the task's last result once the task has finished and its
  last run is not older than the recorded attempt. The agent writes the existing receipt
  (`CompanionUpdateResult`, same file name and format) itself, then deletes the task. The receipt
  is optional evidence: when it cannot be written the exit code still decides the outcome, an
  existing receipt is never rewritten, and no receipt is written for an update this agent did not
  launch. Nothing in this bookkeeping may stop later updates: an unreadable record is cleared, and
  "waiting for the task" never lasts more than 24 hours. A finished self-heal task is removed too.
- State (new `AgentState` fields): the directory of the launched attempt and the directory that is
  the current repair source.
- After a finished attempt: running version at or above the target means success: the launched
  directory becomes the repair source. Below the target with a failure exit code (not 0, not 3010)
  means failure: the launched directory is deleted.
- Cache sweep, at service start (after the first heartbeat) and once a day, on a background thread:
  under `ProgramData\8WestIT\InstallerCache`, after the same directory checks `Prepare` makes,
  delete each directory whose name matches `milepost-package-<64 hex>-<32 hex>` exactly, unless it
  is (a) the install source Windows Installer records for the installed product, (b) the recorded
  repair source, (c) the session's current directory, (d) the launched attempt while its task is
  running or its outcome is not yet known and it is younger than 24 hours, or (e) younger than 24
  hours. If the installed product's source cannot be read, the sweep deletes nothing. Deletion
  never follows a link: a reparse point is removed as an entry, not entered.
- Leftovers of the old updater are removed when present and not in use: `run-update.cmd`,
  `upgrade-task.xml`, `self-heal-restart.cmd` and `agent-*.msi` directly inside
  `ProgramData\8WestIT\Agent\update` (plain files only, older than 24 hours), and a finished
  `EightWestAgentUpdate` or `EightWestAgentSelfHeal` task whose action is `cmd.exe`.

## 4. Agent: refused enrollment

- Every enrollment request adds `"enroll_stop": 1` to its body.
- `ApiException` gains the integer value of a `Retry-After` header (0 to 2,592,000, otherwise
  absent). Bodies of 4xx answers are still thrown away.
- One pure function decides the wait after a failed enrollment:

| Answer | Wait |
|---|---|
| 410 (**stop**) | `Retry-After`, or 3 days without one; kept between 1 hour and 7 days; a tenth of jitter either way; **persisted** |
| other 4xx | 2 minutes, doubling per refusal in a row up to 1 hour; at least 10 minutes after a 429 |
| no answer, 5xx | 2, 4, 8 minutes, then 15 |

- Stop state in `state.json`: the time of the next allowed attempt and a fingerprint of the key that
  was refused (first 16 hex of SHA-256 over a fixed label plus the key; never the key). While a stop
  is active no request goes to `enroll.php` from any caller, including token rotation. The stop ends
  early when the configured key's fingerprint differs (checked at start and at least every 5
  minutes while waiting). A stored time further ahead than any wait this agent could set counts as
  now, so a wrong clock cannot park the computer for good.
- The service keeps running while stopped. It logs one plain line when the stop begins: the portal
  no longer accepts this computer's enrollment key, when it will ask again, and that reinstalling
  with a current installer reconnects it. The key never appears in a log.

## 5. Portal: refused enrollment

### 5.1 Table (migration `2026-12-02_enroll_refusals.sql`, additive, needs approval)

`enroll_refusals`, one row per `agent_uid` (unique, stored lower case): `reason`, `hostname`,
`os_name`, `agent_version`, `last_ip`, `first_seen_at`, `last_seen_at`, `refusal_count`,
`last_audited_at`, `burst_started_at`, `burst_count`, `parked_at`, `park_window_started_at`,
`park_window_count`, `park_disabled`. Indexes: `(last_ip, burst_started_at)`, `(last_seen_at)`. No
foreign key. It is platform-level, like today's `enroll` audit rows (the key did not resolve, so
there is no tenant); no tenant page reads it. It never holds a key, a token or a key id. A down
script drops the table. MySQL 8.0 rules of `CLAUDE.md` apply.

### 5.2 Behaviour (new `portal/lib/enroll_refusals.php`, called from `enroll.php`)

Applies only to refusals of an ordinary enrollment (not a proven token rotation, which keeps
today's code and rows exactly).

1. **Count.** Every refusal updates the row (insert or update in one statement) and removes rows not
   seen for 90 days, at most 100 per call, only when a row is inserted. The table never holds more
   than 20,000 rows: past that, a computer without a row gets today's behaviour (audit row, 403).
   The limit and the park answer apply only after the key was refused, so a valid key always
   enrolls on its next request, whatever the counts say, and its row is deleted.
2. **Audit once a day.** The existing audit row, with its text unchanged, is written when the row is
   new, when the reason changed, or when the last one is older than 24 hours. Otherwise no row.
3. **The per-address limit keeps its meaning.** A refusal that writes no audit row adds one to the
   row's burst counter (a 600-second window per row). The limit check adds, to today's audit count,
   the burst counts of rows with this address inside the window. So an address is limited after the
   same number of refusals as today.
4. **Stop.** When the request carries `enroll_stop` and the reason is `bad_key` or `expired_key`,
   the answer is HTTP 410 with header `Retry-After: 259200` and today's JSON body. Every other
   refusal keeps its 403.
5. **Park.** When the request does not carry `enroll_stop`, `os_name` starts with `Microsoft
   Windows` or `Windows`, the reason is `bad_key` or `expired_key`, the row has at least 20 refusals
   and was first seen at least 24 hours ago, parking is on and not disabled for the row: the answer
   is HTTP 200 `{"ok":true,"token":"","heartbeat_secs":259200}` and nothing else (no agent row is
   read or written, no token is made). One audit row `enroll`, `rejected parked host=<hostname>`,
   when parking starts or resumes after 24 hours; the `rejected` prefix is what makes every reader
   of the audit log treat it as a refusal, never as a computer that was set up. Safety valve: more than 30 park answers for a row in 24
   hours sets `park_disabled`, and that row gets the plain 403 from then on.
   Switch: `cfg('enroll_refusals')['park_old_agents']`, default on; no `config.php` change is needed.
6. **Success clears.** A successful enrollment deletes the row for that `agent_uid`.
7. **Fail open.** If the table is missing or any of this bookkeeping throws, `enroll.php` behaves
   exactly as it does today (audit row, 403). The code may be deployed before the migration.

Decision logic lives in one pure function (row, now, request flags, switch) so it is testable
without a database.

## 6. Module fetcher cap (S2 follow-up)

Failure rows for plans the agent no longer wants are kept so a portal flipping plans cannot reset a
back-off. Bound: at most 4 such rows, oldest next-retry time evicted first, and any such row whose
next-retry time is more than 7 days past is dropped. Rows of wanted pins are never evicted. The
persisted list obeys the same bound.

## 7. Threats and the test that covers each

| # | Threat | Defence | Test |
|---|---|---|---|
| T1 | Compromised portal serves its own MSI with a matching hash | Signer policy is compiled in; no hash-only path | P5 (unsigned, other signer, no-`package` directive) |
| T2 | Portal names its own publisher and thumbprint | `expected_publisher` unused; thumbprint route needs our subject and the pinned root | H1 |
| T3 | Certificate with our name from another CA, or our EKU under another root | Root pin on both production routes | H1 |
| T4 | Subject trick (`O=Evil, CN=x 8 West Ventures, LLC y`) | Exact CN and O | H1 |
| T5 | File swapped between verify and launch | Cache is SYSTEM/Administrators only; write-denying handle held from re-verify until the task has started | H3, P1 |
| T6 | Task definition or command file edited by a user | No file; task readable and runnable by SYSTEM and Administrators only | P1 |
| T7 | Slow or stalled download starves the agent | Background session, no gate, 45-minute limit, cancel on stop | P1, P2, H2 |
| T8 | Portal flips directives to force endless downloads | Verify back-off unchanged; one session; Ready discarded only on an answered heartbeat | H2 |
| T9 | Cache sweep deletes something it must not, or follows a link | Exact name pattern, install-source and age rules, no link traversal, deletes nothing when unsure | H4 |
| T10 | Downgrade or same-version reinstall | Version increase only, unchanged | existing |
| T11 | Bearer token sent to another host | No redirects, host pin, unchanged | existing |
| T12 | Park answer abused to silence a healthy computer | Needs a refused key, 20 refusals and 24 hours; never for a valid key; valve; switch | M4 |
| T13 | Refusal flood grows the table or bypasses the address limit | Limit counts unaudited refusals too; prune; one row per uid | M3 |
| T14 | Stop answer leaks which keys exist | 410 only replaces a 403 that already said "not recognized" or "expired" | M2 |
| T15 | Wrong clock or stale stop parks a re-keyed computer | Fingerprint change ends the stop; far-future time counts as now | H5 |
| T16 | New updater cannot apply the next release (fleet stuck) | P1 on the runner; release thumbprint fallback; signed-MSI check before rollout (section 10) | P1, H1 with real certificates |

## 8. Acceptance criteria and tests

### 8.1 Harness (`agent/EightWestAgent.Tests`, runs in the Windows agent job)

- **H1 signer policy.** Real fixtures (public certificates only, PEM text, supplied by the lead in
  `D:\projects\_worktrees\codex\agent-install-s6-fixtures\`): the 2026-11-15 leaf with its two
  intermediates and the root gives `Identity`. Synthetic certificates made at test time cover: our
  subject without the EKU; the EKU with another subject; our subject and EKU under another root;
  the T4 subject; thumbprint route accepted with our subject and root, refused with another subject
  or root or when the list lacks the thumbprint; same-signer route; null agent signer; a chain that
  did not build. Each refusal case must fail if its check is removed.
- **H2 session.** With fakes for download, gate, task and clock: heartbeat call returns without
  waiting while a download blocks; no gate during download; gate busy keeps Ready and downloads
  once; withdrawn directive cancels Preparing and discards Ready; restarts held does not launch;
  24-hour Ready expiry; failure deletes the directory and records a verify failure; attempt recorded
  before the task runs; a directive without `package` downloads nothing.
- **H3 launch.** Task XML: one action, full path to `msiexec.exe`, exact arguments, SYSTEM, four
  conditions false, no trigger; self-heal XML: two actions in order. A path with a quote or outside
  the cache is refused. The MSI cannot be opened for writing or deleted while the launch holds it.
- **H4 sweep.** In a temporary root: only exact-pattern directories are candidates; each exception
  (a) to (e) is kept; unknown install source deletes nothing; a junction inside a doomed directory
  is removed without touching its target; old-updater leftovers are removed, other files are not.
- **H5 enrollment wait.** The table in section 4, jitter bounds, clamp, persistence, fingerprint
  change, far-future time, "no request while stopped" for every caller.
- **H6 module cap.** Section 6.
- Existing assertions for `UpdateGuards`, `WindowsPackageUpdate.IsValid`, `UpdateStallState` keep passing.

### 8.2 Product check on a GitHub Windows runner (new job, new script `agent/installer/tests/Invoke-UpdaterProductTest.ps1`)

Modelled on `Invoke-ModuleFetcherProductTest.ps1`: the real MSI installed, the real service, a
loopback HTTPS portal. Two builds of the same source with different versions (lower A, higher B),
A's executables and both MSIs signed with one disposable certificate trusted on the runner.

- **P0 old updater into the new agent.** Agent 1.28.0 rebuilt from bc82f05d updates itself to the S6
  build B through its own (old) updater. Proof: the service is B and heartbeating, exactly one
  receipt for B holding 0, the old task gone or finished, no second receipt written by B.
- **P8 the real 1.24.0 agent and the park answer.** Agent 1.24.0 built from a357b0e9~1 runs against
  a portal that answers enrollment with the park body and heartbeats with 401. Proof: enroll,
  heartbeat, enroll, then no request for 5 minutes; still running; `agent_uid` unchanged; a normal
  enrollment answer after a restart enrolls it.
- **P1 update.** The portal offers C to B with the download throttled to last at least 3 minutes. Proof:
  heartbeats keep their interval through the download (no gap over two intervals); the registered
  task read back through the API has the section 3.4 definition, and its security descriptor
  gives rights to SYSTEM and Administrators only; the service comes back reporting C; no `.cmd` or
  `.xml` file was ever created under `ProgramData\8WestIT` (file-system watcher for the whole
  step); the receipt for C holds exit 0; the task is gone; the directory C was installed from
  remains and is the recorded repair source.
- **P2 interrupted.** The service is stopped while a package is downloading. Proof: after start the
  attempt's directory is gone, and the update then completes.
- **P4 rollback.** The portal offers a package built to fail and roll back (as
  `New-ForcedRollbackProduct.ps1` does). Proof: the service is back on the old version and
  heartbeating; the receipt holds the failure exit code; the package directory is deleted; the task
  is gone; no second download of that target happens in the next 10 minutes.
- **P5 refused packages.** Three directives in turn: an MSI with the right hash signed by a second
  trusted disposable certificate; the same MSI unsigned; a four-field directive without `package`.
  Proof for each: no task registered, version unchanged, nothing left in the cache, and for the
  third no download request at all.
- **P6 stop.** A fresh install whose enrollment is answered 410 with `Retry-After: 259200`. Proof:
  exactly one enrollment request in 6 minutes, the service is running, the state file holds the stop
  and no key. Then the key in the registry is changed and the service restarted: an enrollment
  request arrives within one minute.
- **P7 self-heal.** A running service whose on-disk executable is replaced by the higher build
  (rename the running file, put the new one in its place). Proof: the service restarts through the
  `EightWestAgentSelfHeal` task and reports the higher version; no `.cmd` file was created.
  If the runner makes this impossible, say exactly why in the report; do not drop it silently.

### 8.3 Portal (lab, MySQL 8.0)

- **M1 migration.** Shape, up and down, on a schema loaded like production's.
- **M2 answers.** Stop-aware request: 410 and `Retry-After` for a bad and an expired key; 403 for
  every gate reason; body unchanged. Request without the flag: 403 as today. A valid key enrolls
  whatever the row says and deletes the row.
- **M3 counting.** First refusal audited, the next ones not, audited again after 24 hours and on a
  reason change (time injected); the address limit trips at the same refusal as today for one uid
  repeated and for many uids; prune; no key, token or key id in the table or the audit rows.
- **M4 parking.** Not before 20 refusals and 24 hours; Windows only (a macOS `os_name` never parks);
  never with the flag; exact body; nothing written to `agents`; valve at 31 in 24 hours; switch off.
- **M5 fallback.** Without the table, and with the bookkeeping throwing, today's behaviour exactly.
- **M6 rotation untouched.** The existing rotation tests pass unchanged.
- Hermetic test of the pure decision function. Existing guards that pin the audit text keep passing.

### 8.4 Guards (`tests/repo`)

- No `schtasks`, `cmd.exe` or `.cmd` in `Updater.cs`, `SelfHeal.cs`, `SystemTask.cs`,
  `WindowsPackageUpdate.cs`; no `schtasks` anywhere under `agent/EightWestAgent/`.
- The four signer constants, exactly. `VerifyFile` is the only caller-visible trust decision for
  packages; `expected_publisher` is not read for trust.
- `DownloadVerifyAndLaunch` does not exist.
- The new table is registered wherever tables and endpoints are enumerated.

## 9. The terminal's 2-second poll: not here

It stays out of S6. Slowing it changes the 15-second presence rule three portal files use for
"terminal available", and it touches `EndpointTerminalWorker`, which S6 does not otherwise change.
Proposal for a slice of its own (S2b): poll every 2 seconds only while a terminal session is open
or was within the last minute, every 10 seconds otherwise; presence window 15 to 35 seconds; the
portal answers "starting" for the first seconds after a technician opens a terminal. About 80 %
fewer requests. One agent release, one portal deploy, no migration.

## 10. Release notes for the coordinator

- Order: portal first (code works before the migration), then
  `bash deploy/deploy.sh --migrate portal/db/migrations/2026-12-02_enroll_refusals.sql` (approved by
  the coordinator, 2026-12-02; additive, one new table). The agent part ships with the next agent
  release (S3's bump to 1.29.0), which is signed only after S3 and S6 are both merged.
- Slice contract 3.2 changes: the agent-side core MSI limit is 60,000,000 bytes from 1.29.0. No
  portal check holds the 30,000,000 number today; S4 adds the core layout to the catalog and should
  keep its own gate at 30,000,000 until no 1.28.0 agent is left.
- Before any S6 agent is rolled out: production must have a package catalog configured
  (`installer_delivery.package_catalog_sha256`), because S6 agents ignore a directive without
  `package`; and each signed release MSI must be checked against the compiled-in policy with the
  harness command this slice adds (it prints the route). If the route is not `Identity`, stop.
- The first real use of the new updater is the update **after** the release that carries it. Canary
  first, as S7 plans.
- Risk to keep in mind for S7: the identity EKU is tied to Microsoft's identity validation and has
  been seen on two certificates only. Removing the thumbprint route leaves no way to update a fleet
  if that EKU ever changes; the route is not portal-only trust (it needs our subject and the
  Microsoft root), so keeping it is cheap.
- Counting starts with the new table, so the archived laptop (1.24.0) is parked about 24 hours
  after the migration. Expect its requests to fall from about 360 a day to 2 every 3 days.
- Help articles: staff article on enrollment keys (a computer with a deleted, turned-off or expired
  key stops asking and checks back every 3 days; reinstalling with a current installer reconnects
  it at once, and turning the same key back on reconnects it at its next check). The AV exclusions page (S7) should name the two task names. Nothing for customers.
