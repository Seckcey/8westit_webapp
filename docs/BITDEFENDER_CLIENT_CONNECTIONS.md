# Bitdefender client connections — internal pilot deployed

Current client setup, supported operations and release status: [Bitdefender operations](BITDEFENDER_OPERATIONS.md). Dated acceptance below remains historical evidence; it does not authorize automatic deployment to client computers.

September 13, 2026 Pacific time (September 14 UTC). Frankie approved the internal pilot, and the
client/company connection controls are now deployed and signed-in verified. It does not complete product
activation, client-aware installation, existing-install adoption, batch deployment or invoicing.

## What changes

On a selected client's **Clients & computers** tab, an administrator can choose a verified,
unassigned GravityZone company and confirm the exact client connection. Technicians can read
the assignment. Existing assignments show current/needs-review status and cannot be rebound
through the form. Missing shared customer identity, stale evidence, suspended/unmanageable
companies, unavailable connections and conflicts each prevent a new assignment.

The client UUID comes from the existing tenant-scoped `clients.suite_customer_id` record. The
browser supplies neither tenant, customer UUID, actor nor role. POST validates the admin role,
owned client, selected tab, exact form fields and a nonempty session CSRF token before any provider
request. Its signed PUT has a dedicated `customer-mapping` HMAC identity. The acknowledgement must
echo the same customer UUID and opaque company reference. An uncertain response asks for a status
refresh; an exact retry is supported by the gateway's immutable mapping contract.

