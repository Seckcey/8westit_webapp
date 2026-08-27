# Managed customer directory producer contract

**Release state (2026-08-27): source, additive database foundation, and Milepost portal are deployed,
DEFAULT OFF. No customer delivery has occurred.** The Safeharbor receiver is also deployed dark, but the
dedicated secret, worker schedule, 8 West IT canary, and enablement remain separate controlled operations.
This foundation makes no identity grant, financial entry, ticket, or endpoint action.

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
an operator reviews and deliberately requeues it.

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
3. **Done, dark:** deploy and verify the Safeharbor receiver with schema and idempotency/version tests.
4. **Pending:** install one dedicated secret on both servers without printing it.
5. **Pending:** schedule the Milepost CLI worker while its switch remains off.
6. **Pending:** create/use **8 West IT** as the first controlled customer, inspect the frozen v1 event, then
   enable one canary delivery and prove the exact Safeharbor receipt and customer row.
7. Keep identity grants, financial records, endpoint control, and ticket auto-closure outside this channel.

PR #404 merged as `8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8`; exact-main CI and every protected
audit/migrate/deploy gate passed. Production verified exact S2, seven unchanged legacy clients, zero adopted
clients, and zero outbox events. The deployed config has no `managed_customer_dispatch` block and no root or
system cron entry schedules the worker. This is valid production-foundation evidence, but it is deliberately
not delivery evidence. The dedicated secret, worker schedule, and controlled 8 West IT canary are still
required before delivery may be enabled.

See [`deployment/MANAGED_CUSTOMER_OUTBOX_DB_FOUNDATION_2026_08_26.md`](deployment/MANAGED_CUSTOMER_OUTBOX_DB_FOUNDATION_2026_08_26.md)
for the protected migration states, evidence requirements, and backup/restore boundary.
