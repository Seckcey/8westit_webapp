# Westy general endpoint runtime

This is an implementation contract for the general endpoint work. It is not a
production acceptance receipt. The independently released temporary-preview fix
is documented in `WESTY_TEMP_RESULT_REPAIR_2026-10-06.md`.

## Reused execution component

The server compatibility floor for future SYSTEM claim delivery is described in
[`WESTY_TERMINAL_DELIVERY.md`](WESTY_TERMINAL_DELIVERY.md). The compatibility floor does not
enable the protocol or change native execution.

Westy uses the unmodified OpenAI Codex CLI **0.160.1** in
`exec-server --listen stdio` mode. The source tag resolves to
`d27764b82f7118f674371e6d6e76271d9d606edb`. The selected Windows x64 executable
is pinned by its SHA-256 in `agent/EndpointRuntime/runtime.json` and in the
native adapter. The adapter holds the executable and its ancestor directories
against replacement while it runs, checks the binary digest, and verifies the
executor build identity during initialization. A missing or different binary
fails closed. There is no automatic upstream upgrade.

The upstream executor's protocol is experimental. Its release README omits the
required `process/write.writeId` field; the integration uses the exact release's
protocol structures and tests against the actual signed binary. The handshake
reports `executorVersion=0.0.0` for this artifact despite CLI version 0.160.1, so
that field is not a version or trust check. `providerId` is a compatibility check,
not a substitute for the executable digest.

This mode needs no Codex desktop application, model sign-in or ChatGPT subscription.
Westy's existing server provider selection and MSP credentials remain separate.
The helper gets a private runtime home and a limited environment; model credentials,
Codex auth files, plugins and personal SSH configuration are not copied into it.
No network listener or Codex remote registration is opened. The uncompressed
artifact is 326,875,440 bytes, which must be accounted for in installer packaging.

The native adapter supports process start, sequenced output, follow-up stdin,
Stop, Windows ConPTY, bounded file reads/writes, metadata and directory listing.
Task commands travel over a private pipe after process supervision is established,
keeping script content off disk and the process command line. A kill-on-close
Windows job owns the executor and descendants. Losing authority or the transport
ends those processes. Effects which happened before Stop may remain; the result
is unknown until real evidence settles it, and execution is never replayed.

Startup uses three anonymous pipes with explicit BOM-free UTF-8, independently of
the host console code page. Windows inherits only the three child pipe handles.
The image starts suspended, enters the kill-on-close job, then resumes; task RPCs
remain unavailable until the pinned compatibility handshake succeeds. Startup
does not change process-global console encoding. The existing 15-second RPC
deadline and no-replay behavior apply. Real-binary checks cover UTF-8 with and
without a console BOM, code page 437, concurrent independent sessions, launch and
job-assignment refusal, cancelled initialization, handle cleanup and descendants.

The upstream Apache-2.0 license and NOTICE are retained under
`agent/EndpointRuntime/upstream`. `Fetch-Runtime.ps1` downloads only the pinned
artifact into ignored build output and checks its digest and Authenticode signature.
Distribution review must include the actual packaged artifact and applicable
upstream notices; this document is not a legal determination.

## SYSTEM terminal stage diagnostics

The source candidate for these diagnostics is Windows agent **1.26.23** (MSI
**1.26.23.0**) paired with Companion **0.1.19**. It retains the pinned executor
**0.160.1** and existing vendor and signing pins. Companion also includes the
previously merged ended-session page correction: its signed-out page at the
configured portal origin can remain visible after pairing ends, while reconnect
and crash handling stay unchanged. This version allocation is source preparation; signing, publication,
installed upgrade and actual native execution require separate release evidence.

The service opts into an optional per-action diagnostic callback through its
existing protected `RuntimeDiagnostics.Phase` logger (`phase=terminal_v2`). The
companion's existing three-argument peer constructor leaves this callback off.
Diagnostics do not decide execution, authority, timeout, retries, Stop or recovery.
A failed callback cannot change the action result. The service's existing
3,000-millisecond request budget and the immutable progress-only retry remain
unchanged. There are no polling records or new log roots, size limits or collectors.

Records contain only an action ID, fixed stage/outcome/error categories, bounded
elapsed milliseconds, numeric HRESULT/Windows error, and observed-start,
initial-authority, final-save and final-acknowledgment flags. They never include
commands, streams, paths, response bodies, exception messages/stacks/data, type
names, credentials or environment values.

