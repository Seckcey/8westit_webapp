# S3: the core MSI (agent N+1 = 1.29.0)

Date: 2026-12-02. Owner: Fable lead (S3). Builder: Astra. Releases: coordinator.
Context: [diagnosis](AGENT_INSTALL_OVERHAUL_DIAGNOSIS.md), [slice design](AGENT_INSTALL_OVERHAUL_SLICES.md),
[S2 modules](AGENT_INSTALL_S2_MODULES.md) (section 4.6 is the contract this slice is built to).

## 1. What this slice does

Agent 1.28.0 (N, merged as bc82f05d, bundled, not rolled out) can fetch the Westy runtimes itself and
carries the validator for a `core` update. S3 makes the package N upgrades to:

- **One MSI for everyone:** agent service + bundled RustDesk installer + Westy Companion. No
  `codex.exe`, no `cua-driver.exe`, no external cabinets, no Lite/Full, no embedded/modular.
  Under 30,000,000 bytes (expected about 26 MB; N is 390 MB installed).
- **Agent version 1.29.0.** Runtime pins, Companion version (0.1.22) and RustDesk pin (1.4.8) do
  not change.
- **Proof that 1.28.0 really upgrades to it**, by the agent's own updater and by `msiexec`, keeping
  identity, token, state, the module store and a working runtime.

Not in S3: any portal change (S4 serves the package; the list S4 needs is in section 8), the
download link and token exchange (S5), the updater's `.cmd` and scheduled task (S6), rollout (S7).
`WindowsPackageUpdate.cs` and `Updater.cs` belong to the S6 lead and are **not edited here**: N's
validator is the fixed contract, and the package is built to fit it.

## 2. Decisions

1. **`main` builds only the core package from here on.** The switches `ModularPackage` and
   `BundleRustDesk`, the `-Variant` and `-PackageLayout` parameters and every Lite/Full/modular
   branch in the build, validation and signing scripts are removed, not kept beside the new layout.
   N's v1 packages stay on the server as the permanent bridge for agents older than N; they are
   built from bc82f05d, not from `main`. One layout means one set of tests that can pass or fail.
2. **Licence and notice files stay where they are** (`Runtime\LICENSE`, `Runtime\NOTICE`,
   `Cua\CUA-LICENSE.txt`, `Cua\CUA-NOTICE.txt`), in the same components with the same GUIDs, and
   are sourced straight from `agent/EndpointRuntime/upstream/` and `agent/CuaRuntime/upstream/`.
   Only `cmpCodexRuntime` and `cmpCuaRuntime` leave the MSI.
3. **Building the package no longer downloads the runtimes.** The seal's module list comes from
   `agent/EndpointRuntime/runtime.json` and `agent/CuaRuntime/runtime.json` (the files `ModulePins.cs`
   is already guard-pinned to). Tests that run a runtime still fetch it with `Fetch-Runtime.ps1`.
4. **File name `agent-template-core.msi`** (variant `core`), so the portal's
   `agent-template-<variant>.msi` convention carries into S4 without a special case.
5. **`MSIFASTINSTALL=7` is a row in the MSI's Property table**, so every way of running the MSI gets
   it (no restore point, file costing only, fewer progress messages).
6. **`SharpSnmpLib.dll` is not signed by us.** The NuGet build (12.5.7, net471) already carries a
   valid, timestamped Authenticode signature from its author (`CN=Yang Li, O=Yang Li, L=Toronto,
   S=Ontario, C=CA`). The build pins that publisher and refuses a copy without it (section 4.6).
7. **Service install rules are unchanged** (`Vital`, start with `Wait="yes"`, same name, account,
   recovery). Changing them is not needed for the size goal and would move the upgrade tests.
8. **The stand-in "N+1" in the upgrade test is replaced by the real core MSI**, and the 1.27.0 to
   1.28.0 section is retired with it: N is frozen at bc82f05d and is now a predecessor.

## 3. Contracts

