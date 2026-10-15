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
- `gateway` is Milepost's own Security Gateway `customer-allocations` identity, used while
  `enabled` is true and to finish an already started replacement.
- `replacement_enabled` (default `false`) separately admits NEW replacement preparation: recording
  a replacement, its INSTALL and the replacement's first-link check. It also needs `enabled`.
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

## Replacing a computer (source only, default off)
One protection unit keeps its ROOT (the original intent, its original allocation key and allocation)
for life. Its CURRENT leaf is the intent and Gateway allocation holding it now. A replacement moves the
unit from that leaf to a new computer in three named staff actions. The protection unit, and so the
capacity it uses, is conserved: no second unit, license or purchase is created. The Gateway does record
a successor allocation for the same unit when the move finishes, and the old allocation is retained as
replaced. The three actions are on the new computer's installation page (`bitdefender.php`, admin or technician,
CSRF-checked; reloading the page does none of them):
1. **Record replacement** (`replacement_propose`). The customer's owner or administrator has stated
   that the new computer is a different computer. The staff member reviews its package, chooses the
   computer it replaces (the choice starts blank) and types `INSTALL BITDEFENDER`. Milepost records the
   new computer's intent with the unchanged install seam and one immutable step
   (`customer_protection_replacement_steps`). It creates no job and calls nothing.
2. **Install moved protection** (`replacement_install`, `INSTALL BITDEFENDER` again). Only the staff
   member who recorded this replacement can perform this step; another operator does not inherit that
   staff member's installation authority. Outside every lock, Milepost reads back the current leaf's
   allocation revision (`/reconcile`) and asks the Gateway
   to prepare (`/replacement-prepare`). The Gateway reads the OLD computer's CURRENT supplier state and
   answers only when it shows explicit `managedWithBest=false`, explicit `licensed=6` and no installed
   product, read within 30 seconds. Milepost verifies the grant's MAC under the existing bridge key
   (`milepost-protection-replacement-prepare-v1`) and binds it to the step. Then, under the unit's
   root-intent lock, it creates the new computer's one canonical job for the CURRENT leaf's
   allocation and the ROOT resource. The job's lease is the grant's expiry, and the existing start
   checks run after their locks.
3. **Finish replacement** (`replacement_finalize`). The Gateway finalizes (`/replacements`) from a
   fresh OLD-computer read and the new computer's installed, licensed and current protection. Milepost
   verifies the signed result (`milepost-protection-replacement-commit-v1`) and records the completion.
   A new head revision then names the new computer as the current leaf.

Before the job's first installation link, `bd_install.php` asks for one more fresh grant for the same
step, outside every lock, and rechecks the step and the grant under the handoff locks. A refusal
delivers nothing and the job stays retryable.

- One pending step per unit. A newer proposal withdraws a pending step that has no job yet; a step
  with its job blocks any other until it is finished.
- Repeated replacements (A to B to C) move the same unit from its current leaf. The root and every
  step, event and head revision are retained.
- A unit with a legacy `customer_protection_replacements` relationship is not adopted
  (`replacement_legacy_history`). That table stays readable over `replacement-read`, and the earlier
  immediate path is removed: a direct replacement request is refused.
- Admission off, `replacement_enabled` off, another provider tenant or a customer without an ID
  tenant binding refuses a replacement request; it is never silently treated as an ordinary install.

The Gateway reads steps back over the bridge (`replacement-prepare-read` and `replacement-read-v2`:
the ROOT original key plus the step reference, read-only, available with admission off). Anything
missing, filtered, refused, stale or conflicting leaves the unit where it is. A supplier read time is
not an uninstall time.

None of this is live acceptance. Whether the supplier returns that combination for a real uninstalled
endpoint is unverified.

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
  Its catalog was hand-predicted. The owner then measured it on MySQL 8.0.46
  (`MILEPOST_TEST_EXPORT_REPLACEMENT_CATALOG=YES` with `portal/tests/customer_protection_replacements_mysql_test.php`):
  the export and the byte compare both exited 0, and the committed catalog (Git blob `5f1155c3`) matched byte for byte,
  so it was not repinned.
- `customer_benefit_employee_attributions`
  (`portal/db/migrations/2026-10-20_customer_benefit_employee_attributions.sql`), confirmation
  `APPLY MILEPOST CUSTOMER BENEFIT EMPLOYEE ATTRIBUTIONS MIGRATION`. It requires the exact benefit
  schema. Its catalog was hand-predicted. The owner then measured it on MySQL 8.0.46
  (`MILEPOST_TEST_EXPORT_ATTRIBUTION_CATALOG=YES` with
  `portal/tests/customer_benefit_employee_attribution_mysql_test.php`), and it matched byte for byte, so
  it was not repinned.
- `customer_protection_replacement_prepares`
  (`portal/db/migrations/2026-10-21_customer_protection_replacement_prepares.sql`), confirmation
  `APPLY MILEPOST CUSTOMER PROTECTION REPLACEMENT PREPARES MIGRATION`. It requires the exact benefit
  schema and the deployment ledger. Its catalog is hand-PREDICTED and flagged until the owner measures it
  on MySQL 8.0.46 (`MILEPOST_TEST_EXPORT_REPLACEMENT_PREPARES_CATALOG=YES` with
  `portal/tests/customer_protection_replacement_prepare_mysql_test.php`).
Each applier admits only pristine S0 or the exact S2 schema pinned by its catalog; any partial or
drifted state is refused for manual review, never replayed. Applying any of them is a separate
protected production decision; none enables anything.

The order-association prerequisite accepts the exact original order ledger or its exact reviewed
customer-subject-access successor, including `customer_access_json` and its immutable-context
trigger. All other order-ledger tables and trigger bodies must still match their pinned catalogs.
When syncing the association applier's server support files, also install
`customer_subject_access_migration_contract.php` and
`customer_subject_access_migration_catalog.json` beside it. This check reads the hash-pinned access
catalog only; it does not read or run the customer-subject-access migration SQL or alter existing rows.

## Rollback
Turn admission off. Rows are retained (triggers refuse deletes and rewrites); turning off is
containment, not license cancellation or software removal. Turning `replacement_enabled` off stops
new replacement steps, INSTALLs and first-link checks; started steps can still be finished and read
back, and every step, event and head revision is retained. For SBE attribution, stop the Safeharbor
employee actions first, then turn `customer_member_selection` off: no new selection or attribution
is made, and recorded attributions stay readable through `employee_protection_status`.
