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

PowerShell inspection accepts one source plus at most five typed transforms. It does not accept arbitrary syntax, remote execution parameters, calculated properties, script blocks, unknown modules, or PowerShell smart-quote delimiters. Values are encoded as literals and the receiver independently verifies the exact script hash. Each command has a 30-second deadline and 16 KiB per output stream; typed diagnostics also have a 100-row terminal cap; truncation and errors are explicit. Timeouts and interrupted execution report uncertainty.

## Delivery and continuing work

Queueing, claiming and starting are distinct states. A claimed payload is never redelivered. The companion records command IDs and hashes before starting, launches a no-profile PowerShell child inside a Windows kill-on-close job, and kills descendants on Stop or timeout. Native leases recheck current identity, customer membership, pairing, diagnostics policy and staff ownership where applicable. A late actual receipt can reconcile a stopped command; it cannot authorize another execution.

### Shell timing and validation refusals

The native clock repair negotiates `clock_version: 1` on `shell_poll`. Only opted-in requests receive a typed `shell_clock` containing version 1 and the server's response time in Unix milliseconds, rounded upward. It is part of the authenticated HTTPS native response from the fixed paired origin; HTTP Date headers, model data and the laptop's wall clock do not establish shell authority. Old clients retain the exact previous response shape. Deploy the compatible Milepost backend before installing the updated companion.

The companion requires the response clock for a delivered command. It checks that the original expiry is after that server sample and at most 180 seconds away, subtracts the entire locally measured request round trip, then consumes the remainder using `Stopwatch`. This is deliberately conservative for asymmetric or delayed responses. It never changes Windows time, extends the stored server expiry, or refreshes the command's countdown. Local wall-clock jumps cannot renew it. Server start/lease checks and the 30-second process deadline remain in force. The regression reproduces a laptop six seconds behind the server, which previously made a newly issued 180-second expiry fail local validation before start.

Malformed or expired delivery can send `shell_refuse` only with a validated exact session, action ID and fingerprint. The server accepts only the fixed reasons `native_invalid_wire`, `native_clock_invalid`, `native_deadline_expired` and `native_invalid_command`, and only settles a claimed action with no recorded start. Its receipt has empty stdout and the fixed reason in stderr; the audit contains metadata only. Running, unknown and terminal outcomes are unchanged. Missing/invalid correlation or a lost response cannot establish non-execution. The companion displays a bounded failure status and never replays the command. Refusal receipts remain available when cleanup is unhealthy, like Stop and result receipts.

Tests use synthetic clocks and typed native response parsing without executing the fixture scripts; MySQL tests verify negotiation, unchanged expiry, exact refusal correlation, terminal immutability and unknown-execution fences. Source validation is separate from signed installation and real laptop acceptance. A previously cancelled request stays cancelled.

### Staff execution and receipt ownership

Staff native execution retains the original `jobs.id`, repair generation, diagnostic session, probe hash and staff issuer. The native participant's current customer identity is an additional restriction. Reservation sets `repair_executions.owner_token` to exactly 64 ASCII characters: `native:` plus 57 random hexadecimal characters, before commit. The existing CHAR(64) column and unique index remain unchanged. Current consumers use opaque equality or the explicit route-prefix guard; they do not parse a hexadecimal integer. Start and result binding also verify the original probe ID, probe-to-job link, script hash, session, issuer and execution generation. Service claim and both polling/realtime result paths reject that route even when the optional shell ledger is missing. Route checks and writes take the same tenant/device/job locks. There is no fallback after native reservation or claim. Rollback to software unaware of this marker requires a writer freeze and reconciliation of every native reservation first.

The local Stop button withdraws companion check presence and cancels queued work. Future native checks remain paused until the person chooses **Resume computer checks** or reconnects. A desktop session marked `stopped` means screen control ended; fresh check presence is separate and does not grant screen access. No eligible native presence means a new staff job can select unattended service execution before dispatch. A previously native-bound job never changes route.

The Safeharbor continuation is private to its original customer, conversation and browser/companion session. Only a terminal execution receipt can advance its sequence. Concurrent or repeated resumes cannot spend for the same step twice. Provider replay items preserve native provider object shapes. Images and UI Automation observations are not retained in durable replay; a resumed model must observe again. Current model, credential revision, provider availability, budgets and admission checks still apply. A run expires after 30 minutes, admits at most five asynchronous waits within the existing six paid-attempt bound, and stops when its origin stops.

