# Central private device read release — September 23, 2026

Frankie authorized continued implementation and deployment of Central slices, then explicitly selected his existing ID account and 8 West Ventures, LLC for the live pilot. This release adds one dedicated read-only consumer service. One exact owner/customer binding is now active; it runs no device command and makes no Bitdefender request. Existing MSP and repair policies remain unchanged.

- Source: `4fc7212fa0782228fdd910c9f2b8724c943effb2`, [PR #516](https://github.com/Seckcey/8westit_webapp/pull/516).
- PR CI `35828812308` and exact-main CI `35829903749`: passed.
- Protected pre-audit `35830553339`, deployment/migration `35830723736`, post-audit `35830893393`: passed.
- Verified host: `ip-172-31-31-195`, AWS account `406260045660`, instance `i-0aca036629e5f6ea5`, `us-west-1`, `/srv/8west/apps/milepost/current`.
- Previous application revision: `a0fe25cf74b0f44cb2ef85c93b69ec35473127c5`.

The protected `central_devices` migration verified payload SHA-256 `cf883ab275af02bf2b03889eb87aac9ff54e11df939c26dd323761b8eca11677`, acquired its advisory lock and created `central_device_accounts` with the exact empty schema. It retained a 144,678,725-byte logical backup, SHA-256 `956f060263b9f5eaedef403ededd7b37eb12229498d3b82098b1047cb667a526`, named `milepost-dbbackup-20260923T071534Z-4fc7212fa0782228fdd910c9f2b8724c943effb2.sql` under the protected backup root. Its matching migration receipt was written. The previous application is retained at `deploy-state/backups/milepost-backup-20260923T071540Z-4fc7212fa0782228fdd910c9f2b8724c943effb2.W4Zim7`.

Reviewed migration tools were hash-checked before and after installation. Their prior versions are retained under `deploy/tool-backups/central-4fc7212-20260923T071044Z`. No release artifact changed the receiver configuration or production application credentials.

The dedicated service configuration is enabled for live tenant `1`, verified as active `8west` / `8 West IT`. Its secret was generated on the server and transferred only between protected server configurations. The prior Milepost config is retained root-only at `deploy-state/config-backups/central-20260923/config.php`; an exact array comparison confirmed all unrelated values stayed identical. Code rollback may retain this additive table; the service kill switch can be turned off independently.

Before admission, production HTTPS checks passed: unsigned request → 401, correctly signed unprovisioned account → 403, repeated signature/nonce → 401. These requests created only replay-protection nonces.

The account `20fae73d-4345-4dc2-9293-9b679c4d2024` now binds immutable ID subject `t1u1`, ID tenant `1`, provider tenant `1`, client `2`, customer `d2cd5603-512e-46ab-b4c4-469563695b2e`, version `1`. Central and Milepost rows were prepared disabled, checked against the exact active owner/customer records and then enabled together. The user's global ID role remains `owner`; a separate ID profile projects `client_owner` only to Central. The normal internal subscription and explicit pilot grant were checked without changing billing or existing suite roles.

During preparation a concurrent Milepost deployment advanced production to `d774a4e2e7d68557c4a8ba112983a68dae032b43` (PR #518). The version guard stopped safely before admission. The Central route, library and migration were verified identical to `4fc7212`; the tenancy registry only added `alert_ignores`, and the dedicated configuration/secret remained intact. Exact-main CI `35833376379` and protected deployment/post-audit runs `35834488414` / `35834588751` were successful. This task preserved that newer release.

At `2026-09-23T08:03:05Z`, live signed reads returned exactly the selected client's three active devices, with the expected account mapping. Own-device detail passed; wrong subject, ID tenant, account and binding version returned 403, a tampered device token returned 400, and a validly signed reference to another customer's device returned 404. Protection remained unavailable on every result. The user then completed ordinary ID/MFA sign-in and Central displayed that same device list; detail, refresh and account navigation passed. No browser session was manufactured.

Root-only ownership, configuration backup and live-check receipts are under `/srv/8west/apps/central/release-records/owner-20260923`. Contain access by disabling the exact account in both applications, then revoke only the Central pilot grant and remove its explicit ID profile. Do that before rolling ID back to a version without the ownership-profile revocation policy. Keep disabled binding rows and receipts for audit; never restore old authorization generations.

Coastline synthetic tests passed: 40 coordinated Central checks, 15 read-service checks, existing tenant isolation suites and 16 protected-migration cases. Full CI also passed the repository, PHP, ShellCheck, realtime and MySQL guards. Current protection remains unavailable in this route; a historical installation receipt is never shown as current protection.
