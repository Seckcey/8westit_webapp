# Agent install overhaul, slice S4: the portal offers and serves the core package

Status: spec for the build. Part of [the slice map](AGENT_INSTALL_OVERHAUL_SLICES.md) (3.2, 3.5).
Builds on [S2 modules](AGENT_INSTALL_S2_MODULES.md) and [S3 core MSI](AGENT_INSTALL_S3_CORE_MSI.md)
(3.2 seal, 3.3 catalog and directive).

## 1. What this slice does

Agent 1.28.0 (N) can update itself to the core package 1.29.0 (N+1), but the portal cannot offer
it yet: it knows one catalog (`milepost.windows-packages.v1`) with Lite/Full packages. S4 adds a
second, separate publication, the v2 catalog with one `core` package, and offers it only to
computers that can take it. Everything that is live today keeps working unchanged.

## 2. Decisions

1. **Two publications side by side.** The v1 pin (`installer_delivery.package_catalog_sha256`,
   `agent_update.target_version`) keeps its meaning and its code path. The core publication has
   its own pin and its own target. With no core keys in `config.php` the portal offers exactly
   what it offers today.
2. **Who is on the core track.** A Windows computer whose reported agent version is 1.28.0 or
   later and whose stored capabilities include `modules_v1`, while the core track is switched on
   (`agent_update.core_target_version` is not empty). Such a computer is offered the core package
   or nothing; it never falls back to a v1 package. Every other computer takes today's path.
3. **The core track fails closed.** A missing or wrong pin, a catalog that does not validate, a
   missing or different MSI, a missing module file, or a package too big for that agent means no
   directive for core-track computers, and nothing else is offered in its place.
4. **Sizes are the agent's.** 1.28.0 accepts a core package under 30,000,000 bytes; 1.29.0 and
   later accept under 60,000,000 (S6). The portal uses the same two numbers and the same strict
   comparison, chosen by the version the computer reports.
5. **No core offer to a computer that reports a blocked module folder.** On N+1 such a computer
   would have no runtime. The offer needs the computer's stored module report to be present and
   to contain no `blocked` row. The report tool (4.6) lists these computers.
6. **The directive is still withheld while a job is running** (`agent_update_resolve_current`,
   unchanged). 1.28.0 applies a directive as soon as it has one, so the portal cannot both show
   it and defer it. This is harmless for 1.28.0 to 1.29.0 because both carry the same runtime
   pins. Apart from that, the offer depends only on stored facts, so it does not come and go.
7. **Setup links (`.cmd`) keep installing from the v1 catalog in this slice.** The bootstrap script
   travels inside each downloaded `.cmd`; old copies refuse a core manifest in eight places. A new
   computer installs N from v1 and updates to core on a later check-in. Serving core to new
   installs is S5's direct MSI download. So S4 does not change `installer_delivery.php`,
   `installer_manifest.php`, `installer_artifact.php`, `download.php`, `installer_funnel.php` or
   `immutable_installer_bootstrap.ps1`. (Coordinator to confirm; see section 8.)
8. **The retired Lite/Full records stay** in `agent/signing/signing-manifest.json`:
   `id_manifest_installer_record` and two tests still read them to serve v1.
9. **No migration, no feature switch.** Publishing is the two config keys below.

## 3. Contracts

### 3.1 Config (both optional; absent means today's behaviour)

| Key | Meaning |
|---|---|
| `installer_delivery.core_catalog_sha256` | SHA-256 (64 lower-case hex) of `APP_ROOT/installers/windows-package-catalog-v2.json`. The trust anchor for the core package. |
| `agent_update.core_target_version` | The core version computers on the core track move to, for example `1.29.0`. Empty or absent: the core track is off. Must equal the catalog's `versions.agent`. |

`agent_update.enabled`, `fleet_wide`, per-computer holds and the per-computer one-release
selection apply to the core track exactly as they do to v1. In canary mode
(`fleet_wide => false`) the per-computer selection must equal the core target.

### 3.2 Files on the server (placed by the operator, never by `deploy.sh`)

```
APP_ROOT/installers/windows-package-catalog-v2.json
APP_ROOT/installers/packages/<source_commit>/core/agent-template-core.msi
APP_ROOT/installers/modules/execution/<sha256>/codex.exe          (S2 layout, unchanged)
APP_ROOT/installers/modules/computer_use/<sha256>/cua-driver.exe  (S2 layout, unchanged)
```

### 3.3 Catalog v2 as the portal accepts it

The shape in S3 spec 3.3. The portal requires, and refuses the catalog otherwise:

- top-level keys exactly `schema`, `source_commit`, `source_clean`, `versions`, `features`,
  `modules`, `packages`; `schema` is `milepost.windows-packages.v2`; `source_clean` is `true`;
  `source_commit` is 40 lower-case hex;
