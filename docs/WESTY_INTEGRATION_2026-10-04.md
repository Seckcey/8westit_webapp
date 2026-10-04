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

The only AI assembly conflict was the shared fresh-MSP test. Its owner explicitly handed back the complete 56-check version from 28006d4, retained byte-for-byte (SHA256 f9b8098afb4f31f5be586e9c903fda94708fd400b80a1807727b73a4f93b5f15). Native, installer, desktop and protected migration source was unchanged by that merge. Shared provider files pin d8165e2 from Westy PR6, merged upstream as 6aa520a917b8bb7c9af63458d6f7b4728541030d.

## Evidence and remaining gates

Device/desktop combined MySQL evidence passed 77 desktop authority,160 tenancy,34 policy migration and27 desktop migration checks. The signed TLS/MySQL MSP fixture passed56 activation, intake and delivery checks with the exact device source and AI overlay; an independent worker compared that archive against its declared sources with zero differences. These are synthetic fixture proofs. Full assembled-source CI remains required.

Shared provider tests passed on Linux with synthetic transports:75 existing Westy,18 credential,61 provider,20 engine,29 context and30 stream checks. Applicable independent Windows PHP checks passed75/61/20/29/30; the credential fixture requires Unix paths and permissions. No paid inference was used.

The earlier e1b5773 hosted Windows build and signing-readiness lanes passed with native/installer bytes retained here. Final aggregate manual CI and real standard-user Windows acceptance are still required. A test-only MSI is not a production-signed published release. Version1.26.0 is provisionally reserved; this candidate has not bumped the existing1.25.2 version or published a replacement same-version package.

The coupled Safeharbor candidate must include final tenant-AI receipts and desktop continuation. ID must supply the reviewed encrypted store, signed resolver, immutable bindings and per-application service configuration. Production release must verify source gaps, backups, rollback, actual writer closure and held release locks before additive migrations. Existing internal AI bindings must be prepared before consumer activation. Desktop control additionally needs its dedicated bounded noswap transient store and monitored cleanup. These prerequisites are not inferred from a source merge.

Real Windows acceptance needs an assigned isolated machine. Browser navigation, capture/input, ordinary action usability, delayed approval, manual takeover, Stop, locking, multiple users, UAC handoff, restart and uninstall have not been accepted on a live Windows desktop.

See [tenant AI](TENANT_AI.md), [capability policy](westy-capability-policy.md), [desktop contract](WESTY_DESKTOP_CONTRACT_V1.md) and [desktop evidence](WESTY_DESKTOP_VALIDATION_2026-10-04.md) for the component contracts, configuration and limits.
