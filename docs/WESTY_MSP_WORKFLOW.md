# Westy: alert to resolution and billing

Status: implemented in [Milepost PR 466](https://github.com/Seckcey/8westit_webapp/pull/466), 2026-09-07. Exact-main and actual cross-app contract checks passed. The first production source release is held for the required protected workflow migration; evidence is recorded in the [release packet](MILEPOST_WESTY_RELEASE_PACKET_2026_09_07.md). No client, command, scheduler, invoice or email is activated by this document.

## What the operator sees

From **Needs attention**, choose **Troubleshoot with Westy** on an alert. Milepost keeps the alert and computer together, shows the problem, and explains any setup blocker. **Ask Westy to troubleshoot this alert** starts one persistent session per alert. Opening a link does not start a command.

Westy first obtains a Safeharbor ticket receipt. The ticket visibly belongs to Westy, with a human takeover action. In Milepost, each proposed command shows its exact content, purpose and result. Only the reviewed storage, memory, services and processes checks can run automatically under the staff member's current permission. Every other command needs the human's exact SHA-256-bound approval, including when their standalone diagnostic preference is YOLO. Ask first continues to ask for all checks. The reviewed catalog uses exact bytes, rather than a model verdict or a regular expression, to grant automatic execution.

Westy can claim only an untouched eligible ticket: existing human work, time, assignment or takeover prevents the claim. Adding human notes or changing time while Westy owns an active ticket revokes automatic ownership. For the repair-to-billing pilot, record and approve any actual billable human time after verified closure; do not prefill time merely to make the demo produce an invoice.

Westy's report is labeled **report ready**. It does not prove recovery. The server requires a successful linked agent job, later original-alert recovery, fresh non-breaching monitoring, no replacement alert for the same rule, and no failed or unaccounted-for dispatched job. Automatic closure covers processor, memory, free space, service and process monitoring only. Security incidents and other unsupported evidence require a technician. Verification expires after 30 minutes; sessions stop after two hours in the worker. Errors, aborts and missing recovery escalate the Safeharbor ticket. The protected `escalation_assignees` map binds each tenant slug to an exact active Safeharbor technician ID; without that mapping the ticket returns to the human triage queue. Westy never chooses a person from model output or an ambiguous name.

The workflow card links to the actual Safeharbor ticket and separates ticket ownership, pending delivery, recovery and billing. Safeharbor owns the ticket and approved technician time. Coastmark owns customer mapping, agreement pricing, invoice posting and delivery. Westy cannot invent a rate, billable time, email address or approval. Missing approved time is an explicit billing review step.

Coastmark can create the draft from approved time, then post and send it under two separately approved organization policies. Both start off. The posting policy binds the current customer, agreement, rate, tax, payment terms, revenue account, recipient, amount limit, owner, revision and expiration. It requires every included ticket's verified closure and original approved time. Corrected time, mixed manual charges, changed pricing or missing evidence goes to human review. Approval, ledger posting, immutable policy receipt and audit are one database transaction; sending occurs afterward under its own durable delivery claim. A human can still review and approve a draft. The invoice page names the actual next step and does not equate posting with sending.

## Integration boundaries

| App | Owns | Cross-app contract |
| --- | --- | --- |
| 8 West ID | MSP identity, product entitlement and staff access | Existing suite sign-in and tenant slug |
| Milepost | Alert, computer, commands, approval, diagnostic evidence | Dedicated signed Safeharbor workflow v1 |
| Safeharbor | Ticket, Westy ownership, human takeover, verified closure, approved time | Existing v3 approved-time export plus signed workflow closure handoff |
| Coastmark | Client/agreement mapping, integer-cent billing, immutable posted invoice and mail receipt | Closure receipt, invoice review, separate protected posting and sending policies |
| Logbook | Customer documentation and diagrams | Existing tenant-scoped source reads |
| Cloudline | Microsoft 365 licensing/organizations | No endpoint-command or invoice authority |
| Control Panel | Server infrastructure and its own Westy context | No shared command executor or database |

Each repository retains its own runtime and database. No new central gateway or shared database is required: small signed, versioned APIs fit the established ownership model.

Milepost posts only to `https://safeharbor.8westit.com/api/svc/westy_workflow.php` with `X-8W-Service: milepost-workflow`. Signature preimage is `safeharbor-westy-workflow-v1\n<timestamp>\n<exact JSON body>`. The dedicated key stays in protected configuration. The body uses `schema_version`, stable UUID `workflow_key`, request UUID `event_key`, `tenant_slug`, permanent `customer_id`, `alert_key`, `action`, `expected_version`, bounded summary, UTC timestamps and server-derived evidence. The Safeharbor [contract](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/westy-workflow-contract.md) is authoritative for the wire vocabulary.

The outstanding JSON request is persisted before delivery. Retries retain its UUID, bytes and expected version. A 2xx alone is not success: Milepost verifies the complete identity tuple, action, state, version, receipt UUID and exact ticket URL/ID. Ten failures require operator reconciliation; no new command is dispatched while handoff is uncertain. Ticket ownership is refreshed before a provider turn and again after the provider returns. Cross-app takeover cannot retract a command already sent; it prevents the next dispatch after ownership is checked.

The session's separate `workflow_key` marker prevents a missing workflow ledger or disabled switch from downgrading a workflow into legacy diagnostic permissions. A named database lock serializes each session across worker and browser requests, including the initial turn before its transaction becomes visible. Current session state and computer binding are checked after provider and ownership calls. Agent job IDs remain the canonical command identifiers and the existing RT-to-HTTPS fallback remains intact. An interrupted command linkage fails for human review rather than creating a replacement command automatically.

## Controlled activation

The source defaults are `westy_workflow.enabled=false`, empty tenant/customer allowlists and no automatic-start policies. The dedicated secret is unset. An application deployment alone activates no workflow.

Activation needs the reviewed additive migration, matching Safeharbor/Coastmark releases and schema, protected keys, permanent client mappings, and one named pilot client. The workflow prompt and reviewed check catalog join the assistant approval fingerprint only when the feature is enabled; the operator must approve that exact current assistant revision. The cron worker is a separate installation/activation step at `portal/cron/westy_workflow.php`. No cron entry is installed by the application code.

Financial progress also needs independent operational activation: Safeharbor's `app/cron/westy_billing_dispatch.php` delivers closure evidence, and Coastmark's `coastmark:post-workflow-invoices <organization>` and `coastmark:send-workflow-invoices <organization>` commands post and send under their respective policies. Both Coastmark commands preview unless `--execute` is explicitly supplied; the enabled Safeharbor dispatcher has no dry-run argument. Each schedule belongs to its application's protected activation record. Stopping Milepost alone does not stop queued billing work. To contain the whole workflow, stop all four new workers/schedules and disable their workflow, handoff, posting and sending gates while retaining receipts. See the [Safeharbor packet](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/westy-workflow-release-packet.md) and [Coastmark policy guide](https://github.com/Seckcey/coastmark/blob/main/docs/MSP_WORKFLOW_BILLING.md).

Automatic start additionally requires `auto_start` policy entries with `enabled=true`, exact `tenant_id`, active `sponsor_user_id` and exact `rule_keys`. UI enablement alone does not create unattended sessions. The worker filters the configured customer scope before bounding candidates and processes at most two new alerts per policy and five existing sessions per tenant per visit. Broken handoffs enter a durable operator hold while other sessions continue; the worker reports holds with an unsuccessful exit status. The sponsor's fresh permissions, current role, tenant lifecycle and assistant approval still apply. The policy does not grant approval for generated commands.

Pilot acceptance must show one genuine alert creating one ticket, a reviewed check, a proposed change waiting for approval, denial without execution, approval executing once, fresh recovery, correct escalation/takeover, approved-time invoice preparation, one authorized posting and one specifically authorized invoice send to the agreed recipient. No real endpoint command or customer invoice was used during source validation.

The billing basis still needs the founder's decision. The implemented path consumes existing approved Safeharbor technician time and Coastmark agreement rates. It does not measure model or endpoint elapsed time as billable labor and does not invent a repair fee. A fully unattended repair with no approved billable time reaches an explicit billing review hold. Automatically measured Westy time or fixed repair fees would require a separately specified source and billing policy before implementation or activation.

## Validation

`php portal/tests/westy_workflow_test.php` passes 87 checks of the real policy, SQLite storage and tenant seam, exact retry bodies, receipt rejection, monitoring evidence, pilot candidate filtering and missing-ledger/kill-switch refusal. The actual driver passes 23 checks including late-response discard and current approval state. The actual cron passes 21 checks proving poisoned-row holds, continued healthy work, lock release and failure reporting. The real-asset browser fixture passes 36 checks at 1440px/390px using synthetic data. The actual Milepost/Safeharbor signature, receiver and receipt harness passes 90 checks. Existing diagnostics, permissions, chat, tenant predicates and UI guards remain required. MySQL-specific migration/lock verification, CI and live pilot outcomes are recorded separately; passing fixtures is not production acceptance.
