# Central private device read channel

Implemented locally, disabled by default. No production registration or deployment is part of this change.

The protected deployment migration selection is `central_devices`, pinned to `portal/db/migrations/2026-09-22_central_device_accounts.sql`. The first portal release containing this table must select it. Sync and hash-check the exact reviewed server migration tooling first, use its target-SHA attestation, and let the existing receiver take and verify the backup, apply the additive table and retain the receipt. Drift or an existing table without its matching protected receipt is refused. The MySQL verifier covers default tampering, prerequisite shape, parallel migration, exact empty schema, row preservation and receipt-only retries.

Protected runtime configuration adds:

```php
'central_devices' => [
    'enabled' => false,
    'tenant_id' => 1, // Explicit operating provider; never an ID consumer tenant.
    'secret' => '',   // New independent 64-hex secret. Never reuse another service key.
],
```

The receiver accepts only the signed `POST /api/svc/central_devices.php` contract. Central owns the browser session and checks the current ID grant/MFA/revocation. Milepost independently matches the immutable subject, ID tenant, account UUID and binding version against its own disabled-by-default binding row. The row also names the operating tenant, local client and canonical customer UUID; current client ownership and provider active state are rechecked. Provision rows only through a reviewed administrator-run migration, never by email matching or browser input. Every reassignment must increment the version in both systems; disabling either side refuses reads.

Requests contain `account_ref`, `owner_sub`, `id_tenant_id` (string), `binding_version` (integer), `cursor` and `device_ref` (nullable, mutually exclusive). HMAC-SHA256 signs `POST`, the exact route, Unix timestamp, 32-hex nonce and SHA-256 body digest separated by newlines, using the dedicated secret as text. Headers are `X-Central-Timestamp`, `X-Central-Nonce`, `X-Central-Signature`. Timestamp tolerance is 60 seconds, body limit 4096 bytes, page size 20, references expire after 15 minutes and bind the full account scope and purpose. No query parameters are allowed.

The only write is nonce replay protection. No job, ticket, installation, billing, email or provider request code is loaded by the read library. The output projection excludes remote-access fields, tokens, IP addresses and logged-in users. Current protection requires a provider read in the existing adapter; v1 therefore reports protection unavailable. Historical receipts never count as current protection.

`php portal/tests/central_devices_test.php` covers token/account scope, freshness and projection safety. Central's `tests/integration.php` additionally executes signed service calls with two customers in one provider and another provider in an isolated MySQL database. Run existing tenancy guards and the two-tenant suite before release. Central's contract document records the complete request/response and final-check race boundaries. This is a read snapshot, not distributed atomic authorization.
