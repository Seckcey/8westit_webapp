# Westy capability settings and customer device operations

## AI staff

AI Staff in Westy settings lists Dispatcher, L1 Technician, Scribe, Billing Clerk,
Supervisor and Update Planner (role key `patch_planner`). L1 Technician identifies unattended sessions,
including queues a person starts. Dispatcher identifies automatic intake. Scribe can
sign work-log checkpoints. Supervisor reviews sealed cases after the recurrence
window, sends QA to Safeharbor and can lower one client setting or stop work for
one client. Billing Clerk and Update Planner have no execution path here. Audit entries show the AI member and
the sponsor or case starter separately. Existing exact approval and Stop rules
still apply. A person's own attended work is not stamped as AI staff.

Supervisor uses recorded evidence. Its role has no model, device command, ticket
reopening or billing authority. Pausing Supervisor leaves new verdicts and policy
changes pending. The daily staff email still reports outstanding holds. Administrators
restore client levels and resume stopped clients on the client's **Autonomy** page.
[Supervisor rules and staff procedures](AI_SUPERVISOR.md)

An active administrator or technician can Stop any role. L1 Technician Stop
immediately prevents unattended delivery, commits, then stops the current queue;
cron retries cancellation if needed. That queue Stop is recorded for the person
who stopped the role, never for the queue's owner. A technician who does not own
the queue cannot stop it, so the queue is held as it is instead: nothing is
planned, sent or marked attempted until an administrator resumes the role or
stops the queue. Dispatcher Stop prevents new automatic
queues. Other role Stops do not stop L1 work. Only administrators can Resume.
Resume does not restart queues or intake: resume L1 Technician and Dispatcher,
wait for the queue to finish stopping, then click **Resume alert investigation**.
Stopped or previously attempted alerts are not replayed.

Default caps are $1 per case, $20 per client per UTC month and $10 per workspace
per UTC day, plus 3 fixes per device, 10 per client and 30 per workspace per UTC
day. Read-only checks do not consume fix counts. Administrators edit the caps on
the page, with spend caps in dollars up to $1,000; configuration overrides can
only lower them. A model outside the pricing catalog has no honest worst-case
cost, so AI staff do not call it: the case is handed to a technician with the
reason `ai_spend_unavailable`. A person's own chat is not affected. Every unattended model call
reserves its maximum priced cost before contacting its provider. Unknown usage
continues to count at the full reserve. A cap refusal closes the session for a
technician; it does not retry on every tick. A nonpositive `ai.rate_limit` prevents
AI staff model calls and automatic intake. Personal chat keeps its existing rate
limit behavior.

The migration seeds only tenant 1 with slug `8west`, with no human creator or
sponsor acceptance. An administrator of another MSP must sign in, open **Westy
settings → AI Staff → Set up AI staff**, or accept sponsor responsibility there
for themself. Existing sponsorship alone does not create a roster. Until then
that MSP's unattended work is refused: no new automatic queue opens, and a queue
already running drains each item to "needs a person". The action
and member event histories reject SQL UPDATE and DELETE; retention and tenant
purge tooling must preserve those records. No database migration is run by a
page view or cron. Deploy code and `2026-11-18_ai_staff_registry.sql` together.

Workspace administrators manage supported capabilities at `westy_settings.php`, linked from My Account and the work queue. Installing the additive capability schema makes all eight supported capabilities available by default: computer checks, automatic diagnostics, alert investigation, reviewed low-risk actions, temporary-file cleanup, print-service repair, desktop reading and desktop interaction. A missing settings row is revision zero with enabled defaults. A missing schema retains the previous server behavior and cannot authorize either new desktop capability. A partial or unreadable schema refuses access.

These settings govern availability; they do not provide credentials, customer binding, device consent or approval of a command. A real personal **Ask first** decision recorded in `westy_permission_set` remains effective, and an unaudited seeded `ask` stays Ask first. Automatic-origin work needs the named S1 sponsor. Unknown or mutating diagnostic scripts always require exact approval, including under the historical `yolo` value.

## Automatic investigation

