# Bitdefender client connections — source ready, activation pending

September 13, 2026. The first branded workspace is already deployed and signed-in verified;
this follow-up implements its client/company connection controls. It does not complete product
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
CI and final source review evidence are recorded after completion.

## Concrete activation scope for approval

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

This plan is not authorization to migrate, configure credentials, activate tenant access, install
on a new computer, create provider companies, select billable products or invoice a customer.
Those actions still require the concrete production/product decision.

## Billing decision still required

Rain's August 28 quotes differ: 55790 quotes base MSP protection at $1.75; revised 55792 quotes
Secure Plus SKU `2765SEPSN012AAZZ` at $5.53, with a separate 3% portal-payment fee bringing that
single-unit quote to $5.70. Both expire September 27 and neither PDF proves acceptance or ongoing
invoice treatment. Current provider usage has separate endpoint/EDR/MDR quantities. Confirm the
accepted supplier plan and its bundle rules before wiring product changes and security usage
into Coastmark agreements. The existing managed-computer billing count is not MDR consumption.
