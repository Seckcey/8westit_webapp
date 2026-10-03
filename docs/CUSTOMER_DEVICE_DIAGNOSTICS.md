# Customer-approved computer checks

Implementation and release contract. The [October 3 production receipt](deployment/CUSTOMER_DEVICE_DIAGNOSTICS_2026_10_03.md)
records the installed migration/source and enabled diagnostics gates. Genuine
customer page acceptance and an explicitly approved physical repair remain
separate, pending checks; deployment did not issue a device command.

Safeharbor's **Your devices → Computer checks** page uses the existing dedicated
customer service channel. Customer owners and admins explicitly authorize a
read-only Windows check of memory usage, system-drive free space and the print
service. A stopped print service observed within five minutes can produce a
review of the built-in `fix_restart_spooler` recipe. Only the original requester,
with the same current identity session and role, can approve that exact proposal.
Chat text and model output never supply commands or approval.

## Authority and completion

The additive `customer_device_operations` ledger pins provider/customer/device,
immutable subject, session version, role, recipe, script hash, proposal fingerprint,
request digest and an expiry of at most ten minutes. Customer identity never
becomes a technician user. Provider/customer bindings and the signed authorization
feed are checked independently by Milepost. The provider allowlist is unchanged.

Every customer job uses the canonical `mp_job_insert` path, a durable execution
receipt and HTTPS agent polling, including computers outside the old internal
pilot. The receipt has `owner_kind=automation` with NULL subject/session; this is
an impossible legacy automation identity. The actual pre-feature `d72fd0a8ca4bed8868e7ac6c11f075b9b2da944f`
runtime refuses it while retaining the device execution fence. New code admits
it only through its matching customer ledger, exact script and current authority.

At delivery, current ownership, role/session evidence, approval lifetime, script,
maintenance, isolation, staff workflow/queue ownership and execution lease are
checked again. The repair also needs a still-fresh stopped-service observation;
a recent completion timestamp cannot make an old observation fresh. Existing
human-owned or unresolved work is not cleared by this feature. That includes
historical workflow state that still reserves a device; an operator must review
such evidence through the established workflow, rather than treating a customer
reassignment as permission to discard it.

The existing canonical operator retirement is recognized only for an exhausted
original unclaimed request with its matching frozen-body digest, version zero,
no remote ticket, a matching aborted and closed session, and no probe, repair or
queue history. Its original pending body, workflow and audit stay unchanged.
Locally closed `needs_human` or `human_owned` cases still block, including cases
from a former customer assignment. Customer errors reveal no former case details.

Twenty top-level requests per business per hour and a one-hour per-device repair
cooldown bound use. Retries with the same request key return their existing
operation. Approval alone does not report success. A zero repair exit starts two
fixed read-only observations: the first after at least thirty seconds, the second
after at least sixty more seconds. Both must be fresh and show the service running.
The customer sees **service verified**, with a request to try printing. This is
not proof a document printed, a ticket resolution, or antivirus protection.

An unknown delivered result becomes **support review needed** when its request
expires. It never releases the execution fence or automatically repeats the
repair. Diagnostics read only bounded numeric/service fields; raw output, scripts,
credentials and internal job identifiers do not reach the customer projection.

## Service and reconciliation

The existing signed `POST /api/svc/customer_portal.php` adds four closed actions:

| Action | Input | Result |
| --- | --- | --- |
| `operations` | `device_reference` | Feature availability, current action eligibility, and the latest 25 top-level operations for that exact customer/device |
| `health_start` | `request_key`, `device_reference` | Durable health request |
| `repair_propose` | `request_key`, `device_reference`, `health_reference` | Exact proposal; no command |
| `repair_approve` | `reference`, `approval_fingerprint` | The original request's durable repair |

Opaque device references are customer-bound HMACs. Approval controls and the
fingerprint are returned only to the original current requester. The existing
nonce, fixed service path, bounded payload, identity and response rechecks apply.

`operations.eligibility` contains `can_check`, `can_propose_repair` and a closed
reason (`ready`, `repair_cooldown`, `read_only`, `not_available`, `in_progress`,
or `support_review`). The listing locks the current device and checks current
authority and canonical unresolved execution without retiring jobs or changing
receipts. An expired, never-delivered queued reservation is displayed as expired
and does not block a fresh explicit request; submission performs its normal safe
retirement. The read predicts that exception in both receipt and legacy-job scans.
Historical `needs_help` alone is not a fence: genuine late completion
can make a new check available while preserving that historical outcome. The
portal uses the newest completed observation, including verified repair results,
instead of presenting an older stopped-service result as current. Every action
still rechecks authority and execution state at submission and delivery.

`cron/customer_device_operations.php` runs once per minute as `www-data` at
`/srv/8west/apps/milepost/current/cron/customer_device_operations.php`. It advances
only persisted customer-authorized operations and their two fixed observations.
Tenant transactions, current authority and unique parent/step/job constraints
prevent duplicate dispatch. Cron installation is a separate release operation;
shipping this file does not install a schedule.

## Protected release and rollback

1. Review exact main source/CI and the complete gap from production. Retain and
   restore-test a fresh protected application/config/database backup.
2. Sync and hash-check the migration tooling for that exact target. Use the
   normal protected `customer_device_operations` migration selection. Its fixed
   SQL/catalog admit only pristine S0, then verify exact empty S2 including CHECK
   expressions. A populated or unreceipted existing table is not an initial apply.
   A matching protected receipt permits an exact S2 replay without rewriting rows.
3. Deploy matching Milepost source and Safeharbor source with diagnostics off.
   Install the bounded reconciliation cron and verify its path, account and result.
4. Recheck issuer freshness, the current business/device mapping and all existing
   work. Enable `customer_portal.diagnostics_enabled` in Milepost and
   `portal_devices.diagnostics_enabled` in Safeharbor only for the reviewed release.
   Preserve enrollment gates, service secrets, provider allowlist, staff controls
   and unrelated schedulers. No fleet command is part of deployment.
5. Verify signed-in owner/admin and read-only views. An actual device check or
   repair requires the customer's own explicit UI approval. Record runtime and
   customer acceptance separately from synthetic tests.

Containment disables both diagnostics switches. Do not delete queued jobs,
receipts, operation rows or uncertain deliveries. Stop only this reconciliation
cron before restoring prior source. Retain the additive table and existing
execution fence. Old runtime refusal is tested, but it is not permission to
remove a delivered command's uncertainty or roll back shared tenancy mode.

## Validation

`customer_device_operations_mysql_test.php` runs the real protected migration,
schema-drift and prior-data preservation checks, signed service HTTP, canonical
job insertion, actual agent polling/result handlers and the actual reconciliation
cron on disposable Coastline MySQL. It covers role/customer substitution, replay,
exact approval, stale observations, revocation, maintenance/isolation, unknown
delivery, same-device fencing, two separated observations and rollback using the
actual pinned legacy source. `MILEPOST_TEST_LEGACY_PORTAL` points at its archived
`portal` tree; CI archives the exact commit from checkout history and the test pins
the critical file hashes.
Safeharbor separately tests current bindings, projections, CSRF-bearing consent
forms, owner/viewer differences and desktop/mobile browser behavior. These are
synthetic tests, not live endpoint or human printing acceptance.