An alert is verified only by fresh, matching monitoring evidence after the actual job result. A model report, queued job, zero exit code alone, unrelated drive measurement, or old recovery sample cannot close it. The existing whole-queue approval pause remains unchanged.

## Data and maintenance

Scripts waiting for native delivery use the existing private noswap tmpfs, expire after 30 seconds and are consumed once. Execution reservations expire within three minutes. Output is scrubbed at the native and server boundaries; shell result bodies expire after one day. Staff results also enter the original staff job and follow its existing retention policy. Private provider continuations are erased on completion, Stop or expiry. Metadata contains identities, hashes, states and timing rather than script/output copies. Terminal shell metadata is retained 90 days. An unknown mutation is retained as a device fence until actual reconciliation; retention never releases it silently.

The existing desktop cleanup schedule prunes these records. Cleanup failure blocks new execution while preserving Stop, result collection and receipt reads. There is no additional timer or scheduler.

## Deployment and rollback

Production deployment, signing, installation and actual endpoint acceptance remain separate release-owner gates. This document describes source behavior, not a live deployment claim.

The native clock repair reserves agent **1.26.5** and MSI **1.26.5.0**; the companion pairing version remains **0.1.1**, with clock support negotiated explicitly on each shell poll. The earlier 1.26.4 general-tools package must not be reused for these changed binaries. The approved icon packaging from PR #604 is included in the candidate's base. The MSI retains its existing UpgradeCode, component identities and major-upgrade sequencing. The coordinator owns signing, the versioned release and live acceptance; green source/package tests do not establish a signed or installed upgrade. Install the compatible backend first; no fleet publication is implied by preparing this candidate.

Deploy the compatible pairing receiver before installing companion 0.1.1. Its explicit supported-version list is 0.1.0 and 0.1.1; unknown versions remain refused, with all existing identity and consent checks intact. The hosted upgrade test rebuilds predecessor commit `c1b94cd5735182393255ce013fdab60f93200b0b`, installs its agent 1.26.3 / companion 0.1.0, and checks transactional rollback and the current upgrade with exact payload hashes and retained synthetic configuration/identity. That unsigned source rebuild is not the previously published signed MSI. Actual signed-artifact and live-PC acceptance remain separate release-owner checks.

1. Validate the exact candidate and both schema catalogs. Keep the existing desktop/capability/queue receipts and verified rollback.
2. Under the established write freeze, apply the new Milepost `endpoint_shell` migration with the protected package runner. It requires the original verified desktop, capability-policy and queue receipts, a new backup and pre-DDL intent. Partial or unreceipted final schemas require operator recovery, never replay. The canonical module is `portal/db/modules/endpoint_shell.json`.
3. Apply Safeharbor's `deploy/endpoint_tool_runs_migration.php` through its root-only protected CLI, using a private external evidence directory and the exact target/database confirmation. Its canonical schema includes the same table and immutable identity triggers.
4. Release compatible server and signed companion versions, then verify the complete user path on an explicitly authorized test endpoint. An older companion reports no new policy presence and cannot receive shell commands.
5. Before rollback, stop new intake, cancel unstarted work, collect actual receipts and reconcile unknown/delivered native jobs. Preserve ledgers and receipts. Do not drop tables or restart background delivery for a native reservation.

### Rollback to a release without native routing

The release owner must retain the new writer code until reconciliation is complete. An old writer does not recognize the `native:` marker. Disabling the optional shell tables alone is unsafe.

1. Acquire the established release lock and record the exact running/candidate heads. Put new command submissions behind maintenance, stop alert/automation/repair intake workers, and prevent staff/customer command creation through HTTP and realtime. Keep the new native result receiver available only while gathering outstanding results.
2. Use the new Stop/cancel paths to retire every queued or claimed-but-unstarted native action. Keep collecting real receipts for delivered commands. Unknown delivered commands remain blocked; a timeout, expired lease, or missing companion is not reconciliation.
3. With writers frozen, verify there are no active shell actions and no unresolved native jobs. Record the following read-only inventory with the release evidence (use the actual tenant selection as required):

