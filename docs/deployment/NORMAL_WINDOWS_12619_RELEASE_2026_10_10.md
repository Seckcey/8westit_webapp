# Normal Windows 1.26.19 release — October 10, 2026 Pacific

**Published; customer acceptance needs testing.** Milepost runtime and normal Windows packages
identify `b2c300939baf00178db30c7c7a70faab92ac38b3`. Publication completed October 10 at
17:16:42 Pacific (`2026-10-11T00:16:42Z`). Both customer delivery paths still require
Frankie-initiated testing. This record describes the normal customer release; the private
1.26.18 release remains separate.

## Source, signing and serving evidence

Packaging [PR #692](https://github.com/Seckcey/8westit_webapp/pull/692) merged into the final
source above. Its reviewed head `0ff75d03725b12c1e52e88d382035eb392a0b3b2` and the merge have
the same tree, `3fa0e411bd80da4a099f88bb40ccee1d2ef96fff`. The release also contains the
reviewed cleanup, patch visibility, employee-access dependencies, Westy hub and running-version label.
Later documentation-only commits do not change the runtime or signed-package source identity recorded here.

| Proof | Recorded result |
| --- | --- |
| [Exact-main CI 38091622909](https://github.com/Seckcey/8westit_webapp/actions/runs/38091622909) | All 13 jobs succeeded at `b2c3009` |
| [Windows launch 38091622913](https://github.com/Seckcey/8westit_webapp/actions/runs/38091622913) | Succeeded at the same source |
| [Normal signing 38092431607](https://github.com/Seckcey/8westit_webapp/actions/runs/38092431607) | Production / ArtifactSigning succeeded; artifact `11685135455` |
| [Protected backend deployment 38096187167](https://github.com/Seckcey/8westit_webapp/actions/runs/38096187167) | 25 changed files, zero deletions; applied `2026-10-10T23:47:13Z` |
| Actual runtime correspondence | All 454 deployed file SHA-256 values matched the final source |
| Actual serving check | Existing `installer_drift_check.php`, run as `www-data`, passed at `2026-10-11T00:17:08Z` |

The signed versions are Agent **1.26.19**, MSI **1.26.19.0**, Companion **0.1.15**, and
included Codex execution runtime **0.160.1**. All four MSIs and both first-party native
executables passed independent Authenticode validation with actual timestamps. The normal
publisher is `8 West Ventures, LLC`; the signer thumbprint is
`C8C4C3CFDC63199A463BB9F0EC8F534B09AEF4CE`. The cabinets and catalog are hash-bound media
and metadata, not separately Authenticode-signed files.

## Published package identity

The immutable directory is
`/srv/8west/apps/milepost/current/installers/packages/b2c300939baf00178db30c7c7a70faab92ac38b3/`.
The following eight files were verified against the original signed artifact and the published
directory. The active catalog at `installers/windows-package-catalog.json` has the same catalog hash.

| Relative file | Bytes | SHA-256 |
| --- | ---: | --- |
| `windows-package-catalog.json` | 3,707 | `6eceef7a4a1af9c05e167c116069d8c39b36763775b91e9284f07e9f41c93441` |
| `embedded/lite/agent-template-lite.msi` | 92,958,720 | `a80deacd04e6b88948e0fa3d2f851813d66f4a1b38b2cf8c3f2f7111911d8cde` |
| `embedded/full/agent-template-full.msi` | 116,932,608 | `0c3b894761454f6a616ebf3f16c249b29e5d9b077a391e08af4f2dc2cfea5000` |
| `modular/lite/agent-template-lite.msi` | 4,575,232 | `7da8e9d75a0e1e5059c0c343c812ebf88ca26e3ddc83d8daa10839b4a0534a59` |
| `modular/lite/milepost-execution.cab` | 88,295,129 | `5dbcd668a91d0177a2142786b1117de30a1b58434cd1d9797b0442b7624852ec` |
| `modular/full/agent-template-full.msi` | 4,575,232 | `0ef636088b2685bc90514f7d3da7d33145ffb1df3ccb8f94f3d616c6812ca959` |
| `modular/full/milepost-execution.cab` | 88,295,129 | `5dbcd668a91d0177a2142786b1117de30a1b58434cd1d9797b0442b7624852ec` |
| `modular/full/milepost-remote.cab` | 23,956,678 | `02c67b0e6230c884df85dbe236d83d3b6c2926f2fa0df66117a9d474cb46b942` |

Each modular core is below 25 MB; its required cabinets make the total download larger.
Older agents receive the complete embedded bridge for their first upgrade. A fresh package-creator
bootstrap requests the modular package. The [packaging guide](../WINDOWS_MODULAR_PACKAGING.md)
describes prefetch, signature checks, installation and retained repair media.

The release owner published the complete immutable directory first, the inactive canonical catalog
second, and the exact reviewed configuration last. That configuration has SHA-256
`5f41879a0ec1bdfc10c487de900ea0670ca4ff73ba8b74b8bdbaa40ea236ca3b` and changes only:

- `installer_delivery.package_catalog_sha256` to the catalog digest above.
- `agent_update.target_version` to `1.26.19`.
- `agent_update.fleet_wide` to `false` for the temporary Frankie test phase.
- The existing allowed-thumbprint list by appending the normal release signer.

Both previous pins, publisher, required Authenticode, immutable mode, private controls, device
holds and selections were preserved. There was no device command, selection, unhold or installation.
Fleet rollout must not be automatically re-enabled before acceptance. Published files are
`mpdeploy:www-data`, mode `0640`; the live configuration is also `mpdeploy:www-data`, mode `0640`.

## Paired prerequisites and restored operations

Release-owner receipts establish the sequence **Milepost enforcement → Safeharbor → 8 West ID →
Windows publication**. They record:

- Milepost's original customer-device-access SQL
  `a3718a1f95f71de4d4af79c1030c0a90ed876df12dc21340a8ff4d2675fe7d8d` applied once, two of two
  statements. Schema digest is `899ccfe364a83006f14ef4bd8fe755fee9d5abca5d0288baa791c37d89baab5f`.
  The nine existing customer-device-operation rows were preserved; assignment rows remained zero.
  Runtime-principal EXPLAIN checks established select/insert/update readiness without a new grant
  or business-row mutation.
- Safeharbor runtime `1294c84edb7252b8f38cb91f9c843e3bfa55cabd`, full runtime digest
  `4d44e96c18e9040ed8089060a600fd7733d24e1c2e3706c07c3e8690f3c73d85`, retained its original ten
  private report/approval values and provider clocks. Cron, accounts and vhosts were restored;
  the cleanup worker's two natural scheduled runs restored healthy status. Documentation PR #210 / `daf73` does not
  change that application runtime.
- 8 West ID runtime `3a6cce2b180daded7fd6ec767b7fa5e180363165` matched all 318 tracked application files.
  Its original employee SQL `645523269f2240cb21b540173faac13a8c442773103ac9bb73285e65d1ec7b3b`
  applied once: 15 columns, two unique constraints, three foreign keys and the
  acceptance CHECK, with zero rows and no new grant. The canonical installer exited zero,
  TLS login returned 200, and the retained actual prior runtime is
  `daf40d67203d64a043c2e3adc7313d4c603eadd7`.
  Documentation PR #156 / `71bd` does not change that application runtime.

The exact Milepost API vhost was restored and reopened at `2026-10-11T00:13:32Z`; its owned
reconciler holder was physically absent by `00:13:51Z`. The shared onboarding and signup timers
returned to their original active/enabled state at `00:14:12Z`, with all four unit files unchanged;
the release lead subsequently verified their first natural service completions as successful.
No invitation timer or unrelated unit was changed. Remaining owned outer/publication holders were
physically absent at `00:18:32Z`; existing lock inodes were retained and no foreign holder was released.

The four verified Milepost Apache graceful events were `2026-10-10T23:45:45Z`, `23:47:12Z`,
`2026-10-11T00:13:32Z` and `00:17:07Z`. The host journal records **nine** reloads: four attributed
to Milepost, two to ID, two to Safeharbor, and one at `2026-10-11T00:00:01Z` whose initiator remains
unattributed. The suite accepted this explicit accounting limit; nine is within the retained bound
of fifteen. No attribution, retry or additional production action is inferred from that limit.
Login returned 200 and anonymous protected routes returned their expected 401 responses
(GET on the result endpoint returned 405). These checks establish serving behavior, not signed-in
customer, invitation, assigned-device, provider or physical acceptance.

## Recovery boundary and retained evidence

No inverse was used. Before publication, the reviewed `81abc03…` source inverse plus original
configuration and absent catalog was the bounded recovery option. **After publication, do not use
that inverse:** its older routes ignore modular selectors. Retain or restore the complete healthy
`b2c3009` package guards and all ten employee enforcers. If package delivery must be contained,
the approved configuration returns to genuine legacy target `1.25.2`, original pins and no catalog
key, while keeping `fleet_wide=false`; withdraw the active catalog and retain immutable signed
1.26.19 media and receipts. Existing `b2c` stale-request rejection and strictly-newer-version checks
remain necessary. This is delivery containment or source restoration, not a semantic-defect rollback;
an enforcement defect requires a reviewed replacement. Do not bypass receiver state checks by
replaying an incompatible archive, adopting state or treating a no-op as recovery.

The original protected directory
`/srv/8west/apps/milepost/deploy-state/normal-12619-config-01a127a6-49c260f30026/`
remains under the MP release lead's custody, directory mode `0700`, files `root:root` mode `0600`:

| File | SHA-256 | Purpose |
| --- | --- | --- |
| `config.php` | `5f41879a0ec1bdfc10c487de900ea0670ca4ff73ba8b74b8bdbaa40ea236ca3b` | Exact four-field publication source |
| `config.original.php` | `f08c14b5542c48ec56389c43bafc28df905f4d1ac02cbfac10766de4c7b6dc51` | Byte-identical original; not a post-publication fleet-enable instruction |
| `config.containment.php` | `efb94da27f23677d19882841b1d045633c7a1d6c56d790a86134ce1134250cb0` | Original values with only fleet-wide rollout changed to false |

All three protected sources remain unchanged. Metadata-only operator receipts are retained outside
the repository at
`C:/Users/FrankGonzalez/.codex/coordinators/664d4795810130543a6bf175/releases/normal-12619-b2c30093/`.
Relevant records include `normal-signed-independent-receipt.json`,
`backend-forward-actual-receipt.json`, `immutable-directory-actual-receipt.txt`,
`config-publication-actual-receipt.txt`, `publication-serving-readiness-actual.txt` and
`own-physical-custody-release-actual.txt` and `apache-window-journal-actual.txt`.
Protected configuration contents and credentials are not part of this documentation.
Original engineering builds, failed-attempt evidence and signing receipts
remain retained; none were relabeled as customer acceptance.

## Remaining customer acceptance — Needs testing

Frankie must initiate and observe both real paths:

1. **Milepost push/update from an existing installation:** verify the intended device and ownership,
   update/hold behavior, complete bridge or modular delivery, installed versions, preserved state,
   Agent health and the signed-in Companion path.
2. **Package creator → download → install:** verify the actual generated package, authenticated
   catalog and required media, normal elevation/installation, enrollment and the working installed
   Agent/Companion.

A GitHub MSI or a copy placed in Downloads does not substitute for either path. No unattended
customer test, device installation or wider fleet rollout is recorded here. Source, CI, signing,
publication and serving proof are complete at this checkpoint; these two acceptance outcomes are open.
