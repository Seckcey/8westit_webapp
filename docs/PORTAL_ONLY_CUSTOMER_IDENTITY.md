# Portal-only identity upgrade

Existing ordinary customers with a complete Milepost directory history can receive a suite
identity without a weekly-report contact or owner invitation. This is an explicit operator
mode. It does not create an owner account, send email, activate reports or create billing.
Production coverage still requires reviewed ID projection, lifecycle admission and Safeharbor
binding evidence for each immutable customer UUID.

The producer release completed
its verified October 3 migration/source deployment and restored customer writers.
Its six-customer activation phase remains separate from release completion.

Use `portal/cron/managed_customer_operator.php upgrade-identity` with the existing exact
tenant, client ID, customer UUID, expected name/version and identity slug, plus
`--portal-only=true`. Start with `--mode=plan`; apply only the returned exact confirmation
with `--mode=apply`. Do not pass `--weekly-report-email` or `--owner-invite-email` in this
mode. Merely omitting the address does not select portal mode. The master/internal customer,
other providers, retired customers and conflicting permanent bindings remain ineligible.

```sh
php portal/cron/managed_customer_operator.php upgrade-identity \
  --tenant=8west --client-id=EXACT_ID --customer-id=EXACT_UUID \
  --expected-name='EXACT CURRENT NAME' --expected-version=EXACT_VERSION \
  --identity-tenant-slug=REVIEWED_IMMUTABLE_SLUG --portal-only=true --mode=plan
```

The plan is read-only and its HMAC confirmation covers the null-contact mode and every
existing identity choice. Apply preserves the local customer and all Safeharbor v1 events,
then freezes a destination-specific schema 3 history with explicit JSON `null` report and
invitation addresses. Exact replay is a no-op. Later rename/deletion events retain schema 3
and the same null facts; an existing customer cannot switch modes by changing CLI options.
The wire key order, HMAC domain and receipt-ID derivation remain unchanged. ID acknowledges
schema 3 only after storing receipt version 2. Existing schema 2/receipt version 1 bytes
and acknowledgements remain valid.

## Initial portal-only creation

A new customer with no report contact uses the same null-contact mode from its first version:
`create-identity` with `--portal-only=true` instead of `--weekly-report-email`, or the Customers page
option "No report contact yet (portal-only)". One transaction commits the client, active v1, the
permanent binding with null report and invitation facts, and the schema 3 ID event. A retry with the
same confirmation returns the saved customer. No invitation, report or address is created.

```sh
php portal/cron/managed_customer_operator.php create-identity \
  --tenant=8west --name='EXACT NAME' --identity-tenant-slug=REVIEWED_IMMUTABLE_SLUG \
  --portal-only=true --mode=plan
```

Null-contact identities remain house-only in the shared contract: the v2 builder, Milepost's binding and
outbox insert guards, and 8 West ID's receiver and portal lifecycle routine all require provider `8west`.
A managed provider asking for it is refused before any write; widening that needs a reviewed contract
and guard change on both sides, not a Milepost-only edit.

## Deployment and recovery

Release the matching 8 West ID receiver/projector and guarded migration first. Verify its
actual restricted projector grants, lifecycle routine and schema 2 signup compatibility
before allowing any new producer events. Hold the agreed release lock and freeze Milepost
customer writers/dispatch during the producer upgrade. Retain a protected, scratch-restored
database/configuration/grant/application backup.

Apply `2026-09-23_managed_providers.sql` if not already installed, then
`2026-10-03_portal_only_customer_identity.sql`. Fresh installations use the same ordered
migrations after the existing schema/outbox setup. The new migration checks known before
and after column/index/FK/storage shapes, enforced constraints and exact immutable guards;
installs insert blockers; makes only the permanent report column nullable; and installs
the new provider/null-mode checks. It rejects unexpected drift and can resume known partial
states while exact blockers remain installed. Do not run with `mysql --force` or remove
blockers manually to work around an error. Historical outbox migration verifiers describe
the old NOT NULL schema, so use the new migration's checks after this upgrade.

The 2026-10-03 production inventory found the four original immutable guards owned by
`qygiabte_8westit_admin@localhost`, with the later provider insert guard owned by root.
The preflight accepts that exact uniform legacy group or an entirely current-principal
group from a fresh install. It rejects arbitrary or partially mixed owners, preserves the
four existing definers/bodies, and requires the newer insert guard to match the migration
principal. This ownership distinction is reproduced by the MySQL upgrade test.

No additional runtime grant or scheduler is installed by this migration. Preserve separate
dispatcher credentials, current allowlists, HTTPS endpoint and dedicated HMAC secret. Verify
the real worker can send and acknowledge both schemas before resuming it. Review the six
target businesses separately; never choose a slug or tenant by a display-name/email guess.

During the closed write window, use only the reviewed recovery for that exact release.
The October 3 producer packet permits its rehearsed metadata-only inverse solely with
original source, complete protected snapshot evidence and unchanged target/ID rows and
dependencies; it keeps customer writers closed for review. A full preparation backup is
disaster evidence, not permission to replace newer telemetry. Once reopening begins or
new events are accepted, preserve immutable history and repair forward. Reverting the
producer alone leaves schema 3 outbox rows that the old sender cannot deliver. Do not
rewrite events, fabricate a contact, or restore an old snapshot over later writes. ID has
its own v4 guard/routine rollback boundary documented in
`docs/portal-only-customer-identity.md`.

## Checks

The migration SQL is committed as plain SQL; its old generator was removed on 2026-10-19.
The operator SQLite suite checks explicit mode/confirmation/replay/rename and ambiguous
options. The MySQL lifecycle suite tests actual upgrade/replay, retained old bytes, interrupted
guard replacement, schema 3 rename/delete and restricted sender delivery. Its optional
`MILEPOST_PORTAL_TEST_WIRE_EXPORT` output contains only synthetic test events, signatures
using the fixed test key and expected receipt IDs for cross-repository ID acceptance tests.