```sql
SELECT r.tenant_id, r.agent_id, r.generation, r.job_id,
       r.subject_id AS probe_id, r.delivered_at, r.refused_at,
       j.status, j.exit_code
FROM repair_executions r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
WHERE r.owner_token LIKE 'native:%'
  AND (j.status IN ('queued','running')
       OR (r.delivered_at IS NOT NULL AND j.exit_code IS NULL));
SELECT tenant_id, agent_id, action_id, job_id, state
FROM endpoint_shell_actions
WHERE state IN ('queued','claimed','running','unknown');
```

4. Both inventories must be empty, or the release owner must hold rollback for separately reviewed, attributable reconciliation covering both ledgers. Never erase a marker, replace it with a background token, fabricate an exit code, or delete an unknown row to satisfy this gate.
5. Freeze all remaining result writers, including `/api/jobs.php`, `/api/svc/job_result.php`, `/api/desktop_native.php` and the signed desktop service endpoint. Recheck under that freeze, preserve backups/ledgers/receipts, and only then replace the application. Restore command intake after the rollback release passes its own health and authority checks. No migration reversal or table drop is part of this procedure.

A reservation rollback can leave a private volatile payload without a SQL action. It cannot be polled by either route and is removed by the existing thirty-second transient pruner. A committed route survives process loss; a lost claim/start response never causes redelivery.

## Validation status

### October 8 observation, approval and completion follow-up (private package)