Automatic intake requires current tenant AI readiness, active provider/customer provisioning, an eligible staff sponsor, a fresh supported Windows agent, all relevant capabilities and the existing queue/diagnostic authority checks. Missing, skipped, disabled or unavailable AI setup defers intake without creating a queue or a failure ticket. The owning MSP configures and activates its provider at [8 West ID AI settings](https://id.8westit.com/ai-settings.php). External MSPs cannot borrow a global credential.

For a fresh MSP with no assistant decision history, a current signed active tenant-owned AI connection plus the installed capability policy supplies the basic assistant activation state. It creates no approval row and does not approve scripts or dangerous actions. Any existing explicit assistant history, rejection, withdrawal or stale approval continues through the existing exact fingerprint review. The AI settings/review path must expose that current review requirement; unavailable decision storage never counts as empty history. The internal legacy connection retains its previous review requirement.

Each tick examines at most 50 alerts and selects at most 20. Its durable cursor advances past unsupported or unready alerts so older failures cannot starve a later supported alert. Disk diagnostics include non-C drives; that does not enable drive cleanup. Linux inventory remains readable but this change adds no Linux command executor.

Automatic queues retain a tenant-scoped origin row through pause, completion and manual retry. **Stop** on an automatic queue also persists an intake stop. Saving capability settings does not clear that decision. An administrator uses **Resume alert investigation** after the active queue has finished stopping. Previously attempted, deferred or stopped alerts are never silently replayed. Stopping a manually created queue does not stop automatic intake.

## Facts, diagnostics and repair ownership

Device hardware exposes optional `hardware.ram_gb`, `hardware.observed_at` and the fixed `agent_inventory` source, using the actual inventory capture time. Westy must present recorded facts with that time, not infer installed capacity from memory utilization. The fixed health recipe's version-two result adds total and available RAM bytes. Readers accept the previous version-one result as well.

Fixed health checks and bounded temporary-file previews remain available through inactive support history. A genuinely unresolved command still fences the computer; a timeout or the existence of a reconciliation receipt alone does not prove completion. Diagnostics preserve all case, approval and command history.

Repairs require the exact current customer approval, recent matching diagnosis/preview, current identity and capability checks, and a fresh read of actual Safeharbor ownership both when queued and at agent delivery. A terminal, closed diagnostic session with no pending workflow payload and only `needs_human` history does not itself reserve a repair. A current open `human_owned` or `working` Safeharbor case does. The normal MSP operator path is to finish the support work and deliberately resolve its ticket, then have the customer review and approve a fresh proposal if necessary. No case is automatically closed or reassigned to make a repair available.

The signed read-only ownership batch uses only server-stored tenant, customer, workflow, alert, ticket and minimum-version identifiers. It accepts at most 50 cases and 16 KiB per request. More than 50 local case records, incomplete status, missing/mismatched bindings or unavailable support status refuse mutation; fixed reads remain available. Even previously resolved local histories are checked for a newer takeover. The dedicated signature context includes `POST` and `/api/svc/westy_device_ownership.php`, so it cannot authorize a mutating workflow request. Status checks write no workflow receipts or ticket changes.

## Supported repairs

Temporary-file cleanup measures Windows Temp and signed-out workstation profiles. It removes files older than seven days when the candidates total at least 100 MiB and keeps a whole folder if an entry is recent or in use. Servers clean only ordinary files directly in Windows Temp. A person can approve one exact action, or an administrator can allow the current fix for the client on its Autonomy tab. Monitoring verifies recovery. Print-service restart requires its exact approval and subsequent verification. Desktop capabilities additionally require the separately authorized interactive session and active user consent; they cannot approve privileged service repairs.

The exact current built-in Defender signature-refresh recipe may run without a redundant per-action prompt when its script and automation already hold current review approvals, its self-healing policy permits it, the symptom matches, and low-risk actions remain enabled. Changed/appended scripts, a different rule, disabled recipe configuration or a later capability restriction cannot borrow this exception. Deletion and disruptive service restarts retain exact approval.

## Additive migration and release

`portal/db/migrations/2026-10-04_westy_tenant_policies.sql` creates only `westy_tenant_policies`, `westy_automatic_intake` and `westy_automatic_queue_origins`. It changes no existing rows. Its reviewed SHA-256 is `bf9855a7c76344c68e49be35086d4ff6ec91227bedeaa5956791a347bc560a71` (2,365 bytes).

Apply it as plain SQL, after the Westy alert queue migration, with `bash deploy/deploy.sh --migrate portal/db/migrations/2026-10-04_westy_tenant_policies.sql`; the script backs up the database first. Run it once. If a run stops part way, check which of the three tables exist, and that they are empty, before running anything again. The release owner still keeps the write freeze, the rollback plan, exact candidate verification, and the ordering with tenant-AI and desktop prerequisites.

For the first capability/desktop migration-only window from exact old `5c7ffc0`,
the [affected-writer acceptance procedure](WESTY_MIGRATION_WRITER_BOUNDARY.md)
defines that freeze as proven, maintained closure of all six-table writers.
It requires complete runtime/scheduler/database writer inventories and a real
scratch restore, not table absence alone or a blanket app outage. Normal polling
and result delivery remain available. Its proof ends before new-source exposure;
the later source transition needs a separately reviewed writer/reopening plan.

The historical pre-tenancy `schema.sql` remains unchanged; importing it alone is not a complete modern application installer. Live upgrades apply the migration files in order, each with `deploy.sh --migrate`.

Relevant checks are the capability-policy MySQL suite, customer-operation/workspace MySQL and actual agent-poll suites, workflow/queue suites, Safeharbor ownership/lifecycle tests, and desktop/mobile settings browser checks. A passing synthetic test does not claim that the migration, customer repair or desktop session ran in production.

The combined `portal/tests/westy_fresh_msp_mysql_test.php` acceptance test uses the real tenant-AI resolver, signed fixed-host TLS responses and real MySQL intake/delivery code. Run it with the tenant-AI integration present, `MILEPOST_REAL_TENANT_AI_TEST=YES`, the ordinary disposable MySQL test variables, and the synthetic ID responder in `portal/tests/fixtures/tenant_ai_id_server.py`. An isolated internal network resolves `id.8westit.com` to that responder; PHP trusts its temporary certificate only via `curl.cainfo`. `/fixture-state/state.json` is a writable fixture mount. No paid provider is called. This verifies consumption of a signed activation; 8 West ID's own activation suite separately verifies credential testing and activation storage.

The October 4 combined runs passed 35 fresh-MSP assertions, 70 capability-policy assertions, 80 queue/migration assertions and the actual customer workspace/agent-poll scenarios. Both Milepost browser suites passed at desktop/mobile sizes. Safeharbor's portal browser suite uses the desktop helper/assets integration and separately tests expired message operations, deliberate refresh and read-only recovery. These are candidate test results, not production release evidence.
