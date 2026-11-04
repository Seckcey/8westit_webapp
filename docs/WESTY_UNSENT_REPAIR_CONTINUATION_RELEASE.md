# Explicit unsent repair continuation release

This procedure adds a separately authorized successor to a repair proved never delivered. It does not retry the historical job or settle an UNKNOWN. The integration/release owner records the exact merged source SHA, tree, required CI, canonical file hashes, live source gap and selected SQL hashes in the release packet. Source qualification is not deployed or customer-device evidence.

## Source and schema boundary

The application change is confined to automation reservation, Westy repair/queue/continuation authority, the existing tenant ownership helper and delivery origin validation. No endpoint/native code, recipe body, execution timeout, capability default, configured cap or Safeharbor schema changes here.

The two committed migrations add `automation_runs.attempt_key`, `automation_runs.predecessor_run_id` and `westy_repair_attempts.attempt_key`. Empty keys preserve original identities. Unique keys admit one run per automation/alert/attempt, one attempt per workflow/key and one successor per predecessor. The self-reference and enforced UUID checks preserve valid lineage. Existing row values are not updated, backfilled or deleted. MySQL 8 commits each single-table ALTER independently; a multi-file invocation is not one DDL transaction.

The schema classifier checks the new columns, their types/defaults/collation, every relevant index part and flag, enforced CHECK expressions, the self-reference and transactional table engines. It uses only metadata SELECTs. The CLI opens a read-only transaction, returns its classification and rolls back; it does not evaluate eligibility, contact Safeharbor, apply SQL, create a dump or invoke the publisher.

```sh
php tools/deploy/westy_unsent_repair_schema.php --portal-root /srv/8west/apps/milepost/current
```

Run the reviewed candidate helper from a separately verified source copy before publication; it need not be installed in the live application. Do not substitute `deploy.sh --check`: that command stages files, takes the host lock and writes deployment state/logs.

| Exact classifier result | Files for one established publisher invocation |
| --- | --- |
| `original` | Runs file, then attempts file, with both `--migrate` options in **one** invocation |
| `runs_only` | Only the attempts file; do not repeat the runs ALTER |
| `complete` | Source-only deployment; no `--migrate` option |
| `unexpected` or classifier unavailable | Hold the schema operation and reconcile the observed shape; never guess, skip errors or retry duplicate columns |

For an `original` schema, the owner-selected merged commit is passed to the normal publisher:

```sh
bash deploy/deploy.sh EXACT_MERGED_SHA \
  --migrate portal/db/migrations/2026-11-04_westy_unsent_repair_runs.sql \
  --migrate portal/db/migrations/2026-11-04_westy_unsent_repair_attempts.sql
```

The SHA is the publisher's positional commit argument. Verify the exact release SHA before execution. The same file-selection rules apply after interruption or a preapplied schema. Classify again under the agreed schema-writer exclusion immediately before application and afterward. Retain the original failed operation, dump and SQL identities. A complete repeat requires no ALTER; never make a failed migration look successful by discarding an error.

## Protected operator and recovery footprint

Use the existing publisher, its host-wide `/run/lock/8west-deploy.lock`, current app owner and established writer shutdown/drain. Its `pause_jobs`, maintenance marker, runtime stop and bounded job drain precede SQL. Account separately for other entry points that can write the two tables; confirm the agreed schema writer and absence of a competing release. A free lock alone is not proof that all relevant writers have stopped. Do not add a new ad hoc MySQL writer or force a worker tick.

Both migrations in one invocation share one source backup, one database dump and one retention/prune pass. With `STATE_DIR=/srv/8west/apps/milepost/deploy-state`, the exact new directory is selected at execution as:

```text
/srv/8west/apps/milepost/deploy-state/backups/<UTC timestamp>-<from SHA first 12>-to-<to SHA first 12>/
```

The root publisher creates backup directories with mode `0700`. Its inherited `umask 077` makes new `files.tar`, manifests and `database.sql.gz` private (`0600` absent later external changes). Verify actual ownership/modes in the operation receipt. The source archive retains changed/deleted files, ownership, modes and ACLs. The database command is `mysqldump --single-transaction --quick --routines --triggers --events <configured database> | gzip -c`: it is a **full application database recovery copy**, including sensitive data and stored routines/triggers/events, not a two-table metadata export. Keep it on the protected host; no endpoint capture, raw stream export or downloaded customer copy is part of this work.

