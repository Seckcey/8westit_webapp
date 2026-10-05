# Westy capability settings and customer device operations

Workspace administrators manage supported capabilities at `westy_settings.php`, linked from My Account and the work queue. Installing the additive capability schema makes all eight supported capabilities available by default: computer checks, automatic diagnostics, alert investigation, reviewed low-risk actions, temporary-file cleanup, print-service repair, desktop reading and desktop interaction. A missing settings row is revision zero with enabled defaults. A missing schema retains the previous server behavior and cannot authorize either new desktop capability. A partial or unreadable schema refuses access.

These settings govern availability; they do not provide credentials, customer binding, device consent or approval of a command. A real personal **Ask first** decision recorded in `westy_permission_set` remains effective. The old unaudited seeded `ask` value becomes automatic read-only diagnostics after the capability migration. Unknown or mutating diagnostic scripts always require exact approval, including under the historical `yolo` value.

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

The temporary-file workflow remains the bounded Windows system-temp preview, exact manifest approval, cleanup and verification sequence. Arbitrary paths, recursive legacy cleanup and general E-drive cleanup are unavailable. Print-service restart requires its exact approval and subsequent verification. Desktop capabilities additionally require the separately authorized interactive session and active user consent; they cannot approve privileged service repairs.

The exact current built-in Defender signature-refresh recipe may run without a redundant per-action prompt when its script and automation already hold current review approvals, its self-healing policy permits it, the symptom matches, and low-risk actions remain enabled. Changed/appended scripts, a different rule, disabled recipe configuration or a later capability restriction cannot borrow this exception. Deletion and disruptive service restarts retain exact approval.

## Additive migration and release

`portal/db/migrations/2026-10-04_westy_tenant_policies.sql` creates only `westy_tenant_policies`, `westy_automatic_intake` and `westy_automatic_queue_origins`. It changes no existing rows. Its reviewed SHA-256 is `bf9855a7c76344c68e49be35086d4ff6ec91227bedeaa5956791a347bc560a71` (2,365 bytes).

The fixed protected migration selection is `westy_capability_policy`. Its contract and CLI applier pin the payload and independently captured MySQL catalog. The runner requires the exact queue predecessor **and its verified original receipt/backup**, takes a private logical backup, writes a pre-DDL intent, creates the three empty tables, verifies the complete catalog, and records completion. An exact populated schema with a valid receipt is an idempotent success that preserves policy restrictions, Stop/cursor state and queue origins. Missing/tampered evidence, partial DDL or drift requires operator recovery; an intent alone never authorizes replay or synthetic completion.

The first completed release requires this selection. The exact migration phrase is `APPLY MILEPOST WESTY CAPABILITY POLICY MIGRATION`; the tooling attestation is `SYNCED MILEPOST WESTY CAPABILITY POLICY TOOLS FOR <target SHA>`. Install the target's receiver tooling outside the application root before invoking its fixed package. Database-only staging uses the existing `migrate` release mode. Existing migration identities, checksums, receipts and gates remain unchanged. The release owner must retain the established lock, write freeze, verified backup and rollback, exact candidate verification, and ordering with tenant-AI and desktop prerequisites.

For the first capability/desktop migration-only window from exact old `5c7ffc0`,
the [affected-writer acceptance procedure](WESTY_MIGRATION_WRITER_BOUNDARY.md)
defines that freeze as proven, maintained closure of all six-table writers.
It requires complete runtime/scheduler/database writer inventories and a real
scratch restore, not table absence alone or a blanket app outage. Normal polling
and result delivery remain available. Its proof ends before new-source exposure;
the later source transition needs a separately reviewed writer/reopening plan.

`portal/db/modules/westy_capability_policy.json` is the canonical post-prerequisite module manifest. It references that same authoritative SQL and catalog, with no duplicate table definitions. Its fresh-namespace check obtains complete prerequisite definitions from the existing canonical base/tenancy/diagnostics sources, applies the workflow and queue payloads, and compares every policy column, index, foreign key, check, trigger and table property with the additive installation. The fixture makes one declared compatibility adaptation: the historical `jobs.payload` empty-text default uses MySQL 8's parenthesized expression syntax. No policy definition is adapted. The historical pre-tenancy `schema.sql` remains unchanged; importing it alone is not a complete modern application installer. Live upgrades use the protected receipted prerequisite chain, never the test namespace builder.

Relevant checks are the capability-policy MySQL suite, customer-operation/workspace MySQL and actual agent-poll suites, workflow/queue suites, Safeharbor ownership/lifecycle tests, and desktop/mobile settings browser checks. A passing synthetic test does not claim that the migration, customer repair or desktop session ran in production.

The combined `portal/tests/westy_fresh_msp_mysql_test.php` acceptance test uses the real tenant-AI resolver, signed fixed-host TLS responses and real MySQL intake/delivery code. Run it with the tenant-AI integration present, `MILEPOST_REAL_TENANT_AI_TEST=YES`, the ordinary disposable MySQL test variables, and the synthetic ID responder in `portal/tests/fixtures/tenant_ai_id_server.py`. An isolated internal network resolves `id.8westit.com` to that responder; PHP trusts its temporary certificate only via `curl.cainfo`. `/fixture-state/state.json` is a writable fixture mount. No paid provider is called. This verifies consumption of a signed activation; 8 West ID's own activation suite separately verifies credential testing and activation storage.

The October 4 combined runs passed 35 fresh-MSP assertions, 70 capability-policy assertions, 80 queue/migration assertions and the actual customer workspace/agent-poll scenarios. Both Milepost browser suites passed at desktop/mobile sizes. Safeharbor's portal browser suite uses the desktop helper/assets integration and separately tests expired message operations, deliberate refresh and read-only recovery. These are candidate test results, not production release evidence.
