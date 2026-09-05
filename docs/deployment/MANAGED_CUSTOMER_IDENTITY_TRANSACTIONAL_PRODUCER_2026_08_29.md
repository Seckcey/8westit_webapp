# Managed customer identity transactional producer

**State: source-only working tree on 2026-08-29. Not committed, pushed, merged, migrated, deployed, or used.**

This slice puts the first safe local producer on top of the empty identity binding/outbox foundation. In
simple terms, Milepost can prepare the same customer card for Safeharbor and 8 West ID in one locked box. It
still cannot deliver the ID card anywhere.

## Exact runtime allowlist

- `portal/cron/managed_customer_operator.php` remains CLI-only and never scheduled.
- `create-identity` is the only initial binding action. It requires the active Milepost tenant slug `8west`
  and an exact plan/apply confirmation. The confirmation is a domain-separated HMAC over every normalized
  onboarding fact under the existing validated server-only `app_secret`; only its opaque value is returned.
- `portal/lib/managed_customer_operator.php` routes a bound rename through the lifecycle mirror.
- `portal/public/clients.php` routes deletion through the lifecycle mirror. Ordinary browser creation remains
  the established unbound v1 path.
- No API, scheduled worker, config block, sender, email action, user/invite/grant action, billing action, or
  endpoint action is added.

## Transaction contract

For initial identity onboarding, the operator supplies only display name, permanent ID slug, weekly report
address, and an optional separate invite address. Customer UUID, source version, active status, event UUID,
and event time come only from the locked local client and exact frozen Safeharbor v1 event. The client, v1
event, permanent binding, and v2 event commit together or all roll back.

For a bound rename/delete, the producer first proves the current v2 event is byte-exact with the frozen v1
source event and immutable binding. It then writes the next v1/v2 pair in the same transaction. A missing row,
gap, drift, wrong provider tenant, or v2 insert failure refuses and rolls the local lifecycle change back.
Unbound customers never acquire a binding implicitly.

## Required release order

1. Merge the empty foundation and this stacked producer only after review and green exact-head CI.
2. Apply `managed_customer_identity_outbox` through the protected database-only path and prove exact empty S2
   plus idempotent receipt replay. The schema must precede portal code because every delete checks for a
   binding.
3. Deploy the producer with no config change and no sender/schedule.
4. Run `create-identity ... --mode=plan` for the exact canary. Review the canonical email arguments directly,
   plus the returned name, permanent slug, and invite boolean. Plan fails closed on a missing/weak server
   secret, prints neither addresses nor guessable address hashes, and returns an opaque HMAC that changes when
   any normalized onboarding fact changes. It remains zero-write.
5. A separate authorization is required for apply **and** for the Safeharbor customer canary it queues. The
   v1 row is immediately eligible for the already-live one-minute Safeharbor dispatcher under its current
   allowlist. Before apply, either revalidate and trap that exact receiver/transport/allowlist path or establish
   a separately approved sender-off window and prove the v1 row remains pending. Record pre/post queue and
   Safeharbor receipt/customer state; refuse an untrapped production apply.
6. Apply sends no email and performs no HTTP in the operator process. Its output explicitly reports
   `safeharbor_v1_queued=true`, `safeharbor_v1_delivery=existing_dispatch_policy_applies`,
   `identity_v2_queued=true`, and `identity_v2_delivery=not_configured`.
7. Build and review a default-off ID delivery worker as a later slice before any 8 West ID canary receipt.

Before the first binding, a code rollback is ordinary. After a binding exists, rolling back to code that does
not mirror bound rename/delete is unsafe; freeze those lifecycle mutations and forward-fix instead.

## Verification gates

- `php portal/tests/managed_customer_identity_test.php`
- `php portal/tests/managed_customer_identity_lifecycle_test.php`
- `php portal/tests/managed_customer_operator_test.php`
- `node --test tests/repo/managed_customer_identity_outbox_protected_migration.test.js`
- `php portal/tests/managed_customer_identity_lifecycle_mysql_test.php` in the explicit disposable MySQL CI job

The MySQL test creates and drops only its derived throwaway schema after
`MILEPOST_TEST_DB_ALLOW_DROP=YES`; it never accepts or targets a production database name.
