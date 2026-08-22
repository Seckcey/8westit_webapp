# Windows installer incident closeout — 2026-08-22

## Outcome

The fresh-Windows installation outage is closed. The corrected installer path is live on
`support.8westit.com`, and the source fix is merged to `main` through PR #383. A newly downloaded
installer now elevates through Windows, prepares protected storage, downloads the signed MSI, and keeps
any failure visible with a safe support code.

This closeout covers the Windows installer and the related managed-remote-support readiness work. It does
not authorize fleet-wide agent distribution; the existing client-by-client approval rule remains in force.

## Customer impact

On newly prepared laptops, the downloaded installer either closed immediately or stopped before it could
create `C:\ProgramData\8WestIT\InstallerCache`. Earlier messages collapsed different failures into exit
code `1`, then later into protected-cache code `213`, so the screen did not identify the failing operation.
No MSI was downloaded on these paths.

A separate symptom made manually installed RustDesk devices appear offline. A stock RustDesk installation
does not contain Milepost's managed private-relay settings. Milepost prepares and verifies those settings
only after the core agent is healthy; Remote In remains unavailable until that verification succeeds.

## Root cause

The outage was a chain, not one defect:

1. The original elevation handoff used a large encoded PowerShell command. Some fresh Windows or endpoint
   security configurations stopped it before the protected bootstrap could begin.
2. Failures before `InstallerCache` existed had no durable log and initially returned an undifferentiated
   code `1`.
3. Protected-cache recovery inspected the entire Windows uninstall registry. An unrelated protected or
   malformed OEM entry could abort recovery on a fresh laptop.
4. Recovery recognized only part of the safe empty-residue cases. A trusted-owner but noncanonical empty
   `8WestIT` directory could still fail.
5. All protected-storage operations initially collapsed to code `213`, hiding the exact failing step.

## Corrective changes

| Release | Change | Source result |
|---|---|---|
| PR #369 | Locked, digest-pinned elevation handoff; fresh RustDesk repair; current remote-readiness gate | merged as `698daba8` |
| PR #374 | Preserved RustDesk-owned configuration while managing only Milepost relay fields; v3 readiness contract | merged as `f86a133e` |
| PR #378 | Added a real elevated Windows test for protected ProgramData cache creation | merged as `adf69bb6` |
| PR #379 | Replaced encoded PowerShell with a quote-checked plain in-memory handoff; added codes 201–206 | merged as `fb47df90` |
| PR #381 | Added codes 211–213 for failures before protected logging | merged as `29cb095a` |
| PR #383 | Replaced the broad uninstall scan with exact UpgradeCode lookup; repaired bounded empty residue; added codes 221–239 | merged as `55ebf212` |

The final source change is commit `2dadd92`. The production-only overlay is commit `641dd6b`; it contains
the two reviewed deployable files from the final incident fix and preserves the prior protected production
baseline.

## Safety properties retained

- Nothing is downloaded or written before Windows administrator approval.
- The installer ticket and enrollment key never appear in command arguments, URLs, logs, or support codes.
- The generated payload is digest-bound across the administrator handoff.
- Empty-residue repair is exact, bounded, and non-recursive. It refuses to remove existing Milepost data.
- MSI discovery is limited to Milepost's exact Windows Installer UpgradeCode.
- The signed MSI is still verified before installation.
- RustDesk remains optional: remote-support failure cannot stop core Milepost monitoring.
- Remote In stays unavailable until the current device ID, service, private relay, and credential state are
  verified.

## Support-code map

After the closeout copy is reviewed and published, the customer sees a plain-English message first and a
secret-free support code second. The underlying numeric ranges are already live; this copy change gives
them stable, shareable labels without changing installer behavior.

| Range | Meaning | Log expectation |
|---|---|---|
| `MP-HANDOFF-…-201` through `206` | Windows administrator handoff could not start the bootstrap | no protected log yet |
| `MP-PREP-…-211` through `213` | administrator, input, or protected-cache preparation failed | log may not exist |
| `MP-STORAGE-…-221` through `239` | exact protected-storage operation failed | code names the safe operation |
| `MP-INSTALL-1` | Windows or endpoint security stopped normal stage reporting, or a later generic failure occurred | check whether the log exists |
| `MP-INSTALL-<code>` | later installer failure | use the protected result log |

When it exists, the safe result log is:

`C:\ProgramData\8WestIT\InstallerCache\MilepostInstallerResult.log`

Operators should ask for the support code first. Request the result log only when the folder exists. Do not
ask a customer to disable endpoint protection, change ProgramData permissions, or delete the `8WestIT`
folder as a troubleshooting shortcut.

## Verification evidence

- Immutable-delivery PHP suite: 159 of 159 passed.
- Repository contract: 20 of 20 passed.
- Local PowerShell/Pester: 99 passed, 0 failed, with 2 hosted-only tests skipped locally.
- Hosted Windows: 101 tests passed, including real elevated creation and exact empty noncanonical
  `C:\ProgramData\8WestIT` residue recovery.
- All required PR and `main` CI checks passed.
- Production post-audit matched the deployed overlay and found no unexpected drift.
- Live renderer checks confirmed plain `-Command`, no `-EncodedCommand`, exact operation-code reporting,
  exact UpgradeCode lookup, and no broad uninstall-registry scan.
- Public login returned HTTP 200; protected manifest and device routes retained their expected unauthenticated
  responses.

## Customer-facing explanation

Use this wording in the portal and support replies:

> Open the downloaded Milepost installer and choose Yes when Windows asks for permission. Leave the window
> open until Milepost says it is finished. The computer should appear in Milepost within about a minute.
> Managed remote support may take a few additional minutes while Milepost safely prepares and verifies it.
> If installation does not finish, send 8 West IT the support code shown on screen.

Do not tell customers to install RustDesk manually as a substitute. A separate RustDesk installation is not
automatically connected to Milepost's managed remote-support service.

## Rollback and production record

The protected receiver created a backup before each overlay. The final overlay changed only
`portal/lib/installer_delivery.php` and `portal/resources/immutable_installer_bootstrap.ps1`; production
configuration, database state, and signed installer artifacts were untouched. The remote production branch
is intentionally retained because `641dd6b` is the current immutable record of the live overlay.
