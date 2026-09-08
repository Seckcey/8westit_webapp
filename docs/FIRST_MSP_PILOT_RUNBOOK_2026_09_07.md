# First MSP pilot: operator runbook

Prepared 2026-09-07. Use **Westy** throughout the customer experience.
The [suite sweep](SUITE_UX_SWEEP_2026_09_07.md) is the release ledger;
the [workflow guide](WESTY_MSP_WORKFLOW.md) describes implemented behavior.
This runbook records the decisions and evidence needed for an actual MSP
move. It does not claim a customer has completed the pilot.

## Agree the pilot before connecting a customer

| Required decision | Record in the protected operator record |
| --- | --- |
| MSP and sponsor | Actual organization, permanent tenant slug, accountable owner and active staff sponsor |
| Pilot customer | Permanent suite customer UUID and verified local mappings in each participating app |
| Computer | Named Windows computer, actual Milepost device ID, endpoint owner, agent capabilities and current connectivity |
| Repair scope | Exact allowed alert rules, diagnostic permission, command approver and maintenance window where needed |
| Human fallback | Active Safeharbor technician ID, escalation contact, support hours and response expectations |
| Billing basis | Existing approved ticket time, or a separately specified future basis; agreement rate, tax and payment terms |
| Financial authority | Actual approving owner, separate posting/sending policy revisions, exact mapping, amount caps, expiry and saved recipient |
| Stop and recovery | Operator who can disable new work, existing support fallback, retained audit/backup locations |

The founder has supplied the pilot customer/computer and billing basis, and
confirmed that the approval email is an alias for the existing owner sign-in.
Their verified identifiers and proposed settings are in the private operator
review. Terms, tax, posting cap and expiration still need decisions. Never
substitute sample fixtures, similarly named clients or guessed local IDs. The implemented billing path consumes existing
approved Safeharbor time. Automatically charging Westy's elapsed time and
fixed repair fees require further specification and implementation.

## Current pilot constraints

The approved production release stage is complete; customer activation is off.
Support runs 24/7, with no restarts between 07:00 and 19:00 in the intended
Pacific business timezone. Current workflow code has no enforced time-aware
restart window: exclude restarts entirely from the first supervised pilot until
that server-side control is implemented and tested. A prompt instruction alone
does not enforce this restriction. Generated scripts require exact approval.

Use approved human technician time and the existing agreement. Where no
agreement exists, the founder supplied remote and onsite fallback rates; prepare
the real agreement and reviewed import mapping before billing activation. The
current importer prices its mapped agreement line; it does not automatically
choose remote versus onsite rates. Keep onsite work outside automatic posting
until classification/mapping support has been verified.

The existing pilot alerts link to legacy intake-client tickets. Inspect those
tickets and preserve their notes/time/history; reconcile ownership before a
workflow claims them. Do not bypass `ticket_customer_conflict`, delete the
external key or create duplicate tickets to force a demonstration. Older
service-stop alerts are not proof of a current service failure; obtain fresh
monitoring evidence before selecting the repair.

Automatic posting is the requested future setting, after the financial policy
review. **Automatic sending stays off.** The owner reviews the posted invoice
inside Coastmark and manually initiates delivery. Do not install its automatic
sender as part of this pilot. Missing approved time holds billing for review;
an entirely automated repair does not invent billable technician minutes.

## Show the customer one understandable workflow

```mermaid
flowchart TD
    A[Milepost receives an allowed alert] --> B[Safeharbor creates one ticket]
    B --> C[Westy takes ownership]
    C --> D[Run approved diagnostic checks]
    D --> E{A change is needed?}
    E -->|Yes| F[Show exact command and purpose]
    F --> G{Human approves this command?}
    G -->|Yes| H[Agent executes once and returns result]
    G -->|No| P[Record denial without executing]
    P -->|Another check is appropriate| D
    P -->|Report ready| I
    E -->|No| I[Check fresh monitoring evidence]
    H --> I
    I -->|Recovery verified| J[Westy closes the Safeharbor ticket]
    I -->|Uncertain or unsuccessful| T[Keep the ticket for a technician]
    J --> K[Match approved time to the Coastmark agreement]
    K -->|Missing or changed evidence| R[Billing owner reviews]
    K -->|Complete evidence| L[Prepare invoice draft]
    L --> M[Reviewed posting policy records invoice]
    M --> N[Owner reviews and manually sends in Coastmark]
    N --> O[Retain invoice and delivery receipts]
```

Only the exact reviewed diagnostic catalog can run automatically under the
staff member's current permission. Generated commands require approval of
their exact content. A successful command is not proof of recovery. A ticket
closure is not an invoice approval, and a provider's acceptance is not proof
of inbox receipt. Explain these states during the demonstration.

## Acceptance sequence