`claim_saved` follows durable claim creation. `start_send` precedes the request;
`start_accepted` follows a parsed running response. `executor_init`/`executor_ready`
surround the pinned runtime initialization. `initial_authority` surrounds the
first current-authority exchange, before `process_start`. Later pipe/read/control
failures are classified as `execution`, not a failed process-start request.
`final_save` distinguishes local persistence from the server's `final_ack`;
`final_retire` separately records local removal of acknowledged output. `stop`
records the existing final request. A failed local save still permits an actual
available result to be delivered. A server acknowledgment recorded before failed
local retirement remains acknowledgment evidence, not permission to replay.

These records narrow an observed failure; they do not themselves prove completion
or settle historical UNKNOWN actions. Agent version text alone does not identify
the compiled runtime source, and a matching installed executor hash does not prove
initialization or command execution. Before any native release, bind the observed
released Agent artifact to its source and resolve the paired Agent/Companion
versions, package and signing identities with the release owner. Source/CI tests
and classic diagnostic jobs do not replace actual native SYSTEM first-progress
and final-result acceptance.

The EndpointRuntime harness covers lost/refused start replies, initialization
faults, initial authority loss, callback failure, local-save failure and lost final
acknowledgment with immutable no-replay receipts. Its `--diagnostics-only` mode
checks initialization faults without launching an executor or creating a fixture.
The ordinary full harness retains its real pinned-runtime checks; the disposable
SYSTEM storage lane also checks emitted stages and requires all 66 assertions.
Agent assertions exercise the actual fixed projection/logger adapter and throwing
sink; `--terminal-diagnostics-only` runs those checks with the existing scheduling
and Stop assertions. No desktop SYSTEM test, MSI installation or signing is part
of these assertions.

## Private terminal storage

Both participants use `.westy-terminal` under the Windows known-folder UserProfile
for their actual identity. The companion uses its signed-in user profile; the
SYSTEM service uses its own profile, normally
`C:\Windows\System32\config\systemprofile\.westy-terminal`. This uses the known-folder
API, not an environment-supplied or interactive-user path. The former proposed v2
LocalAppData and ProgramData paths were never released, so no receipts are migrated.
Legacy shell receipts, agent state and WebView storage keep their existing
locations. AppData, ProgramData and shared temporary directories are not assumed
to have trustworthy permissions. Actual hosted SYSTEM diagnostics found an
effective Users ACE on ProgramData with write-attribute and extended-attribute
rights; the unchanged trust policy correctly refuses that ancestry.

Before claiming a durable receipt or sending `terminal_start`, a storage lease
opens every existing ancestor with directory-list/read-control/read-attribute
access and without delete sharing. A metadata-only handle is insufficient to
block an empty directory's rename. It checks directory and
reparse attributes, owner and DACL through each same held handle. Only a fixed
local drive is supported. Ancestor ownership must belong to the actual token,
SYSTEM, Administrators or TrustedInstaller. Ordinary read and create-child rights
on a common ancestor are allowed; untrusted replacement, attribute/extended
attribute, ownership or DACL mutation rights refuse. Null DACLs, reparse points
and uninterpreted ACE forms refuse. OWNER RIGHTS is resolved against the actual
owner; a deny never excuses an unsafe allow.

The terminal root, Receipts, Runtime and action directory are created one child
at a time with their owner and protected current-token-only inheritable full-control
DACL supplied atomically at creation. Existing children must already match that
exact policy; Westy never adopts or rewrites their ACLs. Existing application
parents must pass the same ancestor checks; a missing or unsafe parent refuses
before dispatch. This does not depend on the optional updater having run.
All directory handles remain held through the immutable `CreateNew` claim,
execution, final result receipt and `terminal_stop`, then close in reverse order.
Receipt files contain only fingerprint and expiry, never command or output.

## Authority and product behavior

Ordinary work within an authenticated task uses general tools, including commands
outside the old diagnostic catalog. An independent server review examines the
actual proposal and task scope. It is not a proof that arbitrary code is harmless.
The review returns `ordinary`, `approval` or `refuse`. Personal YOLO can waive the
prompt for a completed `approval` review of the person's own user-context command
or input under the conditions below. A proposing model's safety label is never
an independent review. Review failure still requires approval; `refuse` never runs.

Tenant and personal restrictions narrow access. A general shell can manipulate
files and change the system, so disabling its file or repair grants also disables
that general shell route. An administrator-tool restriction prevents service
execution while retaining otherwise allowed user tools. The UI must explain this
relationship rather than promise file isolation while allowing arbitrary commands.

