# Central private device read release — September 23, 2026

Frankie authorized continued implementation and deployment of Central slices. This release adds one dedicated read-only consumer service. It grants no customer account, runs no device command, and makes no Bitdefender request. Existing MSP and repair policies remain unchanged.

- Source: `4fc7212fa0782228fdd910c9f2b8724c943effb2`, [PR #516](https://github.com/Seckcey/8westit_webapp/pull/516).
- PR CI `35828812308` and exact-main CI `35829903749`: passed.
- Protected pre-audit `35830553339`, deployment/migration `35830723736`, post-audit `35830893393`: passed.
- Verified host: `ip-172-31-31-195`, AWS account `406260045660`, instance `i-0aca036629e5f6ea5`, `us-west-1`, `/srv/8west/apps/milepost/current`.
- Previous application revision: `a0fe25cf74b0f44cb2ef85c93b69ec35473127c5`.

The protected `central_devices` migration verified payload SHA-256 `cf883ab275af02bf2b03889eb87aac9ff54e11df939c26dd323761b8eca11677`, acquired its advisory lock and created `central_device_accounts` with the exact empty schema. It retained a 144,678,725-byte logical backup, SHA-256 `956f060263b9f5eaedef403ededd7b37eb12229498d3b82098b1047cb667a526`, named `milepost-dbbackup-20260923T071534Z-4fc7212fa0782228fdd910c9f2b8724c943effb2.sql` under the protected backup root. Its matching migration receipt was written. The previous application is retained at `deploy-state/backups/milepost-backup-20260923T071540Z-4fc7212fa0782228fdd910c9f2b8724c943effb2.W4Zim7`.

Reviewed migration tools were hash-checked before and after installation. Their prior versions are retained under `deploy/tool-backups/central-4fc7212-20260923T071044Z`. No release artifact changed the receiver configuration or production application credentials.

The dedicated service configuration is enabled for live tenant `1`, verified as active `8west` / `8 West IT`. Its secret was generated on the server and transferred only between protected server configurations. The prior Milepost config is retained root-only at `deploy-state/config-backups/central-20260923/config.php`; an exact array comparison confirmed all unrelated values stayed identical. The account-binding table remains empty. Code rollback may retain this additive table; the service kill switch can be turned off independently.

Production HTTPS checks passed: unsigned request → 401, correctly signed unprovisioned account → 403, repeated signature/nonce → 401. These requests created only a replay-protection nonce, no domain object. The registered customer owner, Central account, provider/customer binding, real device list and fresh MFA session still require live acceptance before admitting a pilot account.

Coastline synthetic tests passed: 40 coordinated Central checks, 15 read-service checks, existing tenant isolation suites and 16 protected-migration cases. Full CI also passed the repository, PHP, ShellCheck, realtime and MySQL guards. Current protection remains unavailable in this route; a historical installation receipt is never shown as current protection.