The stock database capacity check requires available bytes to exceed `SUM(data_length + index_length)` for that database. It does not prove the full peak footprint or a recovery reserve. Before execution, the owner records current free space, full-database size, sizes of these two tables, source/stage/backup overlap, MySQL ALTER temporary-space allowance and the retained recovery reserve. Hold if the concrete peak plus agreed reserve cannot fit. Do not create another dump merely to investigate an uncertain earlier run; inspect its durable state first.

After a successful changing deployment, the unchanged publisher sorts backup directories matching `*-to-*` and deletes all but the newest ten. The owner must record the exact pre-operation directory inventory and resulting prune set, including whether an existing recovery artifact would be affected. Source-only publication can also enter this retention path. Preserve separately frozen recovery material and any incompatible retention hold; do not bypass one by changing the publisher or renaming unrelated backups. The explicit release authority must cover this concrete recovery-copy and retention footprint. The coding worker does not execute it.

The dump is retained recovery material, **not permission to restore the full database over later live writes**. No automatic database restore or schema inverse is performed by this PR. A database restore requires a separately assessed recovery window, current-writer accounting and a specific recovery decision. Never restore over appended successor history to make an old runtime appear compatible.

## Before the first successor

Keep the intended repair recipe off until the new source, complete schema, health, rollback/containment target and source hashes are verified. Record the exact qualified successor-aware source as the stable containment codepoint before allowing any new continuation. No current assignee grant, action approval, job or alert is created by deployment.

The historical predecessor continues to count toward both cooldown and daily limits. Fresh status at dispatch supplies the actual decision time. Neither a projected cooldown expiry nor an old approval is authority. Current tenant-hourly/circuit caps, exact material, sponsor, customer/device ownership, Stop and explicit Deny remain effective. The existing Safeharbor assignee grant and a fresh exact queue action approval are required; the latter is consumed only with the successful new reservation.

## Rollback and containment

Before any repair continuation intent or successor exists, the prior source can be restored while retaining the additive schema and empty-key defaults. Under excluded writers, verify there are no nonempty attempt keys or predecessor references in either table and no accepted/pending repair continuation association. Do not infer this from a row count taken before writers stopped. The synthetic fixture proves the two-table schema inverse preserves all original fields **only before any successor**; it is not an authorized production inverse command.

Once a successor intent or identity exists, an older single-attempt runtime is not an acceptable rollback. Retain the complete schema, exact qualified successor-aware codepoint and all old/new rows. Contain the affected repair using its existing recipe-off control and current Stop/handoff paths, then forward-repair on compatible source. The fixture proves that recipe-off prevents the new job's delivery and reconciles only the new attempt, preserving both identities and every original record. Account for any actual delivered/unknown work before changing runtime state.

The publisher's automatic file rollback leaves any applied SQL in place. Before allowing the first successor, make that recovery target compatible, or use the verified compatible codepoint with the affected recipe off. Never allow a generic `--rollback` to select an old single-attempt release after successor activation. Retain all predecessor and successor jobs, receipts, approvals, sessions, queues, workflow archives and attempts; no deletion, rebind, counter refund or timestamp reset is recovery.

## Qualification and evidence limits

`portal/tests/westy_repair_continuation_mysql_test.php` exercises real MySQL migrations, the read-only CLI, exact original/partial/complete/drifted classification, altered unique-index semantics, pre-successor inverse, current assignee grant, new session/queue, fresh action approval, atomic reservation rollback, duplicate connections and actual delivery authorization. It checks unchanged predecessor values, ordinary limits, lineage/material changes, Stop, Deny, competing ownership and compatible containment. Existing queue, execution, workflow, tenancy, browser and repository checks remain required at the final source head.

Tests use synthetic data, transport and presence on an isolated Coastline task stack, cleaned up after use. They do not qualify a native SYSTEM command, endpoint installation, signed-in customer behavior or sustained repair recovery. Record production source, complete schema, normal worker behavior, current grant/action approval, actual delivery/result and sustained observation as separate evidence when the release owner executes the authorized pilot.