The follow-up reserves Agent **1.26.12**, Companion **0.1.8** and MSI
**1.26.12.0**. It starts from the frozen 1.26.11 source
`03ef3a0facff47b1b40d0881306b46db6dc07db3`, adds the reviewed native control
repair from [PR #648](https://github.com/Seckcey/8westit_webapp/pull/648), and
updates only version literals, their existing assertions and this status.
The matching Safeharbor candidate is
`e50ad5198d9267fb1fa469c7a303f365de2b6694`: deployed `74e36c17` plus the
seven reviewed paths from
[PR #194](https://github.com/Seckcey/8_west_helpdesk/pull/194).
Branding, catalog, clock, employee-access and feedback changes reserved for the
later release are excluded. The signed 1.26.11 package and its receipts remain
unchanged. The separately verified private 1.26.12 package is described below;
source checks and private delivery do not establish installation or acceptance.

After a slow independent review, native preflight captures the target again and
checks its fresh age and unchanged identity/geometry. The original reviewed
observation is never retimed or replaced. A valid action classified as needing
human approval reaches the existing exact-action dialog; input still requires
the final fresh, one-use claim with matching approval fingerprint, expiry and
Stop checks. The production preparation path passes 238 synthetic desktop
contract assertions and a clean net48 build. These are source checks; real
browser/native application acceptance remains with Frankie.

Safeharbor preserves the public execution receipt when its private observation
expires. Final output is saved before exact task-bound control cleanup; missing
or replaced bindings keep truthful stop uncertainty without replaying paid output
or input. Earlier confirmed Stop receipts remain confirmed. Controller-surface
protection, explicit Stop and unknown execution history are unchanged.

Safeharbor's exact repair is deployed at `e50ad519`; the original report schedule
is restored. Milepost remains at audited runtime `cc25a818`, whose portal source
matches the native candidate. Paired runtime, service, schema and cleanup evidence
was reviewed at **2026-10-09 05:03:46 UTC**. Existing provider results retain their
original times and sources; no provider request was repeated for this repair.
[Private run 37887789857](https://github.com/Seckcey/8westit_webapp/actions/runs/37887789857)
succeeded at **05:19:49 UTC**. Independent review verified all three signatures,
versions, source archives and all eleven actual embedded Full MSI files.
The MSI is **114192384 bytes**, SHA-256
`2dfa3c65afc73ad0cdcb78991dd04057e53b94285c2452d7f3a2e20d7b508874`.
The signing policy is closed again through
[PR #651](https://github.com/Seckcey/8westit_webapp/pull/651), preserving all source
and workflow pins. The existing laptop owner staged the exact MSI in Downloads
on 8WV-FRANKIE at **05:33:35 UTC**, rechecked its size/hash/signature/version
and did not run it. Frankie installs and tests it. The earlier browser/Notepad failures and unknown job 4446
remain evidence, with no replay or clearance. Full control parity is unproven.
See [the detailed delivery record](WESTY_PRIVATE_GENERAL_ACCEPTANCE.md).

### Historical October 8 browser, desktop and takeover repair

This repair reserves Agent **1.26.11**, Companion **0.1.7** and MSI **1.26.11.0**
for the next private candidate. MSI upgrades remove strictly older versions, so
the changed binaries must not reuse the earlier 1.26.10 package identity. These
source literals do not establish a signed package, installation or live release.

Ordinary mouse movement, clicks and keyboard activity no longer cancel a Westy
task. Use the existing floating **Take control** button, **Ctrl+Alt+F12**, or an
explicit **Stop** control to end it. Windows lock/logoff, secure desktops, account
and device authorization, and elevation boundaries remain enforced. A changed
foreground window requires fresh target selection; old coordinates are not reused.

Only explicit native Stop/takeover pauses future computer requests. A completed
or refused desktop task, unknown desktop result, expired task, or bounded UI
Automation read failure does not turn on the persistent “Resume computer checks”
pause. Unknown input receipts remain unknown and are never replayed. Actual
connection/session loss still cancels work that cannot continue.

Browser acquisition reads the browser-owned top-level document URL and native
toolbar separately from page content. It supports current address-control roles
and IDs and recovers a full URL when the omnibox displays an elided address. It
does not invent a scheme, read an origin from a page title, or accept page controls
impersonating the address bar. Controller surfaces and unavailable origin evidence
remain explicit. This corrects source-level acquisition defects; the exact UIA
condition behind the owner's screenshot has not been observed independently.

General desktop actions and application launch apply the existing persistent
execution-guard preference to support history too: missing/Allow permits the new
authorized request; explicit Deny retains the support hold. Current account,
device, application and saved tool permissions still apply. No old support case,
execution, approval or job is retired, cleared or replayed by this change.

The paired Safeharbor change waits for the launch review deadline and distinguishes
a confirmed rejected enqueue from an uncertain dispatch. It can obtain fresh
evidence after a refused action or unavailable read within the same request. OS
input acceptance and successful user-task completion remain separate facts.

Focused synthetic validation passed 210 native contract assertions, 315 cumulative
Milepost MySQL assertions and 373 cumulative Safeharbor control assertions on
isolated Coastline resources. The Windows companion Release build passed with
zero warnings and errors. These are source checks, not signed installation or
physical device acceptance.
Hosted Windows launch passed at frozen source
`03ef3a0facff47b1b40d0881306b46db6dc07db3`, paired with merged Safeharbor
`74e36c17942103227e6e6f144adfaaf6e9a921f8`. Full Milepost CI and release-owner
integration/signing remain separate gates.
The production-assembly Windows fixture now checks that passive monitor types are
absent and exercises the actual Take control button and hotkey handler. The private
signing policy now binds the exact new source pair and remains disabled with null
execution/readiness/expiry fields. Its closed inventory includes the new browser
helper and exact passive-hook removal; both hook files must be absent from the
candidate tree and checkout. The [private preparation record](WESTY_PRIVATE_GENERAL_ACCEPTANCE.md)
contains the source hashes and 216 policy/eight workflow check evidence. Fresh
paired readiness, signing and physical acceptance remain pending. No new laptop
acceptance was run. Frankie
reported temporary-file cleanup **passed**; browser navigation and the Notepad
edit **failed** in the October 8 owner run. Those results are additive to the
earlier 1.26.9 failures and the frozen 21:10:33 UTC checkpoint, not replacements.

### Earlier validation record

Hosted Windows execution passes 21 shell checks, 115 existing desktop contracts and 25 launch assertions, including the downstream service-peer trust fixture. Real MySQL shell authority passes 111 checks. Isolated Safeharbor continuation passes 111 checks including actual background-health receipt continuation. The actual rendered portal passed desktop (1440 px) and mobile (390 px) wait/resume-once, Stop, preference, private-state reset, layout and console checks with synthetic service responses. Full hosted migration/alert suites and release-owner signed installation/live endpoint acceptance remain required. No performance improvement is claimed without a measured comparison.
