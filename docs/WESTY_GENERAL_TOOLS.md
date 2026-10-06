# Westy general computer tools

This source adds composable diagnostic pipelines and exact, locally approved PowerShell scripts to the existing ordinary-user Windows companion. The customer chat receives the actual bounded result and can continue its investigation. It does not install Codex or introduce another model subscription. Inference uses the customer's currently selected, authorized provider and model through the existing tenant AI interface.

## Capability and authority

| Task | Execution and approval |
| --- | --- |
| Processes, services, disks, memory, network connections, approved event logs and CIM classes | Model-selected typed pipeline, independently compiled by PHP and Windows against `portal/resources/endpoint-shell-policy.json`. Automatic under current diagnostics policy; personal ask mode or tenant restrictions require exact local approval. |
| Arbitrary customer PowerShell | Exact script and effect displayed in the companion. Requires local approval; runs as the signed-in Windows user. No elevation, credentials, profile, or execution-policy bypass. |
| Screen observation and input | Existing separately consented desktop contract. Shell and screen requests serialize on the same device; shell execution invalidates the previous observation. |
| Staff alert diagnosis | Uses the existing staff diagnostic session, probe, queue and canonical job. An eligible companion executes the same job; otherwise the service route is selected before dispatch. |
| Staff model-proposed repair beyond recipes | Existing exact-script staff approval and service execution. This release does not automatically authorize arbitrary repairs or turn a participant's customer grant into staff authority. |
| Linux, macOS, headless Windows, absent/ambiguous companion | No new customer shell executor. Staff work retains the existing service route when selected before dispatch. |

PowerShell inspection accepts one source plus at most five typed transforms. It does not accept arbitrary syntax, remote execution parameters, calculated properties, script blocks, unknown modules, or PowerShell smart-quote delimiters. Values are encoded as literals and the receiver independently verifies the exact script hash. Each command has a 30-second deadline, a 100-row terminal cap and 16 KiB per output stream; truncation and errors are explicit. Timeouts and interrupted execution report uncertainty.

## Delivery and continuing work

Queueing, claiming and starting are distinct states. A claimed payload is never redelivered. The companion records command IDs and hashes before starting, launches a no-profile PowerShell child inside a Windows kill-on-close job, and kills descendants on Stop or timeout. Native leases recheck current identity, customer membership, pairing, diagnostics policy and staff ownership where applicable. A late actual receipt can reconcile a stopped command; it cannot authorize another execution.

Staff native execution retains the original `jobs.id`, repair generation, diagnostic session, probe hash and staff issuer. The native participant's current customer identity is an additional restriction. Reservation sets an opaque `repair_executions.owner_token` with the `native:` route prefix before commit. Service claim and both polling/realtime result paths reject that route even when the optional shell ledger is missing. Route checks and writes take the same tenant/device/job locks. There is no fallback after native reservation or claim. Rollback to software unaware of this marker requires a writer freeze and reconciliation of every native reservation first.

The Safeharbor continuation is private to its original customer, conversation and browser/companion session. Only a terminal execution receipt can advance its sequence. Concurrent or repeated resumes cannot spend for the same step twice. Provider replay items preserve native provider object shapes. Images and UI Automation observations are not retained in durable replay; a resumed model must observe again. Current model, credential revision, provider availability, budgets and admission checks still apply. A run expires after 30 minutes, admits at most five asynchronous waits within the existing six paid-attempt bound, and stops when its origin stops.

An alert is verified only by fresh, matching monitoring evidence after the actual job result. A model report, queued job, zero exit code alone, unrelated drive measurement, or old recovery sample cannot close it. The existing whole-queue approval pause remains unchanged.

## Data and maintenance

Scripts waiting for native delivery use the existing private noswap tmpfs, expire after 30 seconds and are consumed once. Execution reservations expire within three minutes. Output is scrubbed at the native and server boundaries; shell result bodies expire after one day. Staff results also enter the original staff job and follow its existing retention policy. Private provider continuations are erased on completion, Stop or expiry. Metadata contains identities, hashes, states and timing rather than script/output copies. Terminal shell metadata is retained 90 days. An unknown mutation is retained as a device fence until actual reconciliation; retention never releases it silently.

The existing desktop cleanup schedule prunes these records. Cleanup failure blocks new execution while preserving Stop, result collection and receipt reads. There is no additional timer or scheduler.

## Deployment and rollback

Production deployment, signing, installation and actual endpoint acceptance remain separate release-owner gates. This document describes source behavior, not a live deployment claim.

1. Validate the exact candidate and both schema catalogs. Keep the existing desktop/capability/queue receipts and verified rollback.
2. Under the established write freeze, apply the new Milepost `endpoint_shell` migration with the protected package runner. It requires the original verified desktop, capability-policy and queue receipts, a new backup and pre-DDL intent. Partial or unreceipted final schemas require operator recovery, never replay. The canonical module is `portal/db/modules/endpoint_shell.json`.
3. Apply Safeharbor's `deploy/endpoint_tool_runs_migration.php` through its root-only protected CLI, using a private external evidence directory and the exact target/database confirmation. Its canonical schema includes the same table and immutable identity triggers.
4. Release compatible server and signed companion versions, then verify the complete user path on an explicitly authorized test endpoint. An older companion reports no new policy presence and cannot receive shell commands.
5. Before rollback, stop new intake, cancel unstarted work, collect actual receipts and reconcile unknown/delivered native jobs. Preserve ledgers and receipts. Do not drop tables or restart background delivery for a native reservation.

## Validation status

Focused policy, cross-language compiler parity and customer multi-step continuation tests pass in local/isolated environments. Hosted CI is required for the actual Windows executor, native noswap transport and protected migration chain. End-to-end browser acceptance, signed installation and live endpoint acceptance are pending. No performance improvement is claimed without a measured comparison.
