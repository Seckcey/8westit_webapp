# Tenant branding v1 source contract

This is the implemented source contract for tracker LOCAL-df1a8382-3771-426c-a4f8-06439abaf10d. Source acceptance, merged CI, installed schema, configured keys, deployed runtime and signed-in/customer acceptance are separate gates. This document does not claim activation.

## User behavior

An administrator in a currently enrolled MSP workspace opens Advanced → Branding, uploads one PNG, JPEG or WebP, or resets to the default. Files must contain an actual supported raster, be at most 2 MiB, and measure 64–2400 pixels wide and 32–1200 pixels high. The preview fits the logo without stretching it. Personal user branding and explicit Coastmark document logos retain their existing behavior.

Milepost keeps logo bytes and metadata in the selected tenant's existing tenant_settings row. Upload/reset owns one transaction, rechecks the current administrator and enrolled provider, locks the tenant row, increments the revision and writes metadata-only audit evidence. A failed audit rolls back the change. Existing alert settings are preserved. No tenant creation or provider enrollment occurs.

## Logo service

POST https://support.8westit.com/api/svc/tenant-branding.php is fixed; query strings, redirects and URL overrides are unsupported. The body is at most 512 bytes and has exactly version (integer 1) and provider_tenant_slug (string). Consumers are id, safeharbor and coastmark. The selected provider must currently be active, enrolled, eligible and bound to the same registry tenant. No receipt or slug guess substitutes for current authority.

Configuration is the top-level tenant_branding.read_keys namespace with independent id, safeharbor and coastmark entries. Each is exactly 64 lowercase hexadecimal characters used as literal ASCII HMAC key bytes, never hex-decoded. The sample contains empty entries; actual configuration and keys are release-owner work.

Headers: X-8W-Brand-App, X-8W-Brand-Timestamp (10 decimal digits), X-8W-Brand-Nonce (32 lowercase hex), X-8W-Brand-Signature (64 lowercase hex). Timestamp tolerance is 60 seconds. HMAC-SHA256 joins these fields with newlines and no trailing newline:

```
8west-msp-brand-v1
request
APP
POST
/api/svc/tenant-branding.php
TIMESTAMP
NONCE
SHA256(raw request body)
```

The response signature in X-8W-Brand-Signature joins domain, response, APP, HTTP status, request timestamp, request nonce and SHA256(raw response body), in that order. Successful responses have exactly version, provider_tenant_slug, revision and logo. Revision is a nonnegative integer no greater than 9007199254740991. Logo is null after reset, or exactly mime, bytes, width, height, sha256 and data_base64. Consumers verify the signature, exact selected provider, strict JSON shape, canonical base64, hash, actual detected raster type and actual dimensions. Raw responses are capped at 2,800,000 bytes.

Errors contain exactly version and error: 405 method_not_allowed; 400 invalid_request; 401 unauthorized; 403 provider_unavailable; 503 unavailable. Preauthentication errors may be unsigned. Authenticated, valid-body errors are signed. After authentication and current-provider validation, the existing service_nonces table rejects duplicate br1:NONCE markers. Duplicate requests are 401; nonce storage failure is 503. The existing nonce pruner remains unchanged. Image bytes, raw bodies, signatures and keys are excluded from audit.

## Consumer media requests

Page rendering selects a fixed same-origin image URL using already verified local context. It performs no branding HTTP request. Each image request independently rechecks authentication, selected context and current provider before one fresh bounded logo call. TLS is verified, redirects are disabled, response size is bounded, connect timeout is at most one second, and total logo timeout is at most two seconds. Image responses are private/no-store and nosniff. No provider/revision selector or persistent cache exists. Reset, failure, absent binding, missing key and house tenants retain each app's original fixed default artwork.

ID resolves the signed-in selected ID tenant using current enrolled MSP authority, or exactly one valid immutable managed-customer projection, binding, latest receipt and caught-up lifecycle transition. Safeharbor uses its existing verified portal binding and rechecks revocation/access at the media request. Its optional surface enum chooses only the ordinary or Companion fallback picture; a valid existing Companion pair wins. Product names, home targets and mascots remain intact.

Coastmark uses the current accounting organization PK as a canonical decimal string, corroborated by that same organization's canonical slug. Public links first resolve their existing invoice, estimate or portal token issuer; invalid links return 404 before any default or network request. Temporary issuer context is restored or cleared in finally. Existing explicit document-logo routes remain unchanged.

## ID directory for Coastmark

Coastmark first POSTs the exact version=1, local_tenant_key=STRING and organization_slug=STRING object to https://id.8westit.com/svc/tenant-branding-provider.php, capped at 512 bytes. Only coastmark is accepted. The independent namespace on both sides is tenant_branding.directory_read_keys.coastmark, with the same literal-ASCII key format. Headers follow the logo service. Request HMAC uses domain 8west-msp-brand-directory-v1, request, coastmark, POST, /svc/tenant-branding-provider.php, request timestamp, nonce and raw-body hash. Response HMAC uses that domain, response, coastmark, HTTP status, request timestamp, nonce and raw-body hash, in X-8W-Brand-Response-Signature.

A 200 response is exactly version=1 and provider_tenant_slug, capped at 1024 bytes. Errors are exactly version and error: 405 method_not_allowed; 400 invalid_request; 401 unauthorized; 403 provider_unavailable; 503 service_unavailable. Authenticated errors are signed, including malformed-body errors.

The directory selects exactly one existing immutable tenant_ai_app_bindings row in the binary coastmark namespace and exact local key, validates contract version/evidence, corroborates the same ID tenant slug, and rereads current eligible provider authority. AI connection state, credentials, activation, holds and registration are untouched. Missing/drifted/ambiguous bindings default. Authenticated directory repeats within 60 seconds deliberately reread current state without nonce writes. This differs from the logo producer's durable replay rejection.

Coastmark's directory and logo calls share one monotonic two-second media budget. Directory connect is at most 500 ms and directory total at most 1000 ms; the logo call receives only the remaining budget. No page/action/auth/token validation performs branding HTTP.

## Migration and release order

The additive protected tenant_branding migration requires exact T-6 tenant_settings and adds six columns in one ALTER. It preserves populated rows and alert settings. The 642-byte LF-normalized SQL has full SHA256 d1500199cb7b66e5fcff5f23efb64a5bfacf89eb3391fae22c456e8a53ed5d1a and executable SHA256 02b5fed4c62121dc8b851ca52b2e61a361ac3833fdf828d450afb8fef556d6bb. Use the existing protected package/backup/receipt mechanism and exact tenant_branding catalog selection. S0 is exact T-6 with no branding columns; S1 is exact completed schema. Partial/drifted/unreceipted completed states require review. Receipted retry requires exact S1. First source adoption cannot count as schema proof.

The release owner must refresh source/runtime gaps and ownership, validate exact PR heads/CI, retain verified rollback and backups, apply/verify the protected prerequisite, release matching producer/directory/consumers, configure independent keys privately and verify signed-in upload/reset/client-switch/default paths. Actual Coastmark binding population and provider/customer acceptance remain separate evidence. This worker does not apply migrations, populate bindings, configure keys, change versions, sign installers or deploy.
