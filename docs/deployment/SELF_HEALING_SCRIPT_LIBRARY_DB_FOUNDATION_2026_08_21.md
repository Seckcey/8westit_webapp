# Self-Healing v2 and Script Community — Database Foundation Production Record

**Change window:** 2026-08-21 PDT / 2026-08-22 UTC

**Application source target:** `2470415280e8eda2638d62c5a9ad17ca2d7fe36a`

**Source merge:** [PR #384](https://github.com/Seckcey/8westit_webapp/pull/384)

**Live portal state before and after:** `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`

## Result

The four database building blocks for Self-Healing v2 and tenant script sharing were applied successfully,
one at a time and in their required dependency order. Every run revalidated the exact `main` target and live
portal SHA, made and verified a logical backup before DDL, verified its prerequisite schema and receipt, applied
one fixed migration, verified the exact final schema, and wrote a receipt.

The runs were database-only. They streamed no portal files and did not change the accepted deployment marker.
All new feature tables/fields finished with zero feature data: no policy, outcome, publication, withdrawal,
community import, approval, schedule, automation, job, dispatch, or activation was created. The production
community publish/import/upgrade gates remained false.

## Reconciled release boundary

`origin/main` and the reviewed source target were both
`2470415280e8eda2638d62c5a9ad17ca2d7fe36a` immediately before every dispatch. The production receiver's
canonical marker was and remains `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`.

The live SHA belongs to `origin/codex/production-installer-result-hotfix`. It contains eight already-live
Windows installer and RustDesk hotfix commits after merge base
`77d2c0ecf6f74d474aa83d649b27d57f1c7e7580`; those commit identities are not ancestors of current `main`.
`git cherry` shows three are patch-equivalent to work already in `main` and five remain patch-unique. All 24
paths touched by the hotfix line were also changed on `main`; a read-only three-way merge simulation reports
11 textual-conflict paths:

- `portal/public/api/jobs.php`
- `portal/tests/ImmutableInstallerBootstrap.Tests.ps1`
- `portal/tests/capabilities_test.php`
- `portal/tests/immutable_delivery_test.php`
- `portal/tests/job_dispatch_test.php`
- `portal/tests/jobs_lib_test.php`
- `portal/tests/remote_readiness_db_test.php`
- `portal/tests/remote_readiness_test.php`
- `portal/tests/rustdesk_reliability_test.php`
- `tests/repo/macos_remote_m1.test.js`
- `tests/repo/platform_job_contract.test.js`

Therefore no portal release was attempted. Streaming current `main` without first reconciling the five unique
patches and their later mainline evolution could remove already-running fixes. This record does not authorize
merging that other branch or deploying portal bytes.

## Production migration-tool synchronization

The ten required server-side migration files were exported from the exact merge target into one archive and
verified before installation.

- archive SHA-256: `f4a1abb2fcbf1f99c79a0ff8b3bbed133e1c86bf121d098dcb3ee9bb09f3e793`
- installed target: `2470415280e8eda2638d62c5a9ad17ca2d7fe36a`
- preserved tool rollback directory:
  `/srv/8west/apps/milepost/deploy/.bak-tool-sync-20260822T051811Z-2470415280e8`
- receiver and shared-library prerequisites were hash-verified before installation
- all installed files were re-hashed, Bash-syntax checked or PHP-linted, and ownership/modes verified
- the accepted live portal marker remained `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`

## Ordered migration evidence

| Order | Protected selection | GitHub run | Verified backup | Receipt | Verified outcome |
| ---: | --- | --- | --- | --- | --- |
| 1 | `self_healing_v2` | [32554087421](https://github.com/Seckcey/8westit_webapp/actions/runs/32554087421) | `milepost-dbbackup-20260822T052054Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.sql`; SHA-256 `0b0b096dce44c329322e5193979f5dc6cc033cef8e96238665a0f89c0617e6b5` | `milepost-migration-receipt-20260822T052054Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.json` | Both v2 policy/outcome tables exact and empty. |
| 2 | `script_catalog_provenance` | [32554130808](https://github.com/Seckcey/8westit_webapp/actions/runs/32554130808) | `milepost-dbbackup-20260822T052154Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.sql`; SHA-256 `5b054859c88688b415f455a3734e16af3693aafbf10a67f7f54843129f69eff0` | `milepost-migration-receipt-20260822T052154Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.json` | Catalog-provenance columns, tenant/key unique key, and CHECK exact; zero provenanced rows and no backfill. |
| 3 | `script_community_foundation` | [32554169787](https://github.com/Seckcey/8westit_webapp/actions/runs/32554169787) | `milepost-dbbackup-20260822T052249Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.sql`; SHA-256 `828cd67b82f7fea484652e4e7f70277144a8785477fdfa227462946f2dcb87cf` | `milepost-migration-receipt-20260822T052249Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.json` | Immutable publication/withdrawal evidence and copy provenance exact at S3 and empty. |
| 4 | `script_community_mine_index` | [32554210713](https://github.com/Seckcey/8westit_webapp/actions/runs/32554210713) | `milepost-dbbackup-20260822T052347Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.sql`; SHA-256 `ad2ddf4a0c128beb2614c1f0af65a6ff7d68d1100cf525e4ca87d43f323b4896` | `milepost-migration-receipt-20260822T052347Z-2470415280e8eda2638d62c5a9ad17ca2d7fe36a.json` | Exact Mine publisher-history index at I1; zero publication rows preserved. |

## What remains off

- No portal bytes from PR #384 or its feature chain have been deployed.
- No passive Self-Healing v2 verifier schedule has been installed.
- No Self-Healing v2 policy or outcome exists.
- No community script has been published, withdrawn, imported, or upgraded in production.
- `script_community.publish_enabled`, `script_community.import_enabled`, and
  `script_community.upgrade_enabled` remain false.
- No named-device canary, named-tenant sharing acceptance, client expansion, or fleet rollout has occurred.

## Next safe slice

First reconcile the five patch-unique live changes and the three patch-equivalent commit identities with current
`main` in a separately reviewed integration change, resolving the 11 conflict files without overwriting either
line. Only after that source-history problem is resolved may a separately
authorized protected portal release select the Mine-index tail, re-verify the entire receipted chain, and
stream the application with every new switch still off. A later named house-device canary and named-tenant
sharing test remain separate, bounded decisions.
