# Windows customer package delivery

This source change separates large Windows installer media while preserving the installed Agent,
Westy Companion and included execution runtime. It does not publish a release or change fleet
selection, enrollment ownership, paid entitlements, customer identity, or runtime control policy.

> **From agent 1.29.0 this describes the past.** The build now makes one package, the core MSI
> (`agent-template-core.msi`: agent, Westy Companion and the RustDesk installer). The Lite/Full
> variants, the embedded/modular layouts, the external cabinets and the `-Variant` and
> `-PackageLayout` parameters are gone, and the Codex and Cua runtimes are fetched by the enrolled
> agent as modules. The current contract is in
> [the S3 core MSI design](design/AGENT_INSTALL_S3_CORE_MSI.md) and
> [the install overhaul slices](design/AGENT_INSTALL_OVERHAUL_SLICES.md). The rest of this page is
> kept for the 1.26 to 1.28 packages that are still installed in the field.

**Current published checkpoint (October 11, 2026 Pacific):** the
normal 1.26.21 release was published at 17:14:07 Pacific with frozen native source `ede94f2`,
Agent 1.26.21 / Companion 0.1.17, normal signing `38183099769`, catalog `0ef6610…` and
configuration `e4060b9…`.
The serving check passed at 17:14:37. Portal runtime `40473617` and real-time `2b71fb0` remain
unchanged; fleet-wide rollout remains disabled. Both real customer delivery paths remain unperformed.
Frankie's browser/Notepad failures predate publication; no 1.26.21 installation was observed.
Finish this release and stop; no further Cua diagnosis, implementation or retest is assigned this round.
Later documentation commits do not change the frozen native identity.

**Historical published checkpoint (October 11, 2026 Pacific):** the
normal 1.26.20 release retains source
`2b71fb0`, Agent 1.26.20 / Companion 0.1.16 and its original publication/acceptance evidence.
The published 1.26.21 package retains Cua 0.34.0 and executor 0.160.1; physical acceptance remains open.

**Historical published checkpoint (October 10, 2026 Pacific):** the
normal 1.26.19 release
has final source `b2c3009`, signed catalog/media, actual publication and serving verification.
Fleet-wide rollout remains disabled for the temporary Frankie test phase. Both real customer paths
still need Frankie-initiated acceptance; the unsigned measurements below are historical engineering evidence.

## Original 1.26.19 design identity and dependencies

The original modular release versions were Agent **1.26.19**, MSI **1.26.19.0**, and Companion **0.1.15**. The Companion
patch accounts for the running-version label in PR #691, including its screen-reader version text,
at native source head `0264ad3a6cbfeac648111b8607d5644cbe563983` (CompanionWindow blob
`afdc975a3445a7798c08a7bf0c40a469d5538e15`). The final reviewed source used for signing must contain
both that change and this packaging change. This packaging branch does not copy or edit the label.
The pinned upstream execution runtime remains Codex **0.160.1**, byte-for-byte unchanged.

One build produces all four media choices from the same frozen source and signed native binaries.
`windows-package-catalog.json` records the full source commit, whether the source is clean, all four
versions, executable SHA-256 hashes, and a hash of tracked Agent/portal source inventory. These
records identify source and bytes; they do not prove deployed backend identity, working providers,
employee authorization, or customer acceptance. MP647 employee authorization/filtering and the
SH193/ID154 dependencies remain separate integration and live acceptance gates.

The catalog's included feature set is `agent`, `westy`, `execution`. Both Lite and Full keep those
features. Full additionally carries the existing RustDesk installer; Lite retains its existing
on-demand remote setup behavior. `bundle_rustdesk` is a delivery choice, not a paid entitlement.
Bitdefender ordering/licensing/provider authorization stays in its existing separate workflow.
This change does not introduce a paid-module store or silently remove included tools.

## What is downloaded

| Choice | Core MSI | Additional media |
| --- | --- | --- |
| Modular Lite | Agent + Westy + existing install/configuration actions | `milepost-execution.cab` |
| Modular Full | Same core | `milepost-execution.cab`, `milepost-remote.cab` |
| Embedded Lite | Complete included feature set | None |
| Embedded Full | Complete included feature set plus remote installer | None |

The modular core must be **less than 25,000,000 bytes**, checked on the actual MSI. The separately
downloaded modules still consume network/disk space. The complete installation is not under 25 MB.

An unsigned build on 2026-10-10 from clean source
`35065eee4e86c5e1ca413b2dd4cd862884029163` measured the following. The actual MSI Upgrade/action
sequence, Media/File/component mappings and sealed source/version/feature/payload properties passed
inspection for all four choices. These are engineering measurements before PR #691 integration,
not signed customer artifacts or release hashes:

