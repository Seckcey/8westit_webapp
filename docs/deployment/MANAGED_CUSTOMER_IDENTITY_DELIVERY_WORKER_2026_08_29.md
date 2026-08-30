# Managed-customer identity v2 delivery worker

## Source state

This stacked Milepost slice is development-only. It is not merged, migrated, deployed, configured,
scheduled, or active. It adds no credential. The protected Safeharbor v1 customer route and the live Logbook
read route are unchanged.

The worker copies one immutable `managed_customer_identity_outbox` event to exactly:

```text
https://id.8westit.com/api/svc/milepost-customer-provision-v2.php
```

It uses service identity `milepost-customers` and signs the exact raw JSON bytes with:

```text
8west-id-milepost-customer-provision-v2
<positive Unix timestamp>
<exact raw body>
```

The dedicated secret must be exactly 64 lowercase hexadecimal characters. It may not be an OIDC, suite-token,
ID-to-Milepost provisioning, Safeharbor customer-sync, billing, or endpoint credential.

## Safety model

- The sample switch is literal `false`, all allowlists are empty, the secret is empty, and no cron is added.
- The URL is not operator-extensible: scheme, host, and path must all match exactly; credentials, ports, query
  strings, fragments, redirects, and non-HTTPS requests are refused.
- The only permitted provider tenant is `8west`; the 8 West IT master customer UUID is always refused.
- An exact customer UUID is the first canary gate. Tenant-wide routing is a separate explicit list and must be
  a subset of the primary tenant list.
- Before sending, the worker locks and revalidates the immutable binding, frozen payload, complete version
  sequence, frozen report/invite/role facts, monotonic event time, active provider tenant, and current route.
- A later version cannot pass an earlier version whose receipt is missing or semantically dead-lettered.
- Only HTTP 200 with the exact nine-field, value-matching, deterministic ID receipt marks delivery.
- A timeout or malformed/oversized success response is ambiguous. The row remains pending and the worker
  retries the byte-identical raw body. ID's event-id/request-hash receipt makes this replay idempotent.
- Immutable semantic refusals (`400`, `409`, `413`, `422`) dead-letter immediately. Repairable receiver-gate,
  authentication, routing, server, and transport failures stay pending. Their evidence counter saturates at
  the immutable row maximum and their delay caps at one hour, but the same exact bytes remain eligible after
  the receiver or secret is repaired. A dark receiver therefore cannot become a permanent customer block.
- An enabled worker requires its own protected `db_user`/`db_pass`; it never falls back to the portal-wide
  database principal. The dedicated account can read only the tenant and identity binding plus the identity
  outbox, and can update only the six delivery-state columns on that outbox.
- Stored diagnostics are closed error codes and an optional HTTP status only. Response bodies, exception text,
  customer names, addresses, secrets, SQL, and signatures are never logged by the dispatcher.
- Delivery SQL reads only `tenants`, `managed_customer_identity_bindings`, and
  `managed_customer_identity_outbox`; it updates only the outbox delivery-state columns. It does not query or
  mutate clients, endpoints, users, grants, tickets, reports, or financial tables.

## Source verification

```bash
php -l portal/lib/managed_customer_identity_delivery.php
php -l portal/cron/managed_customer_identity_dispatch.php
php portal/tests/managed_customer_identity_delivery_test.php
php portal/tests/managed_customer_identity_dispatch_driver_test.php
php portal/tests/managed_customer_identity_test.php
php portal/tests/managed_customer_identity_lifecycle_test.php
php portal/tests/managed_customer_identity_upgrade_test.php
php portal/tests/managed_customer_identity_lifecycle_mysql_test.php
php tools/deploy/tests/managed_customer_identity_outbox_verifier_test.php
node --test tests/repo/managed_customer_identity_outbox_protected_migration.test.js
```

The adversarial delivery test covers strict configuration, exact signature/receipt matching, ambiguous retry,
byte-identical replay, version ordering, tenant isolation, permanent conflict, repairable receiver/auth retry,
binding drift, and the worker's least-privilege SQL shape. The MySQL 8 lifecycle test creates a temporary
worker account, passes that account through the same runtime connection factory used by cron, proves dispatch
works, and proves client reads plus tenant/binding writes remain denied. That real-MySQL suite now runs on
pull requests instead of being skipped. The driver test proves disabled-before-database behavior, pre-DB
configuration refusal, bounded output, cross-tenant failure containment, and conserved totals.
The upgrade tests additionally prove zero-write plan, exact HMAC binding, complete v1-history mirroring,
unchanged client/Safeharbor rows, atomic rollback, idempotent replay, delivery-state tamper refusal, and two
real-MySQL races: same-customer replay and two customers contending for one permanent ID slug.

## Remaining cross-repository contract

Before any canary, independently verify that the exact 8 West ID release still has all of these facts:

1. path `/api/svc/milepost-customer-provision-v2.php`;
2. service header `milepost-customers`;
3. signing context `8west-id-milepost-customer-provision-v2` and a 300-second timestamp window;
4. a separate 64-lowercase-hex HMAC secret;
5. exact 12-field request semantics and 8 West IT master UUID refusal;
6. HTTP 200 only after the immutable receipt commits and is read back;
7. exact replay returning the same deterministic receipt; semantic collisions returning generic HTTP 409;
8. the exact nine-field outward success response, including `receipt_id` derived with
   `8west-id-milepost-customer-receipt-v1`;
9. receiver switch false, receipt migration unapplied/empty until its own protected release, and no tenant,
   user, invite, grant, report, billing, ticket, or endpoint side effect.

This receipt-only handshake is not customer creation inside 8 West ID. A later separately reviewed projector
must decide how one accepted active version-one receipt creates an ID tenant and optional owner invitation.
Inactive behavior also remains an explicit product decision; this worker only preserves and delivers history.

## Future release order (not authorized by this source)

1. Merge the Milepost outbox foundation, transactional producer, then this stacked worker in that order; run
   exact-main CI after each required merge.
2. Apply the protected empty Milepost migration and the protected empty ID receipt migration, including
   idempotent replays and zero-row proofs.
3. Deploy both applications with both switches false, all allowlists empty, no secrets, and no scheduler.
4. In a protected MySQL administrator session, create one dedicated worker account. Grant only `SELECT` on
   `tenants` and `managed_customer_identity_bindings`, plus `SELECT` and column-limited `UPDATE` on
   `managed_customer_identity_outbox(attempts,error_code,http_status,next_attempt_at,delivered_at,dead_lettered_at)`.
   Prove it cannot read `clients` or write either tenant/binding table. Install its generated 32+ character
   credential only as `db_user`/`db_pass` in gitignored config; never place it on a command line or in logs.
5. Re-compare both live contracts, install one dedicated shared HMAC secret without printing it, and keep both
   switches false. A disabled worker must still exit before opening either database connection.
6. After explicit canary authorization, allowlist one non-master customer UUID only and use a trapped one-shot
   worker run that restores OFF on exit.
7. Verify the exact matching immutable receipts, unchanged unrelated row counts, and zero identity/projector
   side effects. Only then consider one visible-output `www-data` entry in `/etc/cron.d/milepost`; never redirect
   its bounded counts/warnings to `/dev/null`. Tenant-wide routing remains a separate authorization.

Rollback is configuration-first: remove any later scheduler, set the sender false, empty both routing lists,
and preserve pending/delivered/dead-lettered rows as evidence. Keep the dedicated worker account unavailable
while the sender is off, but retain its grant/creation evidence for review. Never delete an outbox row or ID
receipt to make a retry look clean.
