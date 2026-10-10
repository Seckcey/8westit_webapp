# Employee computer access — next-release source candidate

This source works with the employee invitation change in 8 West ID and the
Computer access page in Safeharbor. It has not been applied to production.

## Customer flow

An existing client owner/admin invites an employee to the client's existing ID
tenant from People. In Safeharbor, the owner opens Your devices → Computer
access beside a computer and creates a private 48-hour link. The employee signs
into that same customer portal with their own account and chooses Use this
computer. These are two separate links. Neither feature sends email.

The first eligible, signed-in employee in the same business to redeem the
computer link receives access. Share it privately with its intended recipient.
There is no free-text email/subject assignment API and no new identity directory.
The grant records the verified immutable subject and identity realm, provider,
customer, local client and agent. A display name is a label, never authority.
The creator's current identity authorization and customer binding are checked
again before an unused link can be accepted.

Client owners/admins retain their own-business device access. Employees and
viewers see only computers with active assignments. Employees can request the
existing operations on those computers; viewers remain read only. Enrollment
and purchasing retain their existing owner/admin roles. Existing personal
execution preferences, Stop, recovery, unknown-result history, native elevation
and account/device boundaries keep their established behavior. This feature
does not add work-from-home remote access.

Owners can revoke pending links and accepted assignments. Revoking accepted
access closes every active grant for that exact employee and computer, including
duplicate accepted links. Other employees and pending unclaimed links remain
separate. Revocation removes
the computer from the employee's list and blocks direct operation entry and
subsequent native authority checks. It does not claim to undo work already
delivered, stop an already running Windows process, or erase execution history.
An accepted grant remains active until revoked; 48 hours is the link's
acceptance period, not the employee assignment's lifetime.

## Contract and storage

The existing signed `safeharbor-customer-devices-v1` service adds:

| Action | Actor | Input |
| --- | --- | --- |
| `device_access_create` | Owner/admin | Device reference and request key |
| `device_access_list` | Owner/admin | Device reference and pagination cursor |
| `device_access_revoke` | Owner/admin | Access reference |
| `device_access_redeem` | Employee/viewer | One-use token and server-selected display label |

Creation returns the credential once. A same-request retry returns the existing
reference with a null token; it does not rotate the link. Lists never return raw
tokens or immutable subjects. Tokens are stored only as SHA-256 hashes and must
not enter audit receipts or logs. After an uncertain response, inspect current
access before creating a replacement. Reusing a consumed link as the same
principal returns its existing grant; another principal cannot take it over,
and revocation cannot be reversed by replaying it.

`portal/db/migrations/2026-10-09_customer_device_access.sql` adds the assignment
table and expands only the existing `ck_cdo_role` check to include `client_staff`.
The original October 3 migration and its protected catalog are unchanged.
`portal/db/modules/customer_device_access.json` records this new source payload,
not an executed migration or a protected-operator receipt.

## Release and rollback gates

The integration owner must review the paired ID/Safeharbor candidates and apply
the new schema before deploying the employee-filtering code. Existing employee
and viewer accounts without assignments will initially have an empty device
list; owners must issue appropriate access before those accounts can operate.
Do not create broad automatic grants to preserve the former business-wide view.

The existing protected customer-operation verifier describes the old schema.
The separate `apply_customer_device_access_migration.php` operator now supplies
an exact reviewed-plan, durable-receipt application and read-only verification
path for the new payload. Its catalog also checks the existing workspace and
customer-subject-access operation schema and immutable receipt trigger. See
[the source manifest, protected procedure and rollback boundary](EMPLOYEE_DEVICE_ACCESS_RELEASE.md).
Its live application and verification remain a **release gate**. This source
assignment does not authorize live DDL or rewrite historical migration pins.
Runtime privileges need SELECT/INSERT/UPDATE on `customer_device_access`; the
operator verifies them with EXPLAIN through the runtime's existing connection
and does not issue grants. The original module descriptor is retained as the
historical source-candidate record; it is not an application receipt.

Preserve the assignment table, accepted identities and execution/audit records
during rollback. An older runtime does not enforce employee assignments, so
rolling back to it while employee/viewer customer access remains active would
restore the broader historical device visibility. The release owner needs a
reviewed rollback that preserves these boundaries; an ordinary source revert
alone is not sufficient. No live rollback or account change was performed here.

## Source validation

`portal/tests/customer_device_access_mysql_test.php` uses disposable MySQL with
synthetic customer identities and the actual request, list, binding, direct
device and native authority code. It checks provider/client/employee isolation,
one-use and request replay, expiration, current creator authority, moved devices,
revocation and viewer restrictions. It applies the new migration twice to check
replay and preserves the original diagnostics migration bytes. The CI command
runs immediately after `customer_portal_mysql_test.php` in the existing MySQL
suite. These checks do not establish production or physical-device acceptance.

The appended `customer_employee_operations_scenarios.php` runs after the
unchanged owner/history tests in the operation suite. It proves that an assigned
employee queues diagnostics under their own subject, the actual synthetic agent
poll receives the job, its recorded result reconciles, and revocation before a
later delivery prevents that job from being sent.

Clock work is a separate stacked dependency: Milepost PR #645 supplies the
accepted clock-first `customer_portal.php` baseline. This change preserves its
clock metadata and projection. Current-control repairs and release/signing
ownership remain separate. Frankie owns post-release device testing.