### 3.1 What the MSI contains

Same UpgradeCode, same single feature, same folders, per-machine x64. Exactly these 12 files:

| Folder | File | Component (GUID unchanged) |
|---|---|---|
| `Agent\` | `EightWestAgent.exe` | `cmpAgentExe` (service, CreateFolder rows, `RemoveFolderEx`) |
| `Agent\` | `SharpSnmpLib.dll` | `cmpSharpSnmpLib` |
| `Agent\` | `rustdesk-setup.exe` | `cmpRustDeskSetup` (now unconditional) |
| `Agent\Runtime\` | `LICENSE`, `NOTICE` | `cmpCodexLicense`, `cmpCodexNotice` |
| `Agent\Cua\` | `CUA-LICENSE.txt`, `CUA-NOTICE.txt` | `cmpCuaLicense`, `cmpCuaNotice` |
| `Agent\Westy\` | `WestyDesktop.exe`, its `.config`, three WebView2 DLLs | the five Westy components |

Plus `cmpRegConfig` (registry, unchanged). One embedded cabinet. Custom actions, sequences, the
module-store removal on a real uninstall, launch condition and upgrade rules are exactly N's.
Every component that exists in both N and core has the same ComponentId, directory and key path;
the only components in N that core lacks are `cmpCodexRuntime` and `cmpCuaRuntime`.

### 3.2 The seal (MSI Property table, written before signing)

| Property | Value |
|---|---|
| `MP_PACKAGE_LAYOUT` | `core-v2` |
| `MP_PACKAGE_SOURCE` | the 40-hex source commit |
| `MP_PACKAGE_VERSIONS` | `{"agent":"1.29.0","msi":"1.29.0.0","companion":"0.1.22"}` |
| `MP_PACKAGE_FEATURES` | `{"included":["agent","companion","remote"],"agent_exe_sha256":…,"companion_exe_sha256":…,"source_inventory_sha256":…}` |
| `MP_PACKAGE_PAYLOADS` | `[]` |
| `MP_PACKAGE_MODULES` | `[{"name":"execution","version":…,"bytes":…,"sha256":…},{"name":"computer_use",…}]`, both modules, that order, values from the two `runtime.json` files |

The judge of this table is agent N's own `WindowsPackageUpdate.Validate` and `VerifyCoreSeal`
(`agent/EightWestAgent/WindowsPackageUpdate.cs` at bc82f05d, lines 96-109 and 234-253). If the
table and that code disagree, the code wins and this table is corrected.

### 3.3 Catalog `milepost.windows-packages.v2`

Written to `agent/dist/packages/<sha>/windows-package-catalog.json`; the MSI is archived at
`agent/dist/packages/<sha>/core/agent-template-core.msi` and copied to
`agent/dist/templates/agent-template-core.msi` and `agent-template-core-v<version>.msi`.

```json
{
  "schema": "milepost.windows-packages.v2",
  "source_commit": "<40 hex>", "source_clean": true,
  "versions": { "agent": "1.29.0", "msi": "1.29.0.0", "companion": "0.1.22" },
  "features": { "included": ["agent","companion","remote"],
                "agent_exe_sha256": "…", "companion_exe_sha256": "…", "source_inventory_sha256": "…" },
  "modules":  [ { "name": "execution", "version": "0.160.1", "bytes": 326875440, "sha256": "…" },
                { "name": "computer_use", "version": "0.34.0", "bytes": 35312976, "sha256": "…" } ],
  "packages": { "core": { "filename": "agent-template-core.msi", "bytes": 0, "sha256": "…",
                          "payloads": [],
                          "signature": { "status": "…", "signerSubject": "…", "thumbprint": "…",
                                         "digestAlgorithm": "SHA256", "timestamp": "…" } } }
}
```

How S4 turns it into the directive N accepts (S3's tests build the directive exactly this way):

| Directive field | From |
|---|---|
| `variant` | `"core"` |
| `target_version` | `versions.agent` |
| `sha256` | `packages.core.sha256` |
| `url` | `<portal>/api/agent_update.php?catalog=<catalog sha256>&layout=core&variant=core&module=core` |
| `authenticode` | as v1: `required: true`, `expected_publisher`, `allowed_thumbprints` |
| `package.schema`, `.source_commit`, `.versions`, `.features`, `.modules` | the catalog's, unchanged |
| `package.layout`, `package.variant` | `"core"`, `"core"` |
| `package.catalog_sha256` | SHA-256 of the catalog file's bytes |
| `package.bytes`, `package.payloads` | `packages.core.bytes`, `[]` |

### 3.4 Evidence and signing manifest

- `New-ImmutableArtifactEvidence.ps1` emits one record, same shape as today, with `variant: "core"`
  and `filename: "agent-template-core.msi"`; any other variant is refused.
- `signing-manifest.json`: the four Lite/Full MSI entries become `installer-core-msi` and
  `installer-core-msi-versioned`; `SharpSnmpLib.dll` is added as a third-party file that is never
  re-signed, with its expected publisher. `signingPolicy.gateStatus` stays `CLOSED`.

## 4. Work, by area

### 4.1 `agent/installer/Product.wxs`
Core layout per 3.1 and 3.2; no conditional compilation left for layout or RustDesk; default
`AgentVersion` 1.29.0.0; `MSIFASTINSTALL` property. `repo_hygiene.test.js` cites a line of this
file by number: keep that citation true.

### 4.2 `agent/build-templates.ps1`, `agent/build-agent.ps1`
One build, no `-Variant`/`-PackageLayout` (passing either must fail, not be ignored). No runtime
download. RustDesk download and trust check as today, always. Seal per 3.2, catalog per 3.3, size
gate: the build stops if the MSI is 30,000,000 bytes or more. `build-agent.ps1` builds the same
layout for development.

### 4.3 `agent/Test-MilepostMsi.ps1`
Validates the core MSI and nothing else: layout must be `core-v2` (absent or anything else is
refused); exactly the 12 files and components of 3.1, with `Runtime` and `Cua` holding exactly
their two licence components each; no file named `codex.exe` or `cua-driver.exe` and no custom
action that mentions either; `cmpRustDeskSetup` present; one embedded cabinet; size under
30,000,000; `MP_PACKAGE_PAYLOADS` is an empty list; `MP_PACKAGE_MODULES` equals the two
`runtime.json` pins; `MSIFASTINSTALL` is 7. Every check it makes today that is not about the
runtimes or the modular layout stays, unweakened.

### 4.4 Agent version 1.29.0
`EightWestAgent.csproj`, `Worker.Version`, `Product.wxs`, the harness assertion, and the six repo
guards that pin the version. Nothing else in `agent/EightWestAgent/*.cs` changes in S3 unless a
test in section 5 proves a defect; then stop and report it instead of fixing it in place
(`Updater.cs` and `WindowsPackageUpdate.cs` are another lead's files).

`tests/repo/phase6_1c_isolation.test.js` is hash-pinned by `westy_s3_registry.test.js` and
`westy_s4_autonomy.test.js`. Change only its version line, then move both digests and put this
comment above each, as S2 did: `// Agent 1.29.0 moved only the version pin. An agent release is the
only expected reason to move this digest.` (the first test hashes with CRLF normalised, the second
does not; compute each the way its test does).

### 4.5 Signing scripts and workflows
- `sign-release.yml`: builds the one package; the interlock checks the v2 catalog (schema, clean
  source at the expected commit, versions, `features.included`, the three hashes, the module list
  against both `runtime.json` files and against the MSI's seal, size under 30,000,000, no payloads),
  runs `Test-MilepostMsi.ps1`, verifies the production signature, writes the evidence and uploads
  the MSI, its versioned copy, the catalog, the evidence and the receipts. Its safety rules
  (manual dispatch only, main tip only, environment, confirmation text) are untouched.
- `sign-private-acceptance.yml`, `New-PrivateAcceptanceReceipt.ps1`,
  `Test-PrivateAcceptanceCandidate.ps1` and their Pester tests model the core MSI instead of the
  1.26 Full MSI: the 12 files in File-table order, one cabinet, the stream list, and the closed
  table list extended with `CreateFolder`, `Wix4RemoveFolderEx` and whatever else the real core
  build emits (derive the list from the built MSI, do not guess). No Codex or Cua runtime proof,
  since neither is in the package. The candidate allowlist (`private-acceptance-allowlist.json`)
  is regenerated per candidate at release time and is not part of S3; say in the report what the
  release has to regenerate.
- `Test-AuthenticodeReadiness.ps1`, `Test-InstallerArchitecture.ps1`, `MilepostSigningPolicy` and
  its tests follow the new layout and names.

### 4.6 Third-party code that loads on the endpoint
- The build refuses a `SharpSnmpLib.dll` whose Authenticode status is not `Valid`, whose signer
  subject is not the one in decision 6, or that has no timestamp.
- The readiness job prints one line per PE inside the built core MSI (File table and Binary table,
  including WiX's own custom-action DLL): name, size, signature status, signer. A PE that is not
  validly signed fails the job unless it is first-party (signed later by the release) or named in
  an explicit list in the script with a one-line reason. Report what the inventory shows; do not
  sign or replace a third-party binary to make it pass.

### 4.7 Tests and CI wiring
Section 5. Existing job names in `windows-agent.yml` and `companion-launch.yml` are required
checks: do not rename, remove or reorder them. New work goes in as new steps or new jobs.
`Invoke-ModuleFetcherProductTest.ps1` reads the expected version from the built agent, not a
literal.

### 4.8 Documentation
`agent/signing/README.md` and any README section that describes Lite/Full/modular builds or the
`-Variant` parameter describe the one build instead. Do not write release records.

## 5. Acceptance criteria and the test that proves each

"Runner" is a GitHub-hosted Windows runner. Every product test starts from a clean machine check,
uses the local HTTPS test portal (`agent/installer/tests/module_test_portal.py`, extended as
needed), puts the enrollment key in through `msiexec ENROLLKEY=`, and leaves nothing behind.
Predecessor MSIs are rebuilt from git history as the upgrade test already does (never downloaded):
N is `git archive bc82f05dd94d3f5aa2814bf70a55d3de09a538a1 -- agent`.

| # | Must be true | Proof |
|---|---|---|
| A1 | The core MSI has exactly the contents and seal of section 3 and is under 30,000,000 bytes | `Test-MilepostMsi.ps1` on every build; size gate also in the build and the release interlock; the readiness job prints the byte size |
| A2 | Components shared with N are identical; only the two runtime components are gone | A static comparison of the Component, Directory, ServiceInstall, ServiceControl, Registry and Upgrade tables of N's Full MSI and the core MSI, failing on any other difference |
| A3 | Fresh install on a clean runner: the device enrolls and heartbeats first, then RustDesk is installed from the bundled installer, then both modules are fetched and both runtimes start from the store | Product test with the **real** RustDesk 1.4.8 installer: the test portal's ledger shows enroll and the first heartbeat before any RustDesk installer process starts and before the first module request; a later heartbeat reports RustDesk installed with an id; both modules reach `ready`; the terminal runtime and Cua pass their runtime checks from the store path. Runs on `windows-2022` and on `windows-latest`. Prints the wall time of `msiexec` and the time from start to first heartbeat |
| A4 | A blocked RustDesk never stops the device from showing up | Same test, second pass with a bundled installer the agent refuses (the existing inert fixture): enroll, heartbeats and module fetch proceed; RustDesk reports its failure state |
| A5 | With no bundled copy, a refused store or a tampered module leaves the service healthy and nothing runs | The S2 scenarios re-pointed at core: tampered module gives `failed`/`hash_mismatch`; unusual owner, junction or Users-modify gives `blocked`/`store_acl`; in both the terminal reports unsupported, nothing is launched, heartbeats continue |
| A6 | Uninstall leaves no tree: `Agent\` (with `Runtime`, `Cua`, `Westy`, `modules`) and an empty `8 West IT` are gone; an unrelated file a tester put in `8 West IT` stays | Product test, as S2's step 5, on core |
| A7 | **N upgrades itself to core through its own updater.** N (Full, built from bc82f05d) is installed, enrolled, has adopted both runtimes. The test portal then advertises a v2 directive built per 3.3 from the real catalog, for a core MSI signed with a disposable self-signed certificate that is trusted only for this test and removed in a `finally`. Afterwards: the service is 1.29.0; the agent id, token and registry key are the ones from before, and the portal saw **no** second enroll; the state file kept its identity fields; both store files are the same NTFS file ids as before, with their pinned size and hash; **no module download was requested**; `Runtime\codex.exe` and `Cua\cua-driver.exe` are gone and the four licence files are present; both runtimes start from the store; no restart was requested | New upgrade test on the runner. This is the "N to N+1 upgrade test" the release order depends on |
| A8 | N refuses a core package whose seal does not match its directive, and stays healthy on N | Same fixture, with an MSI whose `MP_PACKAGE_MODULES` differs from the directive (re-signed with the test certificate): no install is started, the service stays 1.28.0 and keeps heartbeating |
| A9 | `msiexec` major upgrade N (Full) to core, with a live terminal runtime and the Companion running, returns 0 (not 3010) and gives the A7 end state | Upgrade test, replacing the stand-in section |
| A10 | N (Lite) to core: `rustdesk-setup.exe` arrives; a RustDesk that is already installed and healthy is not installed again | Upgrade test for the file; an agent harness test for the "not again" decision if the runner cannot hold a real RustDesk across the upgrade (say which was done) |
| A11 | A core install that fails part-way rolls back to a complete, working N: bundled runtimes back with their pinned hashes, service running, identity unchanged | Forced-rollback test (`New-ForcedRollbackProduct.ps1` pattern) |
| A12 | Older agents taken straight to core by hand (1.26.3, and the x86 1.21.0 chain) keep identity; bundled runtime names are gone; modules report not-ready states and are fetched; the service stays healthy | The existing cross-architecture chain, ending on core, with its "bundled runtime present after upgrade" assertions turned into "absent, store state reported" |
| A13 | The release interlock accepts a correct build and refuses each of: wrong schema, a module pin that differs from `runtime.json`, a payload, 30,000,000 bytes or more, a seal that differs from the catalog | Tests of the interlock logic that run in CI without production signing (move the logic into a script the workflow calls if that is what makes it testable) |
| A14 | The private-acceptance model accepts the CI-built, test-signed core MSI and refuses one with an extra table or an extra file | Pester, wired into the readiness job |
| A15 | Every PE in the core MSI is accounted for (4.6) | Readiness job |
| A16 | Nothing else regressed | `node --test "tests/repo/*.test.js"`; the agent harness; all existing jobs of Milepost CI, the Windows agent workflow and the Companion launch workflow green on the pull request; the portal's hermetic and MySQL suites unchanged and green (the lead runs these on the lab) |

Rules for the tests:
- A rewritten guard must still fail when the thing it protects regresses. List every guard you
  changed and what it pins now. No assertion is replaced by a looser pattern to make it pass.
- No test may pass by skipping. A scenario that cannot run on a hosted runner is reported as not
  proven, with the reason, never marked green.
- Job time: keep each Windows job under 45 minutes. Predecessor builds may use a lower cabinet
  compression level; the core build under test uses the release settings.

## 6. What can go wrong, and what catches it

| Risk | Caught by |
|---|---|
| The seal or catalog is off by one field and every N in the fleet refuses N+1 | A7 (N's own code, real MSI), A8 |
| A component GUID or key path moves; the upgrade leaves two copies or removes the service | A2, A9 |
| The upgrade drops the hard-linked store and every computer downloads 362 MB | A7, A9 (file ids, no module request) |
| The upgrade asks for a restart because a runtime or the Companion holds a file | A9 |
| A failed upgrade leaves a computer with no runtime | A11 |
| RustDesk blocked by antivirus keeps the device offline | A3 ordering, A4 |
| The package grows past the gate unnoticed | A1 in three places |
| The runtimes arrive without their licences | A1 (four licence files) |
| Smart App Control refuses an unsigned DLL | A15, the `SharpSnmpLib.dll` publisher pin |
| A computer on N whose store is `blocked` loses Westy and the terminal on N+1 | Not a code fix: the coordinator checks `agents.modules_json` for `blocked` before N+1 rolls out (S2 hand-over) |
| A build of N is needed after this merges | Release note in section 9 |

## 7. Left alone on purpose

- The service is still `Vital` with a waited start, so a service that cannot start still rolls the
  install back (Error 1920). With a 26 MB package this is much less likely; revisit with S1's
  numbers.
- `CloseCompanionBeforeCost` still runs the agent EXE from the Binary table during install.
- Uninstalling the agent does not uninstall RustDesk (today's behaviour).

## 8. For S4 (portal) and S5

S4 must teach the portal the v2 catalog and the `core` variant: `portal/lib/windows_package.php`
(`mp_wp_modules`, the layout and variant loops, the 25 MB gate), `portal/lib/update.php` and
`portal/public/api/agent_update.php` (the directive of 3.3, gated on `modules_v1`),
`portal/lib/installer_delivery.php` (`id_validate_evidence_record` accepts `core`),
`portal/public/installer_manifest.php`, `portal/public/download.php` (the Lite/Full choice goes),
`portal/resources/immutable_installer_bootstrap.ps1` (its layout and property checks know
`core-v2` and `MP_PACKAGE_MODULES`), `portal/cron/installer_drift_check.php`, and
`config.sample.php` (`agent_update.variant`, `expected_sha256`). Keep advertising the directive
steadily (S2 review follow-up b). S5 adds its `OriginalDatabase` registry row to the core
`Product.wxs`.

## 9. Release notes for the coordinator

- **Sign 1.28.0 (N) before this merges.** `sign-release.yml` signs only the tip of `main`; after
  this slice `main` builds 1.29.0 core only. A later rebuild of N comes from a branch at bc82f05d.
- Nothing in S3 is deployed: no portal change, no migration, no config key. The package cannot be
  served until S4 is live.
- N+1 keeps N's runtime pins, so an upgraded computer downloads only the core MSI.
- **Do not sign 1.29.0 until both S3 and S6 are merged** (coordinator, 2026-12-02). S6 raises the
  size cap in the 1.29.0 validator; a 1.29.0 signed from S3 alone would carry the old cap.
- **Size.** The core MSI measures about 29.2 MB (the RustDesk installer is 24.5 MB and does not
  compress), not the 26 MB first estimated. Agent 1.28.0 refuses a core package of 30,000,000
  bytes or more, so the build, the validator and the release interlock all hold the signed MSI
  under that number, with about 0.8 MB to spare. From 1.29.0 the agent accepts up to S6's new
  cap; the build and catalog gates stay at 30,000,000 for as long as 1.28.0 agents must be able
  to upgrade, and the portal's own size checks (S4) must use the same numbers.
- Before rolling out N+1, look for `blocked` module rows (S2 hand-over, item 6).
- The next private-acceptance candidate needs its allowlist regenerated for the core MSI.
- AV submissions for the release: `agent-template-core-v1.29.0.msi`, `EightWestAgent.exe`,
  `WestyDesktop.exe`.
- Help articles: none change with S3 alone. When the package is served (S4/S5): the install steps,
  the AV exclusions page, and wherever the Lite/Full choice is described.
