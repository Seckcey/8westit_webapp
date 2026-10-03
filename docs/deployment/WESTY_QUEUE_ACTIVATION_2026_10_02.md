# Westy queue activation — October 2, 2026 Pacific

Staff-selected Westy queues were enabled at **2026-10-03 02:58:53 UTC** on `milepost-ec2` (`ip-172-31-31-195`), under `/srv/8west/apps/milepost/current`. All nine remaining ordinary customer records and eleven compatible Windows endpoints are in scope. No agent update was required. Mac endpoint 9 and Linux endpoint 17 return `platform_not_allowed` for PowerShell and remain outside this Windows troubleshooting capability.

This record covers the queue release and exact owner-authorized cleanup. It does not attest a real approved repair, fresh monitoring recovery, invoice or customer delivery. No production queue or endpoint command was started for acceptance.

## Source and protected release

| Evidence | Identity |
| --- | --- |
| Implementation | [PR 562](https://github.com/Seckcey/8westit_webapp/pull/562), tested head `abc699d6d232db7aee0a78cffa45c3f83fe47daf` |
| Merged and deployed source | `d72fd0a8ca4bed8868e7ac6c11f075b9b2da944f`; merged tree matched the tested head |
| Previous live source | `cec5009b7641924d28f1dfdc6db2f0b5dd44e000`, the default-off queue release from PR 561 |
| PR CI | [37089234368](https://github.com/Seckcey/8westit_webapp/actions/runs/37089234368), success |
| Exact main CI | [37089803269](https://github.com/Seckcey/8westit_webapp/actions/runs/37089803269), success including native and browser checks |
| Protected pre-audit | [37090587209](https://github.com/Seckcey/8westit_webapp/actions/runs/37090587209), success |
| Source deployment | [37090943177](https://github.com/Seckcey/8westit_webapp/actions/runs/37090943177), success at 02:46:44 UTC; five changed files, zero deletions |
| Protected post-audit | [37091069661](https://github.com/Seckcey/8westit_webapp/actions/runs/37091069661), success; all 390 deployed files independently matched their expected bytes and sizes |
| Queue migration | [37091499602](https://github.com/Seckcey/8westit_webapp/actions/runs/37091499602), success |

The actual deployed source archive SHA-256 is `43fdf96d640893132af2ad6267fc3b0a0cea48aecda23b3297841762a547b4ee`. Its receiver receipt is under `deploy-state/backups/milepost-backup-20261003T024644Z-d72fd0a8ca4bed8868e7ac6c11f075b9b2da944f.l2Oo4r/` beneath the Milepost application directory.

Enrollment source `cd694140761f96c6adc80b87850ef8ce5edcf956` was merged separately after this source release. Its deployment belongs to the customer-device worker and is not certified by this queue receipt. The documentation follow-on carries no application changes or deployment instruction.

## Schema, backup and recovery evidence

Protected migration `westy_alert_queue` moved exact pristine S0 to exact empty S2. It created only `westy_alert_queues`, `westy_alert_queue_items` and `westy_queue_approvals`; all three had zero rows at activation and after browser acceptance. The pinned applier reported prerequisites satisfied, schema exact, no drift and no mismatches. The 4,036-byte SQL full digest is `3bc76814ec6204e2918e5b42465ccf517596c07ba3fa6f77f17f32c3abc429ac`; executable-section digest is `9b0688d7fe0f19f1219cf8853ad9dea1007e731737da635073b3402bb6b17715`.

The actual GitHub migration archive digest is `5a92db4d3ce9c2324c1bd4e15773efdbaa7b3e36ef30ade9dd0489a8edefd9d7`. The receiver created `milepost-migration-receipt-20261003T025631Z-d72fd0a8ca4bed8868e7ac6c11f075b9b2da944f.json` in the protected backup root with `verification=ok`.

Its retained logical backup is `milepost-dbbackup-20261003T025631Z-d72fd0a8ca4bed8868e7ac6c11f075b9b2da944f.sql`: 175,857,448 bytes, mode `0600`, SHA-256 `c2b4fca4239b0fe394cfe10548f0ead53dfac8d51ff2a7ada876dd5cdf1a4a36`. Size, mode and checksum were independently rechecked. **A full database restore of this dump was not rehearsed or performed.** The recovery plan retains the new ledgers and restores verified source/configuration copies under the [queue rollback procedure](../WESTY_ALERT_QUEUE.md#rollback). This rollout did not execute a live rollback; the dump is additional retained backup.

The fresh pre-release source archive was actually extracted and all 389 prior files compared by checksum, size and mode. Archive digest: `efd532762545bd308f234fcbee25c091033d664748f3c3a64b9a1eeb73e6ba9d`. Its protected location is `/srv/8west/apps/milepost/deploy-state/backups/westy-cleanup-20261003-01a0fd64/source-before-d72fd0a/`. Separate cleanup backups also underwent exact temporary-table row reconstruction. Neither proof is described as a full database restore.

Before migration, the six server tools were installed under the existing receiver/pilot locks, with old tools retained and `receiver.conf` byte-identical:

| Tool | SHA-256 |
| --- | --- |
| `migration_lib.sh` | `85b064a8da23e1cfbfd409c22e567d880cc6ab181e2629a0b8896465e385bbda` |
| `remote_migrate.sh` | `3ca4187d9f8d87d15ef9cc2b12e188b1a6f345d608d8136d914d8fe591ada0ac` |
| `apply_westy_alert_queue_migration.php` | `9f43ff8b92690303efb1546b9e2dfc5c9d32a4226142ee6367e665ae90239422` |
| `westy_alert_queue_migration_contract.php` | `87328e8a9acd8815c3594c51de8853b1481a6cca3ce8e7d94546c47e089d8449` |
| `westy_alert_queue_migration_catalog.json` | `58f4758ba61b22b370efb806ee0ee7a0f60deb6dafcb0bc2a19aadb3d1f63fa3` |
| `westy_diagnostics_migration_contract.php` | `68e0ba7023904355a10fe6ba47f3ab502d0860f74aede6e842ac07a99c73da3d` |

## Activated scope and preserved policies

| Milepost client | Customer | Safeharbor client |
| --- | --- | --- |
| 1 | RPM | 15 |
| 2 | 8 West Ventures, LLC | 16 |
| 3 | Thornton Mortgage Inc | 17 |
| 4 | Nexgen Building Group, Inc | 18 |
| 6 | Soft Tissue | 20 |
| 7 | Tim O'Grady | 21 |
| 9 | 8 West Lifestyle | 14 |
| 11 | Central Test - Frank | 22 |
| 12 | Mike Tricker | 23 |

All nine mappings were verified through active permanent customer UUID bindings; no name-based adoption or new identity was used. Approved Windows endpoint IDs are `2, 4, 5, 6, 7, 10, 11, 12, 13, 14, 16`. Actual command-capability checks passed for all eleven without an agent update. Scope does not waive connectivity, staff authority, active customer binding or unresolved-delivery checks.

The one pre-existing automatic-start policy remains tenant 1, sponsor user 1, agent 4 and customer `d2cd5603-512e-46ab-b4c4-469563695b2e`. Its rules remain `cpu`, `mem`, `disk_pct:C:`, `disk_free_gb:C:` and `svc_running:Spooler`. Exact per-policy customer/device lists were installed before the new source; global staff access was widened only afterward. Repair recipe switches, assistant approval and single-use per-action approvals were preserved.

The protected configuration sequence was:

| Configuration | SHA-256 |
| --- | --- |
| Original Milepost | `caaaf9e456b25d9502213433ebc655707324826ade039c95d394f1f17b310784` |
| Milepost policy-only preparation | `75f54b92b5dcba0b51509cbaed8c13ee5d8609033a3f2caccff37bcbd8dbb0d4` |
| Activated Milepost | `d020d24317206952675800d0f967562f6c7e543238c9ad0e3e17dd48ddbdaf0f` |
| Safeharbor before receiver-scope expansion | `d990048cbb1e4e505ca30fbde53d646baa344f703c9e5ca9a2ae4717d4235df9` |
| Safeharbor afterward | `3cb7f1a0d39ceec3a674563dd28e6fa07c97f3b40cfd06f0c06300251c290560` |

Full semantic comparison proved only the reviewed policy, customer/device lists and queue switch changed. Safeharbor runtime remained `e210e7fe8060e9507cdfd73504b58d0f698ba0f2`, artifact `d4ca6f98aeb1b37fe5bbc0ffd0c17dac41e123d83addedaf43387a41453245cf`. Its entire portal-chat block and key, four cleanup grants, maintenance cron, report settings and delivery evidence were preserved. The existing report manager rebound only `protected_config_sha256` and `protected_gates_reviewed_at`; report cron and grants remained byte-identical and scheduler verification returned active. Portal identity/person provisioning is a separate worker's scope and does not gate this staff queue.

## Exact authorized cleanup

At 01:53:14 UTC, supported lifecycle operations removed Trueskil client 10 and archived endpoint 15 under reserved client 13. Endpoint history and 52 LAN-discovery rows were retained; two enrollment keys were invalidated. Original immutable version-1 directory/identity events remained unchanged, alongside new inactive version-2 events. Retired UUID `38e09a28-a5ec-4454-80db-e38a16860720` remains excluded from activation and dispatch. Ticket 488 was preserved. The private 59-row reconstruction receipt and backup are in `westy-cleanup-20261003-01a0fd64/trueskil-apply-01/`; backup digest `618f4243474b9427b917e19565574d5ceca64b4da0e3fcf6956eaafbe58f97e2`.

At 02:49:49 UTC, one cross-schema InnoDB transaction deleted only Safeharbor ticket 392 (`alert:422`, intake client 7) and its sole owned system message 335684, while closing Milepost session 4 as aborted. Full dependency checks found no other child/history requiring deletion. Ticket 488 and the original delivered alert outbox row 466 were unchanged. All five backed-up rows were reconstructed exactly, and the transaction remained active through that check. The initial temporary-table `LIKE` rehearsal refused MySQL's unsupported FULLTEXT index copy before application writes; the corrected temporary row reconstruction passed. Failed and successful rehearsal evidence was retained.

The deployed operator CLI then received authoritative `workflow_not_found` for its exact signed status request and retired workflow `628c49e0-d7a6-4fbd-9ead-ef3321314807`. The original pending SHA-256 `119bedc41176638160247205ed655796bd5e4253c4122a333d09d563c456727c`, ten attempts, unclaimed remote state and version 0 were preserved. A payload-bound local marker and administrator audit release the stale handoff fence. No alert resolution or successful repair was fabricated.

The exact deletion wrapper digest is `43d74aa79f80031eaa0de83ef9f82cbfd0e15925c300d113c352a72084867463`. Applied cleanup and signed-retirement receipts are in `westy-cleanup-20261003-01a0fd64/ticket392-apply-01/`; its five-row backup digest is `1fefac0a85ce42625bb260a3fd75b90aad2eaeb89f92589ad2f6797929dfd1ac`. These directories are under `/srv/8west/apps/milepost/deploy-state/backups/`, protected for operator recovery.

## Validation, cleanup and remaining acceptance

The identical application candidate passed 107 workflow, 80 real-MySQL queue/migration, 115 repair, 23 driver, 21 workflow-cron and 56 queue-browser checks in the isolated Coastline test project. The canonical operator CLI guard passed 4/4, and complete PR/default-branch CI passed. Synthetic tests did not send customer endpoint commands.

Live checks confirmed Apache/MySQL active, Milepost login and Safeharbor portal HTTP 200, unauthenticated queue API HTTP 401, active receiver bindings, no remaining tenant queue admission conflict, and all three empty queue tables. Existing workflow cron runs at 03:02 and 03:03 UTC processed three tenants with zero failures, failed starts or holds.

Signed-in Chrome acceptance opened **Needs attention**, selected alert 424 / Soft Tissue device 13 and alert 422 / Ventures device 4, and verified exact ordered identities plus an enabled **Start Westy** button. No browser console errors appeared. Start was not clicked; selection was cleared and the task-created tab closed. Queue, item and approval row counts remained zero.

Both bounded task guards were explicitly released. The final guard receipt records 03:01:09 UTC, its process was absent and `IS_USED_LOCK('westy:1:queue')` returned `NULL`. Task Coastline containers, preview and tunnel were stopped; desktop Docker remained untouched. Source, cleanup backups and receipts were retained. The coordinator accepted the release and owns integration; the customer-device worker owns the next separately reviewed release.

A genuine authorized incident through command approval, one execution, fresh original-symptom recovery and the intended customer outcome remains a separate acceptance exercise. This activation does not certify that chain or expand billing, notification or disruptive-action authority.
