# Normal Windows 1.26.20 release — October 11, 2026 Pacific

**Published; customer acceptance needs testing.** MAIN completed normal publication at
02:49:46 Pacific (`2026-10-11T09:49:46Z`). The frozen source, deployed Milepost/real-time source
and signed package identity are `2b71fb06702f3898311527c0dfec7f4c98eea428`. Later documentation-only
commits do not replace that identity or require another application deployment.

The release includes the integrated Cua, live telemetry/Companion inventory and reply-feedback
source. PR #695's local selection was included; full RustDesk employee remote access was explicitly
deferred by Frankie, with vendor evidence and follow-up still pending. The `58db` prototype was not
delivered. Publication does not close that deferred work or establish customer acceptance.

## Verified source and release evidence

| Evidence at exact `2b71fb0` | Result |
| --- | --- |
| [Main CI 38116618313](https://github.com/Seckcey/8westit_webapp/actions/runs/38116618313) | All 13 jobs succeeded |
| [Windows launch 38116618288](https://github.com/Seckcey/8westit_webapp/actions/runs/38116618288) | Succeeded |
| [Normal signing 38128787692](https://github.com/Seckcey/8westit_webapp/actions/runs/38128787692) | Production / ArtifactSigning succeeded |
| [Protected deployment 38128811189](https://github.com/Seckcey/8westit_webapp/actions/runs/38128811189) | Succeeded |
| Actual package-serving check | Existing `installer_drift_check.php`, run as `www-data`, passed at `09:49:56Z` |

The frozen source trees are:

| Directory | Git tree object |
| --- | --- |
| `portal/` | `54a1adbfe86429b44718719a62796fb2c83caa81` |
| `agent/` | `6463fc0796b88c7201d20b35c44f091e4fe169e1` |
| `realtime/` | `df46c49a223d23b0b3a109dc944b567bcfad2e1c` |

Earlier PR #698 browser/queue evidence (60/80 assertions and main checks at `883…`) and PR #699's
`c1b…` CI/launch results remain evidence for those earlier revisions. They are not relabeled as
tests of `2b71fb0`; the exact-source runs above establish the final CI boundary.

## Signed and published package identity

Versions are Agent **1.26.20**, MSI **1.26.20.0**, Companion **0.1.16**, and included Codex
executor **0.160.1**. The four MSIs and two first-party executables have valid normal
`8 West Ventures, LLC` Authenticode signatures and Microsoft timestamps. All six original signing
receipts bind the frozen source and signer `24C321225D62A5782A391D9B6A19EDFF3C32DC2D`.
The catalog and cabinets are hash-bound metadata/media, not separately Authenticode-signed files.

The complete immutable directory is
`/srv/8west/apps/milepost/current/installers/packages/2b71fb06702f3898311527c0dfec7f4c98eea428/`.
These eight files comprise four MSIs, three cabinets and the catalog. All seven media files were
verified against the original catalog on the publication host.

| Relative file | Bytes | SHA-256 |
| --- | ---: | --- |
| `windows-package-catalog.json` | 3,708 | `c9fb1310345ca8da9bff5252124e932414cfa6a9d0c9bb57ef99c790ff3181ad` |
| `embedded/lite/agent-template-lite.msi` | 102,592,512 | `fe564c527b3f1bc78c95e95afe076a22f7ce4b5261b77400fd2d096e1e896c4b` |
| `embedded/full/agent-template-full.msi` | 126,951,424 | `ac743093fb9424fdb802e8b1e96adf6995dbabfc4526a5e685c52de3fca2eda5` |
| `modular/lite/agent-template-lite.msi` | 4,468,736 | `99d84557d2373a936e4b546ea7271674cfdb409c97709690a0ade6e680dc8643` |
| `modular/lite/milepost-execution.cab` | 99,109,610 | `ca805cc388ed299e8d7c6385c9acce5e0d9f1d117def2d5d15088db34c6e2a73` |
| `modular/full/agent-template-full.msi` | 4,468,736 | `ab18b0fb11ce6b3f8a16212aa5f87e3b5100b9e90b8db11d0f94aecd1998b35a` |
| `modular/full/milepost-execution.cab` | 99,109,610 | `ca805cc388ed299e8d7c6385c9acce5e0d9f1d117def2d5d15088db34c6e2a73` |
| `modular/full/milepost-remote.cab` | 23,956,678 | `d2bc293cd107e050dd1a14bdd9267754c23c760cbd7b4892705af477db67b408` |

The core alone is below 25 MB; required cabinets make the complete download larger. Older agents
receive the full-size embedded bridge. The [packaging guide](../WINDOWS_MODULAR_PACKAGING.md)
describes capability selection and the actual package-creator path.

MAIN placed the complete immutable directory first, the canonical catalog second, and the protected
configuration last after a fresh original-input hash check, PHP lint and atomic replacement.
Published media, catalog and configuration are `mpdeploy:www-data`, mode `0640`.

The 18,074-byte active configuration has SHA-256
`c25ea1107e73a8cb62e9bd022b098fd0d96bd188c7c3288f1ac01f1a00d3ceb2`. Its source candidate was
prepared at `09:48:24Z` from exact 1.26.19 input
`5f41879a0ec1bdfc10c487de900ea0670ca4ff73ba8b74b8bdbaa40ea236ca3b`, changing only:

- `installer_delivery.package_catalog_sha256` to the catalog digest above.
- `agent_update.target_version` from `1.26.19` to `1.26.20`.
- The existing allowed-thumbprint list by appending the renewed normal signer `24C3212…`.

All original pins, publisher, required signatures, immutable mode, private controls, credentials,
holds and device selections were preserved. `fleet_wide=false` remains the temporary Frankie
test setting; publication does not automatically re-enable fleet-wide rollout. Byte comparison
preserved all 17,959 bytes outside the two scalar replacement spans, with only the authorized
44-byte signer insertion; strict PHP-array comparison and the existing catalog/policy validator
also passed. No customer device was selected, unheld, pushed or installed by this preparation.

## Paired runtime and custody closeout

Owner receipts record compatible Safeharbor source `497a765dbf9233f44dc9290a7a31674d3c1f134e`,
its restored report controls, and ID source `dc070075a2511c06bf1b42ec21c094bc4d7c09b2` with the
original owner-history DDL complete. These are backend/schema release receipts, not signed-in
feedback, invitation, owner-flow or provider acceptance.

The 12 deployed real-time JavaScript source files match frozen `2b71fb0` after accounting for
the Windows archive's LF-to-CRLF normalization; this is not a claim of raw Git LF byte identity.
The retained runtime image is
`sha256:3c2bf0efe4d4139fa5302d9f40a0372308bb232ba488f6ab6cfd85bdda026132`.
The closeout snapshot reports healthy, `portal_reachable=true` and six connections, with both
existing networks retained. That connection count is a snapshot, not proof of telemetry delivery
to a particular customer. Existing hbbs/hbbr/npm staff RustDesk services were preserved;
unrelated services were not touched. The actual container inventory contained no current Plenipo container.
The AWS executor released its own real-time mutex and removed only its hash-matched export tar.

MAIN's root holder session exited zero. Its owned PIDs `4187881`, `4187882` and `4187883` were
physically absent; no owned suite/SH-app/agent-release/publisher lock rows remained. Original
inodes `17`, `1314023`, `1313781` and `1313574` remained `root:root`, mode `0644`.
This closes the named owners' custody; it does not release a foreign holder or declare the host idle.

## Recovery and retained records

The new protected source remains at
`/srv/8west/apps/milepost/deploy-state/normal-12620-config-01a127a6-2b71fb06702f/config.php`,
`root:root` mode `0600` in its `0700` parent. The original 1.26.19 publication, original and
containment inputs, immutable media and receipts remain retained and unchanged.
The [1.26.19 release record](NORMAL_WINDOWS_12619_RELEASE_2026_10_10.md) remains historical.

Do not infer a post-1.26.20 rollback from the older 1.26.19 containment procedure. Any exact
post-1.26.20 recovery requires the release owner's review of current source, packages, catalog,
configuration and installed-client compatibility. Retain the actual 1.26.19 package guards and
recovery evidence; do not revert to pre-modular routes or treat source restoration as a semantic
defect fix. No new recovery action is authorized by this documentation.

Safe operator evidence remains outside the repository at
`C:/Users/FrankGonzalez/Documents/Codex/2026-10-10/suite-12620-01a12734/`:
`publication-12620-actual.txt`, `own-release-locks-closeout.txt`,
`safeharbor-deployed-restored-receipt.txt`, `relay-runtime-source-sha256.txt`,
`telemetry-deployed-receipt.txt`, and `signed-38128787692/download-verification.json`, plus the
original catalog and six signing receipts under that signed-artifact directory. The directory's
October 10 name is retained; the publication occurred October 11. Configuration contents and
credentials are not copied into these docs.

## Frankie acceptance — Needs testing

Both real customer paths remain open: **package creator → customer download → installation**
and **Milepost push/update from the existing installation**. Frankie must verify UID/history
preservation, installed and running Companion versions, live Cua work and Stop/cleanup behavior,
actual telemetry delivery and provider/signed-in feedback behavior. Use those real paths; a GitHub
MSI, Downloads copy or unattended client command does not substitute for acceptance.

Source CI, signing, backend publication and serving proof are recorded above. They do not establish
these physical/customer outcomes. Deferred RustDesk employee remote work, the blue-indicator item,
held security work, unknown jobs, private holds and the accepted backup remain outside this closeout.
