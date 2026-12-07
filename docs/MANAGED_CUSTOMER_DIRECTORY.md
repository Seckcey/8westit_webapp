# Managed customer directory producer contract

## Current closeout — 2026-10-23

The shared directory and device-link source from [PR #753](https://github.com/Seckcey/8westit_webapp/pull/753)
is deployed at `caa432e3fc2f798fd028b9af90800ea670c0bded`. Its exact-main
[Milepost CI](https://github.com/Seckcey/8westit_webapp/actions/runs/40002005959) and
[browser contracts](https://github.com/Seckcey/8westit_webapp/actions/runs/40002005804) passed. The existing
protected `deploy/deploy.sh --migrate` operation applied
[`2026-10-24_managed_customer_admission.sql`](../portal/db/migrations/2026-10-24_managed_customer_admission.sql)
(canonical SHA-256 `809cb41b9f270928ca6465589c0ea9dcbcddd600a2aecaf5c0e38843264e74b4`)
before publishing the matching source. Independent readback matched all 482 runtime files, all 23
completed schema fingerprints/counts, the five completed guards and the three untouched legacy guards.
No existing outbox row was backfilled with an admission marker. The stock file/SQL recovery captures
were included in Frankie's approved limited exception; file rollback does not undo applied DDL.

The actual `8west` provider and acknowledged issuer relation both resolve to numeric tenant 1. The
protected six-entry `managed_customer_directory.legacy_admissions` snapshot proves RPM, 8 West Ventures,
Soft Tissue, Thornton Mortgage, Nexgen Building Group and Tim O'Grady from their original paired birth
events and digests. The values remain in private server configuration; the sample still ships empty.
This snapshot controls roster membership only. Both existing dispatch channels remain enabled for the
approved house-provider routes, their tenant-wide lists are empty, and their pre-existing exact-customer
lists were preserved. No legacy dispatch entry was added for Lifestyle or Valley.

- **Lifestyle:** the existing restore plan and exact confirmation returned the same UUID
  `f22fc65c-70ca-439e-b703-f85c82da885d`, permanent slug `8-west-lifestyle`, client 14 and genuine restored
  v3 event `fc13f524-ea5a-42c3-8ccf-739f12d86b26`. The original v2 was delivered before v3 on each channel
  using the exact restored-chain operations; all four outcomes were committed, matching HTTP 200
  receipts. Original v1/v2 history remains. ID's exact lifecycle reconciliation suspended then restored
  the identity with the expected two session-generation increases; users/invitations were unchanged.
  Safeharbor's one-client reconciliation recorded identity-only restoration with no portal/report
  restoration or change to the retained physical surfaces.
- **Valley Farm Markets:** the portal-only create plan and exact confirmation minted UUID
  `90f3a2a8-49d7-4120-ba95-727af7e98238`, permanent slug `valley-farm-markets`, client 15 and created v1
  event `16a7d69e-54be-48e9-8be9-556ed2ae2f2e`. Report and invitation contacts are null; no invitation
  was requested. The normal admitted functions each delivered its sole eligible birth once with
  HTTP 200, using the configured transports and the dedicated ID sender connection. These functions
  accept a limit, not an exact-ID parameter: the operator proved the complete eligible set was only
  Valley under the retained writer/sender holds before each limit-1 call. The five older pending rows
  retained identical complete-row fingerprints. The original seven clients, bindings and histories
  were unchanged, as were the user, device and enrollment-key ID sets.

The production source helpers prove exactly eight active canonical clients, with matching permanent
identity facts and paired source/admission tuples. The retired canary and master UUID are excluded.
The retained source qualification receipt `mp-eight-source-directory-qualified.json` has SHA-256
`d008709f4821dedea8e54f13c4e0576acf3ab3a09f9aacf9735122786f4bafd7`.
Coastmark's genuine original-user directory read and all eight Billing URLs passed; its nine retained
records finish eight active, with CM3 inactive and financial history preserved. This verifies the
scoped operational/customer-link paths, not every editing/save, keyboard, provider or customer
acceptance path. Non-house sender and commit-fault fixtures remain synthetic evidence.

These deliveries were bounded one-shot operations. Background sender/writer schedule restoration and
the final coordinated release handoff are separate; this documentation update changes neither.

## Historical closeout — 2026-08-31

The following canary and configuration statements describe that dated release, not the current scope.

The identity-bound customer path is merged, migrated, installed, and proven
with the permanent 8 West Lifestyle test customer. Milepost delivered the
controlled identity event through 8 West ID and Safeharbor without creating a
duplicate customer. The temporary v2 dispatch switch and narrow allowlists
were returned to off/empty after the canary. This channel still does not create
financial records or grant customer endpoint control.

The older v1 tenant-wide production record below remains valid history. Its
source-only statements about identity v2 are superseded by this closeout.

**Historical release state (2026-08-27): live for the exact `8west` tenant through PR #410 / production release
`bc0110614605f4f615b44d4061147100f0eccf32`.** The original controlled 8 West IT v1 event remains delivered
exactly once with HTTP 200. The tenant-wide route was then proved without making a fake customer: the supported
operator froze v2 with the temporary name `8 West IT (sync canary)` and v3 restoring `8 West IT` before any
network call. Two trapped one-shot worker runs delivered v2 and v3 in order, each HTTP 200 with zero failures;
a third run found zero due work.

At that August 27 checkpoint, production had `enabled=true`, `tenant_slugs=['8west']`, `customer_ids=[]`, and
`tenant_wide_slugs=['8west']`. Exactly one root-owned one-minute worker entry is installed. Its first scheduled
run was clean with zero due work. Milepost client 8 and Safeharbor client 13 both finish at source version 3
with the name `8 West IT`; all three immutable receipts remain. The canary preserved the existing 277 tickets,
541 messages, and four Safeharbor clients, and created no identity, financial, ticket, or endpoint action. The
scratch-restored backup and root-only evidence are in
`/srv/8west/backups/milepost/20260827T132729Z-pre-managed-customer-tenant-wide`. Logbook activation remains a
separate operation.

The tenant-wide route is accepted only when the same slug is also in the primary tenant allowlist and the
worker proves the customer's complete ordered outbox lineage under lock.

## Ownership

Milepost owns the stable suite customer identifier and supplies tenant/asset/telemetry context. Safeharbor
may consume this directory event for its own customer records and remains owner of tickets, service goals,
SLA clocks, time entries, portal views, and reports. 8 West ID remains the identity/tenant-claim/role source.
Coastmark remains the only financial source of truth.

The separate [managed customer identity projection v2](MANAGED_CUSTOMER_IDENTITY_CONTRACT_V2.md)
includes the transactional producer, two-step admin browser surface, and
separately gated delivery worker on the protected two-table foundation. It is
installed and proved through the Lifestyle canary and the current closeout above. The earlier off/empty
post-canary state is historical; current routing and admission evidence are recorded above. Permanent
slug/report/invite/role facts stay independent of Safeharbor delivery.

## Atomic lifecycle

The Customers page is now the only browser customer-creation path. An admin first reviews the business name,
permanent ID slug, weekly-report email, and explicit owner-invite choice in a short-lived, actor-bound server
session plan. The plan writes nothing. Confirming it calls the same HMAC-bound identity engine as the CLI
operator and atomically creates the client, lower-case UUIDv4 `suite_customer_id`, Safeharbor v1 event,
permanent identity binding, and ID v2 event. If any insert fails, none commits. The Add Computers page accepts
only an existing customer and can no longer create a name-only client that bypasses identity onboarding.

Ordinary deletion requires an administrator and no assigned computers, and refuses the reserved reclaim
client. Active, disabled and expired enrollment keys no longer block removal: all keys owned through that
exact tenant/client are explicitly deleted before the client, invalidating existing setup links. The
confirmation explains this. Enrollment and deletion serialize under the same tenant lock. The next
`inactive` event, key cleanup and client deletion share one transaction; a v1 or bound identity-v2 event
failure restores the client, keys and both event histories. Other clients and tenants are unaffected.
Outbox history survives deletion. A legacy client with no suite identity is atomically adopted as active v1
and then made inactive v2 so consumers never receive an unexplained tombstone. This does not delete a
GravityZone company or start an endpoint action. No schema migration is needed for this behavior.

The supported operator can instead adopt a legacy client **active-only**. It locks one exact tenant/client,
requires the expected display name and legacy version 0, mints the UUID plus active v1 in the same transaction,
and leaves the client, notes, devices, enrollment keys, and name untouched. An exact retry against the now-
stable row is a no-op. A rename similarly requires the exact old name and source version, keeps the UUID, and
atomically freezes the next `active` version. Create-name absence and rename-name conflicts are rechecked after
the active tenant row lock, so concurrent operators cannot create an ambiguous exact name. An exact same-name
rename emits nothing. Cross-tenant targets,
the reserved reclaim row/name, malformed identities, stale expectations, and sequence gaps all refuse.

The browser surface and separate `create-identity` operator action are the only ways to create an identity-
bound customer. The verified production rollout here covers the active house provider `8west`; other
managed-provider admission requirements and synthetic evidence are described in the
[portal-only extension](PORTAL_ONLY_CUSTOMER_IDENTITY.md). The reviewed facts are only
display name, permanent ID slug, weekly report address, and an optional separate owner-invite address. The
canonical active `8west` browser flow requires a separately entered `owner_invite_email` when the admin
opts in to selecting a first owner (unchecked by default for the house only). The server normalizes it with the existing address validator and carries it through
the session draft, Edit details, review and signed apply. Review shows both addresses; they may match only
by explicit entry. The report contact remains required for an invitation. Turning off the owner choice
records a null owner; portal-only records both contacts null. The independent MSP flow still uses its
report contact when its invitation checkbox is selected, and retains its existing namespace and ID link.

Browser plan version 2 requires a fresh review for version 1 house plans with inferred owner intent.
Still-valid version 1 report-only and portal-only plans remain usable, as do independent MSP invitations
with the original owner-equals-report invariant. Both review display and apply recheck current active
tenant/provider authority for that compatibility path; neither accepts an old house recipient as an
explicit immutable choice. The
actor/tenant binding, exact 600-second TTL, CSRF/admin route checks and HMAC-confirmed apply remain intact.
No binding, event schema, sender, protected configuration or delivery admission is changed. Add client
records owner intent and never sends mail itself; saved intent is not proof of ID delivery or acceptance.
No house link to the independent-MSP `/managed-clients.php` route is offered. The saved-client confirmation
and normal `client.php?id=<local id>` detail page offer local house admins **Manage Users for This Client**.
The destination is
`https://id.8westit.com/settings.php?section=people&provider=8west&customer_id=<canonical lowercase v4 UUID>`
only after an exact tenant/client lookup proves the permanent binding and both current active histories.
Both surfaces reuse the same read-only lookup, including for an existing bound ownerless client; they take
no row locks and create no invitation or identity changes. Add client saves intent without queuing an
owner invitation; ID owns the later explicit authenticated send and status/recovery.
The URL contains the fixed provider selector and canonical customer UUID. ID resolves its own freshly
authorized native/CSA People target for the roster and eligible employee actions. Its independently
checked house first-owner authority supports invitation review, history and eligible sending.
People roster access and employee actions require the current authorized People target.
First-owner submission stays on ID's existing invitation route. The saved recipient records invitation
history. ID verifies the current owner from its ownership evidence. ID owns account management and
owner acceptance checks.
Publication depends on ID's verified Settings hub exact provider/customer People route and house invitation fallback.
The existing `/client-people.php` route remains compatible. The Settings navigation change is a separate
source candidate from the earlier People/launcher release; see [settings access](settings-access.md)
for hub equivalence, signed-in acceptance and rollback sequencing.
Release ID first, then publish these Milepost links. Existing immutable bindings cannot be replaced through this form.
Active stable-v1 customers without a binding retain the separate exact
`upgrade-identity` initial-binding procedure below; no legacy upgrade or owner-transfer UI is added.
Milepost derives the customer UUID,
version, status, event UUID, and timestamp from the locked local client and exact frozen v1 event. All four
local records commit or roll back together. Later operator rename and browser delete actions inspect the
permanent binding: bound customers mirror the same event id/version/time to v2 or refuse, while unbound
customers follow the original v1 behavior.

## Frozen v1 event

The JSON object has exactly these eight keys; no wrapper or extra field is part of v1:

```json
{"schema_version":1,"tenant_slug":"8west","customer_id":"01234567-89ab-4def-8abc-0123456789ab","source_version":1,"display_name":"8 West IT","status":"active","event_id":"89abcdef-0123-4567-89ab-cdef01234567","occurred_at":"2026-08-26T12:34:56Z"}
```

- `customer_id` and `event_id` are lower-case RFC 4122 UUIDv4 values.
- `source_version` starts at 1 and increases by one for the same customer.
- `status` is exactly `active` or `inactive`.
- `occurred_at` is the durable business-event time in UTC to whole seconds. It may be old after an outage;
  only the authentication timestamp has a short replay window.

## Dedicated delivery contract

`portal/cron/managed_customer_dispatch.php` is CLI-only and runs only when server config contains literal
`managed_customer_dispatch.enabled=true`. The endpoint is HTTPS with the exact path
`/api/svc/customers.php`; TLS peer/host verification is mandatory and redirects are refused.

Delivery also requires three strict sender lists:

```php
'tenant_slugs' => [],
'customer_ids' => [],
'tenant_wide_slugs' => [],
```

All default empty, so `enabled=true` alone still sends nothing. Lists must be sequential, canonical,
duplicate-free, and at most 256 entries: lower-case tenant slugs and lower-case UUIDv4 customer ids only.
`tenant_wide_slugs` must be an exact subset of `tenant_slugs`; a tenant-wide entry without the primary tenant
entry invalidates the whole tick. Malformed lists fail rather than being partly accepted.

`customer_ids` remains the narrow exact-UUID canary route. When an exact UUID is present, it takes precedence
and retains the existing ordered active/rename/inactive behavior. `tenant_wide_slugs` allows any managed
customer in that one tenant only after a locked proof establishes all of the following:

- source version 1 exists, is a canonical `active` event, and matches every duplicated outbox field;
- versions are contiguous from 1 through the candidate with no gap or reordered row;
- every earlier version was successfully delivered and was not dead-lettered;
- later `active` and `inactive` versions may alternate for explicit reactivation, but never skip a version; and
- the candidate still matches the exact row selected before the lock.

A skipped version, malformed frozen body, inactive v1, undelivered predecessor, removed route, or changed candidate
stops without a network call or attempt increment. The primary tenant is checked before candidate selection;
the three lists are read again after the exact row lock. A config-file change takes effect on the next
short-lived worker process. Exact replay remains UUID-only and cannot be broadened by tenant-wide mode.

The Safeharbor sender also has a `prior_delivery` route for a deletion whose original customer or
signup route has gone away. The provider must still pass the primary tenant gate. The locked outbox
history must start with active v1 and contain every version before the inactive event, up to the
1,024-event lineage limit. Each predecessor must have a delivery timestamp and a clear dead-letter
timestamp. The immediate predecessor must be active. The sender proves the frozen events and sends
the original inactive bytes. A pending active rename therefore holds the deletion behind it.
The deletion must still be the latest version. Once a restore is recorded, the earlier inactive
step remains on the existing restore delivery path. Births, renames and restored active events
continue to use their own routes.

Headers are:

```text
X-8W-Service: milepost-customers
X-8W-Timestamp: <Unix seconds>
X-8W-Signature: <lower-case hex HMAC-SHA256>
```

The signature input is the exact byte string:

```text
safeharbor-suite-customer-sync-v1\n<timestamp>\n<exact raw JSON body>
```

The HMAC secret is dedicated to this channel and exists only in gitignored server configuration. The
worker never accepts the alert-service, OIDC, agent, billing, or remote-control secret.

Only HTTP 200 with exactly these five strictly typed, value-matching response keys marks delivery:

```json
{"ok":true,"event_id":"89abcdef-0123-4567-89ab-cdef01234567","customer_id":"01234567-89ab-4def-8abc-0123456789ab","source_version":1,"status":"active"}
```

Every other status/body retries on a 1-minute, 5-minute, 15-minute, then 1-hour schedule and dead-letters
after 10 failed attempts. Response bodies are never stored. The earliest undelivered version is the only
eligible event for a customer. A dead letter holds later versions until an operator reviews it.
Use `requeue-dead-letter` to return the original event to normal scheduling.

### Investigating held customer deletions

After each drain, the worker counts undelivered inactive events at least 15 minutes old. `stranded`
counts those with a delivery recorded for another version of that customer in the same tenant.
`never_delivered` counts those with no recorded delivery at any version. These can persist during
a customer UUID canary. `dead` counts every undelivered dead letter, including active events and
events still inside the grace period. An old dead-lettered deletion contributes to both its
inactive category and `dead`.

Nonzero totals produce one count-only line immediately before the usual dispatch summary. For example,

```text
WARNING: managed customer held: stranded=2 never_delivered=1 dead=1 — run managed_customer_operator.php list-held
```

When only `never_delivered` is positive, the line starts with `managed customer held`. A zero count
across all three omits the line. An otherwise successful tick exits zero.

1. When `stranded > 0` or `dead > 0`, run `php portal/cron/managed_customer_operator.php list-held --tenant=<provider>`
   for the provider under review. The result gives up to five complete tuples in outbox order.
   When `more` is true, repeat with `--after-outbox-id=<last outbox_id>`. Each row includes the exact
   event and customer IDs, version, status, frozen display name, raw payload SHA-256, attempts and reason.
2. For `blocked_dead_letter`, inspect the earlier `dead_lettered` event for that customer. Review the
   receiver receipt and the original event tuple. `requeue-dead-letter` works only for tenants explicitly
   listed in `managed_customer_dispatch.tenant_slugs`. If `list-held` shows a dead letter for a tenant
   admitted only through the managed-provider or signup route, the operator must first add that tenant
   to `managed_customer_dispatch.tenant_slugs`. That is a configuration decision.
   To retry a dead letter, run the plan below with values from that row. Apply repeats the tuple
   with `--mode=apply` and the returned `--confirm`.

   ```text
   php portal/cron/managed_customer_operator.php requeue-dead-letter --tenant=<provider> --outbox-id=<id> --event-id=<uuid> --customer-id=<uuid> --expected-version=<version> --expected-status=<active|inactive> "--expected-name=<exact name>" --expected-payload-sha256=<sha256> --mode=plan
   ```

   Apply clears the dead-letter timestamp and error, resets attempts to zero and makes this same event
   due now. The reset commits together with a tenant audit entry identifying the outbox row, event,
   customer and source version. The last observed HTTP status and frozen bytes remain available.
   Dispatch must be enabled, the tenant must be active, and every earlier version must already be delivered
   with a clear dead-letter timestamp. Requeue sends nothing. The next drain needs an eligible route
   for the requeued event. A requeued birth still needs its ordinary active-event route.
3. For a current inactive event with delivered predecessors, use the exact
   `deliver-inactive-event` plan and apply described below if operator delivery is needed.
   For an already-restored chain, follow **Exact steps of an already-restored chain** below.
   `routable_pending` can drain on the next tick. For `unroutable`, check the provider route,
   original bytes and complete version history. For `blocked_pending`, inspect the earlier pending
   version first. `retrying` shows retry or backoff state. An `armed` row needs reconciliation of
   the existing exact operation before any further delivery.
   Operators must clear persistent `unroutable` rows in `list-held` through recovery. Ten or more that repeatedly fail the locked check can fill all ten slots each tick and block later rows in that tenant.
4. Check the next dispatch receipts and held counts. A recorded delivery is the proof that allows
   the following version to advance. If a receiver outcome is uncertain, reconcile the immutable
   event ID and its original bytes with the receiver before another send.

## Supported one-shot operator

`portal/cron/managed_customer_operator.php` is CLI-only and never scheduled. It accepts exact `--key=value`
arguments, no credential arguments, and returns one bounded JSON line. Every mutation has a zero-write
`mode=plan`; `mode=apply` requires the exact target-bound `confirmation_required` value returned by that
plan. Identity planning fails closed unless the existing server-only `app_secret` is valid; it derives a
purpose-separated HMAC over the complete normalized plan and emits only that opaque value, never an address
or per-address hash. Production uses the dedicated portal account `eightwest-milepost` (UID 1601),
shown in the examples below. When using relative paths, switch that UID before entering the application
directory. Run an apply only after the owner has approved the exact semantic customer identity.

The [portal-only extension](PORTAL_ONLY_CUSTOMER_IDENTITY.md) adds an explicit null-contact
upgrade mode after the matching Milepost and ID migrations. Its release/grant/rollback
requirements apply before using `--portal-only=true`.

`upgrade-identity` is the separate path for a customer that already has a stable v1 directory identity. It is
active-only and requires the exact client id, customer UUID, current display name, and current source version,
plus the permanent ID slug, weekly report address, and optional owner invite. Plan and apply lock and recheck
the provider tenant and client. Apply creates no client and no Safeharbor event: it atomically adds one binding
and mirrors the complete existing v1 history into v2 with the same event ids and timestamps. Exact completed
replay is a no-op; partial/conflicting rows, the master UUID, a stale expectation, a reused permanent slug, or
an impossible delivery-state combination refuses.

```bash
# Exact read-only absence/existence check; no unrelated customer list is printed.
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php inspect \
  --tenant=8west '--name=8 West IT'

# New customer: plan, then separately authorized apply.
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php create \
  --tenant=8west '--name=8 West IT' --mode=plan
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php create \
  --tenant=8west '--name=8 West IT' --mode=apply \
  '--confirm=APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT'

# Dark identity-bound customer: plan only. The plan prints neither addresses nor address hashes; its opaque
# confirmation is bound to the exact normalized addresses as well as the other onboarding facts.
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php create-identity \
  --tenant=8west '--name=Example Test Customer' \
  --identity-tenant-slug=example-test-customer \
  --weekly-report-email=reports@example.com --mode=plan
# A separately authorized apply repeats the exact inputs with --mode=apply and the exact
# `confirmation_required` string from the plan. `--owner-invite-email=owner@example.com` is optional;
# omitting it keeps the invite choice null. Apply reports that Safeharbor v1 is queued under the existing
# dispatch policy while ID v2 is stored locally and its separate delivery worker remains dark.

# Existing active customer: zero-write plan. Copy the exact bounded identifiers from `inspect`; do not guess
# or create a second customer. The optional invite flag is omitted here, so its permanent value is null.
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php upgrade-identity \
  --tenant=8west --client-id=7 \
  --customer-id=01234567-89ab-4def-8abc-0123456789ab \
  '--expected-name=8 West Lifestyle' --expected-version=1 \
  --identity-tenant-slug=8-west-lifestyle \
  --weekly-report-email=reports@8westit.com --mode=plan
# A separately authorized apply repeats every exact argument with --mode=apply and the opaque
# `confirmation_required` returned by this plan. The result must say `safeharbor_v1_changed=false`.

# Active-only legacy adoption. The original version expectation remains zero on an idempotent retry.
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php adopt \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=0 --mode=plan
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php adopt \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=0 --mode=apply \
  '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: 7 :: 0 :: 8 West IT'

# Atomic rename of an already-stable customer.
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php rename \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=1 \
  '--new-name=8 West IT LLC' --mode=plan
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php rename \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=1 \
  '--new-name=8 West IT LLC' --mode=apply \
  '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: 7 :: 1 :: 8 West IT :: 8 West IT LLC'
```

`create-identity` also accepts an explicit `--portal-only=true` in place of `--weekly-report-email` for a new
customer that has no report contact yet. It records the client, active v1, a permanent binding with null
report and invitation facts, and the schema 3 ID event in one transaction. It refuses any contact option
alongside it, never invents an address and sends nothing. An exact retry with the same confirmation
returns the saved customer. The house provider `8west` can use it, and a managed provider only while it is
the current admitted provider and the admission artifact below is installed (see the
[portal-only extension](PORTAL_ONLY_CUSTOMER_IDENTITY.md#managed-providers)).

```bash
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php create-identity \
  --tenant=8west '--name=Example Customer' --identity-tenant-slug=example-customer \
  --portal-only=true --mode=plan
```

`restore` returns one removed identity-bound customer under its SAME UUID. It needs the exact customer
UUID, the frozen display name and version of its latest `inactive` event, and its permanent identity
slug. Plan and apply lock the provider tenant, the permanent binding, the complete v1 history and its
exact v2 mirror, prove the client is absent and that no current client holds the name, and write
nothing in plan. The plan's opaque confirmation is an HMAC over those exact histories, so apply refuses
if anything changed, and apply re-proves them under the same locks before writing. Apply appends one
`active` version with one new event id to both channels together and recreates only the local client
row (no notes, enrollment keys, devices or accounts). Earlier events, receipts and onboarding facts are
never rewritten. A repeated confirmed apply returns the same version, event and identity outbox row with
`restored=false`. Delivery of the old `inactive` event and the new `active` one stays under each
channel's existing dispatch policy: the restore adds no route.

Occurrence order is proved before any write, in plan and in apply:
- the retained history's `occurred_at` values must never go backwards;
- the new `active` version's occurrence (now) must not precede the latest retained event.

A rolled-back server clock, or a retained inactive event stamped up to five minutes ahead, therefore
refuses the restore instead of freezing an active version that sorts before it (which every consumer's
full-history check would reject). Nothing old is rewritten to make the times fit; retry once the
clock has passed the retained event. Equal seconds are in order.

```bash
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php restore \
  --tenant=8west --customer-id=01234567-89ab-4def-8abc-0123456789ab \
  '--expected-name=Example Customer' --expected-version=2 \
  --identity-tenant-slug=example-customer --mode=plan
# Apply repeats the same arguments with --mode=apply and the exact `confirmation_required`.
```

`inspect` accepts exactly one of `client-id`, `customer-id`, `event-id`, or `name`. New creation returns the
new client id, stable customer UUID, source version, and frozen event id. Identity creation additionally
returns the permanent slug, identity outbox id, invite-choice boolean, and nonsecret Safeharbor-v1/ID-v2
delivery-boundary markers; neither email is printed or hashed into output. Those bounded identifiers are the
only values needed for later reviewed delivery canaries.

Identity upgrade returns the same bounded identifiers plus the number of mirrored history events. It never
prints either email, and `upgraded=false` means the exact binding/history already existed and nothing changed.

Exact replay is intentionally not requeue. It accepts only an already-delivered immutable event and requires
the current dispatch switch, primary tenant allowlist, and exact customer UUID allowlist. Tenant-wide routing
never authorizes replay. Plan validates without sending; apply signs
and POSTs the original frozen JSON bytes with a fresh authentication timestamp. Validation and send hold the
same active tenant registry row lock so suspension cannot race delivery. Replay never updates attempts,
delivery/dead-letter timestamps, error fields, or any other outbox column.

```bash
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_operator.php replay \
  --tenant=8west --event-id=89abcdef-0123-4567-89ab-cdef01234567 \
  --customer-id=01234567-89ab-4def-8abc-0123456789ab '--expected-name=8 West IT' \
  --expected-version=1 --expected-status=active --mode=plan
# Repeat with --mode=apply and the exact target-bound `confirmation_required` value from the plan.
```

## Admitted-business provenance

`portal/db/migrations/2026-10-24_managed_customer_admission.sql` adds one nullable, insert-only
`admission ENUM('created','restored')` column to both `managed_customer_outbox` and
`managed_customer_identity_outbox`. It adds no table and changes no grant. Existing rows keep their
NULL markers. A Safeharbor deletion with unmarked history can qualify separately through `prior_delivery`.

**Who writes a marker.** Only these, on both channels inside one tenant transaction:
- `create-identity` and the Customers page's reviewed onboarding (the same engine): `created` on v1;
- the paired same-UUID `restore`: `restored` on the appended active version.

A bare `create`, `adopt`, rename, delete, retained-metadata edits and self-signup write no marker.
Before the artifact, `create-identity` and `restore` still work and report `admitted=false`; plans
report `admits_on_apply`. A replay reports the stored marker; it never upgrades a NULL. Initial
production metadata needs the qualified, completed artifact and `admitted=true` on its result.

**What a marker means.** `created` is valid only on active v1. `restored` is valid only on an active
version 3 or later right after an `inactive` one. The database refuses anything else, including an
empty value. A marker admits its own version and every later one, never an earlier one: a restored v3
does not admit the original v2. The v2 marker must equal the same-version v1 marker, NULL included.
Both channels refuse any change to a marker.

**Frozen admitted wires (A60).** A marker is written together with the wire that carries it, at NEW
enqueue only:
- Safeharbor v1: an admitted event is schema `2`, the eight schema-1 keys plus a final `admission`
  equal to the marker. An unadmitted event stays schema `1` with eight keys.
- ID v2: an admitted event is schema `4` (report contact) or `5` (no contact), the twelve keys plus a
  final `admission`. An unadmitted event stays schema `2` or `3`.

Existing rows, including any older marked row, keep their stored bytes. Nothing re-encodes or
enriches them. The v1 to ID mirror copies `admission` only from a decoded schema-2 v1 event. Each
insert guard refuses:
- a new-schema body whose `admission` is missing, non-string or different from the row's marker;
- an old-schema body that carries `admission`;
- invalid v1 JSON.

The decoder of a stored row applies the same parity, so a mismatch is never sent.

**Who reads it.**
- **Both senders**, for an allowlisted provider (`tenant_slugs`), add an admitted route beside the
  existing exact `customer_ids`, tenant-wide and self-signup routes. After the row lock they re-read
  the marker prefix from their own outbox and reprove the full lineage. Only a valid marker can
  authorize delivery through this route. The earliest-undelivered rule still applies, so a
  restored v3 waits behind its undelivered original v2.
- **The ID sender** reads its own outbox, `managed_customer_identity_outbox`, with the restricted
  worker's existing `SELECT`; tenant and immutable-binding reads remain required. The MySQL
  restricted-worker proof covers the house provider (`8west`, tenant-wide). There a tick sends
  every routed head in id order, so an older admitted house event goes out in the same tick as a
  portal-only v1.
  - A110 adds a non-house provider. The synthetic worker gains only the provider-proof reads that
    were verified read-only on production: `suite_managed_providers`, plus `users` (`id`,
    `tenant_id`, `role`, `is_active`, `suite_subject`). With those, the fixture sends that
    provider's admitted null-contact birth.
  - An expired, foreign, inactive-owner or suspended provider sends nothing.
  - The worker still cannot read `clients` or the v1 outbox, or write business state.

  The owner executed this synthetic MySQL proof at `0e5ae2e`: the complete identity-lifecycle
  fixture passed 52 checks on MySQL 8.0.46. A production non-house send stays a separate gate.
- **`deliver-inactive-event`** stays the Safeharbor v1 channel's exact operator route only; it does not
  deliver an ID v2 event. The steps of an already-restored chain use `deliver-restored-event` and
  `deliver-identity-event` ([exact steps](#exact-steps-of-an-already-restored-chain-a80)).
- **The client directory roster** lists a bound customer that is a proved entry of the approved
  `managed_customer_directory.legacy_admissions` snapshot or carries a valid marker. Sender
  `customer_ids` are never roster membership
  ([roster membership](suite-customer-metadata.md#client-directory-suite-client-directory-v1)).

Each channel checks its own capability on its own outbox. A missing column means the artifact is
absent. A permission, missing-table or connection failure is raised, never read as "absent". If only
one outbox has the column, writes refuse as a partial schema.

**Apply and recovery.** Owner-run only, on a reviewed exact candidate:
1. Freeze every Milepost writer and stop both outbound dispatchers (Safeharbor v1 and ID v2) and the
   operator. The install blocks refuse inserts and updates, but they do not stop reads or HTTP sends.
2. Run `bash deploy/deploy.sh --migrate portal/db/migrations/2026-10-24_managed_customer_admission.sql`
   (never `mysql --force`).
3. The file's own pre- and postflight pin every affected column, index, foreign key, storage option,
   CHECK and trigger (table, timing, event, body hash and definer). They accept only:
   - the exact completed 2026-10-03 state;
   - an interrupted run of this file;
   - this file's exact completed state.
4. During the swap, install blocks stand on both outboxes (insert and update) and on bindings (insert).
   They are verified before column/guard changes and dropped last, after the postflight. An early
   failure can precede installation of all five blocks.
5. On failure, retain the independent writer/sender holds and inspect the actual schema and native
   outcome. The stock helper may restart PHP/resume its jobs or restore files while DDL remains partial;
   file rollback is not database rollback. Re-run only the same artifact when its strict state checks
   admit the observed state; do not blindly replay it or clear an unresolved outcome.
6. Never re-run 2026-10-03 afterwards: its preflight refuses the new column, by design.

**Definers.** Not every old trigger context is preserved. The artifact runs as the migration principal
(`deploy.sh --migrate`), and its postflight pins each new or replaced guard's exact body and that
definer:
- `trg_mc_outbox_admission_insert_guard` and `trg_mc_outbox_admission_immutable` are new.
- `trg_mci_outbox_insert_guard` and `trg_mci_portal_binding_guard` are replaced. They already belonged
  to the migration principal.
- `trg_mci_outbox_business_immutable` is replaced, and **its definer changes**. Production's
  2026-10-03 inventory has it owned by the legacy `qygiabte_8westit_admin@localhost`, and afterwards
  it belongs to the migration principal. The MP owner accepted this explicitly (A68): the guard only
  compares NEW and OLD columns and SIGNALs. It reads no table, writes nothing and makes no caller,
  role or grant decision.

The three untouched guards, `trg_mci_binding_no_update`, `trg_mci_binding_no_delete` and
`trg_mci_outbox_no_delete`, keep their exact original bodies and definers, legacy or current. The
preflight accepts either a uniformly legacy-owned or a uniformly current-owned group of those three,
and nothing mixed. The MySQL test reproduces the legacy case and asserts both the changed and the
unchanged definers.

## Shared-client device links

Other suite apps link to one client's devices with
`https://support.8westit.com/client.php?provider=<provider-slug>&customer_id=<customer-UUID>`, with the two
parameters in exactly that order. Staff sign-in happens first. The provider is only an assertion: it must
equal the signed-in user's own active tenant slug, and the UUID must belong to a current client of that
tenant. Any other provider, another tenant's UUID, an absent or removed client, a mixed `id` selector, or
a duplicate, reordered, encoded or extra parameter gets the same neutral 404 as an unknown `?id=`. The
existing `client.php?id=<n>` route is unchanged. Release this route before any consumer shows the link.

A signed-out visitor keeps the exact canonical link through Milepost's own sign-in page: the login return
allow-list admits that one `client.php?provider=…&customer_id=…` shape and nothing freer. After sign-in the
route checks the provider, tenant and UUID again. The "Continue with 8 West ID" handoff keeps the same
target once the 8 West ID release that admits this exact shape (lowercase slug of at most 64 characters,
lowercase UUIDv4, at most 160 characters) is deployed. Until then that path lands on the normal Milepost
start page.

## Logbook read contract v2

Logbook's [visual diagram editor](https://github.com/Seckcey/8_west_logbook/blob/main/docs/operations/diagram-editor-guide.md)
is deployed as of September 6 UTC. It can use records already imported into
Logbook and keep record links beside manual network/workflow drawings. Its
refresh operation updates the drawing from those records; it is not a new
Milepost export, discovery, customer-sync activation or endpoint action.
Drawing a connection creates no Milepost relationship and asserts no live
topology. The [consumer release evidence](https://github.com/Seckcey/8_west_logbook/blob/main/docs/evidence/diagram-editor-release-2026-09-06.md)
records acceptance; the wire contract below is unchanged.

The read-only Logbook export uses the same canonical customer identity. Logbook requests
`schema_version: 2`; Milepost refuses a missing or older version instead of silently returning the
old numeric identity contract. Every response includes the credential-owned permanent
`suite_tenant_id` plus the current display-only `tenant_slug`. Logbook must match `suite_tenant_id`
to the signed-in MSP organization; it must never use the mutable slug as an authorization identity.

- A client row contains `customer_id = clients.suite_customer_id` and may also contain numeric `id`
  for cursoring and operator diagnosis.
- Agent and detected-node rows obtain that same `customer_id` by joining the owning client.
- A legacy client whose `suite_customer_id` is `NULL` remains visible in preview, but Logbook must
  not allowlist or import it.
- Numeric `clients.id` and `client_id` are never suite identities and must not become Logbook link
  keys.

## Protected activation order

The identity-bound operator does **not** create a fully local-only production canary. Its v1 row can be sent by
the existing one-minute worker as soon as the transaction commits. Before the first production
`create-identity --mode=apply`, obtain separate authorization for the Safeharbor customer canary and choose one
bounded posture: either (a) revalidate the exact receiver, transport, and allowlist and monitor the intended
Safeharbor delivery, or (b) establish a separately approved sender-off maintenance window and prove the new v1
row stays pending. Record the pre-apply due queue and Safeharbor customer/receipt state, then verify the one
intended v1 outcome and no unrelated receipt. ID v2 remains local because its separate worker must stay
disabled, unconfigured, unscheduled, and empty-allowlisted until the independent ID receipt canary release.

1. **Done:** review and merge the Milepost producer plus additive migration.
2. **Done:** apply the fixed migration through Milepost's protected production runner before the portal.
3. **Done, narrowly enabled:** deploy and verify the Safeharbor receiver with schema and
   idempotency/version tests; its signed boundary is ON only for the exact `8west` tenant.
4. **Done:** review, merge, and deploy the sender-allowlist/lifecycle-operator hardening in this document.
5. **Done:** install the dedicated secret on both servers without printing it, configuring Safeharbor first.
6. **Done for Milepost and Safeharbor:** create **8 West IT** through the exact plan/apply operator, inspect
   its frozen v1 event, and allow only the returned UUID. No Logbook activation is claimed.
7. **Done as one bounded canary:** prove the one approved event, manually run one worker tick, turn the
   Milepost sender back OFF, and verify the exact Safeharbor receipt/customer binding.
8. **Done:** PR #410 merged and deployed the default-off tenant-wide routing code at `bc011061`; no database
   migration was required.
9. **Done for Milepost -> Safeharbor:** 8 West IT v2/v3 proved tenant-wide ordered delivery, the real name was
   restored, and one recurring worker was installed after a zero-due third canary. Logbook remains a separate
   operation; identity grants, financial records, endpoint control, and ticket auto-closure stay outside this
   channel.

## Tenant-wide activation and rollback

Recurring dispatch can be safely enabled **after**, not before, one tenant-wide production canary succeeds.
The earlier 8 West IT delivery proves the exact UUID route; it does not by itself prove the broader route.
Use this exact order:

1. Require a green PR and exact-main CI, then run the protected Milepost audit and code deploy. The release
   changes no schema. Verify the deployed commit, portal health, unchanged protected config hash, and that the
   worker still prints `dispatch disabled`.
2. Back up the root-owned production config and `/etc/cron.d/milepost` with hashes and modes. Confirm the
   Safeharbor receiver still accepts only `8west`, the dedicated customer-directory secret is present without
   printing it, and no customer-dispatch cron/process already exists.
3. Add `tenant_wide_slugs => []` first. Preserve the exact `tenant_slugs => ['8west']` boundary and existing
   exact UUID canary entry. Lint the config, verify the parsed lists, and keep `enabled=false`.
4. For the first separately approved real customer created in Milepost, record only its bounded client,
   customer, and event identifiers. Verify its active v1 was atomically frozen and no unrelated tenant or
   customer row changed.
5. Set `tenant_wide_slugs => ['8west']`, turn `enabled=true`, run one worker tick manually with a shell trap
   that restores `enabled=false`, and verify one exact HTTP 200 receipt, one Milepost delivery mark, and one
   matching Safeharbor customer/binding/receipt. Verify tickets, endpoints, identity, and financial tables did
   not change.
6. After that canary is clean, leave the tenant-wide list exact, turn the transport on, and add one root-owned
   entry to the existing canonical `/etc/cron.d/milepost`. Run the PHP worker as `www-data`, retain the
   worker's bounded count-only output, verify one clean scheduled tick, and confirm there is exactly one
   scheduler entry. Database row locks and the receiver's immutable receipt make overlapping selection
   idempotent, but the canonical schedule must still avoid duplicate entries.

Rollback is configuration-first and preserves evidence: remove the scheduler entry, set `enabled=false`, set
`tenant_wide_slugs=[]`, and verify no customer-dispatch process remains. Restore the hashed config/cron backups
only if their pre-change identities still match. Do not delete outbox rows or automatically delete a customer
already received by Safeharbor; pending rows remain durable for review, and already delivered rows remain the
audit record. A code rollback may then use Milepost's protected release rollback because this slice adds no
database object.

PR #404 merged as `8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8`; exact-main CI and every protected
audit/migrate/deploy gate passed. Production verified exact S2, seven unchanged legacy clients, zero adopted
clients, and zero outbox events. That remains the historical pre-canary foundation evidence. PR #408 later
shipped the hardened producer, and PR #410 added tenant-wide routing. The current production activation and
bounded canary evidence are recorded at the top of this document. Logbook activation is not claimed here.

See `deployment/MANAGED_CUSTOMER_OUTBOX_DB_FOUNDATION_2026_08_26.md`
for the protected migration states, evidence requirements, and backup/restore boundary.


### Exact original inactive-event recovery

The existing CLI operator also supports `deliver-inactive-event` for an explicitly authorized,
original pending inactive event. This operation is a one-event route decision: it can deliver an
excluded customer without adding that UUID to configuration. It does not admit future active events,
change scheduled dispatch selection, or relax the already-delivered-only `replay` contract. Code
availability is not authority to invoke it for arbitrary production customers. Each production plan
and apply needs its reviewed event scope and the release owner's current reconciliation/sequence.

Use `portal/cron/managed_customer_operator.php deliver-inactive-event` with these exact long options:

| Option | Required value |
| --- | --- |
| `--tenant` | Exact active provider slug in the primary dispatch tenant allowlist |
| `--outbox-id`, `--event-id`, `--customer-id` | Original local row and immutable event/customer identities |
| `--expected-version` | Original inactive version, at least 2 |
| `--expected-status` | Literal `inactive` |
| `--expected-name` | Exact frozen display name, including case and whitespace |
| `--expected-payload-sha256` | Lowercase SHA256 of the original raw payload bytes |
| `--mode` | `plan` or `apply` |
| `--confirm` | Apply only: exact `confirmation_required` returned by the matching plan |

Options use `--key=value`; quote complete arguments containing spaces. Plan validates the exact
pending/due/non-dead event, retry limit, enabled master, actual active tenant, primary provider
admission, original active-v1 lineage and all delivered predecessors. It enters no sender and writes
no outbox state. Apply requires the confirmation bound to every option above, repeats the candidate
and byte assertions after taking the active tenant row and exact outbox locks, and enters the existing
sender at most once. A caller-owned transaction is refused before sending: this operation must own
its commit. Ordinary scheduled dispatch and replay retain their own routing and transaction behavior.

Apply sends the original raw body, event key, version and occurrence unchanged through the existing
HTTPS/HMAC sender and strict receipt validation. Only that row's existing delivery/retry bookkeeping
is updated. A recorded failed send retains normal attempt/backoff/dead-letter behavior; no counters,
payloads or history are reset, and there is no automatic retry within the invocation. The command
returns nonzero when delivery is unconfirmed. `delivered=true` and `outcome_recorded=true` require a
successful local commit. An exception after sender entry, including a failed or lost commit
acknowledgement, returns `delivered=null`, `outcome_recorded=null`, `sender_entered=true` and
`delivery_error=delivery_outcome_unknown`. Sender entry is not proof that an HTTP request began.
A network failure recorded locally can also leave remote acceptance uncertain.

The existing tenant transaction serializes competing managed writes during bounded HTTP. Successful
concurrent invocations cannot resend a row already committed delivered. This is not a guarantee of
one HTTP request across crashes, local rollback, later invocations or lost commit acknowledgements:
a receiver may already have accepted the event while the sender still has a pending row. Preserve
the command's receipt and stop for reconciliation; database rollback does not undo HTTP.

Before any later invocation, compare the original immutable receiver receipt and current binding,
current caller/HMAC/transport admission, route authority and technical release custody. A matching
receipt can support an explicitly authorized retry of the SAME body/key; it never licenses a new
version or history rewrite. Safeharbor returns a matching original receipt idempotently even when
its projection has since advanced. An ahead projection without that receipt, mismatched receipt,
changed tuple or unknown outcome requires investigation. Never infer "never sent" from attempts=0.
After an inactive receiver event commits, reverting source cannot undo it; a legitimate later
lifecycle change must use its separately authorized normal event. Do not delete receipts or make
an already-delivered event pending.

Focused synthetic coverage lives in the existing operator, operator-driver and real-MySQL runtime
fixtures: exact tuple/confirmation/byte drift, zero-send plan, current gates and locked rechecks,
nested transaction refusal, two confirmed applies and operator-versus-cron races, normal backoff
and dead-letter outcomes, actual pre-send lock timeout, post-send database failure, and lost commit
acknowledgements. Unrelated/future-active rows and ordinary dispatch/replay behavior are preserved.

### Exact steps of an already-restored chain (A80)

Two CLI operations deliver one exact step of a chain whose restore is ALREADY appended. The
customer's current head must be a genuinely `restored` active version right after an inactive one.
- `deliver-restored-event` is for the Safeharbor v1 channel.
- `deliver-identity-event` is for ID v2. It runs only on the dedicated sender connection, which
  opens before the tenant lookup, and it never falls back to the portal connection.

A step's target is either the immediate inactive predecessor of that restored pointer, or the
pointer itself. The active step waits until its original inactive event has its receipt. The
standalone `deliver-inactive-event` above is unchanged, but it is not the command for this window.
Authority is the exact one-row confirmation together with:
- the current primary provider allowlist;
- enabled dispatch and a valid transport;
- the full proof of the complete contiguous immutable chain and binding.

No old-version `customer_ids` or marker requirement applies. Code availability is not authority
to run either operation.

Both operations take the same eleven expected fields, plus `--mode` and, for apply, `--confirm`:

```text
--tenant=<provider> --outbox-id=<target> --event-id=<target UUID> --customer-id=<customer UUID>
--expected-version=<target version> --expected-status=<inactive|active> --expected-name=<exact>
--expected-payload-sha256=<target raw SHA> --expected-restored-version=<appended version>
--expected-restored-event-id=<appended event UUID>
--expected-restored-payload-sha256=<THIS channel's restored raw SHA> --mode=plan
```

Apply repeats the same fields with `--mode=apply` and the exact returned `--confirm`, which binds
every field. There is no nonce, limit, endpoint or body argument.

The phases:
- **PLAN** proves under the locks and writes nothing.
- **ARM** proves again: tenant, binding, full history, provider, enabled dispatch, transport, a due
  target and the restored tuple. It then commits ONLY a fresh internal sentinel in the target's
  error column: `opexact_armed_` plus 32 lowercase hex, 46 bytes. Attempts, the maximum, the next
  attempt time and the last observed HTTP status stay as they were.
- **SEND** runs in a new transaction. It repeats every proof and requires THIS invocation's nonce.
  It then enters the existing strict sender at most once, with the original frozen bytes. Only a
  true result with an observed 200 is success. That success is written to the ordinary success
  fields, which clear the nonce in the same write.

Every other outcome is **UNRESOLVED** and exits nonzero, with the nonce kept and no failure written
over it: a false result, a non-200, an invalid receipt, a sender exception, an unconfirmed ARM
commit or an unconfirmed final commit. A lost final acknowledgement is reported as unknown
(`delivered=null`, `outcome_recorded=null`); it may mean committed or still armed.

A later invocation does one of two things:
- If the target is delivered locally with an observed 200 and the exact tuple, it returns
  `already_delivered` without sending.
- If the target is armed with any nonce, it holds: no send, nonzero exit.

There is no resolve mode, flag or automatic resend. An unresolved target stays held until a
separately reviewed recovery mechanism exists. Consumer-side receipt readback is read-only
evidence, not a reason to mark or clear.

Ordinary dispatch on both channels excludes only that exact sentinel, in its selection and in its
locked recheck. The SQL twin is NULL-safe, case-sensitive and exact-length, so ordinary or NULL
errors are never filtered. The armed row's successors stay behind it, and other customers continue.

Output is bounded and sanitized:
- channel, target, raw SHA and restored context;
- the nonce while armed;
- `sender_entered`, `delivered` and `outcome_recorded`;
- `observed_http_status`, the status from this send, confirmed only when `state=delivered`;
- `stored_prior_http_status`, the stored prior/last-observed status, never evidence for this send;
- `state`: `planned`, `delivered`, `already_delivered` or `unresolved`.

The ID operation also prints the deterministic `expected_receipt_id` of the original bytes. The
Safeharbor operation prints the receiver tuple instead: provider slug, event, customer, version,
status, name, occurred_at and the original request SHA. It never prints a receipt id or a numeric
tenant.
