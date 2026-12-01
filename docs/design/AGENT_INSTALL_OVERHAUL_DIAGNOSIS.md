# Milepost Windows agent install: diagnosis and overhaul options

Date: 2026-12-01. Author: Fable lead (diagnosis and research only; no code, PR or release).
Source read at `origin/main` 0d84a6e4. Production read-only via `ssh milepost-ec2`.
Signed 1.27.0 artifact inspected statically from `D:\projects\_worktrees\claude\release-agent-127\artifact`.

Confidence labels: **Measured** = read from a file, table or log. **Inferred** = reasoned from code
or public sources, not observed on an endpoint. No install was timed on a real PC in this round;
every time figure below is an estimate until S1 telemetry reports real installs.

---

## 1. Where size, time and failures come from (ranked)

### 1.1 Size: 99.8% of what we install is not the agent (Measured)

File table of the signed 1.27.0 Full MSI:

| File | Installed bytes | Share | Who signs it |
|---|---:|---:|---|
| `codex.exe` (Codex 0.160.1, Westy execution runtime) | 326,875,440 | 83.7% | OpenAI |
| `cua-driver.exe` (Cua 0.34.0, Westy computer use) | 35,312,976 | 9.0% | Cua AI, Inc. |
| `rustdesk-setup.exe` (1.4.8, Full only) | 24,464,752 | 6.3% | Purslane |
| `WestyDesktop.exe` (Companion 0.1.21) | 1,971,504 | 0.5% | 8 West Ventures |
| WebView2 Core + Loader + WinForms DLLs | 931,872 | 0.2% | Microsoft |
| `EightWestAgent.exe` (the agent service) | 654,648 | 0.17% | 8 West Ventures |
| `SharpSnmpLib.dll` | 149,312 | 0.04% | upstream |
| **Total** | **~390.4 MB** | | |

What the technician's PC downloads (production catalog, source d9d73715):

| Delivery | Files | Bytes |
|---|---|---:|
| Modular Lite (what a new `.cmd` fetches) | 5.2 MB MSI + 99.1 MB execution cab | 104.3 MB |
| Modular Full | above + 24.0 MB remote cab | 128.3 MB |
| Embedded Lite (old bootstraps, pre-1.26.19 agents) | one MSI | 103.3 MB |
| Embedded Full | one MSI | 127.7 MB |

History (production `installers/` backups): Lite was 0.48 MB and Full 24.5 MB through August
(1.8.0 to 1.22.0). Lite is now 103 MB: a 200x increase, all from bundling the Westy runtimes.
The agent is .NET Framework 4.8 (in-box on every Windows 10/11), framework-dependent, with one
NuGet dependency. It is already as small as a Go or Rust agent would be. **The agent build is not
the problem; the packaging is.**

Every automatic update re-ships the same bytes: a 1.27.0 agent prefetches the 99 MB cab again for
each release even when Codex has not changed.

### 1.2 Delivery chain: built like a dropper (Measured in code; AV effect Inferred)

In production `installer_delivery.mode = immutable`. The technician does not download an MSI. They
download `8West-<Client>-Install.cmd` (`portal/public/download.php`, `id_render_bootstrap_cmd` in
`portal/lib/installer_delivery.php:822`). The chain:

1. Browser saves an **unsigned `.cmd`** with Mark of the Web. It cannot be signed because each
   download embeds a per-download ticket. `.cmd` is a dangerous file type for browsers, and mail
   systems block it as an attachment (Inferred, general knowledge).
2. Double-click: `cmd.exe` runs one line that starts `powershell.exe -NoProfile -Command "<long inline script>"`.
3. That script reads the `.cmd` itself, **base64-decodes** a second script from comment lines, and
   starts **another PowerShell with `-Verb RunAs`** (the UAC prompt names "Windows PowerShell", not
   8 West).
4. Elevated PowerShell base64-decodes the 1,460-line bootstrap and runs it in memory.
5. It builds an ACL-locked cache under `%ProgramData%\8WestIT\InstallerCache`, queries WMI for
   security products, then calls `Invoke-WebRequest` for the manifest, the MSI and each cabinet.
6. `Add-Type` compiles C# at run time (spawns `csc.exe`, writes a DLL to Temp) to P/Invoke
   `MsiInstallProduct`.
