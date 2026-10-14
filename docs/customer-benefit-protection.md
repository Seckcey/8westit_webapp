# Benefit-backed Windows protection (T04 P6) — default off

Included protection under a trial or funded ID benefit conserves ONE monthly protection unit per
physical PC, under the same verified original customer, supplier company mapping and
subscription/product. A replacement closes only on fresh positive evidence that the old PC's
protection was removed and the new PC is installed, licensed and current; no replacement source
exists yet. No internal ID is a supplier-issued license, and none is called one.

## Configuration
Milepost loads only `config/config.php` (copied from `config/config.sample.php`). Its
`customer_protection` block has three parts, each default off:
- `enabled` governs only NEW admission: new benefit requests at the reviewed install and the
  Gateway bridge `start`. Turning it off hides, frees and deletes nothing.
- `bridge_key` is the dedicated key with which the Security Gateway resolves and reads requests
  that were already recorded, by their original key. It stays in use while `enabled` is false, so
  begun or unknown work can still be reconciled. Empty makes the bridge unavailable.
- `gateway` is Milepost's own Security Gateway `customer-allocations` identity, used only while
  `enabled` is true.
Real values are protected runtime configuration and never reuse another channel's secret.

## What starts an installation
1. The customer's own signed-in ID owner or administrator asks, in the customer portal, for one
   computer's included protection and states which computer it is: a different computer from the
   ones listed, or the same computer as one of them. That request is the member attribution and
   the physical resolution basis. It installs nothing and grants nothing.
2. A current tenant admin or technician uses the existing endpoint review and types
   `INSTALL BITDEFENDER`. For an 8west customer bound to an ID tenant, that records an immutable
   intent (customer, ID tenant, member, the owner request, original allocation key, request
   digest, physical binding and its alias revision, requester and role, company mapping, package
   facts, review expiry and confirmation reference). It creates no job.
3. Milepost asks the Gateway once for the original allocation. Only the Gateway's typed bridge
   `start` for that intent creates the one canonical job, after the Gateway rechecks the current
   benefit and its lease and Milepost rechecks the lease, intent, physical alias, review window,
   requester, owner, package and admission.
Signup, mapping, enrollment, page loads, reconciliation and bridge `resolve`/`read` never create a job.

The start's review-window and lease checks use the clock read after it holds the intent row and the physical alias
row. If the start waited on either lock until the review expired, or until the lease was within its 2-second margin,
it creates no deployment, job, customer receipt or event. Existing Milepost writers of those rows take the tenant row
lock first, and the start takes the same lock before it reads any clock. The guarantee does not depend on that order,
though: the disposable real-MySQL order suite holds each row from a separate connection to test it. These are source
tests, not evidence about any running installation.

## Who is the member
The verified signed-in ID principal of the customer's own identity tenant (owner or administrator)
whose current request names the computer. Its session is rechecked against the suite revocation
feed at the install; ID rechecks the member and tenant versions when the Gateway reads the benefit.
The staff installer is a separate recorded requester and is never the member. Device-access
invitations are not used. A shared PC is one unit. No customer Milepost login or new role exists.

## Physical identity
A permanent server-owned binding (random ID; device identity = SHA-256 of
`milepost-physical-binding-v1` LF ID, no final LF), mutable enrollment aliases, and UNTRUSTED
inventory observations. An unbound computer is bound or attached only on the owner's statement,
made against the customer's current computers; a later change to that list voids the statement.
Inventory only refuses a contradiction: the same hardware as another current computer, or, for
"same computer", two different usable serials or an earlier enrollment that is still checking in.
A new agent UID, a GUID change, serial shape/match/hash, endpoint disappearance or the staff
`INSTALL` confirmation is never continuity, removal or distinctness proof. The statement is an
attestation, not hardware proof. A computer whose binding already carries a live Secure Plus
commercial order is refused (`commercial_protection_exists`); nothing is written.

## Admission off and unknown results
With admission off, the Gateway can still resolve and read every recorded request by its original
key; every `start` is refused. A lost or uncertain Gateway or bridge response is recorded as
unknown. The same review retries the same original key; nothing is replayed. After the lease, a
bridge read closes a never-started intent so its absence is definitive.

## Commercial orders: physical sidecar and association (default off)
`customer_security_orders.physical_binding` (see `config/customer_security_orders.sample.php`) is
off by default; while it is off nothing below is sent and every order request is unchanged. When
it is explicitly enabled with its own dedicated key:
- immediately before `fulfill`, `installation-link` and an approved recovery successor's
  `authorize-existing`, Milepost sends the order's
  `milepost-commercial-physical-sidecar-v1` statement on its own authenticated channel, then
  re-runs the existing current checks (actor, device, review expiry, online state, work hold) and
  uses that fresh row for the request;
- after a durable Gateway stage, Milepost relays the Gateway-signed legacy claim assertion to
  Coastmark under ONE association request key per original order (the root order's key for a
  recovery successor). Each relayed envelope is retained before it is sent, and only Coastmark's
  first accepted, retained assertion is ever recorded. An unknown or refused answer stays pending
  under the same key.
A sidecar or association is historical correlation only: never payment, fulfilment, physical,
provider, installed or licensed proof.

## Protected migrations
Both schemas ship only through the fixed protected migration catalog, after a verified backup:
- `customer_benefit_protection` (`portal/db/migrations/2026-10-15_customer_benefit_protection.sql`),
  confirmation `APPLY MILEPOST CUSTOMER BENEFIT PROTECTION MIGRATION`;
- `customer_security_order_associations`
  (`portal/db/migrations/2026-10-18_customer_security_order_associations.sql`), confirmation
  `APPLY MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS MIGRATION`.
Each applier admits only pristine S0 or the exact S2 schema pinned by its catalog; any partial or
drifted state is refused for manual review, never replayed. Applying either is a separate protected
production decision; neither enables anything.

## Rollback
Turn admission off. Rows are retained (triggers refuse deletes and rewrites); turning off is
containment, not license cancellation or software removal.