The signed-in companion executes in its actual user context. The authenticated
agent service executes in its actual SYSTEM context. Background alert work uses
the existing staff task, repair generation and device fence without needing a
chat window or screen-control toggle. Interactive operations remain on the signed-in
desktop, with target/session validation, Stop, user takeover and locked-desktop
handling. UAC, passwords, MFA and the secure desktop remain human controls.

Agent HTTP requests begin independently of the workflow cron process. The staff
SYSTEM branch initializes the diagnostic authority helpers before checking the
queue sponsor and execution approval; an idle poll cannot qualify a queued poll.
A claim reserves the existing action but does not record execution delivery. Start
rechecks current authority and records delivery once; progress settles the original
job and identical final receipts are idempotent. A lost claim is never replayed.
Stop, expired work, revoked staff authority and human ticket ownership still prevent
an old action from being dispatched.

The executor is not a browser or desktop automation API. Westy's existing
UIAutomation, screenshots and SendInput participant must provide actual browser
navigation, window discovery/selection, click, type, scroll and native-app control.
It does not inherit this Codex app's connectors, credentials or browser permissions.

A final model reply does not mean its command has finished. The original chat
keeps receipt refresh and Stop for its saved process, including after the inference
run expires. Execution and stdin still require an open, unexpired run. Every read
and Stop rechecks current actor access and the saved run, conversation, origin,
device, session, context and generation. Stop wins a concurrent read; unknown
outcomes retain their fence and never create another command or paid model call.
Safeharbor refreshes at most two saved processes per state request, oldest first,
and stores output only in the existing chat reply, not the ownership ledger.
Inference expiry erases replay and pending input; only content-free process
ownership survives until the parent chat's existing retention expires. Exact-account
erasure removes all matching run ownership immediately.

Temporary command output and input expire after one day on Milepost. Pruning
retains hashes, sequences, the execution fence, exit evidence and idempotency
identity. Late or duplicate progress cannot restore expired bytes. The chat's
ordinary retention policy applies to text already included in a reply; a later
receipt refresh removes the expired temporary output from its saved tool result
and displays the expiration notice. Pruning is not proof of successful execution.

Desktop review starts only against a capture no more than 15 seconds old. The
provider call holds no device ownership transaction and has a 40-second review
budget. A successful review grants at most 10 more seconds to dispatch its exact
binding. Before input, the native peer takes a distinct fresh capture and checks
the full target identity, tree, geometry, DPI, focus and origin. A late review
requires a new observation and review; it cannot extend the original capture age.

Staff alert proposals and their independent terminal reviewer are part of the
existing assistant approval fingerprint when the alert workflow is enabled.
Adding or changing either prompt makes the previous material approval stale.
The release owner must use the established staff review/activation path for the
new material; installing source does not create an approval. Alerts preserve the
original staff/session authority, tenant AI revision, repair generation and job.
An offline native executor or one device awaiting exact approval parks that device;
other eligible devices continue. The generic job poll never executes a job owned
by the native terminal route and still serves unrelated inventory work.

### Personal YOLO command preference

`terminal_preferences` returns a boolean `yolo` alongside `revision`,
`restrictions`, `execution_guard` and `general_commands_available`. It is stored
with the restrictions and guard in the existing
`endpoint_shell_preferences.tool_restrictions_json`, per tenant/client/subject.
There is no new tenant switch or migration. Missing preferences or a missing
`yolo` member mean `true`; explicit `false` persists.

YOLO waives the prompt only when all of these hold:

- The independent review completed with `review_available === true` and
  `decision === 'approval'`.
- The command runs in the authenticated person's own `user` context, with the
  existing account, device, pairing and origin checks still satisfied.
- This is customer work, not staff or alert work.
- Both the existing tenant and personal `automatic_diagnostics` switches are on.
- The person's saved `yolo` value is true.

An ordinary review retains its existing behavior. Either automatic-diagnostics
switch off still forces a prompt for ordinary and approval-reviewed work. Review
failure still prompts, and genuine refusal remains refused. SYSTEM approval,
Windows elevation, Stop, ownership checks, restrictions and the separate persistent
execution-guard Allow/Deny choice retain their existing behavior. Staff/alert work
still uses `westy_diag_fresh_level`; personal YOLO never substitutes for that path.
Preferences are rechecked at claim/start as well as review. Changing YOLO to false
before native start can therefore restore the approval requirement.

