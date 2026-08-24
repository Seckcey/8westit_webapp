# Self-Healing v2 and Script Community — Database Foundation Production Record

> **Historical foundation record:** production activation followed on 2026-08-22. Current gates, tenant
> records, and rollback evidence are in
> [`SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md`](SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md).

**Change window:** 2026-08-21 PDT / 2026-08-22 UTC

**Application source target:** `2470415280e8eda2638d62c5a9ad17ca2d7fe36a`

**Source merge:** [PR #384](https://github.com/Seckcey/8westit_webapp/pull/384)

**Live portal state during the database-only window:** `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`

**Application release:** deployed dark at `17b8fadf7eb1f468b7e9760aa32a488c36686b3e` through protected run
[`32556446765`](https://github.com/Seckcey/8westit_webapp/actions/runs/32556446765)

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
`2470415280e8eda2638d62c5a9ad17ca2d7fe36a` immediately before every database-only dispatch. The production
receiver's canonical marker stayed `641dd6b04da9f1f2d143ea844b1c0cdb9512d439` throughout that window and
later advanced to `17b8fadf7eb1f468b7e9760aa32a488c36686b3e` through the protected application release below.

The live SHA belongs to `origin/codex/production-installer-result-hotfix`. It contains eight already-live
Windows installer and RustDesk hotfix commits after merge base
`77d2c0ecf6f74d474aa83d649b27d57f1c7e7580`; those commit identities are not ancestors of current `main`.
An initial ancestry-only comparison found three patch-equivalent commits, five non-equivalent patches, and 11
textual conflicts in a dry branch merge. That established that merging the live branch would be unsafe, but it
did not establish that the deployed fixes were absent from the target tree.

A follow-on range and tree audit closed that question. Each live change has a deliberate reviewed mainline
counterpart:

| Live commit | Reviewed mainline counterpart | Evidence |
| --- | --- | --- |
| `68fa55a` | `6f7542a` in PR #369 | patch-equivalent bootstrap fix |
| `bc60e5c` | `ef848ac` in PR #369 | patch-equivalent payload pin |
| `60f0057` | `562a6f1` in PR #369 | current-proof remote gate, retained through later job-safety work |
| `a030790` | `fc94de1` in PR #374 | expanded RustDesk ownership and v3-readiness release |
| `f0126af` | `9a34270` in PR #378 | patch-equivalent empty-result initialization |
| `b45e577` | `2b1b002` in PR #379 | handoff fix plus disposable Windows integration proof |
| `79d18d5` | `4ce4c7a` in PR #381 | pre-cache diagnostics plus explicit stage tests |
| `641dd6b` | `2dadd92` in PR #383 | empty-residue recovery plus stronger ACL/product/process evidence |

At audited target `9baf068a4fefa6368447d2b7223d71bc066cad8a`, 13 of the 24 hotfix-touched paths are byte-identical to live.
Ten of the remaining 11 are tests and are excluded from the portal release. The only changed deployable overlap,
`public/api/jobs.php`, retains the platform/capability gate and adds the fail-closed Self-Healing v2 claim and
strict result-normalization contract. No installer-delivery, bootstrap, RustDesk, readiness, capability, agent,
heartbeat, requeue, deploy-page, or remote-page runtime file appears in the release delta.

Protected read-only audit
[`32555370118`](https://github.com/Seckcey/8westit_webapp/actions/runs/32555370118) then built the exact target
release as 34 changed files, zero deletions, planned the Mine-index migration with no database connection or
changes, proved the receiver state matches `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`, and returned `AUDIT OK`
for the live deployable baseline. The apparent hotfix-rollback blocker was therefore cleared without merging
the divergent live branch. That database-only checkpoint did not authorize portal deployment; the later
`17b8fad…` release was separately authorized and is recorded below.

PR #387 subsequently merged a bounded Windows installer-ticket expiry and RustDesk viewer-guidance fix. Main
push CI [`32556047632`](https://github.com/Seckcey/8westit_webapp/actions/runs/32556047632) passed. Because that
changed the release package after the first audit, protected read-only audit
[`32556337500`](https://github.com/Seckcey/8westit_webapp/actions/runs/32556337500) pinned exact target
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e` and repeated the proof. It built 39 changed deployable files, zero
deletions, and a 220-file baseline; release archive SHA-256
`87d59ac9c86cf2c8cd75c1dda5b26762444636fe048c3e4fe68e926261ca3c81`; migration archive SHA-256
`df57099709b45e3979d8744d912ef8e08ee625e918cdfa541e0dd345b0e31709`. The Mine-index migration remained
plan-only with no database connection or changes, `config.php` remained untouched, the receiver state still
matched `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`, and the audit returned `AUDIT OK`. This was the final refreshed
candidate proof before the separately authorized `17b8fad…` application release recorded below.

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

## Application release and what remains off

- The dark portal source from PR #384 and its feature chain is deployed. Before the stream, audit
  `32556411324` re-verified the full receipted chain tail without a database write; deploy `32556446765`
  idempotently re-verified the Mine index and released the application; post-audit `32556536097` proved a
  zero-delta accepted tree.
- **Superseded 2026-08-22:** the passive verifier is now installed every minute and the event runner cadence
  is corrected to every minute. See the
  [`Frankie canary record`](SELF_HEALING_V2_FRANKIE_CANARY_2026_08_22.md).
- **Superseded 2026-08-22:** one retained device-scoped policy/automation and one `healed` outcome now exist;
  their temporary assignment and automation are Off after the successful canary.
- No community script has been published, withdrawn, imported, or upgraded in production. The house tenant
  did explicitly import/link the built-in catalog; that is not a community sharing action.
- `script_community.publish_enabled`, `script_community.import_enabled`, and
  `script_community.upgrade_enabled` remain false.
- The named-device success canary passed on `8WV-FRANKIE`; no named-tenant sharing acceptance, client
  expansion, or fleet rollout has occurred.

## Next safe slices

The source-tree reconciliation, dark portal release, post-deploy audit, passive runtime installation, and
named-device success canary are complete. Self-Healing v2 next requires a safe deliberate-failure/duplicate/
circuit/kill-switch drill, then soak and explicitly named-client expansion approval. Script sharing next
requires a separately authorized named-tenant acceptance test and explicit decisions for each
publish/import/upgrade gate.
