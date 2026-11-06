# Milepost settings provider v1

Status: additive provider source candidate, independent of the Settings navigation
PR. This contract describes the provider implementation and ID's agreed consumer
obligations. It does not claim deployment, an implemented ID consumer, or live
signed-in acceptance. No schema, new credential, grant, configuration or existing
company-service behavior changes are required.

The provider branch includes navigation main `49f1fee9` through a normal merge.
The three-action runtime implementation is unchanged by that refresh. The
[next-form map](settings-provider-next-forms.md) is planning only; it adds no
discovery keys, actions or activation to this contract.

## Smallest surface

Fixed endpoint: `https://support.8westit.com/suite_milepost_settings.php`.
ID renders and owns its form CSRF and attempted-form state. Milepost owns local
operator admission, tenant selection, settings state, transaction and audit.
Only discovery and operational alert recipient read/save are in v1. No client
selector, generic action dispatcher, HTML proxy, new token, credential lifecycle,
queue Resume, tenant lifecycle or test email is included.

Use HTTPS JSON POST with an original, unattenuated issuer token in Authorization
Bearer. No cookie/session fallback, session creation, email binding or user
provisioning. Reject methods other than POST (405, Allow: POST), non-JSON media
type (415), body over 16,384 bytes (413), malformed/duplicate JSON keys, extra
fields, arrays where objects are required, and noncanonical values (400).
Responses are JSON, private/no-store, no-referrer, no CORS. Do not log token,
recipient contents or request bodies. Token length/grammar follows the existing
strict company endpoint boundary.

## Exact request shapes

Every request has exactly these common fields:

| Field | Value |
|---|---|
| `contract` | `suite-milepost-settings-v1` |
| `action` | One of the three action names below |
| `expected_subject` | Valid issuer subject; comparison with verified token only |
| `request_nonce` | Canonical lowercase v4 UUID, generated per transport request |

| Action | Additional required fields |
|---|---|
| `discover` | None |
| `read_alert_recipients` | None |
| `save_alert_recipients` | `expected_version`, `recipients`, `intent_id` |

ID pins the original issuer, subject, home workspace, raw role and session
version server-side with each form. Any change invalidates the form and requires
rediscovery. Milepost selects only the current verified home tenant; its existing
CAS already binds the local tenant. There is no additional workspace token,
HMAC, new secret dependency or browser-supplied tenant. ID labels this panel
Your MSP, never the selected client's settings.

