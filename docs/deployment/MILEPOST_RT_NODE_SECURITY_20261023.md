# Milepost RT Node security upgrade — October 23, 2026

Status: candidate preparation; production still runs Node 20.20.2. Release and
technical verification must be recorded separately from source/CI qualification.
Frankie owns post-release customer acceptance.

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

Required candidate evidence: exact image/runtime/source hashes, complete existing
RT suite, native SQLite persistence/reopen test, synthetic old-to-new-to-old
database compatibility, dependency audit, final diff/docs and normal exact-head
PR/default-branch CI. Qualification results are pending.

Before production, MP and the finite security release lead must agree the exact
candidate, executor, slot and existing RT release mutex. Retain the existing
accepted backup and immutable old image; do not take another pre-update backup.
Use the established image-load/Compose service route only after its current
configuration and recovery path are qualified. Never rebuild the stale host
tree, restart unrelated services, overwrite settings/data, change schema or
disconnect either declared network.

After publication, record actual runtime/source/dependency identities, both
networks, unchanged mounts/settings, bounded technical health, retained rollback,
authorized scoped post-update capture and resource cleanup. Customer acceptance
remains Frankie-owned; do not substitute an endpoint command campaign for these
engineering checks.