| Artifact | Bytes |
| --- | ---: |
| Modular Lite core | 4,530,176 |
| Modular Full core | 4,530,176 |
| Execution cabinet | 88,295,129 |
| Full remote cabinet | 23,956,678 |
| Embedded Lite bridge | 92,905,472 |
| Embedded Full bridge | 116,883,456 |

Final signed sizes and hashes must come from the final build catalog and signing receipts. Signing
changes MSI/executable bytes, so a development hash cannot be promoted as a release hash.
The unsigned measurement catalog SHA-256 is
`c5d10daf64e74e944e1210f5a1ea769173b8bee501d7e800340e4090b57560fc`; each signature status is
`NotSigned` and serving rejects it. Subsequent comment/documentation changes do not claim a new
binary measurement, and source-only version labels do not prove the Companion label was installed.

## Compatibility and one installation transaction

The published 1.26.21 Windows package source includes automatic Companion close in the common MSI, covering
both the immutable customer bootstrap and already-installed endpoint updater. The MSI embeds the
same incoming Agent executable used in its installed payload; the validator compares their actual
bytes. A checked synchronous deferred SYSTEM action runs at sequence 1510. An explicit early
`InstallExecute` at 1511 executes that close action before `RemoveExistingProducts` at 1512; component,
service and file operations follow, and normal `InstallFinalize` executes the remaining script. The
`MajorUpgrade` schedule is therefore `afterInstallExecute`, with the execute action deliberately early.
Merely queuing a deferred action before removal would not establish close-before-removal behavior.

The published sequence above still checks files in use at `InstallValidate` 1400 before its close
action. Offline inspection of the signed 1.26.21 media confirms that order and actual Companion
0.1.17.0 payload metadata/bytes. This is a source sequencing gap; without an endpoint installer receipt
it is not a demonstrated diagnosis of the laptop that remained on 0.1.16.

The source correction adds checked synchronous immediate Binary EXE action `CloseCompanionBeforeCost`
at 790, before `CostInitialize`, `FileCost`, `CostFinalize` and `InstallValidate`. It performs only graceful
lifecycle handling under actual existing caller authority, using the fixed MSI-extracted image and
exact retained target token. It adds no NoImpersonate flag, SYSTEM-task registration, copied stage,
ACL/profile/privilege change or force termination in this early action. Existing deferred 1510/flush/
transactional removal and component/configuration preservation remain unchanged.

Windows image access and actor privileges must actually succeed. Exact ordinary callers handle their
own identity; SYSTEM and admitted elevated administrators use only supported exact-token delivery,
with any admin fallback restricted to the caller's session. All pre-cost helpers share one absolute
monotonic 45-second bound. Unknown children/image lifetime are reported truthfully; MSI owns its
temporary image after the action ends. No compiled check establishes installed acceptance.

The helper signals an available exact-process lifecycle event or invokes the legacy process's existing
ordinary-user tray Exit, waits for confirmed exit and rescans. Failed close stops this transaction before
removal; later transaction failure retains MSI rollback. A closed Companion remains closed after rollback
and can be reopened from Start or next logon. Profile, receipts and the existing component/configuration
preservation remain. No forced process termination or SYSTEM Companion launch is added.

Existing sequence evidence includes unsigned compiled MSI order/type/embedded-helper provenance,
hosted compile-only maintenance fixtures and owned source fixtures. Signed 1.26.21 media and serving
are now recorded above. The fixture's actual SYSTEM-to-user delivery,
close-failure retention, later rollback/nested-uninstall results and signed installed legacy-to-new acceptance
remain **Not performed / Not tested** for Frankie's post-release acceptance under the current release plan.
Original cross-architecture rollback, signing, provenance and normal CI gates remain in force.
The frozen 1.26.20 receipt above remains historical and unchanged.

Updater scheduling is not completed replacement. The detached Windows updater preserves an atomic,
protected numeric MSI receipt for each actual target/attempt; exit 0, restart-required 3010, failure and
unknown are distinct. Existing receipts are retained. These results and signed package provenance
do not prove a loaded Companion version or that a particular customer's files were replaced.

Previously installed agents understand only a single MSI download. When their reported version is
below 1.26.19, the existing authenticated update route selects the **embedded compatibility bridge**.
This necessary first upgrade is full-size; it must not be called modular or advertised as under 25 MB.
Agents implementing this contract (1.26.19 and later) prefetch modular media for a later, strictly
newer release. The existing target, hold, canary/fleet, busy-work and retry rules still apply.

A fresh package-creator bootstrap requests `installer_manifest.php?packages=1` and receives modular
media. Previously downloaded bootstraps without that capability flag receive the embedded bridge.
Both routes resolve the same operator-pinned catalog and the variant authorized for the enrollment
or update. The native Linux/macOS update route is unchanged.

