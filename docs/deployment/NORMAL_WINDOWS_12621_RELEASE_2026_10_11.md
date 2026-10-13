# Normal Windows 1.26.21 release — October 11, 2026 Pacific

> Historical publication and October 11 stopping-point evidence. The
> [October 13 normal 1.26.22 release](NORMAL_WINDOWS_12622_RELEASE_2026_10_13.md)
> supersedes its current-release/stopping-point claims. Measurements and owner
> decisions below remain dated history, not new assignments or current runtime proof.

**Published; current development stopping point.** MAIN completed publication at
17:14:07 Pacific (`2026-10-12T00:14:07Z`) from frozen signed-native source
`ede94f2c7ad10f61eed76e30201e1d8b4f0f0687`. Later documentation-only commits do not
replace that identity or require another application deployment.

Agent **1.26.21**, MSI **1.26.21.0** and Companion **0.1.17** retain executor **0.160.1**
and Cua **0.34.0**. The portal runtime remains
`40473617d4f39de8f7c17782dad406a1f91b53cd`; the real-time runtime remains the prior
`2b71fb06702f3898311527c0dfec7f4c98eea428` release. Native publication did not deploy
the newer branding source, ID/Coastmark changes, schemas, keys, enrollment or binding changes.

Frankie's browser and Notepad retests were reported **FAILED, unchanged before publication**.
No 1.26.21 physical installation was observed, so those reports are not attributed to an
installed 1.26.21 package. His latest decision is to finish this signed release and stop:
no further Cua diagnosis, implementation, retesting or new development is assigned this round.

## Exact source, signing and serving evidence