Each `write_stdin` input gets its own independent review. Both the original
command's approval requirement and the input's review must permit execution, or
the exact input needs approval. A failed input review cannot borrow a successful
command review. No prior command or uncertain result is replayed.

The repository's legacy `shell_queue` script path still requires approval.
At Milepost base `da0c6ab4`, a repository-wide search for `run_powershell` finds no
named adapter. The caller is in Safeharbor: verified snapshot
`cf56416afef062ecc409b37e22cd4b299674877f`,
`app/lib/portal_westy_shell.php:68-84` maps `run_powershell` to `mode='script'`,
and `app/lib/portal_westy_runs.php:191-200` dispatches it through `shell_queue`.
That snapshot is source evidence, not proof of the current Safeharbor deployment.
General `terminal_queue` commands also store `mode='script'`; this field alone
does not identify the legacy script API. This change does not add a caller adapter
or alter that API.

An update sends `revision`, `restrictions`, `execution_guard` and boolean `yolo`.
The two older update shapes (`revision`/`restrictions`, with optional
`execution_guard`) remain accepted and preserve the saved YOLO value, including
false. A valid update with a stale revision returns `preferences_changed`; a
present non-boolean `yolo`, including null, returns `invalid_request` (400) before
revision comparison, without writing. Reads always return a bool. For stored data only, the specified
null-coalescing decoder treats a corrupt `yolo:null` like an absent member, as true;
it does not repair the row on read. Other non-bool stored YOLO values are rejected.
A later valid update persists the effective bool. The API cannot create stored null.

**Release hold:** this is source behavior, not activation evidence. A Milepost
deployment makes YOLO on for customers without a saved false immediately. Hold
merge/deployment/default activation for the coordinated Safeharbor checkbox,
owned separately by General's personal Claude. That UI must expose the choice
only when the Milepost response contains `yolo`; verify the paired release's
checked default and saved unchecked state. This PR does not deploy either app.

**Rollback compatibility:** the decoder at `da0c6ab4` removes only
`execution_guard` before checking the exact restriction keys. A saved `yolo:true`
or `yolo:false` therefore makes that old reader throw `Invalid tool restrictions`;
this affects preference reads and customer terminal authority. Once a preference
update has persisted `yolo`, rolling back only the source to that decoder is not
a verified rollback. Compatibility must cover both decoding and preference writes.
At baseline `1d3269dd`, `endpoint_terminal_preferences` serializes only restrictions
and `execution_guard`: a decoder-only backport would still drop `yolo` when an
older client saves preferences. A saved false would then become missing and default
to true after forward restore.

PR #718 supplied the data-compatible predecessor, merged as
`dc726af40ef33d0ca1828619ccbe812b591f6b43`. Its old API deliberately differs
from this feature API. Keep tests and release receipts tied to their actual source
phase, rather than changing expected values based on which functions happen to load:

| Behavior | Compatible predecessor dc726af4 | This feature |
| --- | --- | --- |
| GET capability | No `yolo` field | Boolean `yolo` field |
| Explicit `yolo` POST | Unsupported field: 400, including bool/null | Bool accepted; null/non-bool: 400 before CAS |
| Old save when key is missing | Key remains absent | Effective default true is persisted |
| Old save when key is false/true | Existing bool preserved | Existing bool preserved |
| Existing stored null | Read defaults internally to true; old save preserves raw null | Read defaults to true without repair; valid save persists effective bool |
| Completed approval review, stored true | Existing approval requirement remains | Own eligible user command/input may waive the prompt under the conditions above |

The pinned predecessor's actual tests retain exact old GET/POST, independently
seeded missing/legacy rows, no-materialization, raw-null and no-waiver assertions.
Current tests cover the feature API and behavior. Historical receipts use actual
legacy `1d3269dd`, merged `dc726af4` and exact feature-head files in separate PHP
processes against synthetic MySQL. For each initial state and old save shape,
reset and assert row absence or guard/key presence and revision before GET/save.
Prove both first-install rollback to the intact legacy reader/writer when no future
key exists, and forward-written false/true surviving a compatible inverse save and
forward re-entry. Keep intact legacy-reader rejection and the decoder-only hybrid
legacy-writer key-loss negative controls distinct. No mirrored reader/writer model
substitutes for that evidence.