The bootstrap and capable updater fetch **every required cabinet before starting Windows Installer**.
They verify exact size, SHA-256, the MSI's trusted Authenticode signature/publisher/current certificate
pin, and metadata sealed inside that signed MSI. The seal binds payloads, source commit, features,
version labels, MSI ProductVersion and media layout. Cabinets do not gain trust from their filenames
or from a newly computed server digest. The existing signer is unchanged, and upstream executables
retain their original provenance rather than receiving a first-party signature.

This uses one MSI transaction with the existing component identities and configuration preservation.
There is no sequential collection of independently installed module products. `RemoveExistingProducts`
stays after `InstallInitialize`, so MSI can roll back old-product removal when the transaction fails.
`AllowSameVersionUpgrades="yes"` permits switching embedded/modular media of the final release
without intentionally stacking another registered product. The MSI validator checks the emitted
Upgrade table and action sequence as well as Media/File/component/feature mappings.

Windows Installer compares only the **first three** version components. Same-version replacement
therefore also permits replacement by a build differing only in the fourth component. Future code
releases must advance one of the first three Agent/MSI components; `.0` is not a code-release counter.
This MSI property does not establish source identity. All four final media must come from the same
frozen source/content catalog, and the routes must enforce that catalog/signature/digest binding.
The automatic updater still refuses equal or lower target versions.

Verified MSI and cabinets remain together in a protected, random per-catalog directory under
`%ProgramData%\8WestIT\InstallerCache`. The bootstrap promotes its staging directory atomically;
the updater creates a new confined directory. Downloads are not staged in a user's Downloads or
temporary directory. These verified sources are retained for repair/reconfiguration. Failed updater
prefetch files stay confined for diagnosis and existing backoff applies; no generic cache pruner is
added. MSI metadata checks and mocked flow tests are **not** proof of a successful installed upgrade,
repair, same-version replacement, or rollback on a customer computer.

The updater checks an existing cache's ownership, regular path and applicable/child-inherited mutation
grants **before** tightening the legacy vendor directory, then rechecks the chain afterward. A parent
DACL rewrite can propagate to unprotected children; a later check alone cannot prove the old cache
was never writable or revoke a previously opened handle. Vendor tightening preserves child files,
but inherited child ACLs can change. It does not promise unchanged descendant access. Actual acceptance
must verify Agent state/log access and the signed-in user's Companion path, as well as source retention.

