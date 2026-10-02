# Automatic business customer signup

The public business signup at `https://id.8westit.com/customer-signup.php` verifies an email, automatically creates one client under the existing literal `8west` provider, connects the customer portal and lets the owner choose a password. No staff review, per-customer allowlist edit or manual invitation is required. MSP signup remains the separate subscription/workspace flow.

Production activation and the completed controlled customer journey are recorded in the [2026-10-02 cross-app release acceptance](deployment/BUSINESS_SIGNUP_RELEASE_2026_10_02.md).

Milepost owns the client UUID and source events; ID owns email proof, identity and customer-only grants; Safeharbor owns the portal binding. Signup does not buy a service agreement, provision devices, schedule reports, create invoices or perform repairs.

## Trusted bridge

ID's root-run worker invokes `portal/cron/customer_signup.php create` with verified signup ID, frozen business/email and verification timestamp on stdin. Public input cannot select provider, UUID, identity slug or role. The adapter uses `milepost_signup_worker` from a root-owned 0600 file outside the application. It locks the active `8west` provider, refuses existing companies/contacts and atomically writes the client, identity binding, v1/v2 outboxes and immutable `business_customer_signups` provenance.

The identity slug is `customer-` plus the first 24 characters of the random signup ID. Replays must match frozen facts and return the same client; concurrent callers serialize on the provider lock. Existing clients are never adopted or overwritten.

Dispatchers gain one route for this exact provenance while `customer_signup.enabled` is true. They still prove source lineage. Existing allowlists and historical held records retain their behavior. Receiver acceptance is distinct from portal readiness: ID waits for stored identity evidence and an actual Safeharbor binding.

Partial failures retry from committed evidence. A lost acknowledgment cannot create another client. Dead letters, conflicting facts, removed clients or provider suspension stay held. Never delete provenance or change identifiers to force recovery.

## Configuration and grants

Protected config adds `customer_signup.enabled` and `customer_signup.database_config_path`, normally `/srv/8west/apps/milepost/shared/customer-signup-db.php`. That root-owned 0600 file returns exact ordered keys `host,port,name,charset,user,pass`. Host/port/name match the app database; charset is `utf8mb4`; user is `milepost_signup_worker`. Generate and store the password only on the server.

The account receives:

- SELECT on tenants, clients, managed_customer_outbox, managed_customer_identity_bindings, managed_customer_identity_outbox and business_customer_signups.
- Column SELECT on agents(id,client_id) and enrollment_keys(id,client_id,is_active,expires_at).
- INSERT on clients, both outboxes, identity bindings, signup provenance and audit_log.
- UPDATE only clients(suite_customer_id,suite_customer_version), plus database LOCK TABLES for MySQL locking reads.

No general UPDATE, DELETE, DDL, user management or grant authority. Existing dispatch identities remain separate.

Before enabling the new route, grant SELECT on business_customer_signups to the existing dedicated identity dispatcher named by managed_customer_identity_dispatch.db_user. Its existing tenant/binding SELECT and delivery-column UPDATE grants stay unchanged; it receives no signup DML. Verify the ordinary v1 runtime account can also read the new table. The restricted-account test first proves dispatch refuses without this read grant, then succeeds with it.

## Migration, release and rollback

Install `portal/db/migrations/2026-10-02_business_customer_signups.sql` after the existing customer/identity outbox migrations. It adds one table and three trusted-writer/immutable triggers without changing existing rows. The INSERT guard requires the exact worker session and matching fresh source/binding facts. The base schema historically omits the outbox foundation, so fresh installs must follow that migration chain.

Keep signup disabled. Preflight requires the new table/three triggers absent, healthy existing source guards, exclusive release ownership and a fresh application/config/trigger-inclusive DB/grant backup with scratch restore proof. Use the protected production workflow's fixed `business_customer_signups` selection; it packages only the reviewed SQL blob, verifies its full and executable hashes and requires the existing identity foundation's strong receipt. The exact confirmations are `SYNCED MILEPOST BUSINESS CUSTOMER SIGNUPS TOOLS FOR <target SHA>` and `APPLY MILEPOST BUSINESS CUSTOMER SIGNUPS MIGRATION`. Sync and hash-check the receiver/helper files plus `business_customer_signup_migration.php` and its catalog from that exact reviewed commit before attesting.

The pinned applier compares the table and all trigger definitions with each catalogued DDL prefix, holds an advisory lock, and verifies unchanged client/binding/outbox counts. It may resume only an exact empty prefix with the original verified backup intent and target SHA; drift or populated partial state is refused. An already complete schema requires its strong receipt or verified original backup for receipt recovery. If root authority is needed to create trusted trigger definers, the migration owner uses this same reviewed applier's root-only `--admin-socket` path under the existing release lock and original protected backup intent, then reruns the protected workflow to verify and write the receipt. Never run ad hoc SQL, drop populated objects or skip the receipt. Verify trusted definers independently before activation.

Deploy reviewed source and restricted credentials before enabling ID signup. Follow the existing release lock and service-only procedure, accounting for every source change since production. ID's business-signup runbook owns worker scheduling and cross-app activation order.

Rollback disables new signup/ID worker and restores prior app/config versions while preserving clients, bindings, outboxes and the additive schema. Website rollback never deletes customer state. Retain historical delivery holds.

## Validation

`tools/deploy/tests/business_customer_signup_migration_test.sh` exercises the real package and manifest boundary, rejected tampering and exact confirmation phrases. `portal/tests/customer_signup_db_test.php` uses a disposable signup_test* MySQL DB and the actual restricted account. It covers every empty DDL prefix/replay, drift, populated partial state, concurrent migration lock, strict signup input, immutable replay, existing-customer conflict, transactional rollback, five concurrent real CLI calls, suspended provider and untouched historical held rows. ID's cross-repository integration test exercises both local CLIs, real receiver validators/stores, projection/lifecycle and the independent portal reader. Container tests run on Coastline. Live acceptance additionally requires owned email proof and signed-in portal access.
