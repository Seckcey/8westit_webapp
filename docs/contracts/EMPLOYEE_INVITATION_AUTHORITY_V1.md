# Employee invitation authority v1

8 West ID calls the Milepost verifier for an exact customer grant when an internal 8 West technician issues or manages a managed-business employee invitation, or when a recipient previews or redeems one. ID owns the issuer's current identity, tenant and session versions, invitation data, account creation and native client Owner/Admin flow. Milepost checks its own customer binding, grant and lifecycle. The existing company endpoint continues to require the original signed-in suite bearer for issuer actions. Recipients present their setup token to ID only.

## Request and reply

Use `POST https://support.8westit.com/api/svc/employee_invitation_authority.php` with `Content-Type: application/json`. Use HTTPS without redirects or query parameters. Limit each body to 2,048 bytes. Unknown or duplicate keys, including duplicate names with different JSON escape spellings, are invalid. The request object has exactly these fields.

| Field | Value |
| --- | --- |
| `contract` | `id-employee-invitation-authority-v1` |
| `subject` | Original `t<house-id>u<user-id>` subject. Both components are canonical positive uint32 decimals. |
| `session_version` | Canonical positive uint64 decimal components in the string `user.house`. ID derives them from current rows. |
| `provider_suite_tenant_id` | Positive uint32 JSON integer. It must match the subject's house ID and Milepost's current house mapping. |
| `customer_id` | Exact lowercase UUIDv4. |
| `identity_tenant_slug` | Exact canonical customer identity slug from the immutable binding. |
| `access_reference` | 32 lowercase hexadecimal characters. |
| `access_generation` | JSON integer from 1 through 2,147,483,647. |

Send `X-8W-Timestamp` as ten decimal UTC Unix-second digits within 60 seconds of Milepost time, `X-8W-Nonce` as 32 random lowercase hexadecimal characters, and `X-8W-Signature` as 64 lowercase hexadecimal characters. Use HMAC-SHA256 with the dedicated key decoded from 64 hexadecimal characters to 32 raw bytes. The request preimage uses six LF-separated lines with no terminal LF.

```text
id-employee-invitation-authority-v1
POST
/api/svc/employee_invitation_authority.php
<timestamp>
<nonce>
<lowercase SHA-256 of the raw request body>
```

An HTTP 200 reply is private and no-store. It has exactly `ok` (`true`), `checked_at` (integer UTC Unix seconds), `lifecycle_epoch` (integer 1 through 1,024) and `signature` (64 lowercase hexadecimal characters). Verify the reply against the nonce and raw body digest of this request. The reply preimage uses a separate domain and six LF-separated lines with no terminal LF.

```text
id-employee-invitation-authority-v1
ALLOW
<request nonce>
<lowercase SHA-256 of the raw request body>
<checked_at>
<lifecycle_epoch>
```

ID uses a 1-second connect limit and 3-second total RPC limit. It verifies the signed check time within 15 seconds of its clock and bounds use of the proof to 5 monotonic seconds from verifier dispatch to the final check before invoking the ID commit. Each attempt uses a fresh nonce and check. The result carries no reusable bearer, customer details, recipient data or credentials in URLs.

| Status | Meaning |
| --- | --- |
| 400, 405, 413, 415 | Invalid transport or request. |
| 401 | Bad signature, stale timestamp or replay. |
| 403 | The verified exact scope or current grant did not qualify. |
| 503 | Disabled, misconfigured or unable to prove authority from current storage. |

Failure bodies are `{"ok":false}`. Treat any response other than an authenticated fresh positive reply as no proof. A timeout, proxy failure or incomplete lineage gives no evidence that the grant was revoked.

## Authority and ordering

The dedicated caller represents the fixed issuer and original `8west` realm with raw role `tech`. ID validates those facts and the original actor, or reconstructs the actor from its stored invitation for recipient operations. Milepost requires the exact active house/customer binding and an active CSA row for that subject, original role and home. The effective customer role must be `client_owner` or `client_admin`. Revocation and regrant advance the generation. Old invitations can never resolve a different generation or client row.

Milepost reads the complete customer event sequence and matching immutable ID projection, validates both original delivery acknowledgments, and returns the first source version of the current active spell. Renames preserve that value. A customer restore advances it and requires the exact ID restore delivery acknowledgment. The check is unavailable when required evidence is missing, ambiguous or malformed. ID stores the original epoch and requires it again when accepting the link.

The active provider, client, binding and grant are checked under Milepost's existing provider-first transaction. A revocation committed before that locked check defeats the attempt. A revocation ordered after the check can commit before the independent ID commit. ID calls the company read and verifier before acquiring its transaction locks, then locks its own rows and rechecks the exact tuple and versions before writing. This order avoids a cross-service lock cycle with Milepost's existing outbound identity delivery. The 5-second deadline limits when ID can initiate commit with the proof. It gives no bound on the database's actual commit completion or acknowledgment.

## Configuration and validation

Milepost defaults `employee_invitation_authority.enabled` to off and leaves `hmac_secret` blank in the sample configuration. A separate protected activation sets a unique matching key in Milepost and ID's `employee_house_invitations.hmac_secret`. ID controls issuance through its separate `issue_enabled` switch. Use the existing provider mapping and do not reuse Safeharbor, provisioning, branding, billing or other service credentials.

The verifier reads domain state. After authenticating and validating the request, it reserves `eia:<nonce>` in the existing `service_nonces` primary key before opening the authority transaction. The 36-character record fits the current schema and uses the existing retention window. A denied or failed check still consumes its authenticated nonce. No Milepost migration is part of this change. Verify the protected mapping, runtime table privileges and nonce retention during the separately authorized activation preflight.

`portal/tests/employee_invitation_authority_test.php` runs request and authority checks in SQLite by default. With `MP_EIA_MYSQL=YES` and the existing disposable test database settings, it also runs InnoDB replay and lock contention and exercises the actual route through an isolated loopback HTTP fixture. The suite covers the shared ID HMAC vector, malformed and duplicate inputs, principal and grant mismatches, regrant, rename, restoration and incomplete history.