- `versions` keys exactly `agent`, `msi`, `companion`; `msi` is `agent` + `.0`; `agent` is at
  least 1.29.0;
- `features` keys exactly `included`, `agent_exe_sha256`, `companion_exe_sha256`,
  `source_inventory_sha256`; `included` is exactly `["agent","companion","remote"]`;
- `modules` is exactly two rows, `execution` then `computer_use`, each with keys exactly `name`,
  `version`, `bytes`, `sha256` (version a non-empty string of at most 32 characters, bytes a
  positive integer, sha256 64 lower-case hex);
- `packages` has exactly one key, `core`, with keys exactly `filename`, `bytes`, `sha256`,
  `payloads`, `signature`; `filename` is `agent-template-core.msi`; `payloads` is `[]`; `bytes`
  is a positive integer under 60,000,000; the signature block passes the same checks as v1
  (status `Valid`, SHA256, timestamp present, subject contains the configured publisher,
  thumbprint in the configured allow-list), and the same `installer_delivery` signing policy
  must be configured.

### 3.4 The core directive (what 1.28.0 validates; `WindowsPackageUpdate.Validate` at bc82f05d)

```json
{ "target_version": "<versions.agent>",
  "url": "<base_url>/api/agent_update.php?catalog=<catalog sha256>&layout=core&variant=core&module=core",
  "sha256": "<packages.core.sha256>",
  "variant": "core",
  "package": { "schema": "milepost.windows-packages.v2", "catalog_sha256": "…", "source_commit": "…",
               "layout": "core", "variant": "core", "versions": {…}, "features": {…},
               "bytes": 0, "modules": [ … ], "payloads": [] },
  "authenticode": { "required": true, "expected_publisher": "…", "allowed_thumbprints": ["…"] } }
```

`package` has exactly those ten keys. `versions`, `features` and `modules` are the catalog's,
unchanged. The frozen 1.28.0 code is the judge; if this section and that code disagree, the code
wins and this section is corrected.

The frozen reader additionally parses the agent version as three nonnegative Int32 components.
`ModulePins.FromDirective` requires a three-part numeric module version of at most 32 characters
and at most 536,870,912 bytes per module. A module with the same version as a predecessor's
compiled pin must have that pin's exact size and SHA-256. N and the S6 reader share both pins.
An empty JSON object cannot stand in for an empty list.

### 3.5 Offer order for a core-track computer

After the unchanged common gates (not held, Windows, `agent_update.enabled`):

1. canary mode: the computer's selection equals the core target, else nothing;
2. the core target is strictly newer than the reported version, else nothing;
3. the stored module report is a nonempty list with no `blocked` row, else nothing;
4. the pinned catalog loads and validates, and its `versions.agent` equals the core target;
5. `packages.core.bytes` is under 30,000,000 when the reported version is below 1.29.0, and under
   60,000,000 otherwise;
6. the MSI on disk has the pinned size and SHA-256 (same no-symlink rules as v1);
7. each catalog module file exists as a regular file of the pinned size at its S2 path (size
   only here; the drift check hashes it);
8. the directive of 3.4.

Any failure from step 4 on gives no directive. Nothing in this order reads a request parameter.

### 3.6 Download

`GET /api/agent_update.php?catalog=<64 hex>&layout=core&variant=core&module=core` with the agent's
bearer token. Served only when the computer's current directive (resolved again, with holds and
the running-job rule) is the core directive for that exact catalog; the query must have exactly
those four keys; the bytes come from the verified open file; the directive is resolved once more
before the first byte, as v1 does. Anything else is the same generic 404. One `agent_update`
audit row per served download (`variant=core version=<target>`). Requests for `lite` or `full`
behave exactly as today, including for a computer whose current directive is core (404).

## 4. Work, by area

### 4.1 `portal/lib/windows_package.php`
Add the v2 functions beside the v1 ones (load by pin, validate per 3.3, package, wire per 3.4,
exact-query match, verified open under `installers/packages/<commit>/core/`, module file check,
drift findings). Do not change the behaviour of any existing `mp_wp_*` function: v1 callers
(`installer_manifest.php`, `installer_artifact.php`, the v1 branch of `update.php` and
`agent_update.php`, the drift check, existing tests) must see identical results. The two size
numbers are named constants next to `MP_WP_CLIENT_VERSION`, with the minimum core predecessor
`1.28.0`.