7. Windows Installer extracts 390 MB, runs an **EXE custom action from the Binary table**
   (`CloseCompanionBeforeCost`), installs and starts the service.

`cmd -> powershell -> base64 -> elevate -> in-memory script -> download executables -> csc.exe ->
install service` is the textbook shape that Defender ASR ("Block execution of potentially
obfuscated scripts"), AMSI, Bitdefender ATC and Avast Behavior Shield exist to stop. The bootstrap
already carries an Avast warning (`immutable_installer_bootstrap.ps1:1185`), so this has been hit
before. `Add-Type` also fails outright under PowerShell Constrained Language Mode (WDAC/AppLocker).
The one artifact with publisher reputation, the signed MSI, never passes through the browser or a
double-click, so its signature does nothing for SmartScreen or the user's trust decision.

Frank's read ("antivirus and the multi-step download/install") matches the code. It is not proven
from endpoint logs: see 1.5.

### 1.3 Time (Inferred; S1 telemetry will report real figures)

| Phase | Why it is slow |
|---|---|
| Download 104 to 128 MB | Windows PowerShell 5.1 `Invoke-WebRequest` with the progress bar on (the script never sets `$ProgressPreference`), single stream, PHP streams the file after hashing it. Known to run many times slower than the link allows. |
| Hashing | Each file is SHA-256 hashed after download and again before launch (`Assert-MpPackageFiles`), plus Authenticode checks. ~230 MB of hashing for Lite. |
| MSI | Extracts 390 MB under real-time AV, which scans a 327 MB executable on write. No `MSIFASTINSTALL`, so a restore point may be created. Service start is `Wait="yes"`. |
| Verify | Customer path polls up to ~2 minutes for the first check-in. |

The agent itself is quick: it enrolls on service start and heartbeats immediately
(`Worker.cs:299`, `:804`); RustDesk work is queued after the first heartbeat. A core-only install
should be well under a minute. Today's is plausibly 3 to 15 minutes depending on link and AV.

### 1.4 Fail-closed checks in the bootstrap (Measured in code)

The bootstrap has 70 `throw` sites. Before any network call it verifies owner, ACL, reparse points
and "residue" for `%ProgramData%`, the vendor folder, the cache and the result log, with 19 distinct
exit codes (221 to 239). Any PC whose `C:\ProgramData\8WestIT` exists with a different ACL (an old
install, a failed attempt, a cleanup tool) stops there. Other hard stops: ticket older than 4 hours
(`manifest_request` 401), size/hash/signature/pin/seal mismatch, identity changed, enrollment
check refused. Git history shows a run of field fixes in exactly this chain: "Recover empty Windows
installer cache residue", "Fix elevated installer handoff compatibility", "Fix Full installer
verification in Windows PowerShell 5.1", "extend Windows installer transfer window", "Report
installer failures before protected logging". Each check is defensible alone; together they make a
long chain where any link failing loses the install, and a retry starts from zero.

MSI-level: the service is `Vital` with start `Wait="yes"`. If the service does not reach Running
in time (AV holding the EXE, for example), the whole 390 MB transaction rolls back (Error 1920).

### 1.5 We cannot see where installs die (Measured)

Production audit log, immutable delivery:

| Month | Installer downloads | New Windows devices enrolled |
|---|---:|---:|
| 2026-08 | 16 | 5 |
| 2026-09 | 12 | 2 |
| 2026-10 | 57 | 8 |
| 2026-11 | 12 | 3 |
| **Total** | **97** | **18** |

By day it is starker: 10-06 had 23 downloads and 3 enrollments; 10-29 had 18 and 4; 11-09 had 7
and 0. Downloads include retries and tests, so this is not a strict success rate, but roughly one
download in five ends with a device online, which fits "fails more often than it succeeds".

The server records only the download click and the final `enroll`. Manifest, artifact and
enrollment-check requests are not audited, Apache keeps 14 days of logs (no installer requests
since 11-17), and the per-stage result log stays on the endpoint in
`%ProgramData%\8WestIT\InstallerCache\`. **A result log from one failed PC would turn 1.2 from
inference into fact.**

Fleet today: 21 Windows devices not archived; 18 on 1.27.0 (13 seen in the last 24 h), one each on
1.26.21, 1.25.2 and 1.24.0 (all offline).

### 1.6 Updates use the same risky shape (Measured in code)

`Updater.cs` writes a `.cmd` to disk, registers a one-shot SYSTEM scheduled task with
`schtasks.exe`, and the task runs `cmd.exe -> msiexec /i ... /qn`. A service that drops a script,
creates a task and launches an installer is another behaviour AV scores badly. LAN deploy
(`lan_deploy.enabled` is true in production) starts `msiexec` on targets over SMB + WMI, which the
ASR rule "Block process creations originating from PSExec and WMI commands" blocks by design.

### 1.7 Side findings (not install causes; for the coordinator)

- One archived laptop (agent 1.24.0, deleted key) has posted a refused enrollment every ~4 minutes
  since 2026-10-03: 21,757 "rejected bad key" rows from 47 IPs. The agent has no long back-off for a
  permanently bad key. This is the whole "1,643 x 403 on enroll.php" in the web log.
- `/api/endpoint_terminal.php` took 12.3 million POSTs in 14 days (~10/s) from ~18 devices.
- `installers/` holds ~30 old `.bak` MSIs (~700 MB). Covered by the standing cleanup approval.
- The bootstrap never forces TLS 1.2; fine on current Windows 10/11, a risk on old Server builds.

---

## 2. Comparison

| | Milepost today | Atera | Tactical RMM | MeshCentral | NinjaOne | Level |
|---|---|---|---|---|---|---|
| What the tech downloads | Unsigned `.cmd` (~100 KB) that pulls 104 to 128 MB | Signed MSI (size not in the zip; core files suggest 2 to 3 MB, Inferred) | 5.35 MB signed Inno EXE, or a small "dynamic EXE" that fetches it | 3.5 MB signed EXE | Generic signed MSI | Small signed MSI stub; fetches the agent |
| Tenant/site identity | Ticket inside the `.cmd`; key fetched from a manifest | MSI properties on a per-account MSI (observed in sandbox reports) | Command-line args baked into the dynamic EXE | Config appended in the signature area of the EXE | `TOKENID=` MSI property | `LEVEL_API_KEY=` MSI property |
| Installed core | 390 MB (agent 0.65 MB) | 4.8 MB: 141 KB service + 4 DLLs | not found (installer is 5.35 MB) | ~3.5 MB C binary | not found | not found |
| On demand after install | Nothing; RustDesk only on Lite | 18 packages, 0.6 to 12 MB each, plus one 95 MB helpdesk UI package | MeshAgent at install; Python, Deno later | JS core from server | not documented | agent binary |
| Runtime | .NET Framework 4.8, in-box | .NET Framework 4.5; .NET 6/8 fetched by a "RuntimeInstaller" package when needed | Go | C | not found | not found |
| Steps and prompts | Browser warning, double-click `.cmd`, console window, UAC for PowerShell, wait | Double-click MSI, UAC | Run EXE, UAC | Run EXE, UAC | Double-click or `msiexec /quiet` | `msiexec /quiet` |
| Install time | Est. 3 to 15 min | Frank: under a minute | not found | not found | not found | Device appears 5 to 10 s after install |
| Signing | Azure Artifact Signing, "8 West Ventures, LLC", RFC 3161 timestamp. MSI and both first-party EXEs signed. `.cmd` unsigned | DigiCert OV-chain cert "Atera Networks Ltd"; every EXE and DLL sampled is signed, including third-party `Newtonsoft.Json.dll` | DigiCert OV (paid sponsors) | Server re-signs; own cert optional | "NINJAONE, LLC" | Signed |
| Silent mass deploy | LAN deploy (WMI); no documented GPO/Intune path | GPO, Intune, SYSTEM | script, deployment link | script | GPO, Intune, URL install | GPO, Intune, one-liner |
| Self-update | Whole MSI + cabs again via `.cmd` + scheduled task | Dedicated `AgentPackageUpgradeAgent` package | Re-run Inno installer | Hash check, pull from server | not found | not found |

### Atera (static inspection of Frank's zip; nothing executed, nothing decompiled)

- The zip is an **installed folder**, not the installer: 466 files, 303 MB. 135 MB of that is one
  log file and 94 MB is one Chromium-engine DLL in the Ticketing package. Real code is ~70 MB.
- **Core**: `AteraAgent.exe` 141 KB plus BouncyCastle, Newtonsoft.Json, Pubnub, SharpZipLib,
  ValueTuple. 4.8 MB on disk. Registered as a service by the .NET installer class (InstallLog).
- **Packages**: 18 folders under `Packages\`, each a small EXE with its own DLL copies and a
  `.ini` holding only a version. File dates run from 2021 to 2023 while the core is from one day,
  so packages arrive and update independently of the core.
- Heartbeat is a 26 KB package. Upgrade is its own package. A `RuntimeInstaller` package fetches
  newer .NET only when a package needs it (one package targets .NET 6).
- Cost of their approach: Newtonsoft.Json is duplicated in most packages, and nobody prunes logs.

### Patterns worth copying

1. The download is the signed installer itself, small, with identity in an MSI property or the
   file name. No script in between.
2. Tiny core that enrolls and heartbeats; everything else is a versioned, signed module fetched
   after the device is online, and updated on its own schedule.
3. `msiexec /qn` with a token property as the documented path for GPO, Intune and RMM-to-RMM moves.
4. A separate updater component, so the service never scripts its own replacement.
5. Publish an AV exclusion page keyed on the publisher certificate.

### Patterns not to copy

- MeshCentral's config appended inside the Authenticode certificate table. It survives signature
  checks today, but Windows has an opt-in strict mode that rejects it and AV products flag it.
- ScreenConnect's server-patched MSI (reported unsigned). That is our old legacy mode.
- Tactical's unverified self-update download and its "add Defender exclusions before install" script.
- A Go or Rust rewrite. Tactical and Mesh agents are flagged as riskware constantly; language does
  not buy AV trust, and ours is already 0.65 MB.

### Signing facts that matter (Microsoft docs, 2026)

- EV certificates no longer give instant SmartScreen reputation. Microsoft says paying for EV for
  that reason is not justified. We already use Azure Artifact Signing; **no new certificate is needed.**
- Reputation is per publisher identity and per file hash, and builds with volume. Keep one identity.
- Artifact Signing leaf certificates live 72 hours. Our per-release thumbprint pin still works
  because each released file is timestamped, but every release adds a thumbprint (7 so far). The
  durable pin is the profile EKU (`1.3.6.1.4.1.311.97.<profile>`) plus the subject.
- Smart App Control checks every executable loaded, not only downloads. `SharpSnmpLib.dll` is the
  one PE we ship without a trusted publisher signature of our own; check it.

---

## 3. Options

### Option A: quick wins, keep the `.cmd` (about a week)

- A1. Core-only MSI: agent + Companion only (~5 MB). Codex, Cua and RustDesk become modules the
  agent fetches after first check-in, using the catalog hashes and upstream publisher pins it
  already verifies for updates.
- A2. Bootstrap fixes: progress bar off, force TLS 1.2, hash once, `MSIFASTINSTALL=7`.
- A3. Funnel telemetry: audit manifest/artifact/enrollment-check requests; the bootstrap posts a
  stage code on failure.

Gain: download 104 to 128 MB down to ~5 MB; install est. under 1 minute; we can finally see where
failures happen. Risk: low to medium (module fetch runs a SYSTEM-launched executable, so the fetch
and storage need security review). **AV exposure of the `.cmd` chain stays**, so reliability improves
only partly.

### Option B: signed MSI as the download, modules on demand (2 to 3 weeks; includes A1 and A3)

- The link serves the **immutable signed core MSI**, named `Milepost-<Client>-<token>.msi`.
  Windows Installer records the path it ran from (`OriginalDatabase`); the MSI stores it, and the
  agent exchanges the token for its enrollment over HTTPS at first start. No custom installer code.
- Mass deploy: `msiexec /i <msi> /qn ENROLLTOKEN=<token>` for GPO, Intune and RMM-to-RMM.
- The tech sees: download, double-click, one UAC prompt that says "Verified publisher: 8 West
  Ventures, LLC", done. No console, no PowerShell, no Temp scripts, no `Add-Type`.
- The agent reports install and module state itself, so failures are visible in the portal.
- Updater stops writing `.cmd` files; module updates ship separately from agent updates.
- The `.cmd` stays one release as a fallback, then goes.

Gain: ~26 MB, est. well under today's time to online, and every AV trigger in 1.2 removed except "an MSI installs
a service", which is what every RMM does. Risk: medium. New token-exchange endpoint and the token in
a file name need a security review (the share token is already in the link today, so exposure is
the same class). Renamed files lose the token; the MSI property is the fallback.

### Option C: full rebuild as core + module platform (6 to 10 weeks)

A new minimal core service, a module host with a signed module manifest, per-module versions and
channels, a separate updater service, and every feature (SNMP, LAN scan, patching, terminal,
Westy) moved into modules, Atera/N-able style.

Gain over B: smaller updates and independent feature releases; no further install-time gain,
because B already gets the install to ~5 MB. Risk: high. It rewrites working, reviewed code
(isolation, token rotation, SNMP leases) and resets AV reputation for new binaries. Not justified
by the install problem.

### What breaks for installed devices

- Installed 1.27.0 agents hard-check the catalog: features must be exactly `agent, westy,
  execution`, and payload counts must be 0 (embedded), 1 (lite) or 2 (full)
  (`WindowsPackageUpdate.cs:65`, `:72`). They will refuse a new layout they do not know.
- A major upgrade to a core-only MSI removes `codex.exe` and `cua-driver.exe` from Program Files.
  Westy and the terminal stop working on that PC until the modules are fetched.
- So the upgrade is **two steps** in A and B: release N (still bundled) adds the module manager,
  copies or fetches modules into the protected module folder, switches Westy and the terminal to
  it, and relaxes the catalog check. Release N+1 is core-only. No feature gap, and rollback at N
  is the current package.
- The three offline pre-1.26.19 devices take the existing embedded bridge to N first.
- Previously downloaded `.cmd` files keep working until the fallback is removed (they expire in
  4 hours anyway).
- Device identity, token, history and config are untouched in all options: same service name,
  same registry key, same upgrade code and component GUIDs.

---

## 4. Recommendation and slice plan

**Option B.** It removes the two measured causes (bundled runtimes, script dropper chain), uses
what already exists (signed MSI, catalog hashes, WinVerifyTrust in the agent, on-demand RustDesk in
Lite), and needs no rewrite and no new certificate. Option A alone leaves the AV problem; Option C
adds risk without install gain.

Builder: Astra (gpt-6.2-astra, max). Fable reviews every slice. Each slice is one PR with tests.

| Slice | What | Done when | Review weight |
|---|---|---|---|
| **S1 Funnel telemetry** | Portal: audit manifest, artifact and enrollment-check requests (no secrets); new ticket-authenticated stage beacon; bootstrap posts stage + exit code on failure and on success. Bootstrap quick fixes from A2. | Deploy page or a report shows downloads -> manifest -> artifact -> MSI result -> enrolled per day | Normal (portal only; no agent release) |
| **S2 Module manager (agent N)** | Agent fetches `execution` (Codex, Cua) and `remote` (RustDesk) modules after first heartbeat: catalog hash + size, upstream Authenticode publisher pin, SYSTEM/Administrators-only module folder, resume, back-off. Terminal and Companion resolve runtimes from the module folder first, Program Files second. Heartbeat reports module state; portal shows "preparing" instead of failing. Catalog validator accepts the core layout. Still ships bundled. | On a runner: bundled install works as today; with runtimes deleted the agent restores them and Westy/terminal work; tampered module refused | **High** (SYSTEM runs downloaded executables) |
| **S3 Core-only MSI** | New `core` layout in `Product.wxs`, `build-templates.ps1`, catalog, `Test-MilepostMsi.ps1`, `sign-release.yml`: agent + RustDesk + Companion, no external cabs, size gate under 30 MB (agent + RustDesk + Companion), `MSIFASTINSTALL`, same GUIDs. Upgrade tests N-bundled -> N+1-core with the existing installer test harness. | Signed-shape core MSI under 30 MB; fresh install enrolls and installs RustDesk on a clean `windows-latest` runner; upgrade keeps identity and Westy works after | High (installer, upgrade, rollback) |
| **S4 Portal serving + update path** | Catalog schema v2; manifest and artifact routes serve `core`; update directive gives N to old agents and N+1 only to agents reporting the module manager; module endpoint with its own version pins; drift check covers it. | Old 1.27.0 agent updates to N then N+1 in the test stack; drift check green | High |
| **S5 Direct MSI delivery** | `download.php` serves the immutable signed core MSI with the share token in the file name; MSI records `OriginalDatabase`; agent parses the token and calls a new rate-limited token-exchange endpoint with the same checks as today's ticket (active key, expiry, customer guard). `ENROLLTOKEN` property for silent installs. Deploy page: "Download installer" button plus a copyable `msiexec` line; `.cmd` kept behind "Other options". | Double-click MSI on a clean runner enrolls into the right client with one UAC prompt; renamed file fails with a clear portal-visible reason; revoked link refused | **High** (enrollment authority) |
| **S6 Updater without scripts** | Replace `.cmd` + `schtasks.exe` with the agent EXE's own `--apply-update` mode registered through the Task Scheduler API (or a tiny updater service). Long back-off for a permanently refused enrollment key. | Update on battery, with the service stopped mid-way, and with rollback all pass on the runner | High |
| **S7 Rollout and cleanup** | Release N to the canary (8WV-FRANKIE) then fleet; release N+1; AV submissions; publish AV exclusion page; remove modular cabs, `.cmd` path and legacy byte-patch mode; pin on the signing profile EKU; prune `installers/` backups; update docs. | Fleet on N+1; new-PC install time reported by S1 telemetry; funnel shows success rate | Normal; release is Frank's/coordinator's per standing approvals |

Order: S1 first (it tells us whether the diagnosis is right). S2 -> S3 -> S4 are sequential. S5 can start after S3. S6 any time after S2.

Testing: GitHub Actions Windows runners for everything that needs a fresh Windows; portal and
MySQL suites on the lab (`ssh seckcey@8west-lab`). No Docker Desktop, no Coastline.

---

### Frank's change (2026-12-01): agent + RustDesk first

New PCs are usually installed because someone needs remote support now. The core MSI is
therefore **agent + RustDesk** (~26 MB). Order on first start: enroll and heartbeat (device
online), then install RustDesk silently from the bundled installer, then fetch Codex and Cua in the
background. RustDesk runs after enrollment so an AV block on RustDesk cannot stop the device from
showing up. The Companion can wait, because users need a login before they can use it. Decided: the Companion's 3 MB **stays in the core MSI**; it is idle until the user signs in.
Core MSI = agent + RustDesk + Companion, one variant for everyone (Lite is retired).

### Frank (2026-12-01): no S0, no hard time target

S0 is dropped. There is no 60-second gate; slices optimize install time as far as is practical
and S1 telemetry reports the real figures once it is live.

## 5. Needs Frank

1. **Is the Westy runtime needed on every PC at install?** It is 84% of the bytes. Default proposed:
   fetch it in the background right after the device is online, on every PC. Alternative: only for
   clients with Westy turned on.
2. **RustDesk**: fetch right after enrollment (remote ready a minute or two later) instead of in
   the installer. Proposed: yes.
3. **Certificate**: nothing to buy. EV would cost $300 to $600 a year and no longer helps
   SmartScreen. Azure Artifact Signing (about $10 a month) is already in use.
4. **AV submissions** (free; they need the publisher's sign-off): Microsoft (WDSI "software
   developer" file submission) for each new MSI and EXE; Bitdefender and Avast false-positive forms
   if they flag it. For clients on our own Bitdefender GravityZone we can add a publisher-certificate
   exclusion in policy ourselves.
5. **One failed-install log**: from any PC where setup failed, the result file in
   `C:\ProgramData\8WestIT\InstallerCache\`. It names the exact stage and would confirm or correct
   section 1.2 before we build.
6. **Pin by signing-profile EKU instead of per-release thumbprints**: a security-policy change in
   S7; needs his OK (or the coordinator's under standing approval).
7. **The orphan laptop** posting refused enrollments since October: re-enroll it or leave it.

## 6. What was not done

- No install was run or timed. All time figures are estimates until S1 is live.
- AV causation is inferred from the code's behaviour and public AV documentation, not from an
  endpoint detection log.
- Vendor installer sizes and install times for NinjaOne, Datto, ConnectWise, N-able, Syncro and
  Kaseya were not available in public sources; only identity and deploy patterns are sourced.
- Atera's installer MSI was not in the zip, so its MSI tables were not read.
