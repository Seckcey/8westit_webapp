# Managed customer directory producer contract

**Release state (2026-08-27): the additive database foundation, original Milepost producer, and
sender-allowlist/lifecycle-operator hardening are merged and production-exact at
`5971d352c7d3fb569187b0589c09b9b730cfd63b` through PR #408.** The controlled 8 West IT canary is complete:
customer `4ebaeefa-b101-47f8-ac76-e49ab309d272`, event `dce77b64-e382-466d-b4e3-5cf5bd7ce74b`, delivered
exactly once with HTTP 200. Milepost records the outbox row delivered with `attempts=0` and no dead-letter
mark. Safeharbor has exactly one 8 West IT client, one customer binding, and one immutable event receipt.

The canary preserved the existing 277 tickets and 541 messages. The new 8 West IT client has zero tickets,
contacts, time entries, portal edges, or report edges. Milepost's sender is OFF; Safeharbor's signed receiver
remains ON for the exact `8west` tenant. No scheduler or worker is installed for recurring dispatch. The
root-only production receipt is
`/srv/8west/backups/customer-sync/20260827T114420Z-8west-it-canary`. Recurring dispatch and Logbook remain
separate, unclaimed operations. This channel makes no identity grant, financial entry, ticket, or endpoint
action.

## Ownership

Milepost owns the stable suite customer identifier and supplies tenant/asset/telemetry context. Safeharbor
may consume this directory event for its own customer records and remains owner of tickets, service goals,
SLA clocks, time entries, portal views, and reports. 8 West ID remains the identity/tenant-claim/role source.
Coastmark remains the only financial source of truth.

## Atomic lifecycle

Both ordinary Milepost client-creation paths call `mp_managed_customer_create_client()`. It generates a
lower-case UUIDv4 `suite_customer_id`, stores version 1 on the client, and freezes the `active` event in
`managed_customer_outbox` in the same active-tenant transaction. If either insert fails, neither commits.

Ordinary deletion keeps the existing endpoint/enrollment guards, refuses the reserved reclaim client, and
freezes the next `inactive` version before removing the client. Outbox rows have no client foreign key and
survive deletion. A legacy client with no suite identity is atomically adopted as active v1 and then made
inactive v2 so consumers never receive an unexplained tombstone.

The supported operator can instead adopt a legacy client **active-only**. It locks one exact tenant/client,
requires the expected display name and legacy version 0, mints the UUID plus active v1 in the same transaction,
and leaves the client, notes, devices, enrollment keys, and name untouched. An exact retry against the now-
stable row is a no-op. A rename similarly requires the exact old name and source version, keeps the UUID, and
atomically freezes the next `active` version. Create-name absence and rename-name conflicts are rechecked after
the active tenant row lock, so concurrent operators cannot create an ambiguous exact name. An exact same-name
rename emits nothing. Cross-tenant targets,
the reserved reclaim row/name, malformed identities, stale expectations, and sequence gaps all refuse.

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

Delivery also requires both strict sender lists:

```php
'tenant_slugs' => [],
'customer_ids' => [],
```

Both default empty, so `enabled=true` alone still sends nothing. Lists must be sequential, canonical,
duplicate-free, and at most 256 entries: lower-case tenant slugs and lower-case UUIDv4 customer ids only.
Malformed lists fail the tick. The tenant is checked before candidate selection, customer ids constrain the
SQL selection itself, and both lists are read again after the exact row lock. A row removed from approval
inside the running process remains untouched and consumes no attempt; a later config-file change takes effect
on the next short-lived worker process.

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
eligible event for a customer, so inactive cannot overtake active; a dead-letter blocks later versions until
an operator reviews it. Exact replay below does not requeue or unblock a dead-letter; that remains a separate
recovery decision rather than an implicit side effect of this canary tool.

## Supported one-shot operator

`portal/cron/managed_customer_operator.php` is CLI-only and never scheduled. It accepts exact `--key=value`
arguments, no credential arguments, and returns one bounded JSON line. Every mutation has a zero-write
`mode=plan`; `mode=apply` requires the exact target-bound `confirmation_required` value returned by that
plan. Run it under the same unprivileged account as the portal only after the owner has approved the exact
semantic customer identity.

```bash
# Exact read-only absence/existence check; no unrelated customer list is printed.
sudo -u www-data php portal/cron/managed_customer_operator.php inspect \
  --tenant=8west '--name=8 West IT'

# New customer: plan, then separately authorized apply.
sudo -u www-data php portal/cron/managed_customer_operator.php create \
  --tenant=8west '--name=8 West IT' --mode=plan
sudo -u www-data php portal/cron/managed_customer_operator.php create \
  --tenant=8west '--name=8 West IT' --mode=apply \
  '--confirm=APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT'

# Active-only legacy adoption. The original version expectation remains zero on an idempotent retry.
sudo -u www-data php portal/cron/managed_customer_operator.php adopt \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=0 --mode=plan
sudo -u www-data php portal/cron/managed_customer_operator.php adopt \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=0 --mode=apply \
  '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: 7 :: 0 :: 8 West IT'

# Atomic rename of an already-stable customer.
sudo -u www-data php portal/cron/managed_customer_operator.php rename \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=1 \
  '--new-name=8 West IT LLC' --mode=plan
sudo -u www-data php portal/cron/managed_customer_operator.php rename \
  --tenant=8west --client-id=7 '--expected-name=8 West IT' --expected-version=1 \
  '--new-name=8 West IT LLC' --mode=apply \
  '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: 7 :: 1 :: 8 West IT :: 8 West IT LLC'
```

`inspect` accepts exactly one of `client-id`, `customer-id`, `event-id`, or `name`. New creation returns the
new client id, stable customer UUID, source version, and frozen event id; those bounded identifiers are the
only values needed to prepare the sender and Logbook customer allowlists.

Exact replay is intentionally not requeue. It accepts only an already-delivered immutable event and requires
the current dispatch switch plus both current sender allowlists. Plan validates without sending; apply signs
and POSTs the original frozen JSON bytes with a fresh authentication timestamp. Validation and send hold the
same active tenant registry row lock so suspension cannot race delivery. Replay never updates attempts,
delivery/dead-letter timestamps, error fields, or any other outbox column.

```bash
sudo -u www-data php portal/cron/managed_customer_operator.php replay \
  --tenant=8west --event-id=89abcdef-0123-4567-89ab-cdef01234567 \
  --customer-id=01234567-89ab-4def-8abc-0123456789ab '--expected-name=8 West IT' \
  --expected-version=1 --expected-status=active --mode=plan
# Repeat with --mode=apply and the exact target-bound `confirmation_required` value from the plan.
```

## Logbook read contract v2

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
8. **Pending:** separately approve and install recurring dispatch. Logbook remains a separate operation;
   identity grants, financial records, endpoint control, and ticket auto-closure stay outside this channel.

PR #404 merged as `8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8`; exact-main CI and every protected
audit/migrate/deploy gate passed. Production verified exact S2, seven unchanged legacy clients, zero adopted
clients, and zero outbox events. That remains the historical pre-canary foundation evidence. PR #408 later
shipped the hardened producer at the exact production commit named above, and the bounded canary evidence is
recorded at the top of this document. No recurring dispatch or Logbook activation is claimed.

See [`deployment/MANAGED_CUSTOMER_OUTBOX_DB_FOUNDATION_2026_08_26.md`](deployment/MANAGED_CUSTOMER_OUTBOX_DB_FOUNDATION_2026_08_26.md)
for the protected migration states, evidence requirements, and backup/restore boundary.