### 4.2 `portal/lib/update.php`
One new pure function decides the core track for a row: not on the core track (null), or a
result with the directive (or none) and a reason slug from a fixed list (`offer`,
`not_selected`, `no_newer`, `modules_unreported`, `modules_blocked`, `package_unavailable`,
`too_large`). `resolve_agent_update()` calls it right after the `enabled` gate and returns its
directive when the row is on the core track. **The rest of `resolve_agent_update()` is not
edited**: same statements, same order. Exceptions never escape; a failure is
`package_unavailable`. Update the docblock.

### 4.3 `portal/public/api/agent_update.php`
The core request of 3.6 as its own early branch. The existing variant, package and legacy
branches keep their behaviour.

### 4.4 `portal/lib/update_policy.php` and `portal/public/agent.php`
`agent_update_change(..., 'target')` selects the core target for a core-track computer (same
conditions otherwise), so canary mode can reach core. The computer page shows the target that
applies to that computer. No other change in either file. `agent_update_resolve_current` is not
edited.

### 4.5 Drift check: `portal/cron/installer_drift_check.php`, `portal/lib/agent_modules.php`
When the core pin key is present: catalog unavailable; enabled core target differs from the
catalog; core MSI missing or different; core MSI is 30,000,000 bytes or more (cannot go to
1.28.0); a catalog module file missing, wrong size or wrong hash. Reported the way package
findings are reported today. With no core pin key the cron's output is unchanged. The existing
"every file under `installers/modules` hashes to its folder name" check stays.

### 4.6 Report tool: `portal/cron/agent_update_report.php` (new, CLI only, read-only)
For the operator on the server. It runs only `SELECT`s, takes no locks, writes nothing, and
refuses to run from the web. It follows the tenant-boundary pattern the other fleet crons use.
Output (plain text; `--json` for the same data):
- the update settings with no secret (enabled, both targets, canary or automatic, the first 12
  hex of each pin);
- for every Windows computer that is not archived: tenant id, agent id, reported version, track
  (`core` or `v1`), what the resolver would offer now (target or none) and the reason slug for
  core-track rows. It uses the same pure functions as the heartbeat. It does not apply the
  running-job rule and says so in its header;
- totals per track, target and reason;
- module report: totals per module and state, then one line per computer with a `blocked` or
  `failed` module (tenant id, agent id, computer name, version, module, state, error slug, last
  seen).
Run before and after a deploy, the offer lines must be identical while the core keys are absent.

### 4.7 `portal/config/config.sample.php`
Document the two keys under their blocks, in the file's style, including the 30,000,000 /
60,000,000 rule and that removing `core_target_version` stops core offers at once. S6 (PR 1052)
adds an unrelated `enroll_refusals` block to this file; do not touch that area.

### 4.8 Tests
- `portal/tests/agent_update_core_test.php` (no database): the catalog validator (one failing
  case per rule in 3.3), the directive against 3.4 key by key, every step of 3.5 with a row that
  fails only that step, both size limits at the boundary (29,999,999, 30,000,000, 59,999,999,
  60,000,000) for 1.28.0 and 1.29.0, a broken core publication giving nothing while v1 stays
  valid, and v1 rows (below 1.28.0, or without `modules_v1`) getting exactly the v1 result with
  and without core keys. A `--dump-matrix` mode prints the directive for a fixed table of rows
  under a fixed v1-only config as JSON, so the lead can run it on this branch and on `main` and
  compare.
- `portal/tests/agent_update_core_mysql_test.php` (MySQL, through the real endpoints the way
  `agent_modules_mysql_test.php` and the installer tests do): a 1.28.0 computer with `modules_v1`
  and a ready module report gets the core directive from `heartbeat.php`; the download returns
  the exact bytes; wrong, extra or missing query keys, a v1 request, a held computer, a running
  job, a different token and a changed pin all give 404 and no bytes; a 1.27.x computer in the
  same database gets the v1 directive; canary selection through `agent_update_change`; the
  report tool's output for that database; the drift findings.
- `portal/tests/core_directive_cli.php` (test tool): given an installers tree laid out as 3.2, a
  base URL and a reported version, prints the directive that the real `resolve_agent_update()`
  returns for a core-track row. No database.
- Windows runner (`agent/installer/tests`, `windows-agent.yml` add-only): after the core MSI and
  catalog are built, lay them out as 3.2, run the tool above with PHP on the runner, and
  (a) have the frozen 1.28.0 validator accept that directive
  (`Test-PredecessorCoreDirective.ps1`), and (b) in the existing Updater scenario hand 1.28.0 that
  directive instead of the one the test portal builds. The test portal still serves the bytes.
  If PHP is not on the runner image the step fails with that message; it is not skipped.
- Repo guards for whatever they pin; `ImmutableInstallerBootstrap.Tests.ps1` and the bootstrap are
  untouched.

### 4.9 Documentation
`docs/AGENT_AUTOMATIC_UPDATES.md` (the two tracks, the keys, the report tool, how to stop);
this spec's section 7 kept current.

