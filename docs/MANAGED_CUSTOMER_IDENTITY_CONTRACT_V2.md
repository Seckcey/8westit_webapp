# Managed customer identity projection v2

**State (2026-08-29): source-only dark contract plus dormant durable foundation; not migrated or active.**
This slice defines and tests the pure payload builder, validator, caller-less storage wrapper, and protected
empty binding/outbox migration. No production entrypoint includes the storage wrapper, the migration has not
been applied, no sender/configuration/schedule exists, and Milepost cannot send this object anywhere. It does
not create an 8 West ID tenant, user, invitation, role grant, product entitlement, or session. The existing
Milepost-to-Safeharbor v1 directory event remains byte-for-byte unchanged.

In simple terms, this is a blank form, a strict form checker, and locked plans for an empty mailbox. The
mailbox is not installed, and there is no delivery truck.

## Exact object

The object has exactly these twelve keys. The order shown is the producer's canonical order; a validator checks
the exact key set without trusting caller order.

```json
{"schema_version":2,"provider_tenant_slug":"8west","customer_id":"01234567-89ab-4def-8abc-0123456789ab","source_version":1,"display_name":"Example Customer","status":"active","identity_tenant_slug":"approved-customer-slug","weekly_report_email":"reports@example.com","owner_invite_email":null,"owner_role":"client_owner","event_id":"89abcdef-0123-4567-89ab-cdef01234567","occurred_at":"2026-08-28T00:00:00Z"}
```

- `schema_version` is the integer `2`. This is a separate 8 West ID projection, not a change to the frozen
  Safeharbor schema version `1`.
- `provider_tenant_slug` is fixed to `8west` by the builder and validator. It is not caller-controlled in this
  bounded 8 West IT 365 path.
- `customer_id` is Milepost's stable lower-case UUIDv4. The 8 West IT master customer UUID
  `4ebaeefa-b101-47f8-ac76-e49ab309d272` is always refused, so the master MSP cannot be provisioned as one of
  its own managed customers.
- `source_version` is an integer starting at `1`. The dormant application and database guards preserve strict
  per-customer ordering, exact replay, and conflict refusal after the protected migration is applied. There is
  still no caller, backfill, sender, or delivery.
- `display_name` is trimmed valid UTF-8, at most 128 characters, with no control characters. `status` is exactly
  `active` or `inactive`.
- `identity_tenant_slug` is the separately approved, permanent 8 West ID tenant slug. It is 2 to 63 characters,
  starts with a lower-case letter or number, then uses only lower-case letters, numbers, and hyphens. It cannot
  be any ID-reserved name: `8west`, `internal`, `admin`, `administrator`, `api`, `billing`, `support`, `help`,
  `security`, `login`, `signup`, `account`, `accounts`, `system`, `root`, `staff`, `test`, `demo`, `www`, `mail`,
  `id`, `sso`, or `auth`, and it must differ from `provider_tenant_slug`. The builder does not guess or derive
  this slug from the display name.
- `weekly_report_email` is required, trimmed, lower-cased, valid, and at most 190 characters. It is a delivery
  preference only—not a login, user, role, or permission.
- `owner_invite_email` is either `null` or a separately supplied canonical email. The builder never copies
  `weekly_report_email` into it. When it is `null`, no owner invitation has been requested.
- `owner_role` is always `client_owner`; callers cannot request an MSP or staff role through this form.
- `event_id` is a lower-case UUIDv4. `occurred_at` is a real whole-second UTC timestamp and cannot be more than
  five minutes ahead of the validator's clock. Old event times remain valid after an outage.

## Frozen onboarding facts after version 1

Every event with `source_version` greater than `1` must repeat the version `1` values exactly for
`identity_tenant_slug`, `weekly_report_email`, `owner_invite_email`, and `owner_role`. A later Milepost event
may report lifecycle changes such as a new display name or inactive status, but it is not an 8 West ID
preference update or owner-invitation request. Changing any of these four frozen values is a contract conflict
and must fail closed.

The dormant durable Milepost wrapper retains the version `1` values and requires later events to repeat them.
If a person needs to change a report address, invitation choice, or identity role, that change belongs to an
explicit 8 West ID owner/operator workflow. An `inactive` event follows the same frozen-value rule and does not
automatically disable a Safeharbor-owned report schedule.

## Failure behavior

The builder throws before producing an object when an input is invalid. The validator returns false for an
extra or missing key, a wrong type, a noncanonical email, a reserved slug, an elevated role, the master UUID,
or an impossible timestamp. No failure can fall back to the master tenant or infer an owner.

The dormant Milepost storage boundary fails closed on identity UUID/slug collisions, changed replays, and
out-of-order versions. An eventual 8 West ID receiver must independently reject duplicate raw JSON keys and
enforce its own collision/replay rules; this source slice does not pretend that receiver exists.

An `inactive` event must preserve identity and service history. Whether it merely marks the customer for human
review or also suspends sign-in still needs an explicit product decision; this contract does not perform either
action.

## What remains before a canary

Activation still needs approved business inputs and separately reviewed receiver/delivery slices:

1. approve the permanent 8 West ID slug for the test customer;
2. state whether its report mailbox is also an explicit owner-invite mailbox or leave the invite `null`;
3. merge and apply the protected empty Milepost binding/outbox migration, then prove exact S2 and idempotent
   protected replay without creating a binding or event;
4. ratify dedicated authentication headers/signature and exact success receipt, then add the 8 West ID
   receiver/storage default-off before adding any Milepost sender;
5. choose product grants and inactive-customer behavior without granting Coastmark billing access or Milepost
   endpoint control.

Coastmark is not part of this generic provisioning path. Financial setup remains a separate human-approved
mapping, and 8 West IT remains the unbilled master MSP tenant.