`expected_version` is the original recipient service's lowercase 64-hex opaque
CAS value: SHA256 of PHP's JSON encoding of `[local tenant ID, exact stored
alert_email_to or null, effective email_to list]`. ID neither computes nor
interprets it. `recipients` is a UTF-8 string of at most 8,192 bytes, processed by
the existing parser: whitespace/comma/semicolon separation, exact duplicate
removal, at most 40 valid addresses, each at most 190 bytes. Empty means an
explicit recipient opt-out. `intent_id` is a new lowercase v4 UUID stored in the
ID form before submission. It correlates a reply; v1 does not persist it as an
idempotency key or receipt.

## Authority and freshness

The closest existing resolver is `mp_customer_metadata_actor()`: configured JWT
signature/issuer/time validation; rejection of any `aud`, `nonce` or `azp` claim
on the original suite cookie; original subject, home and raw role;
Milepost entitlement; exact home-slug tenant lookup; existing immutable
`suite_subject` match; current stored role matching admitted role; active user
and tenant; MFA policy and signed revocation. Do not use client-company's client
admin authorization to authorize operator settings. No numeric issuer/local
tenant joins or fallback to the house are allowed.

The new endpoint additionally requires a present valid session-version claim
and a fresh signed versioned revocation snapshot, generated no more than 300
seconds ago and no more than 60 seconds in the future, matching the established
company-service freshness posture. Missing/stale/unavailable authority returns
503; invalid token or verified-subject/expected_subject mismatch is `sign_in`
(401), matching the existing company/metadata seams; rejected actor/version is
403. Existing
endpoint behavior must not change through a shared resolver extraction.

An admitted current MP admin gets only `alert_recipients` with read/write true.
An admitted technician gets an empty panel list. Client-only identities, viewers
not admitted by the operator resolver, missing local operators, mismatched raw
roles, inactive/revoked actors and suspended tenants get no settings state.
Read/save independently require the current own-MSP admin; ID panel display and
prior discovery are never authority. Tenant scope comes only from the verified
home binding and is restored after each operation.

## Responses and unknown outcomes

Success common fields are exactly `ok:true`, `contract`, `action`,
`actor_subject`, `request_nonce`, and `read_at` (integer UTC
epoch seconds). ID checks contract/action/subject/nonce and accepts
`read_at` only within 60 seconds either side of response receipt. Do not cache
state across actors or versions. Nonce is response correlation, not replay or
authorization protection.

- Discover adds `panels`: either `[]` or
  `[{"key":"alert_recipients","read":true,"write":true}]`.
- Read adds `state:{"email_to":[...],"version":"<64hex>"}`.
- Save adds the submitted `intent_id`, `result:"applied"`, and `state` captured
  under the save lock, returned only after successful commit. A later independent
  reread cannot substitute for the committed response.

Errors contain only `ok:false` and `reason`, no panel/state/identity details.
Reasons: `invalid_request` (400/405/413/415), `sign_in` (401), `not_permitted`
(403), `authorization_unavailable` (503), `stale_version` (409),
`validation_failed` (422), `settings_unavailable` (503). Do not classify generic
runtime errors by matching human-readable exception text. A post-write transport
failure or unavailable response is an unknown result, not a confirmed rollback.
In particular, `503 settings_unavailable` can follow a lost commit acknowledgement:
the transaction may already have committed. ID must retain the attempted intent
as unknown, not claim that values were preserved or automatically resend it.
A timeout, reset, truncated/malformed response or mismatched success correlation
has the same recovery. A typed authorization refusal is different from proof
about an unobserved save; ID may conservatively retain attempted state on any 503.

Before transport, ID stores the original actor/workspace/session tuple, panel,
before/desired values, version and intent server-side. Under its existing session
storage lock it atomically changes the form from unattempted to attempted and
persists that transition. Two simultaneous submissions have one winner; the
other returns the already-attempted state without a provider call. Release the
session lock before outbound transport, retaining the durable attempted flag
through a timeout or process interruption. A failed persistence prevents the
call. It never automatically resends an attempted form. After unknown, offer read-current only;
matching values may be described as current settings matching, never proof that
the attempt succeeded. A new save requires a fresh read/form and deliberate
user submission. There is no receipt action, durable intent table, schema change
or exactly-once claim in v1. Durable operation receipts would need separate
storage/transaction review. Unknown history does not block unrelated settings.

## Transaction and compatibility

`mp_msp_recipient_save()` retains its signature and void result. It delegates to
the shared internal `mp_msp_recipient_save_transaction()`, preserving its original
read/write sequence. The provider uses `mp_msp_recipient_save_state()` to request
captured state and a locked-authority callback from that same transaction. Typed
authority/CAS outcomes remain RuntimeException-compatible for the local page.
Queries select only the columns each caller needs, including compatibility with
older local fixtures. Lock order is tenant, active administrator, then settings.
The original stored-plus-effective CAS, parser, house envelope, external-MSP array,
and atomic count-only audit remain unchanged. Post-save state is captured inside
the transaction and returned only after commit. Audit failure rolls back the save.
No mail, schedule, configuration or unrelated branding field is changed.

Signature/JWKS verification and signed-feed refresh happen before the transaction.
After all SQL lock waits, the callback checks the exact locked tenant, immutable
subject, stored/admitted role and active user, token expiry and existing MFA policy.
It reads and verifies the current signed cache with the opt-in nonblocking file
reader (`LOCK_SH | LOCK_NB`), preserving private-path, owner, mode and inode checks.
The snapshot must be versioned, fresh within 300 seconds / 60 seconds future, and
at least as new as the admitted preflight snapshot. Missing, invalid, older or
contended cache returns `authorization_unavailable`; revoked or changed subject
version returns `not_permitted`. These failures roll back. No network, JWKS fetch,
feed refresh or blocking file lock occurs while SQL locks are held. Existing cache
readers retain blocking behavior by default. The provider uses the already
configured cache and signing key; it creates neither a path nor a credential.

Discover and read also lock the bound tenant and operator, with read locking the
settings row, before this same authority check. Technician discovery is empty;
read/save require an administrator independently of any prior discovery.

This endpoint adds no UI entry point. Local MSP settings, recovery, client company
and metadata paths remain available. ID alone owns its section, CSRF, server-pinned
form and attempted-form persistence. The shared UI package is unchanged.

## Validation and release

CI runs `portal/tests/suite_milepost_settings_test.php` against disposable SQLite.
The MySQL job sets `MP_SETTINGS_MYSQL=YES` and explicit disposable-test database
variables, creating and dropping a uniquely named schema. It executes the same
fixtures plus an actual loopback HTTP endpoint and independent processes observed
in MySQL `performance_schema.data_lock_waits`. The suite tests tenant/operator
changes, published authorization changes and token expiry after real waits,
strict request/response boundaries, CAS, opt-out, fallback changes and rollback.
Existing private cache, signed revocation, company service and local settings
suites continue to run. The control-plane inventory restricts the authenticator
to this exact endpoint. Fixtures contain synthetic identities and send no mail.
The auth-policy source pin records the reviewed revocation reader's new canonical
LF bytes; its LF/CRLF equivalence and appended-byte rejection tests remain intact.

### Consumer fixture alignment

The ID Settings worker's consumer-readiness packet is a requirements handoff, not
an implemented consumer or live proof. Re-pin that packet to the reviewed provider
head before consumer work. The provider fixture owners are:

| Provider proof | Executed fixture | ID consumer proof still required |
|---|---|---|
| Exact actions, fields, original actor, role/tenant isolation, signed JWT/feed and CAS | `portal/tests/suite_milepost_settings_test.php` | Fixed origin; original bearer; CSRF; server-pinned issuer/subject/home/raw role/version; reject changed form authority |
| Exact HTTP statuses, private JSON, no cookie fallback, committed response and stale form | `portal/tests/suite_milepost_settings_mysql.inc.php` | Exact success keys and contract/action/subject/nonce/time/intent correlation; reject malformed, extra, stale or mismatched replies |
| Real SQL waits followed by current actor/feed/expiry/CAS recheck | Same MySQL fixture, observed through `performance_schema.data_lock_waits` | Rediscovery is presentation only; never bypass independent read/save authorization |
| Successful commit followed by synthetic lost acknowledgement; current read matches desired without a save receipt | Same MySQL fixture, `MpsCommitAcknowledgementLost` | Persist attempted before transport; exactly one concurrent submit sends; release session lock; preserve unknown after timeout/process loss/generic 503; never resend that form |
| Audit failure rolls back; generic HTTP storage failure exposes only a fixed error | Both storage fixtures and actual HTTP boundary | Do not infer rollback from generic 503; distinguish current values from proof about the original attempt; fresh read/form and deliberate submit for a new save |

The lost-acknowledgement fixture injects a failure after a real disposable MySQL
commit; it adds no production hook. Provider tests do not establish ID session
persistence, concurrent form arbitration or its network-recovery user interface.
Those tests belong to the actual separately authorized consumer. Local fallback
navigation remains available without clearing unknown history or replaying it.

Provider source/CI approval precedes ID consumer integration. Release remains
with the application owner under the existing release lock, exact-source review,
health/active-job and rollback procedure. No migration is needed; restore the prior
application build for rollback. Preserve local paths during provider outage.
Authenticated role parity and normal ID-to-provider user flows must be witnessed
before removing duplicate discovery. This source change is not live proof.
## Required proofs and sequence

1. Strict parser and actual HTTP fixtures: methods, media type, duplicate/extra
   fields, oversized/invalid UTF-8 input, canonical UUID/hex, token grammar,
   headers, no cookies/CORS, no writes for discovery/read/refusal.
2. Signed synthetic identities: house/nonhouse admins, tech empty panels,
   viewer/client-only/missing operator refused, wrong subject/role/tenant,
   inactive/suspended/revoked actor, stale/missing feed/version, MFA policy,
   expired token; no session/provisioning side effects or cross-tenant leak.
3. Real SQLite and isolated MySQL transaction fixtures: exact existing CAS,
   fallback configuration change, stale form/concurrent admin save, actor
   demotion/rebinding/revocation between discovery and locked save, preservation
   of other columns, empty opt-out, max input, audit failure rollback, scope
   cleanup, unchanged local wrapper, and no nested transaction.
4. ID consumer fixtures: fixed origin, CSRF, server-pinned actor/workspace/session,
   malformed/wrong/stale response, subject switch, attempted form, dropped
   response after committed write, concurrent submits with one attempted-form
   winner, persisted attempted state after timeout, no session lock held across
   the call, read-current matching without success claim,
   explicit fresh-form save and provider outage preserving existing local paths.
5. Exact-head provider review/CI before ID consumer review/CI. Release provider
   with local paths intact; verify runtime/authenticated role parity; release ID
   consumer; remove duplicate MP discovery only after both are live and witnessed.
   Existing release owners/locks/rollback and active-job checks remain required.
   No release lock or production allocation is created by this draft.
