# Client company context and name service v1

Frozen SETTINGS-ACCESS-20261021 interface. This pre-deployment response revision
supersedes commit `a9ce7f9e19380bed780004ed5a4cd838bb6ae5ce` by adding mandatory
`provider_suite_tenant_id` to each context/list item; request shapes are unchanged. This revision also supersedes
`b47f20e01d98646ad2ce29838166a549ecde8c33` by correcting the canonical house
configuration key to `coastmark_billing_export`; the response shape is unchanged. JSON `POST /suite_client_company.php`,
`Content-Type: application/json`, `Authorization: Bearer <original suite-cookie JWT>`.
The token is the original signed ID principal, never an OIDC ID token, exchanged
foreign-workspace session, service HMAC or Milepost operator login. The configured
issuer/signature/time/MFA checks apply; `aud`, `nonce`, `azp` tokens are rejected.
The exact signed `safeharbor` product and a current versioned session authorization
snapshot (at most 300 seconds old, at most 60 seconds ahead) are required.
No account, grant, tenant, schema, secret or session is created by this endpoint.

## Requests

Every object has exactly its documented keys; unknown and duplicate JSON keys,
arrays in place of objects, coerced scalar types and malformed UTF-8 are refused.
Maximum request is 8,192 bytes; maximum Authorization header is 16,400 bytes.
`contract` is always `suite-client-company-v1`; `expected_subject` is the original
signed subject and is comparison-only. UUIDs are canonical lowercase UUIDv4.

* `access_list`: `{contract, action:"access_list", expected_subject, read_nonce}`.
* `read`: `{contract, action:"read", expected_subject, read_nonce, target}`.
* `mutate` and `receipt`: `{contract, action, expected_subject, target, intent_id,
  expected_version, expected_name, expected_status:"active", name}`.

`read_nonce` and `intent_id` are UUIDv4. `target` is
`{provider_slug, customer_id, access}`. `provider_slug` is a canonical tenant slug;
`customer_id` is the immutable UUIDv4; `access` is explicitly `null` for native
client access or `{reference, generation}` for a personal CSA grant. Reference is
32 lowercase hexadecimal characters; generation is an integer 1..2147483647.
Names satisfy the existing canonical operational display-name validator: trimmed,
nonempty UTF-8, at most 128 characters, no control characters. Mutation/receipt
`expected_version` is an integer 1..1023. There is no status/report/billing/role
write input. Names matching the current name still create the normal next version
and receipt. Version 1023 can advance to 1024; version 1024 remains readable but
cannot accept another mutation through this bounded history contract.

## Current authority

Native access requires signed raw `client_owner`/`client_admin` in the exact
immutable bound client realm. CSA access requires the exact current active
reference/generation, original subject, home realm and raw role; the effective
`client_owner`/`client_admin` role comes from that row. A settings-context claim
does not grant resource access. Provider lease/current owner, active tenant/client,
immutable original binding and contiguous canonical outbox history are checked.
The original identity creation must have been acknowledged by both downstream
projections. A later pending display-name delivery does not block authoritative
read or receipt; its durable matching identity event is still required.

The fresh target/read response is the agreed authority ingress for ID's bounded
delegated Client Admin ordinary-member People and report-contact adapter. ID owns
those operations and must revalidate this original principal and target for each
operation. These fields do not establish ID primary ownership: only ID's genuine
immutable primary-owner evidence may permit appointing/removing admins or closing
a subscription. CSA `client_owner` is not primary-owner proof. No numeric-ID
mapping or raw-role rewrite is inferred from the response.

## Responses

All successful replies contain `{ok:true, contract, actor_subject, read_at}`.
`read_at` is integer Unix UTC seconds. Names/statuses are strings; source versions
are integers 1..1024. No full history, contact fields or local numeric IDs escape.

* List adds `read_nonce` and `items`, each containing
  `{provider_slug, provider_suite_tenant_id, customer_id, identity_tenant_slug, role, access, name, source_version}`.
  This is company-admin discovery only, not a full member/viewer workspace list.
  The maximum is 50 authorized contexts; overflow returns `discovery_unavailable`
  without truncation or a partial success.
* Read adds `read_nonce`, `context` and `current`.
* Mutation/receipt adds `intent_id`, `context`, `current` and `receipt`.

`context` is `{provider_slug, provider_suite_tenant_id, customer_id, identity_tenant_slug, role, access}`;
`access` uses the same null/reference/generation shape as the request.
`provider_suite_tenant_id` is a JSON integer 1..4294967295 derived only from the
current managed-provider issuer mapping or the exact acknowledged house
`coastmark_billing_export.tenant_id` / `suite_tenant_id` tuple. The older
`coastmark_billing` numeric tuple remains compatible only when the canonical
block is absent or both validated tuples agree; conflicting mappings are refused. Missing/stale/invalid
mappings return `customer_unavailable`; there is no implicit 1, home-actor ID,
Milepost tenant/client ID, slug/name inference, secret read or new configuration.
Consumers match this issuer namespace against their existing immutable links.

`current` is `{name,status:"active",source_version}`. `receipt` is null when no
original result exists, otherwise `{event_id,source_version,name,status:"active"}`.
`event_id` is an opaque original receipt string. A null receipt is not proof that
a dispatched request failed. Preserve the exact original intent/before/after
fields and query its receipt before deciding whether to retry.

Intent identity binds contract, issuer, original subject, provider, customer and
intent UUID, independently of editable fields. An exact replay returns the saved
receipt without another event/audit. Changed before/after fields with that intent
return `intent_conflict`. A new intent against a stale version/name returns
`state_changed`; reload and let the user decide. Original receipts can differ from
the latest current name/version. All operations require current authority, even
for historical receipts. A later revoked grant/provider/client cannot use them.
Mutation rechecks authority inside the existing tenant transaction and writes the
existing canonical client, paired outboxes and original-subject audit atomically.
The audit has no synthetic operator/user ID.

## Closed errors and transport

Errors are exactly `{ok:false,reason}`; internal exceptions and provider details
are never returned. `Cache-Control: no-store, private` applies to every response.

| HTTP | Reason | Meaning |
|---|---|---|
| 400 | `invalid_request` | Invalid shape/type/value/JSON |
| 401 | `sign_in` | Missing/invalid original token or subject mismatch |
| 403 | `not_permitted` | Product, role, grant or current session revoked |
| 403 | `customer_unavailable` | Target, provider lifecycle or binding unavailable |
| 405 | `invalid_request` | Method other than POST (`Allow: POST`) |
| 409 | `scope_changed` | Principal/context changed during operation |
| 409 | `state_changed` | Canonical version/name changed |
| 409 | `intent_conflict` | Original intent has different before/after facts |
| 413 | `invalid_request` | Body exceeds limit |
| 415 | `invalid_request` | Non-JSON content type |
| 503 | `authorization_unavailable` | Fresh session authorization unavailable |
| 503 | `projection_unavailable` | Canonical history/binding/transaction unavailable |
| 503 | `discovery_unavailable` | More than 50 valid contexts |
| 503 | `audit_unavailable` | Atomic audit could not be recorded |

Unknown transport failures leave mutation outcome unconfirmed. Do not automatically
replay with a new intent. No CORS/cookie fallback or browser mutation path is added.
Existing staff metadata and device/customer portal endpoints are unchanged.