| Evidence | Result |
| --- | --- |
| [Source PR #706](https://github.com/Seckcey/8westit_webapp/pull/706) | Version allocation and strict existing release-pin maintenance merged as `5ea0c158e74bb97ddd11dddfc5ec90ddd50bd82c` |
| [Native assertion PR #707](https://github.com/Seckcey/8westit_webapp/pull/707) | Only the current-version assertion and its diagnostic changed; merged as frozen `ede94f2` |
| [Final main CI 38181873691](https://github.com/Seckcey/8westit_webapp/actions/runs/38181873691) | All 13 jobs succeeded at exact `ede94f2`; native job `114596012545` reported all 931 assertions passed |
| [Normal signing 38183099769](https://github.com/Seckcey/8westit_webapp/actions/runs/38183099769) | Production / ArtifactSigning succeeded at exact `ede94f2`, both variants and both layouts |
| Download verification | MAIN's retained receipt at `23:23:40Z` records eight selected valid signatures, four MSI versions `1.26.21.0` and seven media hash/size bindings |
| Actual publication | Owner receipt records `00:14:07Z`, source `ede94f2`, catalog `0ef6610…`, configuration `e4060b9…`, target 1.26.21 and `fleet_wide=false` |
| Actual serving check | Existing `installer_drift_check.php`, run as `www-data`, passed at `00:14:37Z` / 17:14:37 Pacific |
| PHP refresh and health | Apache configuration test returned Syntax OK, reload succeeded and the anonymous Milepost login returned HTTP 200 |

The anonymous health check is not signed-in, provider or customer acceptance. Earlier
[Windows launch 38180292940](https://github.com/Seckcey/8westit_webapp/actions/runs/38180292940)
succeeded at `5ea0c158`; that remains prior application-tree evidence. The test-only #707 change
did not trigger another launch run. The failed `5ea0c158` main run and its 930-pass/one-stale-pin
native log remain retained; the final exact-source main run above closes that assertion failure.

These frozen Git trees are preserved by the documentation closeout:

| Directory | Git tree object at `ede94f2` |
| --- | --- |
| `portal/` | `d589f05ce12efafe60dc17012cb76b08d245bc3f` |
| `agent/` | `06d1d4921d79110c731cf7d153f0d890604a8d59` |
| `realtime/` | `df46c49a223d23b0b3a109dc944b567bcfad2e1c` |

The portal tree in the signed source is not a claim that all of it runs in production;
the actual portal runtime identity is `40473617` as recorded above.

## Signed and published media

Four MSIs and two first-party executables have normal `8 West Ventures, LLC` signatures and
Microsoft timestamps. All six original receipts are Production / ArtifactSigning, `allVerified`,
and bind exact source `ede94f2` and signer `24C321225D62A5782A391D9B6A19EDFF3C32DC2D`.
This is the same normal leaf admitted for 1.26.20; no certificate pin was added for 1.26.21.
Catalog and cabinets are hash-bound metadata/media, not separately Authenticode-signed files.

The complete immutable directory is
`/srv/8west/apps/milepost/current/installers/packages/ede94f2c7ad10f61eed76e30201e1d8b4f0f0687/`.
It contains the following eight files. MAIN's candidate review verified all seven media files
against the original catalog before publication.

| Relative file | Bytes | SHA-256 |
| --- | ---: | --- |
| `windows-package-catalog.json` | 3,708 | `0ef661013c13a5d17f5911c96d15a24e27548c5091377b202a78b502c7946e8d` |
| `embedded/lite/agent-template-lite.msi` | 103,190,528 | `7015b270d8c70257c602e1b3eb11840abf4b970b00ad70e7970138146c0d412a` |
| `embedded/full/agent-template-full.msi` | 127,553,536 | `9d14dfc8c42384b7dfb5cbfa8824a70806a95bf95187f8dea0112202a8037647` |
| `modular/lite/agent-template-lite.msi` | 5,070,848 | `3e82d70cb95387fbcc9639444ea18364227b94ebe6c1d35ea669b833fab75ec8` |
| `modular/lite/milepost-execution.cab` | 99,109,610 | `cf9177ad91ac46314f3d6c77fa3af04e0bf74cff57efa58d628ad98070ba70b5` |
| `modular/full/agent-template-full.msi` | 5,070,848 | `68f2ab6cbf57ff68e778f92257757db8000f053601380cea368356240a16c3f3` |
| `modular/full/milepost-execution.cab` | 99,109,610 | `cf9177ad91ac46314f3d6c77fa3af04e0bf74cff57efa58d628ad98070ba70b5` |
| `modular/full/milepost-remote.cab` | 23,956,678 | `5a886dea426462ca3878e3ea2a493834e1d3630f6393a5fcc97df6a695c0e66f` |

The modular core is below 25 MB; required cabinets make the complete download larger.
The [packaging guide](../WINDOWS_MODULAR_PACKAGING.md) retains the embedded bridge for older
agents and the actual package-creator/customer route. Publication does not prove either device path.

## Two-field configuration and publication order

MAIN installed the complete immutable source directory first, the canonical catalog second,
and the hash-guarded configuration last using the existing atomic procedure. PHP refresh,
the `www-data` serving check and health verification followed.

Active configuration is 18,074 bytes, SHA-256
`e4060b93f67a5767c9e74eee55c4881624116a60e7673109a506edb2b816aea3`, prepared from guarded
live input `c25ea1107e73a8cb62e9bd022b098fd0d96bd188c7c3288f1ac01f1a00d3ceb2` of the same size.
Only two leaves changed:

- `agent_update.target_version`: `1.26.20` to `1.26.21`, offset 877, seven bytes.
- `installer_delivery.package_catalog_sha256`: `c9fb1310…` to the full `0ef6610…` digest above,
  offset 1770, 64 bytes.

All 18,003 bytes outside those spans and every other PHP value were preserved. All existing
pins, publisher, required Authenticode, immutable mode, private/controller settings, credentials,
UID/click/unknown history, enabled flags, per-device holds and target selections remain unchanged.
`fleet_wide=false` retains named-client delivery. Native PHP lint and the existing
`mp_wp_validate` / `id_delivery_config` policy checks passed; MAIN independently repeated the
candidate two-span, strict-value and seven-media review before publication.

The protected source remains at
`/srv/8west/apps/milepost/deploy-state/normal-12621-config-01a127a6-ede94f2c7ad1/config.php`,
`root:root`, mode `0600`, link count one, in its `0700` parent. Original 1.26.19/1.26.20
protected inputs and immutable evidence are retained. No credentials or configuration contents
are copied into this documentation.

## Runtime, custody and remaining acceptance

MAIN reports paired Safeharbor PR #216 source `5d…` with report controls restored; the Safeharbor
documentation owner maintains its authoritative full source/receipt. That does not establish
signed-in feedback, provider behavior or the deferred branding/schema/key/consumer binding prerequisites.
Portal `40473617` and real-time `2b71fb0` remain distinct from signed native `ede94f2`.

MAIN's named publication holder, PID `962608` / session `55106`, released and closed its own
publisher FD 6, agent-release FD 5 and suite FD 3 at `00:17:34Z` / 17:17:34 Pacific, with exit zero.
MAIN's owner closeout receipt additionally records its own PID `962608` absent, its own lock rows
absent and original inodes `1313574`, `1313781` and `17` retained. The absence-check time is not
separately stated; it is not dated to the descriptor-release timestamp. This owner proof does not
infer broad lock freedom, release foreign custody or represent an independent server probe.

Both real paths remain **Not performed / Needs testing** for 1.26.21:
Milepost update push from an existing installation, and package creator/customer download/install.
Actual SYSTEM-to-user close, close-failure retention, later rollback, nested uninstall and installed
open-app upgrade remain **Not performed / Not tested** under Frankie's release decision.
Signed-in live telemetry, provider work and feedback acceptance are separate and remain open.
The pre-publication browser/Notepad failures are preserved without claiming a 1.26.21 installation
failure. This is the requested stopping point; no further diagnosis, implementation or retest is
assigned by this receipt. Deferred remote-provider and branding runtime prerequisites stay deferred.

Any recovery needs the release owner's review of actual code, media, configuration and installed-client
compatibility. Older containment or pre-modular routes are not automatic post-1.26.21 recovery authority.
The [1.26.20](NORMAL_WINDOWS_12620_RELEASE_2026_10_11.md) and
[1.26.19](NORMAL_WINDOWS_12619_RELEASE_2026_10_10.md) receipts retain their original identities.

Operator evidence remains outside the repository:
`C:/Users/FrankGonzalez/Documents/Codex/2026-10-11/native21-publication-01a12734/`
(`actual-publication-receipt.json`, `candidate-review.stdout`, `own-lock-closeout.json`) and
`C:/Users/FrankGonzalez/Documents/Codex/2026-10-11/milepost-signed-12621-38183099769/`
(`download-verification.json`, original catalog and six signing receipts).
