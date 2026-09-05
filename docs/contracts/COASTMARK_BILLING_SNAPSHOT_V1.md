# Milepost to Coastmark device-count snapshot v1

Status: deployed and activated for the verified `8west` local tenant 1 / permanent suite tenant 1
on 2026-09-05. Signed production acceptance passed for the known Lifestyle customer, nonce replay
refusal and unknown-customer refusal. See the
[release and activation evidence](../deployment/COASTMARK_BILLING_SOURCE_RELEASE_2026_09_05.md).

Milepost supplies current enrollment evidence. Coastmark owns approved customer mappings, agreements,
rates, billing periods, frozen evidence and draft invoices. No shared database, Stripe call, payment,
invoice posting/sending, endpoint command or security-provider action is involved.

## Request and authentication

`POST https://support.8westit.com/api/svc/coastmark_billing_snapshot.php`, HTTPS only, no query string.
Content type is JSON. The body is at most 1024 bytes, with exactly these two fields:

```json
{"schema_version":1,"customer_id":"11111111-aaaa-4111-8111-111111111111"}
```

The customer is the lower-case UUIDv4 in `clients.suite_customer_id`; names and numeric local client
IDs are never identities. A null legacy identity is unavailable for billing and must be adopted through
the existing customer workflow. There is no request tenant or period/as-of input.

| Header | Exact value |
|---|---|
| `X-Milepost-Coastmark` | Dedicated secret shared only with Coastmark |
| `X-Milepost-Timestamp` | Unix seconds as decimal digits |
| `X-Milepost-Nonce` | Fresh lower-case UUIDv4 for every transport attempt |
| `X-Milepost-Sign` | Lower-case hex HMAC-SHA256 of the base below |

The secret is the configured 64-hex **text**, not hex-decoded key bytes. Sign the exact raw JSON body:

```text
POST\n/api/svc/coastmark_billing_snapshot.php\nTIMESTAMP\nNONCE\nSHA256_OF_RAW_BODY
```

Here `\n` means one LF byte. No trailing LF. Authentication rejects alternate paths, query strings,
methods, stale timestamps, changed bodies and replayed nonces. A retry uses a fresh nonce and signature.
Only the existing replay-nonce store and an audit receipt are written.

Protected `coastmark_billing_export` config supplies `enabled` (literal boolean true), independent
`secret`, `replay_window` (integer 30–900, default 300), local `tenant_id` and permanent 8 West ID
`suite_tenant_id` (both positive integers). Default configuration is off and has invalid zero identities.
Pool mode is required. The credential selects one tenant; no browser session or supplied slug can widen it.

## Response and count meaning

```json
{"ok":true,"schema_version":1,"suite_tenant_id":7007,"tenant_slug":"example-msp","customer_id":"11111111-aaaa-4111-8111-111111111111","observed_at":"2026-09-05T08:00:00Z","count_basis":"currently_enrolled_non_archived_agents_v1","device_count":3}
```

The exact eight-field allowlist includes an integer `device_count >= 0` and whole-second UTC `observed_at`.
The permanent suite tenant ID is the cross-app authorization identity; the slug is display context only.
Coastmark must verify both stable tenant ID and canonical customer UUID against its approved mapping,
require the exact schema and basis, validate all types, and refuse stale or future-dated evidence.
Recommended transport acceptance: at most 300 seconds old, at most 30 seconds in the future.

One SQL statement reads active tenant, customer, count and database observation time consistently;
Milepost pins its database session to UTC. Count only `agents` whose present `tenant_id` and `client_id`
both match, and whose `is_archived = 0`. Offline, Windows, Mac and Linux enrolled agents count alike.
An enrollment reattachment updates the existing unique agent UID rather than adding a second row.

Archived/unattached agents, enrollment keys/setup links, LAN discoveries and SNMP resources do not count.
The reserved house reclaim client is refused. Historical `reclaimed_at` lineage alone does not exclude an
agent deliberately restored to a real client. Tenant suspension/closure fails closed and its lifecycle
reclaim moves active agents out of the original customer; reactivation does not restore them automatically.
Clients have no archive flag: the managed-customer deletion workflow emits an inactive event and removes
the client row. Deleted/missing customers produce 404, not a valid zero.

This is a **current snapshot**, not a historical month-end, peak, average, online-only or prorated count.
The current enrollment model cannot reconstruct historical membership intervals. Coastmark must freeze
the response, observed time and hash with each prepared draft's billing evidence. Reopening an existing
draft must not silently replace its evidence with a fresh count. Rates and monthly period decisions remain
in Coastmark. A real empty owned customer returns zero; upstream failures never do.

| HTTP | Meaning |
|---|---|
| 200 | Valid current snapshot |
| 400 | Invalid or oversized request |
| 401 | Generic authentication/replay failure |
| 404 | Unknown/deleted/cross-tenant/reserved customer or inactive tenant |
| 405 | Unsupported method |
| 503 | Disabled/malformed config, wrong tenancy mode, database/audit infrastructure or invalid source evidence |

Responses carry `Cache-Control: no-store`. Provider payloads, names, hostnames, addresses, credential
material and raw database errors are never returned.

## Verification and coordinated release

The first production activation is accepted. Fresh deployments still default off until explicitly
configured; the live `8west` credential does not authorize other tenants. Coastmark records its own
consumer deployment and draft-evidence acceptance in its separate repository.

Run `php portal/tests/coastmark_billing_export_test.php` and
`node --test tests/repo/coastmark_billing_export.test.js tests/repo/control_plane_contract.test.js tests/repo/tenancy_predicates.test.js tests/repo/tenancy_seam.test.js`.
The PHP suite loads the real tenancy seam from an isolated temporary tree and executes ownership/count
and replay cases against disposable in-memory SQLite. It never reads checkout or production credentials.
The repository guard invokes this executable suite without changing a GitHub workflow.

Release through Milepost's protected workflow without a migration; source publication alone leaves the
channel off. Before coordinated activation, verify the live stable/local tenant mapping and create the
dedicated credential through protected host mechanisms without printing it. Then verify an owned known
customer, a true zero, an unknown/cross-tenant refusal and a Coastmark draft with frozen source evidence.
No provider scan, endpoint operation, Stripe test or financial posting belongs to this acceptance.
Rollback is disabling only this channel and its Coastmark consumer; retain already-frozen draft evidence.
