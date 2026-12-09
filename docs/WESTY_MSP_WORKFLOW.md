# Westy: alert to resolution and billing

For finite staff-selected batches, per-action approvals and rollback requirements, see [Westy alert queues](WESTY_ALERT_QUEUE.md). Queues are separately enabled and preserve the existing customer/device scope.

On October 2, 2026 Pacific time, staff queue access was activated for all nine remaining ordinary customer records and eleven compatible Windows endpoints. At that time the automatic-start policy was limited to agent 4 / 8 West Ventures and its original five rules. The installed capability-policy path now uses current managed identity and delivered directory/identity bindings, supported alert rules, sponsor and runtime readiness; that older list is only the fallback when policy storage is absent. The November 2 read-only check found 22 identity-admitted devices across five populated clients, including 19 Windows devices. Those counts are potential coverage, not proof of connected executors or completed repairs. The scheduler was blocked by log/lock ownership; see the [scheduler recovery packet](WESTY_WORKFLOW_SCHEDULER.md).

Historical status on 2026-09-07: implemented in [Milepost PR 466](https://github.com/Seckcey/8westit_webapp/pull/466), 2026-09-07. Exact-main and actual cross-app contract checks passed. At that time, the first production source release was held for the required protected workflow migration. No client, command, scheduler, invoice or email is activated by this document.

## What the operator sees

From **Needs attention**, choose **Troubleshoot with Westy** on an alert. Milepost keeps the alert and computer together, shows the problem, and explains any setup blocker. **Ask Westy to troubleshoot this alert** starts one persistent session per alert. Opening a link does not start a command.

Westy first obtains a Safeharbor ticket receipt. The ticket visibly belongs to Westy, with a human takeover action. In Milepost, each proposed command shows its exact content, purpose and result. Unattended staff commands require server identity and current policy as described below; an independent review can only tighten that decision. Ask first continues to ask. An upgraded device without fresh v2 SYSTEM presence cannot fall back to generic execution. Older devices retain their exact-byte reviewed checks and compiled diagnostic plans. See [the general runtime](WESTY_GENERAL_RUNTIME.md) for the execution protocol.

**Ask Westy about this computer** starts a staff session without inventing an
alert, ticket or queue. New sessions on supported Windows agents use the same
native review and SYSTEM execution path, with current staff and device authority.
The explicit **Approve and run** button submits the displayed script hash once;
**Stop** (the button was called Abort session) uses the existing cancellation handler. Neither needs a second
browser confirmation. An already-sent command may finish after Stop; its history
remains. Existing pending proposals keep their original route and decision.
Completed commands alone do not establish recovery of the reported problem.

### Read-only closure for an on-demand Windows service

A reviewed check can finish a case while its alert remains open. A healthy Windows Update or BITS service may be stopped between requests. Westy records a finding and closes the local session as `done` with audit cause `closed:seen_no_action`. The alert queue shows `seen`. The signed version-1 `close_no_action` event identifies the check job, its completion time and the evidence digest. Its verification method is `agent_read_only_check` and its alert resolution time is null. Safeharbor acknowledges `closed_no_action` as a terminal state.

Safeharbor keeps the workflow in `closed_no_action` if staff reopen its ticket. Customer repair and desktop ownership checks clear this case while the ticket is `resolved`. They report the computer busy while the ticket is `open`, `in_progress` or `waiting`.

The shared `westy_case_close_no_action` entry point checks the case, reason and evidence before writing the finding and ticket event together. This disposition creates no repair charge or repair QA. For Windows Update and BITS, four previous seen closures for the same computer and exact rule within seven days send the fifth healthy case to a technician. A receiver that returns HTTP 422 with exactly `{"ok":false,"error":"invalid_action"}` gets one escalation. A transport failure retries the original event with its existing key.

### System event-log cases

For `eventlog_error_count:System`, Westy sends one reviewed read-only check to an eligible Windows workstation. It counts Critical and Error events in the last hour and returns only counts and service states. Every error must be a Service Control Manager event 7000, 7001, 7031 or 7034 naming Print Spooler, Windows Audio or Windows Search.

Westy can close the case without a charge when each affected service is running or has an open or acknowledged alert on the same computer. When Westy defers to a service alert, it closes the event-log case immediately. The queue runs one case at a time, so the service alert can take its turn and handle its own repair. A service that is still down without its own alert goes to a technician. After three no-charge System closures on the same computer within seven days, the fourth qualifying case goes to a technician. A server, an unreadable check, a check outside the first 50 minutes of the alert, or an unexplained error follows ordinary diagnose-only assessment. Application log alerts follow that assessment directly.

### CPU and memory checks that changed nothing

In an adaptive case on a supported Windows device, a reviewed CPU or memory helper can find that the helper was below its threshold or was not the main cause. Westy checks the delivered job, exit code 1 on an `error` or `done` receipt, the saved pre-state and its hash, and the absence of an undo. It records one finding for that run and returns the reason to the planner. This also applies after a staff member approves the recipe from a card.

The attempt stays failed. It counts toward the cooldown, daily cap and circuit breaker. Diagnosis continues on the same case under its existing Stop and approval settings. The case can resolve on later independent monitoring and diagnostic evidence. The helper contributes no charge and gets no second attempt. Other helper failures follow the usual technician handoff.

### AI staff identity and caps (S3)

The **AI Staff** section in Westy settings gives unattended work an L1 Technician
identity; automatic intake uses Dispatcher. The audit trail displays that member
and the responsible sponsor or case starter separately. Staff can Stop a role;
administrators can Resume and edit caps. L1 Stop prevents delivery and stops the
queue, while Dispatcher Stop prevents new automatic queues. The other four
roster roles have no work path. Resume leaves queues and intake stopped.

Defaults are $1 per case, $20 per client/month, $10 per workspace/day, and 3/10/30
fixes per device/client/workspace/day, all on UTC boundaries. Unknown provider
usage counts at the full reservation. Another MSP's administrator must click
**Set up AI staff** or accept sponsorship personally. After a role Stop, resume
L1 Technician and Dispatcher, wait for the queue to stop, and click **Resume
alert investigation**. See [AI staff settings and accounting](westy-capability-policy.md#ai-staff-s3).

### Stop and a named sponsor (S1)

Queue **Stop** commits the Stop decision first, then immediately refuses unsent receipts,
expires their queued jobs, and cancels queued or claimed native actions for every queue item.
Running native actions, including Windows update installs, become **unknown** and the runtime
is told to stop on its next progress exchange. Late results check the committed Stop even when
cancellation is delayed, and do not turn it into success.
A classic command already held by an agent cannot be killed by this server path; its history
and device fence remain for human review. Cancellation failures leave Stop in place and are
retried by the existing cron sweep. Delivery rechecks Stop independently of queue approvals,
including unattended sessions that have no queue item.

In **Westy settings → Sponsor**, a signed-in administrator can accept responsibility only
for themself. The page shows their name and acceptance time; any administrator can withdraw
the sponsorship. The additive `2026-11-17_westy_tenant_sponsors.sql` migration creates no
sponsor or acceptance. There is no automatic backfill. Delivery requires that the sponsor is
still active, still an administrator, and still the session owner. Changing the sponsor also
invalidates pending approvals that were bound to the previous policy.

Without an active sponsor, automatic intake still starts a queue in **propose mode**, with the
first active administrator as case owner. Every step needs an exact approval card; personal
Auto preferences cannot authorize unattended work. A current human-approved exact action
can still be delivered. With no active administrator, no automatic queue starts. Stored
**Ask first** now always means Ask first, including previously seeded technician preferences;
technicians can deliberately choose Auto for their own sessions. The stored `yolo` preference
is labelled **Auto (reviewed actions only)**. S0's reviewed-action boundary is unchanged.

This source change does not add an idle Stop control, role/client policy tables, or a fence
for sessionless background automations. It does not change the assistant approval material.
Migration, CI and live acceptance remain separate release gates.

### S0 automatic execution fence

This is the source contract, not evidence of production activation.

**What runs without a human.** In every staff session, attended or not, a command
runs automatically only when the server can rebuild its exact bytes:

- a `westy_workflow_checks` catalog entry;
- a validated diagnostic plan that recompiles to the same bytes;
- the server-built `assess` and `recheck_updates` stages;
- the server-built `install_updates` stage, only with the setting below.

A model's catalog or stage label, hypothesis, `ordinary` review or read-only
classification is never an identity. The read-only classifier is a heuristic that
labels real changes read-only (a redirect to a file, a bare executable path, a
static .NET process start), so it can only refuse more, never allow. Recipes keep
their existing dispatcher, scope and approval rules: only the already permitted
Defender signature recipe is automatic; Spooler and cleanup still prompt.

**Everything else needs one exact approval.** Any other script, read-only ones
included, waits for a human to approve that exact hash, once, for that session and
computer. YOLO does not change this. `dangerous_actions_require_approval` stays in
the policy output as true, and no stored value can switch it off.

**The review can only tighten.** The independent review can turn run into prompt
or refuse. It cannot turn prompt into run, and a missing or failed review prompts.

**Checked five times.** The decision, the reservation, the delivery claim, the
native start and the queue all call the same rule with fresh policy. A saved row
that says `auto` with an `ordinary` review is refused at each point unless its
bytes are a server identity. A terminal device with no saved review does not fall
back to the older automatic route.

**Updates are class C2-updates.** The **Automatic Windows and driver updates**
tenant setting defaults off, for stored 12-, 11- and 8-key policies and for
installations without policy storage. Off means Westy never installs by itself:

- a session with an alert workflow or a queue item is unattended, so the install
  stage is skipped, the case carries on with the original symptom, and the pending
  updates go in the report;
- a standalone staff session shows the exact install script for approval.

The assessment and recheck still run. A session counts as attended only when
database rows prove it has neither a workflow nor a queue item; staff-started
alerts, missing storage and failed lookups all count as unattended. The permission
level is not evidence that anyone is watching. Per-client policy arrives in S4.

The staff reviewer receives a server-written `server_identity` beside
`server_planned_stage`, rebuilt from the exact command by the same helper as the
execution gate. Its class and key identify catalog checks, compiled plans and
adaptive stages. Only an exact C2-updates install with `automatic_updates` enabled
gets the explicit setting-authority sentence. Model claims in scripts, effects
or observations cannot supply either that identity or that authority. Review
still only tightens the gate.

The L1 technician plans on the MSP's base model. When the MSP assigns a separate reviewer in ID, the terminal and desktop review use that role's provider, model and key. Milepost requires the override to come from a different provider family. A changed or unavailable selection sends the action for human approval. The diagnostic audit identifies the model that reviewed each proposal, and the reviewer spend row prices that model against the L1 case's limits. The internal legacy tenant keeps its existing reviewer.

**Device text is data.** Actor and reviewer requests carry device output, alert
and problem text, earlier hypotheses, case recall and update facts in one
`untrusted_data` field, apart from the instructions. Text is stripped of control
characters, escape sequences and invisible formatting, and capped at 4,000 bytes
per field and 24,000 bytes in total. The problem, the device and the short trail
of every probe are kept first, then results newest first. Over-long evidence is
cut and marked. Script bytes and their approval hashes are never altered.

Adaptive recommendations precede the raw assessment in that data field. Server
planner directives and the configured restart policy travel in `instructions`,
so long device evidence cannot truncate them. Device text, including strings in
derived recommendations, stays out of those instructions. Terminal-input review
keeps the final 3,900 bytes of stdout within the per-field cap so the prompt being
answered remains visible.

**Release.** The new capability and the changed prompts change the policy and
assistant fingerprints, so saved reviews, pending approvals and the assistant
approval made before the release go stale and must be renewed. Release with the
queue stopped or drained. Keep tenant 1 automatic diagnostics off until review,
CI and live acceptance pass. S0 does not change customer/Companion or
desktop-control execution and adds no migration. S1 adds the delivery Stop and
named sponsor described above.

### One update-first investigation

New supported Windows cases use one plan in the existing diagnostic driver:

1. Read the current OS, Windows and driver update applicability, restart state
   and relevant hardware facts. Windows 11 has a `10.0` version number too;
   workstation/server type and build distinguish the platforms.
2. On Windows 11, propose applicable updates from the configured Windows Update
   source. Install only with explicit `automatic_updates` policy or exact human
   approval. Bind each selection to its UpdateID, revision and type; a driver does
   not need a KB number. Record actual per-item results and restart requirements.
3. Obtain fresh update and original-symptom evidence. A busy installer, incomplete
   inventory, pending restart or uncertain result remains visible. Do not start
   competing installers or replay an uncertain installation.
4. If the symptom remains, diagnose its cause, apply an appropriate repair and
   verify the original symptom. Independent monitoring and the accepted ticket
   receipt still determine recovery; a successful command alone does not.
5. Show staff the useful findings, unresolved needs and recommended next steps.

SYSTEM update installation requests `ForceQuiet=true` before `Install()` as well
as suppressing source prompts. Updates that cannot run quietly retain their real
WUA result/HRESULT; Westy does not retry them interactively. The command receipt
records download and installation operation codes separately from per-update
codes. If COM throws, the failed command keeps structured partial evidence and
the underlying COM HRESULT, while unobserved outcomes remain unknown. A completed
report does not mean every update succeeded; fresh applicability and symptom
checks remain required, with no automatic replay of an attempted identity.

A failed or settled UNKNOWN update prerequisite stays unresolved in the same
case, but does not veto later independently verified recovery of the original
symptom. This distinction requires the original authenticated v3 stage, command,
native receipt and current case ownership. Failed or unknown diagnosis, repair
or verification, legacy/malformed evidence, active execution, Stop and explicit
Deny retain their existing barriers. Fresh original-rule monitoring and the
original ticket's accepted resolution are still required.
The same rule applies to a staff-started alert workflow without a queue item.
Authenticated native expiry with no final result remains UNKNOWN, just like an
explicit UNKNOWN receipt; missing command or ownership evidence is not equivalent.

The same authenticated staff request, explicit exclusions, saved permissions and
Stop choices govern this flow. Prerequisite update stages use the existing
probe/job/action ledger and do not consume the eight adaptive reasoning
proposals. Previously proposed commands and deliberately selected legacy repair
attempts retain their original route and history.

Windows 10 findings recommend Windows 11 after compatibility assessment. CPU,
TPM, firmware, graphics, application compatibility and current security coverage
are measured or identified as unknown; Windows version alone does not establish
that a computer must be replaced. A confirmed hardware constraint calls for a
compatible upgrade or replacement. Westy does not migrate the OS or bypass
Windows requirements as part of this investigation. Server, Mac and Linux
records remain distinct from the Windows 11 workstation path.

Staff opportunities stay attached to their client, computer and case. They state
the observed evidence, confidence and missing facts, impact and priority,
recommended action and options, coverage or quote needs, and the next step.
Unknown prices, service coverage and compatibility remain unknown. These are
recommendations through existing staff/report surfaces, not purchases, invoices
or automatic client messages.

Useful case knowledge is projected from retained observations, attempted actions,
actual results and recovery records. Recall supplies sanitized, relevant cases
from the same tenant and customer within the existing 30-day window, with case
IDs and digests recorded when supplied to the assistant. Failed or unverified
attempts remain distinguishable from verified outcomes. Prior findings are
evidence for a fresh decision, not authority to replay a command. This is case
retrieval, not model-weight training.

Westy can claim only an untouched eligible ticket: existing human work, time, assignment or takeover prevents the claim. Adding human notes or changing time while Westy owns an active ticket revokes automatic ownership. For the repair-to-billing pilot, record and approve any actual billable human time after verified closure; do not prefill time merely to make the demo produce an invoice.

A report with completed checks is labeled **report ready**; an inconclusive result is labeled **diagnosis inconclusive**. Neither proves recovery. The server requires a successful linked agent job, later original-alert recovery, fresh non-breaching monitoring, no replacement alert for the same rule, and no failed or unaccounted-for dispatched job. Automatic closure covers processor, memory, free space, service and process monitoring only. Security incidents and other unsupported evidence require a technician. Verification expires after 30 minutes; sessions stop after two hours in the worker. Errors, aborts and missing recovery escalate the Safeharbor ticket. The protected `escalation_assignees` map binds each tenant slug to an exact active Safeharbor technician ID; without that mapping the ticket returns to the human triage queue. Westy never chooses a person from model output or an ambiguous name.

The workflow card links to the actual Safeharbor ticket and separates ticket ownership, pending delivery, recovery and billing. Safeharbor owns the ticket and approved technician time. Coastmark owns customer mapping, agreement pricing, invoice posting and delivery. Westy cannot invent a rate, billable time, email address or approval. Missing approved time is an explicit billing review step.

Diagnostic snapshots separately expose each linked job's stored status and nullable exit code as `probes[].execution`. The read-only projection binds the session, tenant, computer and job; missing or mismatched job records display as unavailable. `decision=auto` means **authorized automatically**, not that the command ran. The stored classification describes potential impact, and the original script and result excerpt remain visible.

A closed report has the display-only `diagnostic_outcome=completed` only when at least one automatically authorized or approved check exists and every such check has a stored `done` job with exit code zero. Otherwise it is `inconclusive`, including expired, unknown, missing, unfinished and failed results. Active, approval, stopped and error sessions keep their existing meanings. Neither report prose nor output text determines this value. Completed checks still require independent monitoring evidence before recovery or ticket closure can be claimed.

This display correction changes no session/job/workflow state and sends no ticket event or command. The existing backend completion path remains separate: a report is saved locally, successful job plus fresh alert evidence can resolve the same workflow, and an unresolved report normally reaches escalation on the same ticket after the existing 30-minute interval. The UI retains the received needs-human, human-owned and resolved workflow meanings; it does not force a handoff or closure.

Coastmark can create the draft from approved time, then post and send it under two separately approved organization policies. Both start off. The posting policy binds the current customer, agreement, rate, tax, payment terms, revenue account, recipient, amount limit, owner, revision and expiration. It requires every included ticket's verified closure and original approved time. Corrected time, mixed manual charges, changed pricing or missing evidence goes to human review. Approval, ledger posting, immutable policy receipt and audit are one database transaction; sending occurs afterward under its own durable delivery claim. A human can still review and approve a draft. The invoice page names the actual next step and does not equate posting with sending.

## CPU and memory alerts that clear on their own

While Westy owns a ticket, a workstation CPU or memory alert can close without a repair charge. This includes threshold alerts and the device’s own CPU and memory baselines. A diagnostic whose only remaining blocker is the cleared alert can end immediately. Milepost then waits for monitoring. By default it needs 30 clear minutes, three subsequent samples, a recent heartbeat, and a healthy threshold reading or normal baseline band. A new alert for the same metric interrupts the proof.

Milepost checks the tenant, customer, computer, original rule and all case sessions again before queuing the close. Person-resolved or acknowledged alerts, Stop, pending work, unknown outcomes, delivered changes and outside interventions disqualify it. A reviewed helper can qualify only when its own receipt proves it changed nothing. After three previous closes for the same rule on the same computer in seven days, Westy requests one technician review. Later qualifying cases in that week can close normally.

Milepost saves the release decision in the case log and audit log when it ends the diagnostic. If it cannot record that decision, the diagnostic stays active. A released diagnostic can close only with monitoring proof. If that proof fails or self-recovery is switched off, Westy hands the ticket to a technician with its saved report and available findings. The self-recovered close summary mentions a computer check only when a probe from the case actually finished.

Milepost checks portal and Companion shell and terminal actions, interactive desktop sessions, retained actions and events, and technician terminal and remote-access audits for the computer. A terminal opened before the alert can still overlap it.

A direct RustDesk connection can happen outside Milepost. A Windows computer with RustDesk can still qualify if its agent reports a clear inbound watch covering the whole alert. On older Windows agents and on macOS, Milepost still needs a fresh heartbeat confirming RustDesk is absent and no previously reported RustDesk ID or version. If neither source proves the alert window was clear, a released diagnostic goes to a technician. An ordinary completed diagnostic can still resolve a verified repair, and an ordinary error follows its usual handoff.

The manual **Mark resolved** action updates the alert before it writes the tenant’s `alert_resolve` audit row. If that write fails, the manual resolution can be indistinguishable from a monitoring resolution.

A standing **Ignore for this computer** or **Ignore for this client** also clears matching alerts. Both self-recovery paths check whether the exact rule was ignored when the alert cleared. An ignore created later or restored before the alert cleared allows the monitoring evidence to qualify.

### When the ticket is already with a technician

Westy can close an open, untouched handoff if the original workstation CPU or memory alert cleared **after** the handoff. The same rule, device, intervention and fresh-sample checks apply. The default clear window is 30 minutes. A clearance older than 24 hours, a Stop, a paused client, a hardware outcome, or an unknown command result keeps the ticket with the technician. At the weekly repeat limit, the ticket also stays open. Earlier working and after-handoff closes both count.

Safeharbor checks the ticket under lock at the version returned by the escalation. A staff or customer reply, a note, a ticket edit, a merge, a time entry or a pending grant prevents closure. On acceptance Safeharbor preserves the assignee and adds the monitoring summary. Milepost records the queue item as `seen` with reason `self_recovered_handoff`. To reopen the ticket, open it in Safeharbor and change its status to open. The Westy workflow keeps its recorded closure.

This behavior is enabled by default. Set `westy_workflow.self_recovered.after_handoff` to `false` to leave handed-off tickets with the technician. Set `westy_workflow.self_recovered.enabled` to `false` to disable both self-recovery paths.

Milepost sends `alert_self_recovery_after_handoff` with the escalation version, a digest bound to that handoff, and null job and assignee fields. A version conflict triggers a fresh status check, with at most three distinct close events per handoff. A definite refusal ends that attempt with the technician. An older receiver returning the unsupported-method response pauses new closes for that tenant for six hours. A timeout or HTTP 503 retries the same event and body, up to five sends. If the reply was lost, a status receipt can still confirm the close even if the alert subsequently reopened. The `westy_handoff_recovery` audit distinguishes a requested close from a confirmed one.

### Windows RustDesk inbound watch

Windows agents that support the watch advertise `rustdesk_inbound_watch_v1` and send an `inbound` member inside the heartbeat’s `rustdesk_status` object.

```json
{
  "inbound": {
    "contract": "inbound_watch_v1",
    "watch_age_secs": 7200,
    "truncated": false,
    "intervals": [
      {"kind": "session", "start_age_secs": 600, "end_age_secs": 300}
    ]
  }
}
```

All ages are whole seconds before the agent builds the heartbeat, from 0 to 2678400. `watch_age_secs` gives the length of the watch. The list holds up to 20 intervals, newest start first. A `session` records an incoming connection, a `gap` records time without a watcher, and `unknown` records a failed check or clock jump. A start age is at least as large as its end age. A null end means the interval is still open. The report contains only kinds and times. Milepost anchors the ages to its UTC receipt time and drops the entire watch if any field is invalid.

For a self-recovered close, the watch must start by the time the alert opened. Milepost must receive it between resolution and the decision, within 2.5 heartbeat periods of the decision (using at least 30 seconds per period). An interval touching any part of the alert, including either endpoint, or any still-open interval sends a released case to a technician. If `truncated` is true, older entries fell off the list, so the oldest retained start must reach back to the alert opening.

### Safeharbor receiver contract for a working ticket

`close_self_recovered` uses the signed v1 workflow endpoint and the existing 16-field envelope. The method is `alert_self_recovery`. The SHA-256 digest binds the workflow, tenant, computer, alert, rule, resolution time, verification basis, newest sample time and monitoring window. Both job fields and the assignee are null. The UTC resolution time must be 15 minutes to 24 hours before the event. Match the workflow, tenant, customer, alert and positive working version together. Accept only an active binding and an unresolved, unmerged ticket with no human assignee. Apply the take-back check from the claim time, including human notes, messages, assignments and status changes.

On acceptance, Safeharbor posts the summary as a system message, closes the ticket without billable time, repair charge or QA review, and returns HTTP 200 with the event key as the receipt ID, state `closed_self_recovered`, and version incremented by one. Both status versions report the new state. Replaying identical bytes returns the same receipt. A changed-body replay returns HTTP 409 `version_conflict`. See the [contract fixture](../portal/tests/fixtures/westy_self_recovered_contract.json).

The receiver returns exactly `ok: false` and `error` on refusal. HTTP 409 carries `ticket_touched`, `not_working`, `binding_changed` or `version_conflict`. Invalid fields receive HTTP 422 `invalid_request`. Receiver tests should include a human note, a foreign tenant key, both replay cases, v1 and v2 status, and unchanged bytes for existing actions.

For this close, HTTP 401, 403, 408 and 429, server errors, timeouts and a 200 response without a valid receipt retry the frozen event. An HTTP 409 containing exactly `{"ok":false,"error":"version_conflict"}` clears the pending close. On the next tick Milepost checks ticket ownership and can queue one new close with fresh proof. After a second conflict, a case that still qualifies goes to a technician. Every other HTTP 4xx response queues the cleared handoff, even with an empty or malformed body. When monitoring remains inconclusive for 60 minutes by default, Westy hands off. A technician can reopen an accepted ticket in Safeharbor.

After deployment, count `westy_self_recovery` audit rows by event for the tenant. An older receiver produces `queued` followed by `refused` and a technician handoff. If an ordinary session loses proof before the first send, `queued` is followed by `discarded`. That close still counts toward the two-close limit. An accepted close leaves the workflow in `closed_self_recovered` and the queue item in `seen` with reason `self_recovered`.

## Integration boundaries

| App | Owns | Cross-app contract |
| --- | --- | --- |
| 8 West ID | MSP identity, product entitlement and staff access | Existing suite sign-in and tenant slug |
| Milepost | Alert, computer, commands, approval, diagnostic evidence | Signed workflow v1 plus assignee-granted v2 continuation |
| Safeharbor | Ticket, Westy ownership, human takeover, verified closure, approved time | Existing v3 approved-time export plus signed workflow closure handoff |
| Coastmark | Client/agreement mapping, integer-cent billing, immutable posted invoice and mail receipt | Closure receipt, invoice review, separate protected posting and sending policies |
| Logbook | Customer documentation and diagrams | Existing tenant-scoped source reads |
| Cloudline | Microsoft 365 licensing/organizations | No endpoint-command or invoice authority |
| Control Panel | Server infrastructure and its own Westy context | No shared command executor or database |

Each repository retains its own runtime and database. No new central gateway or shared database is required: small signed, versioned APIs fit the established ownership model.

Milepost posts only to `https://safeharbor.8westit.com/api/svc/westy_workflow.php` with `X-8W-Service: milepost-workflow`. Signature preimage is `safeharbor-westy-workflow-v1\n<timestamp>\n<exact JSON body>`. The dedicated key stays in protected configuration. The body uses `schema_version`, stable UUID `workflow_key`, request UUID `event_key`, `tenant_slug`, permanent `customer_id`, `alert_key`, `action`, `expected_version`, bounded summary, UTC timestamps and server-derived evidence. The Safeharbor [contract](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/westy-workflow-contract.md) is authoritative for the wire vocabulary. V2 ticket statuses are canonical `open`, `in_progress`, `waiting` and `resolved`; rendered labels are presentation only. Current continuation ownership requires `working` with an unassigned `in_progress` ticket, its active binding and the exact original acceptance receipt.

For the unchanged v1 path, the outstanding JSON request is persisted before delivery. Retries retain its UUID, bytes and expected version. A 2xx alone is not success: Milepost verifies the complete identity tuple, action, state, version, receipt UUID and exact ticket URL/ID. Ten failures require operator reconciliation; that workflow dispatches no further command while its handoff is uncertain. Ticket ownership is refreshed before a provider turn and again after the provider returns. Cross-app takeover cannot retract a command already sent; it prevents the next dispatch after ownership is checked.

An assigned `needs_human` case can continue through the current assignee's normal Safeharbor **Return to Westy** action, followed by the strict v2 status/resume protocol. Recording or cancelling a pending grant does not transfer ticket ownership. Only confirmed-unsent terminal history qualifies. Milepost first freezes a non-executing intent, validates the complete original acceptance receipt and fresh current ownership, then atomically creates a fresh queue/session and changes the current association while preserving the same case and all old evidence. [The queue contract](WESTY_ALERT_QUEUE.md#return-an-assigned-case-to-westy) describes cancellation, lost replies, expired requests, Stop and release order. An accepted continuation that already stopped uses the ordinary same-case escalation with its configured assignee; it never restarts that consumed grant. A later deliberate return requires the actual current eligible assignee and a fresh grant.

The **Needs attention** page loads its AI readiness dependency for each fresh request and checks the current tenant connection. Its setup notice and the worker use the same readiness helper; a configured feature switch alone does not establish an active AI connection.

A finished native command with an unknown outcome can leave the tenant queue through a confirmed same-case human handoff while retaining its original job, native action, probe and execution records. Partial evidence is not completion, and elapsed time is not recovery. Current execution ownership stays effective on that computer; its completed handoff does not block independent authorized work elsewhere or a later batch. [Unknown command outcomes](WESTY_ALERT_QUEUE.md#unknown-command-outcomes) describes the current-owner, frozen-retry and Stop boundaries.

The sponsoring staff account uses its current saved execution-guard preference: missing/unset means Allow, and explicit Deny is honored. Allow permits independent authorized work alongside expired historical unknown records on the same device without modifying those records. Current queued/running jobs, unexpired native claims/actions and unexpired unsettled leases remain exclusive, including live ownership retained under a previous tenant. Staff identity, tenant/client/session, case ownership and material authority are revalidated through creation, claim and native start; a preference change to Deny is read again before execution. This application policy does not prove that an earlier native command ran, repair an unknown native failure, release a human Stop or consume a new return grant.

Safeharbor and Milepost have independent numeric client IDs. The permanent customer UUID and tenant are the cross-app identity; remote binding and ticket IDs must agree within Safeharbor, and local agent/client ownership is checked separately. An old accepted receipt cannot override a later human takeover. Closed prior sessions remain visibly read-only, and no old command is replayed to demonstrate repair.

The session's separate `workflow_key` marker prevents a missing workflow ledger or disabled switch from downgrading a workflow into legacy diagnostic permissions. A named database lock serializes each session across worker and browser requests, including the initial turn before its transaction becomes visible. Current session state and computer binding are checked after provider and ownership calls. Agent job IDs remain the canonical command identifiers and the existing RT-to-HTTPS fallback remains intact. An interrupted command linkage fails for human review rather than creating a replacement command automatically.

## Controlled activation

The source defaults are `westy_workflow.enabled=false`, empty tenant/customer allowlists and no automatic-start policies. The dedicated secret is unset. An application deployment alone activates no workflow.

Activation needs the reviewed additive migration, matching integration releases and schema, protected keys, permanent client mappings, and explicitly approved customer/device scopes. The original pilot scope and the later broad staff queue scope are dated separately in their release records; financial activation remains independent. The workflow prompt and reviewed check catalog join the assistant approval fingerprint only when the feature is enabled; the operator must approve that exact current assistant revision. The cron worker is a separate installation/activation step at `portal/cron/westy_workflow.php`. No cron entry is installed by the application code.

Financial progress also needs independent operational activation: Safeharbor's `app/cron/westy_billing_dispatch.php` delivers closure evidence, and Coastmark's `coastmark:post-workflow-invoices <organization>` and `coastmark:send-workflow-invoices <organization>` commands post and send under their respective policies. Both Coastmark commands preview unless `--execute` is explicitly supplied; the enabled Safeharbor dispatcher has no dry-run argument. Each schedule belongs to its application's protected activation record. Stopping Milepost alone does not stop queued billing work. To contain the whole workflow, stop all four new workers/schedules and disable their workflow, handoff, posting and sending gates while retaining receipts. See the [Coastmark policy guide](https://github.com/Seckcey/coastmark/blob/main/docs/MSP_WORKFLOW_BILLING.md).

With all three capability-policy tables installed, a missing tenant policy row means revision zero with supported capabilities allowed except the default-off automatic updates and network map settings. Explicit restrictions and Stop remain effective. Automatic intake requires current signed AI readiness, an active administrator, supported Windows alerts, current identity admission, heartbeat and connectivity. An active sponsor owns automatic work; otherwise the first active administrator owns a propose-only queue whose actions each need exact approval. It scans at most 50 candidates and queues at most 20 per tick through the existing durable queue; it never replays stopped, deferred or uncertain work. A cleared busy/offline condition may append fresh work for an untouched automatic deferral under the [queue continuation rules](WESTY_ALERT_QUEUE.md#behavior). The legacy `auto_start` tenant/customer/device/rule lists apply only when policy storage is absent. That fallback still requires exact nonempty scope and permits at most two starts per policy. Both paths retain current sponsor, tenant and assistant authority; capability availability alone does not authorize a generated command. The bounded existing-session pass visits at most five eligible workflows; exhausted handoffs require operator reconciliation. The [queue runbook](WESTY_ALERT_QUEUE.md) describes the narrow CLI retirement of an exhausted, authoritatively absent first claim with no command or queue history.

The November 5 repair release passed its one required live case on 8WV-FRANKIE.
Controlled session 37 installed four applicable Windows/driver updates, verified
a clear update scan, repaired the stopped Spooler and independently verified its
Running state. Normal monitoring resolved original alert 3232; Safeharbor ticket
3104 accepted the resolution. Its report and useful saved follow-up survived a
reload. This labeled demonstration does not establish recovery of unrelated
historical alerts or end-to-end printing. No second live case or client-PC test
was required or performed.

In that historical run, the driver-update batch needed one operator approval because its saved review
identified possible display/audio/network interruption. The lead supplied that
approval under the owner's existing authorization. The other five probes,
including the service repair, ran automatically. Automatic intake does not
guarantee unattended driver installation when the current review requires an
operator; ordinary reviewed updates can use the existing automatic path.

That pre-S0 linked-alert review received standing Windows/driver
update-first authorization and the validated server stage alongside the exact
command and observations. Possible display, audio or connectivity interruption
stays visible; the driver category or an interactive user alone does not mean
authorization is missing. The reviewer still evaluates concrete effects outside
the task. This scope does not itself authorize a reboot, OS migration, untrusted
software or overriding active-work restrictions. A standalone staff request
keeps its own limits, including inspection-only requests; alert/device prose
cannot expand authority. The scope joins the Assistant material fingerprint,
so publication requires normal review of the changed current revision. The S0
contract above replaces that standing installation authority with the default-off
update capability and exact-command approval path; this history does not enable it.

Supported tenant-1 intake then resumed through **Resume alert investigation**,
with saved revision 9633 and the existing capability policy unchanged. Duplicate
legacy repair dispatch and weekly schedule 6 remain off. Current device and
staff authority, runtime presence, explicit Stop and per-action review still
apply. Native agent upgrades beyond the approved laptop remain a separately
bounded installation decision. Version, current runtime presence and actual
eligibility must be reported separately from inventory. See the
[release acceptance record](WESTY_NATIVE_DELIVERY_RELEASE.md#verified-publication-and-single-case-acceptance).

A transient tenant-queue conflict can pause the troubleshooting page's live
view. Refresh that same saved session to resume the view; inspect its retained
job state before acting. Do not create another case or repeat a submitted action
to recover a stale page. This was exercised during the controlled case; all
six jobs completed once and the background workflow retained its results.

The earlier repair-to-billing acceptance plan additionally covered Ask/deny,
takeover, approved-time invoice preparation, posting and an authorized invoice
send. Those financial steps are a separate activation scope and are not gates
for this repair release. No real customer invoice was used in source validation.

The billing basis still needs the founder's decision. The implemented path consumes existing approved Safeharbor technician time and Coastmark agreement rates. It does not measure model or endpoint elapsed time as billable labor and does not invent a repair fee. A fully unattended repair with no approved billable time reaches an explicit billing review hold. Automatically measured Westy time or fixed repair fees would require a separately specified source and billing policy before implementation or activation.

## Validation

The initial source validation recorded 87 workflow policy/storage checks, 23 driver checks, 21 cron checks, 36 real-asset browser checks and 90 Milepost/Safeharbor signature, receiver and receipt checks. The October 2 queue activation candidate subsequently passed 107 workflow checks, 80 real-MySQL queue/migration checks, 115 repair checks, 23 driver checks, 21 cron checks and 56 queue browser checks. Existing diagnostics, permissions, chat, tenant predicates and UI guards remain required. Passing synthetic fixtures and enabling the production queue do not establish a completed real repair or customer outcome.

The November 2 read-only baseline recorded three resolved workflows using exact diagnostic checks, zero linked workflow repair attempts, and seven exhausted pending handoffs. One was already locally retired and remains untouched. The other six initially returned HTTP 409, which was not authoritative remote absence. Historical cleanup was deferred from the [scheduler ownership repair](WESTY_WORKFLOW_SCHEDULER.md#applied-outcome--november-2-2026), then separately authorized and applied through the protected operator.

The [historical reset](WESTY_ALERT_QUEUE.md#exact-historical-ticket-reset-operator) deleted
exactly 2,929 approved Safeharbor tickets while retaining 18 protected parents and their
history. Milepost verified the actual deletion receipt, archived and released only the six
exhausted claims, preserved 16 other workflows and original session/command history, and
retired two failure events plus 189 service events without changing attempts, payloads or
delivery results. UNKNOWN job 4446 and its related evidence remain unchanged.

Required source PR/main CI passed, the published operator committed with acknowledged
lock release, and fresh held POST comparisons passed. All original schedules are restored.
Signed-in saved sessions 19 and 20 show their original states and the historical reset label.
Natural minute ticks now report no tenant failure and have admitted a fresh automatic queue;
no incident, endpoint command or financial test was manufactured. This establishes reset and
fresh-queue admission evidence, not a completed repair or current all-client unattended
repair acceptance. Historical self-healing outcomes remain separate evidence.
