# Normal Windows 1.26.22 release — October 13, 2026 Pacific

**Published; physical acceptance pending.** The normal release was published at
16:06:56 Pacific (`2026-10-13T23:06:56Z`) from signed source
`40d28cfcdbf384ee0daf9d29749fcfa0f85a9876`.
Agent **1.26.22**, MSI **1.26.22.0** and Companion **0.1.18** retain executor
**0.160.1** and Cua **0.34.0**. Fleet-wide updating remains false.

**Companion includes blue control glow on all monitors.** This describes the
published payload. Actual installed behavior, visible pixels and screenshot
exclusion on **8WV-FRANKIE** remain **Not performed / Needs testing**.
No endpoint installation, push-update command or device retry was performed by
this publication. No further device test or development is assigned by this receipt.

## Source review and validation

[PR #713](https://github.com/Seckcey/8westit_webapp/pull/713) was fully reviewed
after the earlier independent review stopped. Corrections were pushed to its same
branch and reviewed at `880ecefd37a4d3d26c07bdd0fc28b793404d1115), then normally
merged as `4ec770578054a8ff5deddf154585d5f9c7f915b3`. The merged tree exactly
matched the reviewed tree.

The corrections check native allocation, bitmap selection and update failures;
retain narrow-strip DC/DIB surfaces for supported pulse updates; clean up partial
builds and owned windows/resources; use actual window DPI; rebuild on display,
DPI and settings notifications; and immediately hide stopped presentation while
suppressing stale terminal callbacks. Cancellation, receipts and future authorized
work retain their existing behavior. The original NULL-source pulse call returned
TRUE/error 0 in the baseline probe; no original pulse failure is claimed.

[PR #714](https://github.com/Seckcey/8westit_webapp/pull/714) applied the approved
version literals and matching guard expectations plus
[source-preparation evidence](NORMAL_WINDOWS_12622_SOURCE_PREPARATION_2026_10_13.md).
Its reviewed `cb131acc` tree exactly matched the final `40d28cfc` merge tree,
`4876f83c04dc30bc27342e05902e15ad337ba361`.
The native code from #713, capability minima, signing policy and runtime pins were preserved.

| Evidence | Actual result |
| --- | --- |
| Corrected #713 review | Author and independent reviewer each passed 602 private-desktop UI assertions and 231 contract assertions |
| Version candidate | All 931 Agent assertions and focused repository guards passed; native builds succeeded |
| Final source before signing | Exact `40d28cfc` Companion/UI Release builds: exit 0, zero warnings/errors; complete full-absolute-path UI fixture: **PASS 602**, exit 0, `22:07:09.192Z–22:07:12.142Z`; owned fixture processes 0 before/after |
| PR #713 CI | [Milepost 38471092649](https://github.com/Seckcey/8westit_webapp/actions/runs/38471092649) and [Windows launch 38471092548](https://github.com/Seckcey/8westit_webapp/actions/runs/38471092548): success at exact reviewed head |
| PR #714 CI | [Milepost 38472676370](https://github.com/Seckcey/8westit_webapp/actions/runs/38472676370) and [Windows launch 38472676266](https://github.com/Seckcey/8westit_webapp/actions/runs/38472676266): success |
| Final source main CI | [Milepost 38474241190](https://github.com/Seckcey/8westit_webapp/actions/runs/38474241190) and [Windows launch 38474241741](https://github.com/Seckcey/8westit_webapp/actions/runs/38474241741): success at exact `40d28cfc` |
| Normal signing | [38476663325](https://github.com/Seckcey/8westit_webapp/actions/runs/38476663325): one accepted dispatch, Production / ArtifactSigning success at exact source |

CI selected checks and skipped jobs retain their actual outcomes; a skipped
Windows build/assertion job is not native fixture proof. Agent builds had two
existing CS0618 warnings from unchanged SNMP SHA-1 calls; Companion/UI builds
had none. The final fixture exercised actual native update success/failure, DIB
layout, DPI, timer delivery, owned cleanup and Stop/hotkey/simulated-lock/stale
presentation paths. Process totals can fluctuate with WinForms caches.
Synthetic 4K/8K timings are private-desktop measurements, not physical composition
or screenshot proof. Capture exclusion is requested; the pinned driver's actual
capture behavior remains a device acceptance check.

## Signed media and live publication

The actual signing artifact was downloaded and independently inspected:
four canonical embedded/modular Full/Lite x64 MSIs at **1.26.22.0**, their
source/version/feature/payload database seals, three CAB copies, two signed
executables, two template aliases, eight valid timestamped Authenticode/SignTool
checks and six untouched original Production receipts all matched the signed
source and catalog. The read-only collector's temporary COM scalar/Close-output
errors were corrected; produced seal rows were present and the media was not
modified, re-signed or reattested.

| Published value | Verified identity |
| --- | --- |
| Immutable package directory | `/srv/8west/apps/milepost/current/installers/packages/40d28cfcdbf384ee0daf9d29749fcfa0f85a9876` — 8 files / 463,188,246 bytes |
| Canonical catalog | 3,708 bytes / SHA-256 `3db5f83f0efbe45437712ccf51343ef6b227522411ff022e9175347bd78959d1` |
| Final configuration | 18,460 bytes / SHA-256 `955c8bf2b33167d63d50b7a849310387378be94f57bce1c5e1e2847245562ce2`; `mpdeploy:www-data`, mode 0640, link count 1 |
| CLI installer drift check | Existing `www-data` `cron/installer_drift_check.php` **PASS**, `2026-10-13T23:07:18Z` |
| Web/service health | Apache configtest **Syntax OK**, one graceful reload; login HTTP 200; Apache/MySQL active at `23:07:21Z` |
| Portal source observed at publication | `8ce15b43eed683b36b2cbbb06a9ae37348681247`; unchanged by this native publication |

A positive authenticated installer HTTP download and endpoint installation were
not performed in this publication verification.

The signing service renewed its certificate. The old and new certificates have
the same exact `8 West Ventures, LLC` publisher, Microsoft trust root and durable
profile EKU `1.3.6.1.4.1.311.97.54029777.674671753.350979685.720445093`;
the Azure account/profile/endpoint were unchanged. Microsoft documents
[daily certificate renewal and 72-hour validity](https://learn.microsoft.com/en-us/azure/artifact-signing/concept-certificate-management).
The new leaf is `969FE8195715278F126F9DE7EC195F531E3D70AE`.

Frank explicitly approved **only** appending that verified leaf to
`installer_delivery.allowed_thumbprints`. At `23:04:31Z`, the separate
one-field admission changed configuration `2e94295…` / 18,417 bytes to
`b875fc0…` / 18,460 bytes, preserving the four old literal pins, mandatory
Authenticode, expected publisher and every other old byte. Native target/catalog
remained 1.26.21 / `0ef6610…` at this step. No new trust scheme, private
attestor/allowlist change, signing bypass, code change or backup framework was introduced.

Publication then installed verified immutable media **first**, atomically replaced
the canonical catalog **second**, and applied configuration **last**. From the
fresh admitted base, only `agent_update.target_version` and
`installer_delivery.package_catalog_sha256` changed; the other **18,389 bytes**,
all five signer pins and `fleet_wide=false` were preserved.
A trailing stat-command path error occurred after the three promotions; fresh
reads proved the resulting configuration/catalog/paths and temporary-path absence.
No blind replay or inverse was performed.

This publication deployed no portal or real-time source, schema, key, feature
activation, branding/identity/billing change or fleet expansion. The portal tree
in the signed source is not a claim that all of it runs in production.

## Rollback, custody and remaining acceptance

Existing admitted source `ede94f2c7ad10f61eed76e30201e1d8b4f0f0687`,
Agent **1.26.21** / Companion **0.1.17**, catalog
`0ef661013c13a5d17f5911c96d15a24e27548c5091377b202a78b502c7946e8d`,
was independently rechecked at `23:06:54Z` and retained. A guarded native
target/catalog inverse preserves the approved five-pin admission and every
other current value. Publication rollback does not downgrade an already
installed endpoint or erase/replay unknown installer outcomes.

Colonel owned the existing suite-release, agent-release and agent-publish locks.
The owned SSH session exited successfully; PID 187599 was absent at `23:10:45Z`;
its three descriptors closed and original mutex inodes remained.
This proves the owner's release, not global absence of other owners.

Installation and physical acceptance on **8WV-FRANKIE** remain
**Not performed / Needs testing**: all monitors visibly glow; input passes
through; the bar stays above the glow; Stop/Take control/Ctrl+Alt+F12/lock remove
it; and actual Westy screenshots exclude it. Source, private fixture, signatures,
publication and anonymous health do not substitute for these results.

Retained operator evidence:
`C:/Users/FrankGonzalez/Documents/Codex/2026-10-13/native22-publication-01a1308f/`
contains `actual-publication-receipt.json` (2,388 bytes, SHA-256
`60771974baaf09ea356fe77fef66b82adcedaa2c8a3caa4854b4a8676bfbacdb`),
`own-lock-closeout.json` (464 bytes, SHA-256
`290e24c44bb469cfebce189be811e00905f921df959a04bd625d8956edbd14a6`)
and `RELEASE-RECEIPT.md`. Signed media and detailed verification remain at
`C:/Users/FrankGonzalez/Documents/Codex/2026-10-13/milepost-signed-12622-38476663325/`
and the retained updater's task artifacts. The GitHub ZIP digest was provider
reported; the extracted media was independently hashed.
