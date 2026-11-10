# Milepost settings provider v1 — review draft

Historical design draft from the navigation-only change. The additive provider
candidate and current consumer obligations are in
[suite-milepost-settings-v1.md](suite-milepost-settings-v1.md). The original text
below records the preimplementation review, not remaining implementation work or
deployment approval. The provider still requires its own review and release.

Status: contract and test plan only. No provider endpoint, helper refactor, ID
consumer, grant, configuration, schema or runtime change is included in the
Settings navigation PR. Both application owners must review this exact draft
before provider implementation. The existing company v1 service stays unchanged.

## Smallest surface

Proposed fixed endpoint: `https://support.8westit.com/suite_milepost_settings.php`.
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

## Transaction and compatibility work required before implementation

`mp_msp_recipient_save()` currently owns its transaction, refuses nesting, and
locks tenant, active admin, then tenant_settings. It CAS-checks stored plus
effective fallback state and atomically saves recipients and a count-only
`msp_alert_recipients_changed` audit. House saves the existing
`msp-alert-recipients-v1` envelope; other MSPs retain their JSON array. No mail,
configuration, schedule, unrelated branding column or activation is changed.

Provider writes need a reviewed shared internal transaction routine while
preserving the current local wrapper/signature and behavior. Recheck exact
immutable subject, admitted raw/stored role, tenant and fresh session/revocation
inside the established lock order before writing; do not nest a transaction or
add a second write implementation. Capture post-save state inside that same
transaction. Authentication failures and stale CAS need typed internal outcomes.
Fresh discovery alone cannot cover actor changes before save. Network/feed
refresh placement and failure handling must be reviewed before holding locks.

Proposed provider files: new `portal/public/suite_milepost_settings.php`, new
`portal/lib/suite_milepost_settings.php`, reviewed narrow recipient helper change
in `portal/lib/msp_settings.php`, and an actor seam only if existing contracts
remain byte/behavior compatible. New synthetic provider tests plus existing
`msp_settings_test.php`, `settings_access_test.php`, customer metadata/company
tests and CI wiring belong in the same provider PR. No ownership of these
source files is claimed by this documentation-only draft. ID owns its separate
consumer, section and form tests. No shared UI package change is necessary.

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