Source reconciliation follows the merged compatibility base without waiting for
production installation. Release remains separate: before a first installation
backed by legacy files, verify actual preexisting rows contain no unsupported future
key. The predecessor creates none on old saves. If future keys already exist,
retain a compatible fallback; never erase them. Before feature writes, deploy and
verify the actual compatible installed source/backup through the existing protected
procedure, preserving employee/native enforcement and intervening changes. Build
the feature package with that verified source as `expected_current_sha` and verify
both preference files in `baseline.tsv` and the actual backup. The receiver backs
up installed files; a Git commit or synthetic archive is not a live backup.

After feature writes, the paired inverse restores the verified compatible Milepost
source and agreed Safeharbor UI/proxy state. The older GET hides unsupported YOLO
controls; cached new payloads receive an honest 400. Preserve saved false/true/null,
CAS, subject/realm boundaries, restrictions, guard Deny and automatic diagnostics.
Never restore incompatible legacy preference files after future keys exist, delete
the key, rewrite false to true, reset preferences, or rewrite live data to accommodate
an old reader/writer. Paired UI/save/read acceptance and the actual source/data/backup
floor remain release gates, not prerequisites for this source reconciliation.

Validation uses the existing pure policy/decoder and real-MySQL terminal tests,
plus the unchanged staff/alert suite. Providers, endpoint claims and results are
synthetic; these tests do not establish signed-in UI, provider or physical-device
acceptance. No installer, native binary, schema or production configuration changes
are included.

## Schema installation

`portal/db/migrations/endpoint_terminal_v2.sql` ships as plain SQL with the code that needs it:

```bash
bash deploy/deploy.sh --migrate portal/db/migrations/endpoint_terminal_v2.sql
```

The deploy script dumps the database before it applies the file
([deploy/README.md](../deploy/README.md)). Existing populated data is admitted; the
migration is not gated on empty tables. If it stops part-way, inspect the actual
state against that dump before deciding on recovery; there is no automatic DDL
resume or blind replay. Source rollback alone neither reverses schema nor endpoint
effects.

Safeharbor separately requires `endpoint_tool_runs_v2.sql` through its protected
`deploy/endpoint_tool_runs_v2_migration.php` adapter and original v1 evidence.
It adds nullable process ownership while preserving every original run column
and identity trigger. Both applications must pass their own exact schema gates
before admitting the v2 tools; do not install one application's receipt as the
other application's migration evidence.

## Validation and remaining release gates

`endpoint_terminal_v2.sql` adds columns to existing tables and replaces the staff
binding check constraint; the constraint work is not purely additive. It adds the
new check before dropping the old one, so an interruption never leaves the table
without a binding constraint. Terminal admission refuses a partial column set,
both checks still present, or a missing replacement check. The release takes a
database dump first (the deploy script does this), inspects actual state after an
interruption, and verifies the final schema before admission. Do not replay the
DDL blindly. Reverting application files does
not reverse executed endpoint actions or automatically restore the old constraint.

The local `EndpointRuntime.Tests` harness exercises the actual pinned Windows
binary. It covers wrong-binary rejection, no-login startup, separate output and
exit codes, process identity and input deduplication, output cursors, cross-session
isolation, real filesystem RPC, ConPTY, Stop, descendant cleanup, immutable grants,
task input continuation and authority revocation. These are component tests,
not customer-endpoint or production claims.

Storage checks use a unique private fixture under the actual current profile,
label that token as non-SYSTEM, and verify permissive and differently protected
preplants, ancestor/private-child junctions, blocked concurrent rename, receipt
replay refusal, pre-dispatch refusal and lease retention through final receipt and
Stop. Synthetic outside canary bytes and ACLs must remain unchanged. The disposable
GitHub Windows 2025 lane additionally runs the storage cases under actual SYSTEM,
including a differently owned private preplant and actual pinned-runtime commands.
It first classifies the entire SYSTEM known-folder ancestry, then creates a
unique private fixture there as SYSTEM. It also proves actual ProgramData ancestry
refusal without creating a child or changing its ACL. The profile fixture is
checked for redirects and removed before success is recorded; the profile and
ProgramData ACLs must remain unchanged. Its unique scheduled task and separate
private ProgramData launcher are also removed afterward. It does
not change accounts, privileges or machine policy, and is never launched as SYSTEM
on the developer desktop. Neither identity proves an installed ordinary-user
endpoint or private signed acceptance.

