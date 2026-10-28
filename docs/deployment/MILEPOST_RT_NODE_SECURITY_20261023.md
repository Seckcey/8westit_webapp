# Milepost RT Node security upgrade — October 23, 2026

Status: **published and technically verified** on October 23, 2026 at 20:15 Pacific
(2026-10-24 03:15 UTC). Production runs Node 24.22.1 LTS. Source/CI, running
runtime, recovery/capture and customer acceptance are separate evidence tiers.
**Frankie customer acceptance: Not tested.**

## Reason and bounded change

The [October 21 Node advisory](https://nodejs.org/en/blog/vulnerability/october-2026-security-releases)
publishes patched supported releases, including
[Node 24.22.1 LTS](https://nodejs.org/en/blog/release/v24.22.1/).
Node 20 is unsupported. Individual Node 26-only defects are not evidence of a
reachable Node 20 vulnerability. The upgrade replaces the unsupported runtime;
no exploitation or compromise has been established.

Both Docker stages use Node 24.22.1 Alpine. Production installs the committed
lock with `npm ci`. The necessary native dependency change is `better-sqlite3`
11.10.0 to exactly 12.11.1. Node 24 support began in
[12.0.0](https://github.com/WiseLibs/better-sqlite3/releases/tag/v12.0.0), but that
release still bundles SQLite 3.49.2. The qualified 12.x target bundles
[SQLite 3.53.2](https://github.com/WiseLibs/better-sqlite3/blob/v12.11.1/deps/sqlite3/sqlite3.h),
including intervening [SQLite correctness and memory-safety fixes](https://sqlite.org/changes.html).
This is not a claim that untrusted SQL or a particular SQLite CVE is reachable
through RT's fixed prepared queries. The chosen package is available in the
registry and explicitly supports Node 24; no 13.x/N-API migration is included.
A native database-open build
check prevents npm's optional dependency handling from silently removing the
active cache. The lock resolves `ws` 8.22.0, preserving the observed running
version instead of regressing to the old Git lock's 8.21.0.

No application JavaScript, wire protocol, tenant/HMAC/idempotency logic, SQLite
schema, portal, endpoint agent, credentials, settings or network topology changes
are included. HTTPS polling remains additive and unchanged.

## Read-only production reconciliation

The existing strict-known-host SSH alias `app-relay` resolves to
`ubuntu@3.101.1.156`; the authenticated hostname is `app-relay-aws`. The old
Linode address and older copied-source instructions are historical.

Observed before engineering:

| Item | Actual value |
| --- | --- |
| Container | `milepost-rt`, ID `dd84dd014326b175e5af160eb2409bdf8d59b73b53b5233f9814fc6c8dfa6c70` |
| Immutable image | `sha256:3c2bf0efe4d4139fa5302d9f40a0372308bb232ba488f6ab6cfd85bdda026132` |
| Retained image tag | `milepost-rt:2b71fb06702f3898311527c0dfec7f4c98eea428` |
| Actual runtime | Node `v20.20.2`, `ws` `8.22.0`, `better-sqlite3` `11.10.0`; SQLite configured |
| Compose | `/opt/milepost/realtime/docker-compose.aws.json`, sole service `milepost-rt`, image-only `realtime-milepost-rt` |
| Persistent data | `/opt/milepost/realtime/backend/data` bind-mounted at `/app/data` |
| Networks | `realtime_default` and `8westbio-lots_default` |
| Listener | `127.0.0.1:8090:8090` |
| Process | user `node`, restart `unless-stopped`; healthy |

Every regular file in `/app/src` was enumerated: exactly the twelve Git
`realtime/backend/src/*.js` files, with no extra source files. All twelve and
`/app/package.json` equal Git `5745bbb766b098a74232925a9abdeb4234802e94`
after **only CRLF-to-LF normalization**. Raw image hashes differ; this is code
equivalence, not byte equality. The historical image has no OCI source/revision
label, so its original build commit remains unknown; its tag alone does not
establish that commit.

The host's copied `connection.js`, `hub.js`, `liveStore.js` and `server.js`
differ from that Git source. **Do not build from the existing host copy.** Use
the full reconciled Git backend, without copying its sample settings or data
over production. The live installed graph also has build helper `node-abi`
3.98.0 versus the old Git lock's 3.92.0; account for the final locked graph in
qualification rather than assuming the historical `npm install` was reproducible.

## Qualification and release gates

Container engineering runs only on verified `coastline` with task-owned source,
images, containers and synthetic SQLite files under the existing canonical
`/home/seckcey/.local/8west-validation/heavy.lock`. Keep the persistent lock inode
and release only this task's resources. The obsolete `/tmp` test-lock path must
not be recreated.

Coastline qualification on 2026-10-24 02:37:55–02:38:32 UTC (October 23 Pacific):

| Check | Result |
| --- | --- |
| Complete RT suite in the production image | 89 passed, zero failed/skipped; `MILEPOST_RT_REQUIRE_SQLITE=1` |
| Native persistence/reopen | Metrics and unacknowledged outbox persisted; cleared results stayed cleared; integrity check passed |
| Synthetic upgrade/recovery | Node 20.20.2 / module 11.10.0 / SQLite 3.49.2 → Node 24.22.1 / module 12.11.1 / SQLite 3.53.2 → old runtime; metrics/outbox read/write/reopen passed |
| Image package audit | Zero reported vulnerabilities; no overrides or ignored findings |
| Actual runtime | Node 24.22.1, OpenSSL 3.5.9, ABI 137, `ws` 8.22.0, module 12.11.1, SQLite 3.53.2 |
| Image source binding | All twelve source files and package manifest byte-identical to raw Git `75c5c69cfe768453869488d7a76b674b33b5674e` |

The source packet used raw Git blobs, not Windows worktree line conversion.
Qualified and published image: `milepost-rt:security-20261023-75c5c69c`, image ID
`sha256:bc86b6ea7f1ec8eec22d6ad65666195a1d97bd619e877a11418ef6ea23272817`.
Its Docker export archive is 66,721,792 bytes, SHA-256
`242e9540e56185401742d8e5020be3961670046bb16daa8a297b19d37727da68`.
The archive config digest is
`sha256:a9e5dbf822c717a2b01ad3765ba9c7ffc7050dcaa0822f1cfd0c9a49fb9cb71e`.
All eight image layer diff IDs were compared after loading on AWS; the image
manifest/index ID and config digest are distinct identities.
Source/qualification logs and per-file manifests are retained by worker
`01a16bb1-3532-7541-b5dc-2da3e5fe21bd`. All task test containers and lock FDs
were released. [PR #756](https://github.com/Seckcey/8westit_webapp/pull/756)
merged normally at `d27d7ecf2d703d12568f4aa2b019baa3222ad17b`.
All five required checks passed on final PR head `fb11294400245992047ee4f205c1d7f8b5e2dadb`
([run 40055176860](https://github.com/Seckcey/8westit_webapp/actions/runs/40055176860))
and on the exact merge commit
([main run 40056244651](https://github.com/Seckcey/8westit_webapp/actions/runs/40056244651)).
Every RT build/package/lock/source/test file at that merge equals qualified
`75c5c69c`; the image's OCI source label remains that actual build source.

Before production, MP and the finite security release lead must agree the exact
candidate, executor, slot and existing RT release mutex. The observed existing
mutex is `/run/lock/milepost-rt-release.lock`, regular empty root-owned mode 0644,
device/inode `30:6`; revalidate and acquire its existing inode at the window.
Retain the existing
accepted backup and immutable old image; do not take another pre-update backup.
Use the established image-load/Compose service route only after its current
configuration and recovery path are qualified: load the verified candidate,
retag its exact ID as `realtime-milepost-rt:latest`, then use the existing project
`realtime` and `docker-compose.aws.json` with
`up -d --no-build --pull never --no-deps --force-recreate milepost-rt`.
Rollback uses the same service-only carrier after retagging the retained old
immutable image. Never rebuild the stale host
tree, restart unrelated services, overwrite settings/data, change schema or
disconnect either declared network.

## Actual publication and technical readback

The accepted batch lead granted the finite app-relay slot to the same worker,
after MP review and green main CI. The operator verified the current host, local
Docker daemon, all thirteen normalized predecessor source files, retained image,
healthy local/public routes and an empty result outbox. The existing lock was
opened without creation and held by root bash PID 2421965, FD 41, from
03:11:54 UTC through final capture/readbacks/cleanup. Kernel FD evidence showed
the exclusive advisory lock on the same `30:6` inode.

The verified archive was loaded and the exact image retagged. The existing
Compose service-only command completed with native exit 0 in 1.2 seconds at
03:15:12 UTC. No host source was rebuilt or overwritten.

| Actual readback | Result |
| --- | --- |
| New container | `722cdabce640710fc1893e69c56a605dc92bd4db4b8ce4f07b7f7735d9e7a5f8`, started `2026-10-24T03:15:13.768591958Z` |
| Image/config/layers | Exact published identities above; all eight layer diff IDs match the qualified archive |
| Executable/dependencies | Node 24.22.1, OpenSSL 3.5.9, `ws` 8.22.0, native module 12.11.1, SQLite 3.53.2 |
| Source | All twelve `/app/src` files and package manifest byte-identical to raw Git `75c5c69c` |
| Persistent state | Native SQLite enabled, integrity `ok`, result outbox count 0; existing data bind retained |
| Local/public HTTPS health | HTTP 200, `ok:true`, `portal_reachable:true`, five connections, including at 416 seconds uptime |
| Startup logs | SQLite cache enabled; zero errors, zero warnings |
| Preserved resources | Both declared networks, data mount, loopback mapping, all eighteen service settings and Compose hash unchanged; `/hbbr`, `/hbbs` and `/npm` container IDs/images unchanged |
| Rollback | Old immutable `3c2bf0…` and its retained tag still present; no rollback used |

The host's copied source remains historical/stale. Future releases must keep the
image-only route or independently reconcile an exact full Git source packet.
No portal/agent release, flag/key/credential change, migration, endpoint command
or provider/customer acceptance action was performed.

## Scoped post-update capture and custody release

No new pre-update backup was taken. The existing accepted backup and immutable
predecessor image remain available. After successful publication, the installed
[`Database.backup()` API](https://github.com/WiseLibs/better-sqlite3/blob/v12.11.1/docs/api.md#backupdestination-options---promise)
opened the configured source read-only and created one exclusively named mode-0600
temporary copy in the existing data bind. The completed copy had 14 pages,
57,344 bytes, 18 cached metrics rows, zero result rows and SQLite integrity `ok`.

Retained post-update archive:

- Path on app-relay: `/var/backups/milepost-rt-security-20261023-01a16bb1/post-update.tar.gz`
- Owner/mode: root:root 0600, physical root-owned parent 0700.
- Size: 66,413,795 bytes.
- SHA-256: `40a9e4f2453780c42f5f09148ac31d55f8b77cbe9fd3516ba9afec2ed7fe5b72`.
- Contents: consistent SQLite copy, unchanged AWS Compose, qualified image
  export and nonsecret source/runtime identity metadata. Private settings/data
  were never printed or downloaded.
- Readback: gzip integrity, exact four-member list, and each archived
  SQLite/config/image/identity hash matched its input; SQLite copy integrity passed.

Only the literal temporary database, its two sidecars and the three uploaded
task staging files/directory were removed. Original data and Compose were not
changed. No new backup helper/framework/timer was installed.

FD 41 was unlocked with native exit 0 and closed at 03:22:34 UTC. The canonical
lock remained `30:6`, root:root 0644, one link, empty. SSH session 78411 exited
0 and was reaped. An independent read confirmed PID 2421965 gone and a fresh
nonblocking probe returned 0 without replacing the lock. The complete safe
receipt is `production-final-receipt.json` in the worker's retained `rt-security`
artifact directory; the private server receipt is `runtime-release-receipt.json`
beside the archive. The publication window is released; this documentation
closeout requires no additional runtime step. Frankie acceptance remains
**Not tested**.