## 5. Acceptance criteria

| # | Criterion | Proof |
|---|---|---|
| B1 | With no core keys, every directive is identical to `main` at 284162e3 | matrix dump compared across the two commits (lab); hermetic v1 cases |
| B2 | A 1.28.0 computer with `modules_v1`, a clean module report and a valid core publication gets the directive of 3.4 | hermetic, MySQL |
| B3 | Frozen 1.28.0 accepts the directive produced by the real resolver from the real built catalog, and updates itself to core with it | Windows runner |
| B4 | A computer below 1.28.0, or without `modules_v1`, never gets a core directive, whatever is configured | hermetic, MySQL |
| B5 | Each failing step of 3.5 gives no directive and no v1 fallback | hermetic |
| B6 | Size limits match the agent's, per reported version | hermetic boundaries |
| B7 | The download serves exact bytes only to the computer whose current directive is that core package; every other request is a 404 | MySQL |
| B8 | Holds, the kill switch, canary selection and the running-job rule apply to core | MySQL |
| B9 | Drift check reports each core and module fault; silent when the core pin is absent | MySQL or hermetic |
| B10 | The report tool is read-only, CLI only, and lists blocked and failed modules | MySQL |
| B11 | PHP suite, MySQL suite, repo guards and the Windows jobs pass | CI, lab |

## 6. What can go wrong, and what catches it

| Risk | Caught by |
|---|---|
| Deploying S4 changes an offer on the live fleet | Decision 1; B1; the report tool before and after the deploy |
| A computer that cannot run core is offered it | Decisions 2 and 5; B4; the agent's own prefetch rule |
| A swapped file or catalog on the server | config pins; size and SHA-256 at offer and at download; drift check |
| Core offered to 1.28.0 above its size limit (agent would refuse, forever) | B6; drift finding at 30,000,000 |
| A request parameter chooses a file | 3.6; exact-query match; paths built only from the pinned catalog |
| Module files not published when core rolls out | 3.5 step 7; drift check |

## 7. Release steps (for the coordinator)

1. Leave both core keys absent. Copy the reviewed `portal/cron/agent_update_report.php` to a
   private directory as `agent_update_report.php`. Run both captures as `eightwest-milepost`
   from that directory. Before deploying, use the current portal libraries.

   ```sh
   umask 077
   /usr/bin/php ./agent_update_report.php --app-root=/srv/8west/apps/milepost/current > before.report &&
       awk '/^offer /' before.report > before.offers
   ```

   Deploy S4 with `deploy.sh` (no migration). Run the installed report and compare. Devices
   with the same stored facts must have identical offer lines.

   ```sh
   umask 077
   /usr/bin/php /srv/8west/apps/milepost/current/cron/agent_update_report.php > after.report &&
       awk '/^offer /' after.report > after.offers &&
       diff -u before.offers after.offers
   ```

   The lab can also compare `php portal/tests/agent_update_core_test.php --dump-matrix` with
   the same command followed by the path to a clean 284162e3 checkout's `portal` directory.
2. Publish the two module files (S2 layout) and check the drift cron is quiet.
3. Later, for the N+1 rollout (Frank's approval): place the v2 catalog and the signed core MSI as
   in 3.2, set `installer_delivery.core_catalog_sha256`, run the drift check, read the module
   section of the report for `blocked` rows, then set `agent_update.core_target_version`.
4. **Release rule: no runtime pin change yet.** The portal withholds the directive while a job
   is running (decision 6), and 1.28.0 and 1.29.0 drop their prefetch plan when a check-in carries
   no directive. That is harmless only while the offered package has the same runtime pins as the
   agent that receives it. Do not publish a core package with a changed Codex or Cua pin until
   the agent keeps its plan and files for a grace period when the directive is missing.
5. Stop: remove `agent_update.core_target_version` (core offers stop on the next check-in), or
   `agent_update.enabled => false` for everything. Code rollback: `deploy.sh --rollback`.

## 8. Left alone on purpose, and open points

- Setup-link (`.cmd`) installs stay on v1 until S5 (decision 7). If the coordinator wants `.cmd`
  installs to receive core in S4, that is a second work package (manifest version `packages=2`,
  the bootstrap's eight checks, `installer_artifact.php`, `installer_funnel.php`, evidence).
- `noc.php`, `westy_hardware_contract.php` and `compliance.php` still read the single global
  target; with the core track on they show N as the target. Follow-up.
- The trust findings on the update path from the S2 review (publisher and thumbprints come from
  the directive they verify) are S6/S7 work.
- Steady advertising across a running job at the first runtime-pin change needs an agent-side
  grace period; not solvable in the portal for 1.28.0.