TTY execution additionally requires the actual `ReleasePseudoConsole` export in
Windows `kernel32.dll`. The adapter checks the export, not the reported OS name.
Microsoft introduced this API in Windows 11 24H2 (build 26100) and Windows Server
2025. Without it, this pinned upstream runtime can report a process exit while its
ConPTY output remains open. Such endpoints refuse only `tty=true`; ordinary
commands, piped stdin, file operations, user/SYSTEM execution and the separate
browser/native desktop tools retain their existing availability and authority.
The upstream executable is unchanged.

Authenticated idle polls report the actual boolean capability. Milepost stores a
domain-separated tenant/agent/peer marker in the existing presence table; it is
never a desktop session or executor identity. Both the real peer and marker must
be fresh within 15 seconds, and customer projections require the matching live
actor pairing. User and SYSTEM capability are independent. Missing, false, stale
or revoked evidence cannot advertise support; false or an older poll without the
field deletes the marker. This adds no DDL or migration.

Queue admission refuses unsupported TTY before creating an action or paid review.
Prepared review and claim recheck support. At start, the authenticated native
peer supplies its current typed capability after any local human approval; the
server validates the same claim, actor, context, approval and expiry before
refreshing that peer's marker. Missing or false support refuses a TTY start.
The native adapter also checks before starting a process. Only that definite original queue refusal can
guide a new `tty=false` intent; existing intents are never changed or replayed.
Once dispatched, the peer exchanges authenticated progress instead of idle polls:
idle marker expiry does not stop an otherwise authorized running TTY. Existing
authority, lease, Stop, output and unknown-outcome checks remain in force.

The Windows 2022 lane requires actual API absence and tests refusal plus ordinary
execution. A separate Windows 2025 lane requires actual API presence and verifies
ConPTY stdin, output drain at natural exit and Stop, holding the exact live child
and descendant handles before proving both exited. Neither lane skips a capability
mismatch or extends the native lifecycle deadline. Support on 8WV-FRANKIE still
requires inspection and signed live acceptance.

The descendant fixtures use explicit `ProcessStartInfo` with shell execution off
and no window, and a harmless PowerShell child sleeping through the .NET API.
The earlier `Start-Process` fixture stalled before its child marker on hosted
Windows 2022/2025; that failed source and log remain diagnostic evidence. Passing
the direct process fixture does not establish `Start-Process` compatibility. On
failure, the harness reports bounded synthetic output and lifecycle state, and a
cleanup failure cannot hide the primary exception or turn a failed test green.
The orphan census omits an unreadable or absent process module only after that
same process confirms exit; an unidentified live process still fails the check.
CI also records bounded name/PID/parent-PID/creation-time snapshots around the
runtime build, execution, legacy agent harness and SYSTEM storage fixture to
attribute hosted console processes. These snapshots contain no command lines or
environment values and do not kill processes or relax lifecycle assertions.

Saving the personal automatic-diagnostics preference rebinds its freshly verified
tenant after the locked identity lookup ends its scope. The current tenant,
customer, actor and write-role checks still apply, and a failed audit rolls back
the preference write. The default remains automatic, with the user's ask mode
preserved when selected.

Windows agent 1.26.6 and companion 0.1.2 package the runtime, LICENSE and NOTICE
as required x64 installer components. Fetch, package and private-receipt checks
verify the exact runtime digest and OpenAI Authenticode publisher. The unsigned
package inspection and negative controls are component evidence only. The
installed upgrade harness additionally checks that rollback to the predecessor
does not leave the runtime and that the upgraded installation has the pinned
runtime and notices. A signed candidate, installed upgrade/rollback and live GUI
acceptance remain separate release-owner gates.

Full acceptance requires the reviewed source, schema, private signed installer,
current tenant/device permissions and actual endpoint evidence. The release owner
must verify a user command, service command, cancellation and fresh result in the
originating chat; a scoped background alert diagnosis/ordinary repair/recovery with
durable provenance; and harmless navigation, reading, clicking and typing in an
actual browser and native app. Only an actual fresh observation or monitored
recovery can confirm success. Other devices should continue safely when one waits
for approval, while each device retains its own execution fence.

Source references: [Codex exec-server](https://github.com/openai/codex/tree/rust-v0.160.1/codex-rs/exec-server),
[pinned protocol](https://github.com/openai/codex/blob/rust-v0.160.1/codex-rs/exec-server-protocol/src/protocol.rs),
[Windows ConPTY lifetime API](https://learn.microsoft.com/en-us/windows/console/releasepseudoconsole),
[local shell integration](https://developers.openai.com/api/docs/guides/tools-shell).
