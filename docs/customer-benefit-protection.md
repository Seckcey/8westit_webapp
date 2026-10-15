# Benefit-backed Windows protection (T04 P6) — default off

Included protection under a trial or funded ID benefit conserves ONE monthly protection unit per
physical PC, under the same verified original customer, supplier company mapping and
subscription/product. A replacement closes only on fresh positive evidence that the old PC's
protection was removed and the new PC is installed, licensed and current (see "Replacing a
computer"). No internal ID is a supplier-issued license, and none is called one.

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

A separate `customer_member_selection` block (`enabled`, `origin`, `hmac_secret`) is the private ID
member-selection reader used only by the SBE employee actions below. It is off by default, its key is
shared with ID only (never with Safeharbor), and it may not reuse the customer portal, protection
bridge/Gateway, Security Gateway or customer-order material.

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
For an SBE employee request (next section) the member is instead the ID-verified selected employee;
both that employee's and the requesting owner's sessions are rechecked at the install.

## SBE employee attribution (source only, default off)
Small Business Essentials covers one PC per employee. The customer's owner or administrator picks the
employee in the customer portal; Safeharbor relays three closed actions over its existing signed
channel, and only Milepost talks to ID:
- `employee_protection_choices` (`device_reference`, `cursor`: null first, then ID's opaque cursor)
  returns exactly `employees`, `next_cursor`, `issued_at`, `expires_at`. Each employee is exactly
  `display_name` and an opaque `employee_reference`. Pages hold at most 20; every current member is
  reachable through the cursor. There is no first-member default.
- `employee_protection_request` takes the Family request's four inputs plus `employee_reference`.
  Before any lock, Milepost checks the actual owner/admin and its current, owned Windows computer and
  asks ID to resolve the reference. After the existing tenant, customer, computer and request locks it
  reads a fresh clock, and a resolution that already ended records nothing. Otherwise it writes ONE
  owner request (unchanged columns: the requester stays the actor) and ONE immutable
  `customer_benefit_employee_attributions` row that keeps the actor and the selected employee (subject,
  member and tenant versions) apart. After every write that could wait on a lock, immediately before the
  commit, it reads the clock again. A resolution that ended meanwhile rolls back the new owner request,
  the supersession, the attribution and the audit row. Result: exactly `reference`, `computer`, `state`
  (`recorded`/`superseded`).
- `employee_protection_status` takes the same five facts and returns the matching receipt,
  `{reference: null, computer, state: absent}`, or 409 when a fact changed. It takes the same locks,
  so it waits for an in-flight first write's commit or rollback. It needs no ID call and works while
  the reader is off.

Employee request keys live in their own namespace, so a Family `protection_request` key never
replays an employee request or the reverse; the Family request's four inputs, three-key result and
request hash are unchanged. An exact replay returns the original receipt without asking ID, even
after the reference expired. A changed fact under an existing key is 409, never absence.

The table's `created_at < selection_expires_at` check only orders the timestamps Milepost provides
(`created_at` is the clock read after the initial locks). The database does not read the wall clock at
commit, so that check alone cannot prove the resolution was still open when the row committed. The
application's pre-commit clock check is what enforces that. In the disposable real-MySQL suite, a separate
connection holds the existing current owner request so the new request waits past a short resolution;
the suite checks that this case writes nothing, and that a still-open control records exactly once. On
MySQL 8.0.46, the owner ran this case against the earlier source, which had no pre-commit check: an
expired resolution committed there, and the still-open control recorded once. These are source tests,
not evidence about any running installation.

A same-computer statement cannot move an employee's unit to another person (`beneficiary_changed`, 409,
nothing written):
- an employee request naming another member for a binding that already has a unit for an earlier
  member;
- a Family `protection_request` naming a binding whose recorded intent belongs to an SBE-attributed
  employee, made by anyone other than that employee. Its matching replay still returns the original
  receipt;
- the staff INSTALL of a computer whose resolved binding already has an intent for an SBE-attributed
  employee other than this install's member. This covers a Family same-computer request recorded before
  that employee's intent existed, and a newer request for another person on a computer already bound to
  that unit. The request stays readable and replays as history, but its INSTALL is refused inside the
  install transaction, after the existing locks. The alias, observation and intent are rolled
  back, and Milepost makes no Gateway call, job or audit row. The same review of an intent that already
  exists still reads it back.
Bindings without an employee attribution keep the household behavior: a Family same-computer statement
stays one shared unit, whoever in the household makes it.

ID's references and cursors are signed, not encrypted; Milepost relays and hashes them and never
decodes one. Milepost authenticates every ID response (status, timestamp, nonce and exact bytes) and
accepts only ID's closed list/resolve shapes (no role field). The selection grants no role, login,
device, install or account. INSTALL stays the current tenant admin/tech on the selected Windows PC
after package review; the Gateway's unchanged benefit-v2 read, one PC per employee and capacity rules
apply to the selected employee. The SH picker, live ID availability, keys and the migration are
separate releases.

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

## Replacing a computer (source only)
A started original unit can move to a replacement computer only through the same reviewed install:
- The customer's owner or administrator first states that the new computer is a different computer.
- A current tenant admin or technician reviews that new computer's package, types
  `INSTALL BITDEFENDER`, and names the computer it replaces (`replaces_agent_id`).
- Milepost derives that computer's single started ORIGINAL intent from stored rows. It records the
  new computer's intent with the unchanged install seam.
- In one transaction it then writes an immutable `customer_protection_replacements` row and its
  history row, and creates the new computer's one canonical job. The job carries the ORIGINAL
  allocation and resource.

No Gateway allocation, provider start, purchase or end fact is made. The existing start checks
(admission, intent, alias, review window) run after their locks. A refusal writes no relationship
and no job.

- One relationship per original intent and per new intent. A replacement's own intent is not
  replaced again in this slice.
- The relationship must keep the same customer, ID tenant, member and company mapping, on a
  different physical binding.
- Admission off, another provider tenant or a customer without an ID tenant binding refuses a
  replacement request; it is never silently treated as an ordinary install.

The Gateway reads the relationship back over the bridge (`replacement-read`: original key plus the
new binding digest, read-only, available with admission off). The unit moves only when the Gateway
proves two things from a CURRENT authenticated supplier read:
- the old computer's endpoint reports explicit `managedWithBest=false` and explicit `licensed=6`;
- the new computer is installed, licensed and current.

That read time is not an uninstall time. Anything missing, filtered, refused, stale or conflicting
leaves the unit where it is, and both histories are kept.

None of this is live acceptance. The staff page that renders the replacement choice is not part of
this source slice. Whether the supplier returns that combination for a real uninstalled endpoint is
unverified.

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
These schemas ship only through the fixed protected migration catalog, after a verified backup:
- `customer_benefit_protection` (`portal/db/migrations/2026-10-15_customer_benefit_protection.sql`),
  confirmation `APPLY MILEPOST CUSTOMER BENEFIT PROTECTION MIGRATION`;
- `customer_security_order_associations`
  (`portal/db/migrations/2026-10-18_customer_security_order_associations.sql`), confirmation
  `APPLY MILEPOST CUSTOMER SECURITY ORDER ASSOCIATIONS MIGRATION`;
- `customer_protection_replacements`
  (`portal/db/migrations/2026-10-19_customer_protection_replacements.sql`), confirmation
  `APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENTS MIGRATION`. It requires the exact benefit schema.
  Its catalog is hand-predicted until the owner measures it on MySQL 8.0.46
  (`MILEPOST_TEST_EXPORT_REPLACEMENT_CATALOG=YES` with `portal/tests/customer_protection_replacements_mysql_test.php`).
- `customer_benefit_employee_attributions`
  (`portal/db/migrations/2026-10-20_customer_benefit_employee_attributions.sql`), confirmation
  `APPLY MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS MIGRATION`. It requires the exact benefit
  schema. Its catalog was hand-predicted. The owner then measured it on MySQL 8.0.46
  (`MILEPOST_TEST_EXPORT_ATTRIBUTION_CATALOG=YES` with
  `portal/tests/customer_benefit_employee_attribution_mysql_test.php`), and it matched byte for byte, so
  it was not repinned.
Each applier admits only pristine S0 or the exact S2 schema pinned by its catalog; any partial or
drifted state is refused for manual review, never replayed. Applying any of them is a separate
protected production decision; none enables anything.

## Rollback
Turn admission off. Rows are retained (triggers refuse deletes and rewrites); turning off is
containment, not license cancellation or software removal. For SBE attribution, stop the Safeharbor
employee actions first, then turn `customer_member_selection` off: no new selection or attribution
is made, and recorded attributions stay readable through `employee_protection_status`.
