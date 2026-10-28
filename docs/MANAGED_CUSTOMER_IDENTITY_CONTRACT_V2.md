# Managed customer identity projection v2

**State (2026-08-29): source-only dark transactional producer and delivery worker; not merged, migrated,
deployed, scheduled, configured, or active.**
The protected empty binding/outbox foundation is now paired with CLI-only new-customer onboarding, a bounded
existing-customer identity upgrade, and transactional lifecycle mirrors. Identity operations are allowed only
inside Milepost's exact active `8west` tenant. New onboarding writes the local client, frozen Safeharbor v1
event, permanent ID binding, and frozen v2 event in one transaction. The upgrade path leaves an existing client
and its complete Safeharbor v1 history byte-for-byte unchanged while atomically adding the permanent binding
and an exact v2 mirror of every existing version. A bound rename/delete must advance both event histories
together or roll back. The Customers browser path is identity-bound and requires a same-actor review and
confirmation; the old name-only browser creation path is closed. Existing unbound customers retain their
legacy rename/delete behavior until an explicit identity upgrade. The separate delivery worker is implemented
behind a literal-false switch, empty tenant/customer allowlists, an absent dedicated secret, an exact ID
host/path restriction, and no schedule. This source therefore makes no network call.
Initial onboarding also writes the established v1 event, which can be picked up by the already-live
Milepost-to-Safeharbor worker under its current allowlist. This slice does not create an 8 West ID tenant, user,
invitation, role grant, product entitlement, or session.

In simple terms, this adds a careful clerk who can put one approved form into two mailboxes at the same time.
Safeharbor's mailbox already has a running delivery truck. The new 8 West ID truck is built and tested, but it
is parked with the switch off, no customer on its list, no key installed, and no schedule.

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
- `source_version` is an integer starting at `1`. Application and database guards preserve strict
  per-customer ordering, exact replay, and conflict refusal after the protected migration is applied. Initial
  creation is either the explicit CLI operator or the admin-only Customers page. The browser requires a
  read-only review followed by a separate confirmation from the same actor within ten minutes; the permanent
  facts are bound by the same server-only HMAC as the CLI. There is no automatic backfill. The CLI operator may
  separately upgrade one exact active existing customer after binding its client id, stable UUID, current
  name, and current source version in a private plan confirmation. The dark ID-v2 sender can select only
  separately allowlisted frozen rows after a future release decision.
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

The durable Milepost binding retains the version `1` values and requires later events to repeat them.
If a person needs to change a report address, invitation choice, or identity role, that change belongs to an
explicit 8 West ID owner/operator workflow. An `inactive` event follows the same frozen-value rule and does not
automatically disable a Safeharbor-owned report schedule.

## Failure behavior

The builder throws before producing an object when an input is invalid. The validator returns false for an
extra or missing key, a wrong type, a noncanonical email, a reserved slug, an elevated role, the master UUID,
or an impossible timestamp. No failure can fall back to the master tenant or infer an owner.

The Milepost producer fails closed on the wrong provider tenant, identity UUID/slug collisions, changed
replays, source gaps, or any mismatch between the locked local client, the frozen v1 event, and the current v2
event. Its outer transaction also rolls back a client rename/delete when v2 insertion fails. The sender proves
the immutable binding and complete ordered lineage again under lock, accepts only ID's exact deterministic
HTTP 200 receipt, and retries an ambiguous outcome using byte-identical JSON. Immutable semantic refusals
(`400`, `409`, `413`, `422`) dead-letter immediately; repairable receiver-gate, authentication, route,
server, and transport states retry on the bounded schedule. Their persisted attempt counter saturates at
the row's immutable maximum while the delay stays capped at one hour; it never turns a repairable outage
into a dead letter. An unconfirmed or semantically dead-lettered earlier version blocks every later version.
The separately reviewed 8 West ID boundary remains receipt-only and default-off; this source does not call it.

The existing-customer upgrade locks the active client and provider tenant first, proves every Safeharbor v1
version from `1` through the caller's exact current version, and copies each immutable event id, display name,
status, and timestamp into v2 with the one approved permanent slug/report/invite choice. It never creates a
second client, changes the stable customer UUID, changes source version, or edits Safeharbor delivery state.
An exact completed retry is a no-op, including after a legitimate ID delivery receipt. A partial binding,
missing or extra v2 event, cross-customer/cross-tenant key collision, altered payload, or impossible combination
of attempts/error/HTTP/delivered/dead-letter fields refuses instead of being adopted as history.

