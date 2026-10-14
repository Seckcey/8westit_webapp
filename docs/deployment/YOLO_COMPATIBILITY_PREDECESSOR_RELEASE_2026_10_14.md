# Portal preference compatibility predecessor — October 14, 2026

The compatible preference reader and writer are installed at
`dc726af40ef33d0ca1828619ccbe812b591f6b43`. This predecessor retains the legacy
preference API and approval behavior. It does not activate personal YOLO.

## Release evidence

| Gate | Verified result |
| --- | --- |
| Source | [PR #718](https://github.com/Seckcey/8westit_webapp/pull/718), reviewed head `2a9adbd358fab8a01e14226a0a17a78a734d2a0f`; normal squash merge `dc726af40ef33d0ca1828619ccbe812b591f6b43`, identical tree |
| Main CI | [38550685732](https://github.com/Seckcey/8westit_webapp/actions/runs/38550685732), success at the exact merged revision |
| Protected pre-audit | [38556419009](https://github.com/Seckcey/8westit_webapp/actions/runs/38556419009), success against the complete former live baseline `8ce15b43eed683b36b2cbbb06a9ae37348681247` |
| Protected deployment | [38556715828](https://github.com/Seckcey/8westit_webapp/actions/runs/38556715828), success; actual receipt `2026-10-14T11:28:25Z` / 04:28:25 Pacific; four changed files, zero deleted |
| Protected post-audit | [38557023824](https://github.com/Seckcey/8westit_webapp/actions/runs/38557023824), success at `11:30:53Z`, target and expected-current both `dc726af4` |
| Independent runtime check | All 466 regular files under `lib/`, `public/`, `resources/`, `cron/` matched exact target Git-blob SHA-256 values; zero missing, extra or changed files; current marker agrees |

The target was `ssh milepost-ec2`, application
`/srv/8west/apps/milepost/current`, with its `public/` DocumentRoot. Only the
existing manual protected workflow was used, with migration and recovery both
`none`. Its normal graceful Apache reload and HTTPS `/login.php` acceptance passed;
an independent public request also returned 200. No signed-in paired YOLO UI,
supplier, remote command or physical-device test was performed by this release.

## Complete deployable scope

The full former-live-to-target source gap was reviewed. Its four deployable paths
were:

- `lib/endpoint_execution_preferences.php`: compatible decoder.
- `lib/endpoint_terminal_service.php`: compatible writer, legacy GET/POST shapes.
- `lib/managed_customer.php` and `lib/managed_customer_operator.php`: previously
  reviewed merged R1 helper/operator source. Deployment did not invoke the held
  original-event PLAN/APPLY action or replay an event.

There was no schema, config, flag, cron, asset, installer or native payload change.
Generic job delivery/results and native execution enforcement were preserved.
Configuration stayed mode `640`, `mpdeploy:www-data`, SHA-256
`955c8bf2b33167d63d50b7a849310387378be94f57bce1c5e1e2847245562ce2`.

Before and after application, the preference table held one row, zero invalid JSON
and zero `yolo` keys. Job counts stayed done 4645, error 29, expired 12, queued 32,
running 1. Existing powershell job 4446 on agent 16 retained its unknown execution
outcome; it was not cancelled, replayed or declared dead.

## Backup and later feature boundary

The actual retained deployment backup is:

```text
/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261014T112824Z-dc726af40ef33d0ca1828619ccbe812b591f6b43.TRBbvX
```

Its four replaced files independently match the exact former `8ce15b43` Git
contents. `state.prev` records that former revision; `created.list` is empty.
The receiver completed its config, receipt, state and owned-lock checks normally.

This is a **legacy backup for the first predecessor installation**, valid for that
window while no future preference keys exist. It is not the compatible inverse
for later YOLO writes. Current installed `dc726af4` is the verified compatible
source floor. A later feature deployment must use that verified baseline and
retain its actual compatible writer/terminal backup while preserving the unchanged
compatible decoder. Confirm the actual source, data, baseline and backup then;
a synthetic archive or this earlier legacy backup cannot substitute for it.

[PR #717](https://github.com/Seckcey/8westit_webapp/pull/717) was reconciled onto
the merged predecessor at `7a7830634919be18e2ca2b47b725fb261b2364f5`.
[Exact-head CI 38553677551](https://github.com/Seckcey/8westit_webapp/actions/runs/38553677551)
passed, including the database suite. Actual pinned predecessor and feature tests,
109 historical assertions, 648 source-blob/hash rows and forward/inverse package
checks were reviewed. These establish source compatibility, not paired runtime
acceptance. Merge/default activation remains held for the separately owned
Safeharbor checkbox/proxy and coordinated forward/inverse acceptance. Preserve
saved false/true/null; never erase choices to accommodate an old reader or writer.

## Lock artifact reconciliation and ownership

An unexpected empty regular file occupied the receiver's directory-lock path.
Colonel located a completed historical file-flock probe at that exact path,
`exec-7351ddb8-0e31-4893-a81f-572efe24d739`, in turn
`01a12fad-4a2d-74b3-9d60-6460d1ea0e5b` of prior Colonel
`01a12734-3190-7763-83b9-1c3d495907c5`. That record proves inappropriate file-lock
use, but does not independently bind the current inode's creation time to the
command. The bounded reconciliation did not rely on age alone.

Under the agreed suite kernel flock, canonical nonsymlink paths, exact empty
root-owned `0644` inode 1326453 with link count 1 and recorded timestamps, and no
active holder were reverified. Only that object was renamed into the existing
external evidence directory:

```text
/srv/8west/apps/milepost/deploy-state/tool-backups/mp-deploy-lock-probe-20261014-01a137ca-inode1326453
```

Its inode, bytes, owner, permissions, birth and modification time were preserved;
rename changed ctime normally at `11:24:36.979184105Z`. No deletion, chmod, receiver
override or helper was introduced. The unchanged receiver subsequently acquired
and released its real directory/token lock during both audits and deployment.

Sergeant Milepost held actual suite WRITE FLOCK PID 1002161 through that bounded
window and released its own SSH custody normally. Fresh checks confirmed no suite
holder and no receiver lock by `11:31:29Z`. Safeharbor's retained release ownership
was not transferred. Native publication, physical acceptance, P6 protection,
identity, supplier and broader suite delivery gates remain separate.