Windows Installer does not automatically retrieve missing external cabinets for an MSI installed
from a local file. Prefetching beside the MSI is therefore required. See Microsoft's
[internet installation behavior](https://learn.microsoft.com/en-us/windows/win32/msi/downloading-an-installation-from-the-internet)
and WiX's [MajorUpgrade version semantics](https://docs.firegiant.com/wix/schema/wxs/majorupgrade/).

## Build and publication contract

The existing `agent/build-templates.ps1` accepts `-PackageLayout Embedded|Modular|Both`; default
`Embedded` preserves the established single-MSI build. A complete customer catalog requires
`-PackageLayout Both -Variant Both`. The existing signing owner supplies the normal approved signing
arguments. This worker does not invoke private signing or change signing policy/controller inputs.

Development measurement command (no signing or installation):

```powershell
./agent/build-templates.ps1 -PackageLayout Both -Variant Both -SigningMode None
```

The script archives outputs below `agent/dist/packages/<source-commit>/<layout>/<variant>/` before
building the next layout. It refuses to replace an existing release directory. The catalog sits at
`agent/dist/packages/<source-commit>/windows-package-catalog.json`. With `Both`, MSI signing receipts
are prefixed with their layout so one layout cannot overwrite another's receipt. Existing executable
receipts and signing calls retain their paths and behavior. No bytes are modified after MSI signing.

The existing manual `.github/workflows/sign-release.yml` is the normal customer signing lane. Its
build uses both layouts and both variants, then independently inspects all four archived MSIs and
their catalog: exact clean source, versions, native/runtime hashes, included features, payload sizes
and hashes, actual publisher/signature/timestamp evidence, MSI seals and the modular core size.
The existing signature verifier also checks both first-party executables and all four archived MSIs.
The bootstrap is imported only as a library for reading MSI properties; no enrollment or installation
runs during validation. The workflow's source approval, manual confirmation, signing environment,
OIDC, manifest policy and signing order remain unchanged.

After signing, the workflow copies the archived **embedded** pair back to the canonical template
filenames. The existing two-template validation, immutable-artifact evidence and upload therefore
continue to describe complete single-MSI compatibility bridges. These aliases are identical signed
copies; they are not modular cores. The uploaded workflow artifact also retains the complete
`agent/dist/packages/<source-commit>/` directory, including the catalog, all four MSIs and every
required cabinet, plus existing signing receipts. Summary digests use complete paths and byte counts
to distinguish each layout/variant. The catalog and cabinets are hash-bound records/media, not
individually Authenticode-signed artifacts. Workflow output still requires separate promotion and
both customer acceptance paths; it neither publishes a release nor changes rollout settings.

The separately authorized release executor must:

1. Freeze the fully integrated source, including PR #691, existing employee-access dependencies and
   all approved release changes. Record exact backend/native source identities and a verified rollback.
2. Build all four choices from that clean checkout with the approved signing owner. Inspect existing
   receipts, versions, feature/native hashes, actual sizes and trusted signatures. Do not use the
   unsigned development catalog; serving rejects dirty, unsigned, incomplete or policy-mismatched
   catalogs. Retain release evidence separately from runtime configuration.
3. Place immutable complete directories under `portal/installers/packages/<source-commit>/`, preserving
   `<layout>/<variant>/<filename>`. Publish the corresponding catalog as
   `portal/installers/windows-package-catalog.json`. Neither the web process nor consumers should
   mutate a published source directory. Never replace individual bytes beneath an existing identity.
   The dedicated `eightwest-milepost` runtime account must be able to traverse the package directories
   and read the catalog and media, while retaining no write access to those published files.
4. In the controlled promotion, set `installer_delivery.package_catalog_sha256` to the exact catalog
   SHA-256, retain complete Authenticode publisher/certificate pins and immutable delivery mode, and
   align `agent_update.target_version` with the catalog only within the separately approved rollout.
   The existing kill switch/hold/selection settings are not changed by source, CI or package creation.
   Absence of the catalog key preserves the old route; a configured invalid catalog never falls back
   to arbitrary templates. Old single-MSI pins/evidence remain necessary for an intentional legacy
   configuration rollback; do not regenerate them from whatever files happen to be present.
5. Run the existing read-only `portal/cron/installer_drift_check.php` on the actual serving release.
   With a catalog configured it checks all four sets, current signing policy and enabled update target
   through the same validators used for serving. Without it the old drift checks remain. No new timer,
   monitor, CI job or configuration mutation is installed by this change.

Manifest credentials remain in `Authorization: Milepost-Install`; enrolled-agent downloads retain
their bearer authentication. Queries contain only the exact noncredential catalog/layout/variant/
module selectors. They cannot supply arbitrary paths or URLs. Downloads use the original trusted
HTTPS origin without redirects, userinfo or fragments. The server hashes and streams the same open
file descriptor and rechecks current update authority or complete enrollment validity/ownership after
hashing. Generic refusals reveal no ticket, key or request-controlled error details.

## Validation and actual acceptance

Existing test coverage includes catalog/signature/pin/type/module/size rejection, stale selector and
cross-origin refusal, same-descriptor bytes, drift reporting, preserved update holds and compatibility
selection. The existing Agent harness adds eight pure package cases (931 total); CI retains its exact
count assertion. Existing bootstrap tests exercise complete module prefetch before one mocked MSI
call and refusal before install on a damaged cabinet. No standalone framework or job was added.

The bootstrap normalizes signed payload JSON after parsing so Windows PowerShell 5.1 checks both
Full cabinets separately. Regression coverage verifies the two-cabinet package and rejects a changed
second cabinet or a missing cabinet; the existing Windows workflow runs these tests in Windows
PowerShell 5.1. PowerShell 7 remains supported too.

The following retained acceptance requirements are unperformed; they are not another test
assignment at this release's stopping point. Acceptance requires Frankie to observe **both actual customer delivery paths**:

1. The real Milepost push/update path from the existing installation: preserve UID, customer and
   history; record the offered catalog/source, bridge versus modular selection, complete installed
   features, Agent/Companion versions, retained settings and a subsequent healthy check-in. A pre-19
   agent uses the documented full-size bridge. A manual downloaded MSI is not evidence for this path.
2. The actual package creator/customer download: verify the selected business and variant, the small
   modular core plus required cabinet downloads, trusted signatures, one complete install, correct
   Companion running-version label and enrollment/check-in. Include the relevant same-version
   bridge-to-modular case, repair/source retention and controlled rollback verification where required.
   Do not substitute a GitHub MSI or a source-only test for the customer-generated package.

Record both outcomes, including failures or unknown results, against the exact final signed catalog
and deployed backend release. Normal 1.26.21 signing, publication and serving are recorded above;
backend runtime identity, provider behavior and physical/customer checks retain their own evidence
boundaries. Customer acceptance remains open at the requested stopping point. This documentation
does not assign another test or reopen historical private signing policy.