Milepost receives only verified display names, opaque references, timestamps and availability.
It has no operator provisioning/validation route, raw provider ID, provider API key, installation
URL or licensing mutation. It uses existing client identities and requires no Milepost schema
change in this slice. Gateway [PR #14](https://github.com/Seckcey/8_west_it_security/pull/14)
owns the additive four-table migration and provider hierarchy proof.

**Default off:** `customer_companies_enabled=false`, `customer_mapping_enabled=false`, an empty
`customer_tenant_slugs` list and empty dedicated mapping identity. Existing reader/action/deploy
credentials cannot serve as the mapping credential. New company mode refuses new legacy-account
install requests for its allowlisted tenant until the customer-aware package/job contract is
implemented. Already accepted installation receipts and provider reconciliation retain their
existing behavior. Client product and license tabs do not claim account totals as client evidence.

## Validation

Local: 62 executed PHP connection checks cover config, tenant scope, key/secret separation, CSRF,
strict catalogue/response parsing, private fields, duplicate/orphan bindings, future/stale data,
admin confirmation, exact PUT routing, acknowledgement identity, output escaping and read-only
technician/missing-identity/assigned-company states. Existing 42 workspace and 109 reader tests
pass, together with 145 deployment, 7 tenant-store seam and 19 executed SQLite store/worker checks.
All 56 focused Node checks pass for the client connection guard, existing installer/reader
contracts and control-plane inventory. All eight changed PHP files pass syntax checks.

Browser: the real view rendered with isolated synthetic data; verified company selection, the
named-client confirmation field and the existing customer computer table. Desktop and 390px
viewport checks passed; the form wraps within the page, the wide table scrolls within its own
container, document width equals scroll width (375px), and no browser warnings/errors were recorded.
The temporary viewport was reset and the local preview closed. No production company
mapping, installation, scan, quote acceptance or payment was submitted during these checks.
The new hierarchy request uses a bounded 15-second transport budget; ordinary reader requests
retain their existing timeout. This is a small internal pilot. The gateway verifies each direct
child, so a large customer directory requires background synchronization before general rollout.
PR #494 final-head CI `34785645708` passed at `d80b0b92b9b73881635e76927f58d68579a3a3e8`.
The reviewed merge and live release evidence are recorded below.

## Approved activation scope

1. Verify the production host, portal SHA and gateway image, then confirm no installation is in
   flight. Preserve a recoverable gateway DB backup and the previous image/config. Pause gateway
   provisioning writers while migration 005 backfills existing company ownership; apply only
   that checksum-pinned migration and verify repeat migration and schema health.
2. Deploy the reviewed gateway binary and Milepost consumer with new gates off. Configure a
   new dedicated, tenant-allowlisted mapping identity through protected operator mechanisms.
   Authorize only gateway tenant `8west` and the verified **8 West Ventures** partner root;
   the raw partner ID stays in protected runtime configuration.
3. Validate that exact connection using the existing protected operator identity with explicit
   tenant scope. Read the direct **8 West IT** customer company's current details. Refresh the
   Milepost client record before proposing the **8 West Ventures, LLC** client assignment; no
   other client is auto-matched or created. Enable only this internal tenant's client connection
   pilot after its identity is approved. Client-aware installation remains unavailable in this
   slice, so the older account package cannot be routed through the new mapping accidentally.
4. Separately approve the already-deployed receipt worker for `8west` on a five-minute schedule.
   It checks only already-linked in-progress receipts and cannot queue installs or buy licenses.
   Record exact runtime flags, health, readback and audit evidence. Roll back by disabling new
   gates/schedule and restoring prior images/config; retain additive tables and mapping history.

Frankie explicitly approved this internal pilot in the task, including its database update,
restricted mapping access, the named internal assignment and five-minute receipt checks. That
approval does not activate installation on another computer, provider company creation, billable
product selection or customer invoicing.

## Production acceptance

The mapping-pilot evidence below is historical. The subsequent
[client deployment activation](BITDEFENDER_CUSTOMER_DEPLOYMENT.md#production-activation-acceptance)
is live with Gateway migration 006/image `a34bdb4` and the matching Milepost customer receipt
table. Real client package/endpoint reads and guarded computer review passed; another endpoint
installation still requires separate approval. The existing mapping and historical receipts are retained.

Milepost PR #494 merged as `be4cd7170f361903afc8e454bda053b465744af9`. Exact-main CI
`34794435486`, protected pre-audit `34794987918` and deploy `34795071955` passed. An earlier
audit `34794751635` was correctly refused because main CI had not finished; no production apply
ran from that attempt. Post-deploy audit `34795383320` passed. The successful release retains
the workflow's exact-SHA/CI/audit gates. Portal backup/rollback receipt:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260914T011125Z-be4cd7170f361903afc8e454bda053b465744af9.lbNG3P/deploy-receipt.json`.
The live state file on `milepost-ec2` / `ip-172-31-31-195` returned the merge SHA above.
Apache's existing support vhost serves the portal and proxies only the existing tenant API prefix.

Gateway PR #14 merged and deployed as `dcca004a43b1ce7055e327a6cfe83d665abefd53`; exact-main
CI `34794432162` passed. Migration 005 ran with provisioning writers stopped, after the dedicated
database backup, and passed a repeat run and checksum verification. Its SHA-256 is
`cf3cd5aeefc239bdc7090f325ab57a427e034ef345a6d16ec461afcb967755ff`.
Protected gateway/config backups and receipts are in
`/srv/8west/apps/security-gateway/backups/customer-pilot-20260914T010506Z-dcca004`.
The previous service remains stopped as `8west-security-gateway-prev-f5a6064-20260914T010506Z`.

Only `8west` is authorized for the **8 West Ventures** partner connection. The new standalone
`milepost-customer-mapping-v1` identity is tenant-allowlisted; no secret left the host. A temporary,
tenant-scoped operator identity validated the connection and was then removed from active config.
The existing global operator identity and all existing reader/action/deploy scopes were preserved.

The live signed-in administrator form connected **8 West Ventures, LLC** (Milepost client 2) to
**8 West IT**. A refresh retained “Connected and verified” without a rebind form. The database
contains exactly one `8west` customer binding, one accepted connection-validation audit event and
one accepted client-binding event. Browser warnings/errors were empty. SSO restored the existing
8 West ID session without password entry. The displayed computer protection states remain their
own evidence; a company assignment does not make an endpoint healthy or enrolled.

The protected portal config was backed up, syntax-checked, compared against the original with
only the six approved keys excluded, and replaced after a content-drift check. The update preserves
its existing assignment/array structure and all unrelated values. The reader tenant list remains
exactly `['8west']`. Both mapping gates and receipt reconciliation are on for this internal pilot.
`/etc/cron.d/milepost-bitdefender-reconcile` runs the CLI as `www-data` every five minutes and logs
counts through `milepost-bitdefender-reconcile`. Its first observed scheduled run at
**2026-09-14T01:15:01Z** reported `checked=0 advanced=0 unavailable=0 backlog=0 failed_tenants=0`.
This is a verified successful no-op: all four existing receipts were terminal (three failed, one
succeeded), so there was no in-flight receipt to advance. No new installation, scan or charge ran.

Rollback: disable the new portal gates and remove only the named cron entry; restore the protected
gateway/config snapshots and previous image if needed. Keep the additive mapping tables and audit
history. Restoring the older database dump would discard later history and is a separate decision.

## Approved selling price; supplier and billing verification outstanding

Rain's August 28 quotes differ: 55790 quotes base MSP protection at $1.75; revised 55792 quotes
Secure Plus SKU `2765SEPSN012AAZZ` at $5.53, with a separate 3% portal-payment fee bringing that
single-unit quote to $5.70. Both expire September 27 and neither PDF proves acceptance or ongoing
invoice treatment. Current provider usage has separate endpoint/EDR/MDR quantities. Confirm the
accepted supplier plan and its bundle rules before wiring product changes and security usage
into Coastmark agreements. The existing managed-computer billing count is not MDR consumption.
Frankie's recalled $5.50 cost remains approximate. Rain's email explicitly describes the corrected
Secure Plus option as monthly, but current invoice and provider-bundle reconciliation are still
pending. Frankie subsequently approved **$15/device/month** as the standard Secure Plus selling
price, with AV/EPP, EDR and MDR Foundations included. The provisional $5.70 supplier allowance
must remain configurable. Included components cannot be charged again as add-ons. No customer
invoice or charge is authorized. See [pricing](BITDEFENDER_PRICING_OPTIONS.md) and the
[client deployment slice](BITDEFENDER_CUSTOMER_DEPLOYMENT.md) for the accepted RPM installation and subsequent operational workflow.