| Step | Action | Evidence required before advancing |
| --- | --- | --- |
| 1. Release | Apply only the separately approved schema/source packets; leave customer workers and financial policies off | Exact source/image, green CI, protected backup, migration receipt, healthy current runtime |
| 2. Access | Have the real MSP owner and restricted technician sign in; use All apps and return to the preferred app | Both role journeys work; foreign tenant/client reads and unauthorized approvals are refused |
| 3. Customer setup | Reconcile permanent customer identity, documentation, ticket contacts, agreements and device ownership | One unambiguous cross-app mapping; no guessed local IDs or duplicate imports |
| 4. Endpoint | Enroll or verify the named computer and observe ordinary monitoring | Current capabilities, connectivity and a bounded set of approved alert rules |
| 5. Manual start | Select a genuine pilot alert and choose Troubleshoot with Westy | One alert-bound session and one acknowledged Safeharbor ticket before any device work |
| 6. Approval | Inspect and deny one proposed change, then approve a specifically reviewed appropriate change | Denial dispatches nothing; approval matches exact command bytes and creates one linked agent job |
| 7. Recovery | Inspect the command result and later monitoring | Original alert recovery, fresh non-breaching signal and no failed/unaccounted-for job before automatic closure |
| 8. Handoff | Prove a failed/unsupported case and human takeover | Correct technician or triage ownership; Westy stops the next dispatch; any already dispatched job remains traceable |
| 9. Charges | After verified closure, record/review any actual billable human time, approve/export it and verify the customer's current agreement | Correct time export receipt, rate, tax, recipient and closure evidence; missing time holds for review; no invented labor |
| 10. Post/send | Use the agreed human approvals or reviewed organization policies on the named invoice | One posted invoice and balanced ledger; separate durable delivery outcome; retries do not create another charge or blind resend |
| 11. Unattended intake | Enable the exact tenant/customer/rule policy and install the separately approved worker | Next allowed alert is picked up once; a held item is visible and healthy work can continue |
| 12. Expand | Review pilot exceptions with the MSP owner | Documented missed alerts, false positives, escalation timing, billing exceptions, export/rollback route and explicit next customer/rule scope |

Keep the existing support route available until the pilot owner accepts the
real incident and billing evidence. Do not retire other tools or bulk-import
customer records merely to complete a demo. No real incident, invoice or
email was manufactured during source validation.

An already worked or assigned ticket cannot be claimed by Westy. Human notes
or time changes during active Westy ownership trigger human takeover; do not
prefill billable time on the pilot ticket before troubleshooting. A completely
automated repair without actual approved billable time stops for billing review.

Policies alone do not schedule work. The separately controlled operational
steps are Milepost's `portal/cron/westy_workflow.php`, Safeharbor's
`app/cron/westy_billing_dispatch.php`, and Coastmark's
`coastmark:post-workflow-invoices <organization>` followed by
`coastmark:send-workflow-invoices <organization>`. Each application's protected
activation record must name its schedule and owner. Coastmark commands
preview by default and need `--execute` to act; an enabled Safeharbor billing
dispatcher acts when invoked and has no dry run. Follow the linked
[workflow guide](WESTY_MSP_WORKFLOW.md) and per-app release packets.

## Prepare the MSP's daily workspace

8 West ID must show the entitled products and a reliable All apps escape.
Milepost needs an obvious Needs attention queue and the assigned computer.
Safeharbor needs clear Westy/human ownership, contact details, approved time
and a takeover route. Coastmark needs an active agreement, accurate imported
charges and an understandable approval/delivery state. Logbook should hold
the customer's support notes and recovery instructions. Cloudline needs the
customer's intended Microsoft 365 connection accepted by its authorized
administrator. Control Panel is available only to the intended infrastructure
operators; its chat advice does not grant endpoint execution authority.

The owner navigation and desktop/phone checks in the sweep do not certify a
new MSP's entitlements or provider consent. Cloudline's existing Office 365
connection reported Needs attention during this sweep; consent repair and
the real restricted-role checks remain part of this customer's onboarding.

## Stop, reconcile, resume

Disable new automatic-start policies and all four new workers/schedules:
Milepost troubleshooting, Safeharbor billing dispatch, Coastmark posting and
Coastmark sending. Disable their workflow, handoff, posting and sending gates
to stop further action. Stopping Milepost alone does not cancel queued
financial work. Preserve the
alert, ticket, pending request, exact command/job, invoice and delivery receipt.
A dispatched command can still finish. A mail attempt with an uncertain
provider outcome requires reconciliation before any further send.

Resume only after the operator understands the held item and current owner.
Do not delete receipts, reset delivery claims, remove workflow markers,
reassign human-owned tickets back to Westy automatically, or restore an old
database over newer customer activity. Use each app's reviewed recovery
packet; keep repositories, databases, credentials and backups separate.