An `inactive` event must preserve identity and service history. Whether it merely marks the customer for human
review or also suspends sign-in still needs an explicit product decision; this contract does not perform either
action.

## Same-UUID restoration

A removed identity-bound customer may return only through the supported `restore` operator. Under the
locked permanent binding, the complete v1 history and its exact v2 mirror, it appends one `active`
version to both destinations with the same event id, version and time, or neither. The new v2 event
repeats the version `1` onboarding facts exactly, keeps the binding's schema (`2` with a report
contact, `3` without), and carries the same customer UUID. Earlier events and their delivery evidence
are unchanged; the local client row is new and starts with no keys, devices or accounts. A repeated
confirmed restore returns the same version and event. Ordered delivery still requires every earlier
version, including the original `inactive` one, to be delivered first.

## Initial portal-only creation

`create-identity --portal-only=true` and the Customers page's explicit no-contact choice create a new
customer with null report and invitation facts and a schema `3` v2 event in the same single transaction
as the client and v1 event. Omitting the address never selects this mode. The schema `3` wire itself is
provider-neutral. The house provider `8west` may use it; a managed provider only while it is the current
admitted provider and the admission artifact is installed (see
[portal-only identity](PORTAL_ONLY_CUSTOMER_IDENTITY.md#managed-providers)). Otherwise it is refused
before any write and keeps report-contact onboarding.

## Durable admission

Each outbox row carries a local `admission` marker (`created`, `restored` or NULL), and the v2 row's
marker must equal the same-version v1 row's marker, NULL included.

An admitted event is frozen at its NEW enqueue on its admitted wire (A60). Schema `4` (report contact)
and schema `5` (no contact) are schemas `2` and `3` plus one final 13th key, `admission`, which equals
the row's marker. The receipt id covers it as the last normalized key, after the twelve schema-2 keys.
An unadmitted event stays schema `2` or `3` with no `admission` key, byte-identical to before. Rows
frozen before this change are never re-encoded or enriched, and a replay returns the stored bytes. The
insert guard refuses a schema `4`/`5` body whose `admission` is missing, non-string or different from
the marker, and a schema `2`/`3` body that carries one. Only the canonical identity
create and the paired restore write markers. A marker admits its own version and later ones on this
channel's sender; it never admits an earlier version. Markers are immutable. Details:
[admitted-business provenance](MANAGED_CUSTOMER_DIRECTORY.md#admitted-business-provenance).

## What remains before a canary

Activation still needs a separately reviewed release:

1. record the permanent ID slug, weekly report address, and separate invite choice for the exact canary;
2. merge and apply the protected empty Milepost binding/outbox migration, then prove exact S2 and idempotent
   protected replay without creating a binding or event;
3. deploy this producer only after that schema proof, then run its zero-write operator plan; the operator must
   review the canonical email arguments directly. The returned confirmation contains only a domain-separated
   HMAC of the complete normalized plan, so it binds both addresses without printing them or guessable hashes.
   For an existing customer, it also binds the exact client id, stable customer UUID, current display name, and
   current source version;
4. a new-customer identity apply still needs a separately authorized and trapped Safeharbor v1 canary:
   revalidate the
   current receiver/transport and exact allowlist, or establish a separately approved sender-off maintenance
   window. An existing-customer upgrade creates no Safeharbor row and must instead prove the entire v1 table
   snapshot is unchanged before and after apply;
5. independently review this default-off delivery worker against ID's exact current receipt implementation,
   merge both prerequisite Milepost PRs plus this stacked slice, run exact-main CI including the real MySQL
   job, and deploy it while the switch remains false, all allowlists remain empty, both worker credentials
   remain absent, and no scheduler exists;
6. create and verify the dedicated column-limited MySQL worker account, then install its `db_user`/`db_pass`
   only in protected config. Separately install one dedicated HMAC secret on both applications without
   printing either credential. Enable only the exact
   non-master customer UUID canary, run one trapped manual tick, and verify the same immutable receipt on both
   sides before considering a recurring schedule or tenant-wide route;
7. choose product grants and inactive-customer behavior without granting Coastmark billing access or Milepost
   endpoint control.

Coastmark is not part of this generic provisioning path. Financial setup remains a separate human-approved
mapping, and 8 West IT remains the unbilled master MSP tenant.
