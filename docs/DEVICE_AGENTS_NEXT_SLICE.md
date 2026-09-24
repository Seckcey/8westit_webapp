# Device coverage: combined implementation slice

This document records the earlier PR #529 slice. The subsequent Linux 0.2.0 / Mac 0.5.0 /
Android operations work is tracked in
[`deployment/NATIVE_DEVICE_OPERATIONS_2026_09_24.md`](deployment/NATIVE_DEVICE_OPERATIONS_2026_09_24.md).
PR #532 is deployed at `951983db7d392d3f54dc587b6553aa9da2adfd56`; that record separates shipped
capabilities from pending owner installation and Google/device acceptance. Capability limits below
describe the historical PR #529 slice, not the subsequently published binaries.

Owner authorization: 2026-09-23. Work started on `codex/device-agents-next-slice-20260923` from
`cbca3d8`. The owner approved parallel development with one branch and one deployment, including
Linux activation. Do not open or deploy a separate flag-only change. A feature is not complete just
because its code is present while its intended users cannot use it.

## Delivery scope

| Track | This slice | Release evidence |
| --- | --- | --- |
| Linux | Existing outbound-only L1 agent, amd64 and arm64 Debian packages, installer publication and enabled delivery | Both package hashes and metadata, installation/lifecycle checks, portal enrollment and inventory, enabled live configuration |
| Mac | Agent 0.4.0 health inventory: uptime, load, estimated available memory, observed FileVault/SIP/firewall posture | Parser and timeout tests, Darwin builds, normalized/authenticated inventory, honest rendering; native endpoint acceptance separately identified |
| Android | Customer-scoped Android Enterprise inventory connector, setup/mapping UI and read-only sync | Tenant/client ownership, trusted enterprise binding, safe credentials, complete bounded snapshot sync, migration verification and UI acceptance |

No desktop command runner is added to Mac, Linux, or Android by this slice. Mac health has no Jamf
dependency and no Remote In readiness prerequisite. Android Enterprise uses Google's Android Device
Policy; this is not a custom Android daemon or an implemented remote-control service. The Android
inventory connector does not yet issue enrollment tokens, install apps, apply policies, or wipe devices.

## Impact and isolation

- Preserve the dirty primary checkout. All three agents edit assigned files in one shared worktree.
- Shared portal changes cover the capability/platform vocabulary, inventory normalization and its
  locked authorization check, inventory presentation, Android navigation, and scoped-table registration.
- Mac data remains in existing inventory snapshots, using server receipt time. No Mac database migration.
- Android has dedicated tenant/client-owned tables and a dedicated additive migration, including the
  unique `(tenant_id, id)` client index required by its composite ownership foreign keys. Provider credentials
  remain server-side outside the served tree. A server-configured enterprise binding is required before
  a tenant administrator can access provider device data.
- Existing Windows jobs, remote sessions, customer activations and Central device service contracts retain
  their current scope. Android cannot inherit Linux or Windows actions, even through forged capabilities.

## Release requirements

1. Review and test the combined tree locally and on Coastline. Container builds never run on the desktop.
2. Coordinate with the `Continue Central implementation` task before merge/deploy. It owns its dedicated
   Central service files in a separate worktree. Include both merged histories and reread production's
   current release marker immediately before preparing the release.
3. Apply and verify the additive Android migration in the combined release session before activating
   the new portal routes. Preserve existing database and configuration backup/rollback controls.
4. Publish both verified Linux packages and their source-bound manifest in the same release session,
   set exact pins/version, and enable Linux delivery. Do not report deployment complete while Linux is off.
5. Publish both Mac 0.4.0 binaries and their source-bound manifest, with exact digest pins. Prepare the Mac
   configuration from the current file after Linux publication so neither change overwrites the other.
6. Verify signed-in Add Computers, authenticated package delivery and a real Linux enrollment. Native
   Mac acceptance and Google-provider/device acceptance must be reported separately from synthetic tests.
7. Stop only this task's Coastline test containers after use. Record actual outcomes and unresolved
   external prerequisites, not inferred acceptance from CI or successful HTTP responses alone.

Google project/service-account authorization and an enterprise enrolled with Android Enterprise are
external setup prerequisites. The UI must show the exact setup needed rather than hide the feature behind
a general feature switch. A successful code build does not establish provider eligibility or enrolled-device
acceptance. Apple native installation/signing and endpoint acceptance likewise require their actual evidence.

## Coordination

The Central task confirmed branch `codex/central-protection-20260924`, also based on `cbca3d8`.
It will avoid agent, inventory, capabilities, tenancy and shared portal changes. This task avoids its
`central_devices` and Central lifecycle service files. Both tasks notify the other before release and
must never overwrite a later production revision with an older source tree.

## Published outcome — 2026-09-24 UTC

PR #529 is merged and deployed at `a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`, including Central PR #528.
Linux is enabled, both Debian architectures are published, and both Mac 0.4.0 binaries are published.
The Android schema is exact and its protected pilot credentials authenticated with Google. Its enterprise
has not been created and quota approval remains pending, so provider inventory is not yet verified.
Signed-in Linux setup and Android setup-required pages passed acceptance; Central's independent signed
service and desktop/mobile regression checks also passed. After the owner installed on Coastline,
native Linux enrollment, continuing heartbeat, inventory and signed-in health-page acceptance passed
on September 24 UTC. The service remains running and enabled at boot. Native Mac acceptance is pending.
See the [release record](deployment/DEVICE_AGENTS_RELEASE_2026_09_24.md) for hashes, receipts and remaining gates.
