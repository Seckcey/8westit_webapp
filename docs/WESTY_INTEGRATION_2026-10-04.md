# Westy integration candidate - October 4, 2026

Status: assembled source, production pending. The existing 8 West IT 365 coordinator owns integration and release. This document records the candidate and evidence; it does not claim an installed companion or a completed customer acceptance test.

## User workflow

A question asked in the customer portal stays in that portal conversation. Westy can use the enrolled device's Milepost diagnostics and, when paired and locally authorized, the Windows companion's desktop tools. A question asked in the companion receives its response in the companion. Both use the same cloud orchestration and centrally record conversation context, authorized actions, approvals and outcomes. Reconnect does not create a second task or repeat an uncertain action.

MSP owners manage their provider and model in 8 West ID. MSP onboarding offers Skip AI; managed client onboarding does not collect provider credentials. Supported installed Westy capabilities are enabled by default, with tenant restrictions available in settings. Dangerous repairs still require their exact approval. Desktop input also requires the current user's selected window and local consent; it cannot bypass a privileged repair approval.

## Source assembly

The private merge 74e56a4bf979967b346748ffef70b47f22135063 retains these original component histories:

| Component | Frozen source | Component PR |
| --- | --- | --- |
| Device repair, policy and alert queue | de3a0dcb133e6925239d49314498dbf13b43973f | #587 |
| Desktop companion and server transport, including device merge | fb95f52eaa6951e45e98abf7036cf20540062b9d | #586 |
| MSP-owned AI and signed activation | 28006d43d88e0b9c7a805f60e1a054200a585383 | #588 |

The only AI assembly conflict was the shared fresh-MSP test. Its owner explicitly handed back the complete 56-check version from 28006d4, retained byte-for-byte in the original assembly (SHA256 f9b8098afb4f31f5be586e9c903fda94708fd400b80a1807727b73a4f93b5f15). Native, installer, desktop and protected migration source was unchanged by that merge. The reviewed follow-up 529664e adds seven signed public-catalog checks and restores the existing legacy-helper test coverage without weakening the public tenant boundary. The new fixture's Git LF SHA256 is 35fefece18572a90ea3785fd933f2618b52dda2b2b61ca965161f2ca1885565b. Shared provider files now pin the formatting-only Westy PR7 source 3003a3c, merged upstream as e4af9cd9400680f0e2ef12cf5a3dbbdc37711cc0.

The private integration branch also contains the reviewed test-only follow-ups for the closed desktop capability lookup and the attention browser fixture. The original tenancy negatives and attention/Bitdefender interactions remain in place. These changes do not modify native, policy, migration or production application behavior.

## Evidence and remaining gates

Device/desktop combined MySQL evidence passed 77 desktop authority, 160 tenancy, 34 policy migration and 27 desktop migration checks. The original aggregate c1376bd signed TLS/MySQL MSP fixture passed 56 activation, intake and delivery checks using checkout content with Windows CRLF conversion; its canonical LF content matches the declared Git source exactly. The named 529664e overlay then passed all 63 checks, and Linux legacy-helper/public-refusal tests passed 57 assertions. These are synthetic fixture proofs, without paid inference or production data.

Shared provider tests passed on Linux with synthetic transports: 75 existing Westy, 18 credential, 61 provider, 20 engine, 29 context and 30 stream checks. Applicable independent Windows PHP checks passed 75/61/20/29/30; the credential fixture requires Unix paths and permissions. The final PR7 formatting also passed those applicable independent checks. No paid inference was used.

The complete test-only CI run [37216468037](https://github.com/Seckcey/8westit_webapp/actions/runs/37216468037) at aggregate c1376bd passed Windows agent/assertion, signing readiness, Linux packages, macOS native, realtime backend, ShellCheck and two-tenant database isolation. The overall run failed in PHP, repository and browser checks. All identified repairs are now assembled: the closed-resolver follow-up passed 263 pure tenancy checks; the attention fixture passed its existing interactions at 1440 and 390 pixels with no page, console or PHP errors; the unmodified repository secret guard passed all eight checks and the public-catalog boundary check passed. The full aggregate run [37219782811](https://github.com/Seckcey/8westit_webapp/actions/runs/37219782811) passed all 12 lanes at exact source 6b3bc32714644ccb973c77bf0617463dbe66655a: scope, ShellCheck, PHP, repository, browser, two-tenant database, realtime, signing readiness, Windows build/assertions, Linux packages, macOS native and the final gate. Later changes to this document do not change that tested application source. The browser fixture has a pre-existing clipped desktop ignore popup; its interaction proof is not broad visual acceptance.

Real standard-user Windows acceptance remains required. A test-only MSI is not a production-signed published release. Version 1.26.0 is provisionally reserved; this candidate has not bumped the existing 1.25.2 version or published a replacement same-version package.

The coupled Safeharbor candidate must include final tenant-AI receipts and desktop continuation. ID must supply the reviewed encrypted store, signed resolver, immutable bindings and per-application service configuration. Production release must verify source gaps, backups, rollback, actual writer closure and held release locks before additive migrations. Existing internal AI bindings must be prepared before consumer activation. Desktop control additionally needs its dedicated bounded noswap transient store and monitored cleanup. These prerequisites are not inferred from a source merge.

Real Windows acceptance needs an assigned isolated machine. Browser navigation, capture/input, ordinary action usability, delayed approval, manual takeover, Stop, locking, multiple users, UAC handoff, restart and uninstall have not been accepted on a live Windows desktop.

See [tenant AI](TENANT_AI.md), [capability policy](westy-capability-policy.md), [desktop contract](WESTY_DESKTOP_CONTRACT_V1.md) and [desktop evidence](WESTY_DESKTOP_VALIDATION_2026-10-04.md) for the component contracts, configuration and limits.
## Server and package release boundaries

A server-only release can use the existing accepted Windows installer and installed Milepost agents for ordinary diagnostics and repair. The reviewed portal availability correction offers computer-task controls only after an authorized, unexpired companion connects; unavailable native configuration does not establish a connected companion. Replies and audit routing retain the same originating conversation.

Milepost's server artifact allowlist excludes binaries, templates and protected configuration. Its download/update routes must keep the current accepted artifact hashes, signing evidence, version targets and canary policy. Every new full/lite Windows package built from this candidate includes the companion, so all new Windows package/template signing, publication and update-target changes remain held until actual Windows acceptance. No version or replacement same-version package is authorized by a server-only release.

The server-only path still requires the final coupled Safeharbor/ID sources and configuration, reviewed tenant bindings, exact additive migration prerequisites, actual backup/restore and writer closure, in-flight work checks, rollback and held release locks. These are release gates, not completed production evidence. The identity and Safeharbor tenant-AI schema-only window must retain existing application source/configuration and immutable grants; the separately reviewed future-table grant comes after accepted reopening and before a fresh application-source release.
