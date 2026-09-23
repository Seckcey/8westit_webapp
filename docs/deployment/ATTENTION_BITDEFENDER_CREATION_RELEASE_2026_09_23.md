# Alert Ignore, Bitdefender creation, and client deletion release

Status: deployed September 23, 2026 at 07:58:43 UTC. Required CI and protected release checks passed. Frankie owns hands-on acceptance.

## Delivered scope

- Needs attention offers Ignore Once, Ignore for this Device, and Ignore for this Client, with a persistent Restore interface. Decisions target the exact alert rule/instance, suppress attention totals and future opening notifications, and preserve monitoring and history.
- Administrators can create a GravityZone customer beneath the verified partner and connect it to an existing Milepost client, create a client-specific installer package, and inspect or reconcile durable creation results. Uncertain mutations are never automatically repeated. Creation starts no endpoint installation and sends no invitation email.
- Administrators can delete a client with no assigned computers even if enrollment keys exist. Active, disabled, and expired keys are removed with the client in one tenant-owned transaction, invalidating setup links. Downstream event failure restores the client, keys, and both event histories. Reserved clients, other clients, and other tenants remain protected. GravityZone objects are not deleted.

The [behavior contract](../ATTENTION_AND_BITDEFENDER_CREATION.md), [client lifecycle contract](../MANAGED_CUSTOMER_DIRECTORY.md), and [complete API capability inventory](../BITDEFENDER_API_CAPABILITIES_2026-09-22.md) describe behavior and remaining API coverage.

## Source and verification

Milepost implementation [PR #517](https://github.com/Seckcey/8westit_webapp/pull/517) merged as `69f4304ef6733f9faedfb0ac56ff362c970e27ac`; [PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35830377537) and [main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/35831229900) passed. [PR #518](https://github.com/Seckcey/8westit_webapp/pull/518) adds the stylesheet cache update and distinct client-deletion commit `a5e8aa47a0c66ffa08e7c9316fdee188f17fff39`.

Synthetic checks cover Ignore scopes, recurrence, restoration, client moves, future-device inheritance, queue limits, notifications, authorization, tenant isolation, migration contracts, provider payloads, duplicate reservations, uncertain outcomes and read-back recovery. Actual PHP views were exercised with synthetic data on desktop and 390px layouts. Client deletion passed 70 managed-customer assertions, 9 identity lifecycle assertions, 16 MySQL lifecycle/concurrency checks, 11 MySQL identity checks and 12 tenant lifecycle repository guards.

Security Gateway [PR #23](https://github.com/Seckcey/8_west_it_security/pull/23) is deployed at `e57a5d8000f933e51b965d58f0ccbd12931b5626`, image `sha256:491fa573b4b24ae8a92b3733374e37bf619599f66ea34952524466e9f15c8863`. [Main CI](https://github.com/Seckcey/8_west_it_security/actions/runs/35830272213) passed. Additive migration 007 and an independent, tenant-allowlisted `customer-provisioning` identity are active for `8west`. Existing credentials and deployment settings were preserved. Its protected backup and receipt are at `/srv/8west/apps/security-gateway/backups/customer-creation-20260923T071458Z-e57a5d8`; the old container remains stopped for rollback. Gateway documentation closeout is merged in [PR #24](https://github.com/Seckcey/8_west_it_security/pull/24).

## Portal release evidence

| Check | Evidence |
|---|---|
| Release | `d774a4e2e7d68557c4a8ba112983a68dae032b43`, merged PR #518 |
| PR / exact-main CI | [35832644358](https://github.com/Seckcey/8westit_webapp/actions/runs/35832644358) / [35833376379](https://github.com/Seckcey/8westit_webapp/actions/runs/35833376379), passed |
| Protected pre-audit | [35834370687](https://github.com/Seckcey/8westit_webapp/actions/runs/35834370687), passed |
| Protected migration and deployment | [35834488414](https://github.com/Seckcey/8westit_webapp/actions/runs/35834488414), passed |
| Protected post-audit | [35834588751](https://github.com/Seckcey/8westit_webapp/actions/runs/35834588751), passed |
| Verified target | `milepost-ec2`, `ip-172-31-31-195`, `/srv/8west/apps/milepost/current`; deployment-state marker equals the release SHA |
| Prior release | `4fc7212fa0782228fdd910c9f2b8724c943effb2` |
| Application scope | 21 files changed, zero deleted; PHP runtime reloaded; protected configuration unchanged during deployment |
| Schema | `alert_ignores` is exact S2, prerequisites pass, no drift, zero rows at release verification |
| Services | Apache and MySQL active; Security Gateway ready at the expected image |
| Public assets | Attention and Bitdefender stylesheets served over HTTPS match the exact Git revision and deployed bytes |

The verified 144,750,188-byte pre-migration database backup is `milepost-dbbackup-20260923T075835Z-d774a4e2e7d68557c4a8ba112983a68dae032b43.sql`, SHA-256 `7fda9384c2259be71fe05da0fe17a9f588486fdd32014b0fef639a6ac3019d95`, under `/srv/8west/apps/milepost/deploy-state/backups`. The matching `milepost-migration-receipt-20260923T075835Z-d774a4e2e7d68557c4a8ba112983a68dae032b43.json` records exact schema verification. Migration source SHA-256 is `8e6c83c6ff512c79c51de5daa913fd5a8695bd2d8203668f374cb4f4043e41d8`.

Application backup and `deploy-receipt.json`: `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260923T075842Z-d774a4e2e7d68557c4a8ba112983a68dae032b43.hpCDKh`. Server tooling source/hash receipt: `/srv/8west/apps/milepost/deploy-state/tool-sync-backups/creation-before-20260923T074557Z-d774a4e`.

The initial audit [35834155412](https://github.com/Seckcey/8westit_webapp/actions/runs/35834155412) correctly refused an empty regular file left at the directory-lock path by the preparation helper. No application or database migration ran. Its inode, root ownership, empty contents and lack of an open holder were verified; the file was preserved in the earlier tooling backup. The helper was corrected to the receiver's directory/owner protocol, then the full protected audit passed. No lock or baseline check was bypassed.

## Acceptance ownership and rollback

Frankie explicitly elected to perform all hands-on acceptance himself. No live company, package, Ignore/Restore decision, or client deletion was performed for testing. Automated and release checks do not establish live-provider creation acceptance. Temporary Coastline test containers were stopped after use.

Rollback disables creation first, restores the saved gateway/Milepost configuration together with the prior application release, and retains both additive ledgers and audit history. Provider objects already created must not be deleted or recreated during rollback. Restoring an Ignore decision is a separate operator action. The client-deletion change needs no schema migration; any deletion an operator later performs invalidates its setup links permanently.
