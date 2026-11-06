# Private runtime isolation — renderer and release record (T-20261013-05)

**What this is:** a deterministic, offline renderer plus templates that turn one reviewed input file into
candidate configuration for a dedicated Milepost PHP runtime. The renderer alone is not an installed
configuration, a measured production identity, or evidence that Milepost is isolated. The renderer never
creates accounts, changes permissions, starts or reloads a service, edits cron, or deploys. Every
output carries `certified: false` and a list of unmet compatibility facts that only a separate,
owner-approved live acceptance can close.

**Removed on 2026-10-19.** The renderer (`tools/deploy/runtime-isolation/render.mjs`), its templates,
its guard tests (`tests/repo/runtime_isolation.test.js`) and the cold-window adapter in the old deploy
scripts were deleted together with the old deploy path. Milepost now ships with `bash deploy/deploy.sh`
([deploy/README.md](../../deploy/README.md)). The sections below that describe the renderer, its tests and
the cold window are a historical record; git history keeps the removed files.

## October 20, 2026: selector record installed in isolated mode

Westy desktop pairing was refused for every client with `cleanup_unavailable` because
`/etc/8west/php/runtime-identities.json` did not exist. It is now installed in isolated mode: `milepost`
is `eightwest-milepost` 1601:1601 and `safeharbor` is `eightwest-safeharbor` 1602:1602. `/etc/8west` is
mode `0750` with named `--x` entries for UIDs 33 and 1601-1605 and `other::---`. The format is described
under "Runtime identity selector" below. The desktop-cleanup side of the same change is in
[`WESTY_DESKTOP_CLEANUP_OPERATIONS.md`](../WESTY_DESKTOP_CLEANUP_OPERATIONS.md). Undo material, including
the previous `/etc/8west` ACL (`etc-8west.acl`), is in
`/srv/8west/apps/milepost/deploy-state/backups/desktop-cleanup-isolation-2026-10-20`.

## October 18, 18:22 Pacific: `241f569` attempt held; recovered on `09e5c2ad`

Frankie approved one Milepost-only release of main `241f569` through this route (selector `milepost`) and,
separately, the root-installation gate it needed. These facts are recorded for whatever deploy path replaces
this one:

- **Root inputs refreshed.** `/etc/8west/cold-window/profile.json` was written before the October 16 release
  changed the host. It was re-pinned to the live host on 2026-10-19 at 01:01 UTC (new SHA-256 `a2b91b75…`,
  39,259 bytes; the prior file is kept in the root-only `backups/` folder): `MP_COLD_CURRENT_CONTRACT` changed
  from `legacy` to `fpm`; all 11 cron files and the 16 drifted Apache closure files were re-pinned
  (`proxy_fcgi.load` added, the two unloaded `php8.3` files dropped; the `/etc/8west/php/apache-*.inc`
  includes lie outside the carrier's admissible closure roots); seven lock owner/mode pins were re-taken;
  `fpm` was limited to `8west-php-milepost.service` for this Milepost-only operation (see defect 3); and the
  Milepost recovery input points at `recovery/milepost/source-09e5c2ad.tar` (19,404,800 bytes, `21dd0790…`)
  with its `root-current-source-inverse-v1` sidecar (135,090 bytes, `4802e504…`), built from Git and matched
  against all 474 live leaves. The October 16 `source.tar` pair is untouched.
- **Entry.** The installed deploy receiver (`/srv/8west/apps/milepost/deploy/receiver.sh`) is the August 31
  version and has no `milepost-cold-deploy` literal, so the carrier's reviewed sudo entry
  (`cold-window enter milepost`) was invoked as `mpdeploy` with the artifact on stdin.
- **Result.** Operation `2ee808849fb2d240142f4ba72283349b` held after 68 seconds (receipt SHA-256 `90f9e70d…`)
  and was recovered as recorded in the [roadmap](../MILEPOST_PRODUCT_ROADMAP.md). Its slot, journal and receipt
  are kept, the used permit was moved to `backups/`, and `8west-cold-window@milepost.service` shows `failed`
  (its designed exit `2` after `release-custody`).

Carrier defects found (no fix was made here):

1. The first acceptance check is plain HTTP on the loopback acceptance listener. Milepost's login redirects
   HTTP to HTTPS (`301`), so this check can never pass for Milepost as configured.
2. The independent inverse quits the app's started PHP-FPM and never starts it again, so on an FPM-to-FPM
   release its own public check returns `503` and the operation holds with the app down.
3. The drain quits every master in `profile.fpm`, but apply starts only the permit apps' `start_units`, and the
   units are `Restart=on-failure`; a single-app operation leaves sibling runtimes stopped unless `fpm` is
   scoped to that app.
4. The root profile pins host state that every release changes (cron and Apache hashes, lock metadata, the
   current contract), so each later release needs a fresh root-installation step first.

## October 16, 19:07 Pacific: normal runtime accepted

ID corrected only existing stale producer role/configuration and fixed-receipt
metadata under stock locks. Both cleanup jobs then completed two natural
scheduled successes and reached `healthy=true` under the existing rule;
onboarding completed naturally with exit `0` and `Result=success`. No source
change or manual job run occurred, and correction callers/locks are closed.
Current receipt SHA-256 is `9ade6e3e29d31b70536dcea0c2e35340570a09ec9ea5074d7082e92f08f6b3e1`.
The initial failures below remain retained; the before capture had no prior
`Result`, so no pre-existing-failure claim is made. Runtime `09e5c2ad`, accepted
web routes, recovery inputs and canonical `UNKNOWN` are unchanged. Provider/
customer acceptance remains pending with Frankie; see the linked release addendum.

## October 16, 19:01 Pacific deployment snapshot: three failed producers

ID's final native receipt records all four private FPM runtimes active, all
application APPLY work complete, the manual Website current-link flip and its
twelve rows complete, and five real public HTTPS acceptance checks passing
with their expected markers at 18:59:05 Pacific. Both application commit
commands returned `0`; cron and the six prior timers were restored. Safeharbor's
report schedule is active with its new release/artifact/config binding and
unchanged original delivery evidence. Missed ticks were not replayed; no new
canary or report was sent. Original custody exited naturally; the same-owner
successor released all nineteen locks, its native caller exited `0` and was reaped, and final
custody closed at 19:01:05 Pacific.

Three resumed jobs returned exit `1`: `8west-desktop-cleanup@milepost.service`,
`8west-desktop-cleanup@safeharbor.service` and `8west-suite-onboarding.service`.
Cause and pre-existing-versus-regression status remain unqualified, with no
forced replay. The intended Website processor completed normally as UID/GID
`1605`; A91 attempt 1 remains `3 / base_mode`, while the separately authorized
attempt 2 returned `0 / worker_read=1`. There was no further private installer
invocation or investigation read/hash. Passing HTTPS routes do not establish healthy
background work or complete the overall release.

Milepost's committed runtime remains `09e5c2adbc5699c484bd8d2b20351fb9ef633b15`,
whose application and deployment-tool material equals merged main
`71335650da824d131928211adff015b75cbfc448`. [Main CI 38982557194](https://github.com/Seckcey/8westit_webapp/actions/runs/38982557194)
passed all twenty jobs. Do not call `71335650` the deployed runtime revision.

Frankie approved a one-release-only exception for the existing direct-root
canonical entry and Milepost `cold-prepare` / `cold-apply` / `cold-commit` adapter
route instead of the protected GitHub publication workflow. No such workflow
ran for this publication. The controller's `UNKNOWN` remains the recorded
controller result; the manual continuation is separate evidence and must not
be relabeled as a successful canonical controller run. The generic
cross-filesystem current-link flip defect remains a known follow-up, with no
fix or extra test cycle here. Website's private HTTP `301` is not a passing
result; its two real HTTPS routes passed `200` with markers. Frankie's
provider/customer acceptance remains pending and does not assign a new agent
test gate.

Final receipt: ID's `manual-forward-release.json`, operation
`fe6a424b14cc46c19f2d796b9d81aa3a`, SHA-256
`4e3dd4f740fe4245debfa8aa8225d6517c8ba55f539f2ef72cf8d3305f8b9392`.
The [PR #724 release closeout](https://github.com/Seckcey/8westit_webapp/pull/724#issuecomment-6228278589)
records the final native handoff.
The original journal/T0/deadline and canonical `UNKNOWN` are unchanged.
Accepted-source recovery archives, inverse metadata, ID's retained tree and
Website's root-protected same-filesystem `current.before` link are preserved.
No production inverse is claimed by these forward results.

The source contracts, candidate gates and failed guest evidence below are
historical to their stated stages. The renderer only ever emitted uncertified output;
runtime observations do not change that source contract.

## October 16 integration and release boundary

PR #724 head `09e5c2ad` passed all 14 selected Milepost CI jobs in run
`38868797337`. Its application and deployment-tool bytes equal reviewed source
`d95cd3c1`; the later MySQL fixture correction only copies the required runtime
identity helper. Joined guest run 123 remains **FAIL**, with two failures and
the reported summary `536/3/0/2` preserved. It is not a clean qualification:

- Website `/` is static, so the probe's absent on-demand PHP worker was expected;
  a later actual PHP request supplied positive private-UID evidence.
- ID's session file was `1603:1603 0600`; Secure-cookie behavior on the fixture's
  plain HTTP transport leaves the exact rejection unknown. Production uses the
  established HTTPS acceptance path.
- The mailbox unit failed `226/NAMESPACE` because a denied directory was absent.
  Before release, the actual owner must create that empty root-owned `0700`
  directory only if absent, preserving any existing path for its normal checks.

The release lead authorized ordinary source integration with existing CI,
documentation, review and branch rules. No new test campaign, helper or factory
execution is required. The procedures and tests below document existing source
contracts and evidence boundaries; they do not assign another qualification run.
Actual production package/runtime transition, compatible inverse and HTTPS
acceptance remain with ID's sole release sequence. The public package operation
must be terminal, dormant and reaped, with custody released, before private
cold-window entry. Milepost must not independently deploy these group/cache/
selector changes through the ordinary portal release path.

## The boundary it encodes

Different directory names under one shared web UID do not isolate apps. The candidate therefore
requires all of the following and refuses any input that contradicts them:

| Concern | Contract |
|---|---|
| Runtime identity | Dedicated `eightwest-milepost` user and private group with a non-root, non-overflow, non-frontend UID/GID; no supplementary groups. No sibling app may share its UID or GID. |
| Frontend | Apache (`www-data`) belongs to no app group. A `mod_php` frontend fails the boundary, because any PHP running as the web UID can reach every app socket. |
| Application code | `/srv/8west/apps/milepost/current` is `mpdeploy:eightwest-milepost`, directories `0750`, files `0640`: readable by the runtime, never writable by it, never owned by it, never world-readable. The DocumentRoot is exactly its `/public` child. |
| State outside code | Deploy state and backups stay at `/srv/8west/apps/milepost/deploy-state`, outside the application root. |
| Private directories | `/var/lib/8west-php/milepost` with `sessions/` and `tmp/` children, and `/var/cache/8west/milepost`, each `eightwest-milepost:eightwest-milepost 0700`. Never under `/tmp`, `/var/tmp`, `/dev/shm` or the code tree. |
| FPM socket | One Unix socket `/run/8west-php-milepost/fpm.sock`, `root:www-data 0660`, in a `root:www-data 0710` directory. No TCP listener and no listen ACL options (they override owner/group/mode). The socket group is never the app group or a sibling group, so neither app workers nor siblings can connect. |
| Handlers | Both `support.8westit.com` vhosts (80 and 443) route PHP only through this socket. Another root sent to this socket is refused; a static or proxy-only root gets PHP-source denial, not just a removed handler. |
| Cron/CLI | Every script in `portal/cron/` is either routed to `eightwest-milepost` or explicitly listed as unrouted with a reason (root controller, operator CLI, wrapper-only, retired, unverified). An unaccounted script is an error, not a silent gap. |
| Config and issuer reads | `config/config.php` is `mpdeploy:eightwest-milepost 0640`, outside the DocumentRoot, and never readable by the frontend group. The suite JWKS and revocation cache reads must be accounted for and stay **held** with the cache change. |

## Running it

Historical: the renderer was removed on 2026-10-19, so these commands no longer work.

```bash
node tools/deploy/runtime-isolation/render.mjs --input INPUT.json --check
node tools/deploy/runtime-isolation/render.mjs --input INPUT.json --output /some/new/directory
```

`--check` validates and prints a summary without writing. `--output` requires a **new** directory
outside this repository; an existing path is never overwritten or adopted. Exit `0` renders, `2` refuses
with every reason listed as `code: detail`, `64` is a usage error. The input must be a regular file (not
a symlink) and may not repeat a JSON key.

The input schema is closed (`eightwest-runtime-isolation-input-v1`): unknown keys, missing keys, wrong
types and out-of-contract values are refused. Order-insensitive lists are canonicalized, so an equivalent
input in a different order renders identical bytes, and every artifact carries the input digest. An
optional `observed` list holds a read-only metadata snapshot of the target host; any configured path that
traverses an observed symlink is refused, and every path without an observation is reported as unmeasured.

Outputs:

- `pool-milepost.conf` — a one-pool FPM master configuration with private session/upload/temp paths.
- `apache-milepost.conf` — an insert for the reviewed vhosts, not a complete vhost.
- `provision-private-dirs-milepost.sh` — **verify-only by default**. It refuses to create anything
  when the identity checks fail, never adopts or re-modes an existing path, and contains no service,
  package, account, ACL or permission-change command. Running it is a separate live step. See
  [Private-directory creation and its race](#private-directory-creation-and-its-race) for how
  `--apply-missing` creates absent private directories.
- Its `verify_code_tree` check covers **every** entry under the application root, not only the root:
  one filesystem (an entry on another device is a mismatch, because `find -xdev` would not descend it);
  only directories and regular files (no symlinks, FIFOs, sockets or devices); every entry owned by
  `mpdeploy` and grouped to `eightwest-milepost`; directories exactly `0750` and files exactly `0640`.
  It does **not** read extended ACLs and prints an `UNVERIFIED` line saying so, because the receiver's
  public-only frontend ACL contract is still open. A file that must be executed directly would break the
  `0640` contract.
- `cron-milepost.env` — an `/etc/cron.d` candidate with `TMPDIR` set to the private temp directory.
- `facts.json` and `manifest.json` — open facts and per-artifact digests.

## Private-directory creation and its race

The private directories form two trees: `/var/lib/8west-php/milepost` with `sessions/` and `tmp/`, and
`/var/cache/8west/milepost`. The renderer refuses any private directory that is neither a tree top
directly under a root ancestor nor a direct child of one. `--apply-missing` creates an absent tree in an
order the app UID cannot race:

1. Every ancestor up to `/` must be a physical, root-owned directory without group or other write. A
   symlinked, app-owned, group-writable or sticky world-writable ancestor such as `/tmp` refuses before
   anything is created.
2. The top is created `root:root 0700`, so only root can enter it.
3. Its children are created `eightwest-milepost 0700` inside it.
4. Only then is the top handed to `eightwest-milepost 0700` by a second `install -d` on the directory
   this run created.

If the top already exists app-owned, `--apply-missing` **refuses** to create a missing `sessions/` or
`tmp/`. The app UID could swap that path between the absence check and the creation, and no later check
can undo what root did to a swapped target. Create such a child by a reviewed per-path step while the
app identity is quiesced. A failed check after root-only creation leaves the top `root:root 0700` for
review, which fails closed.

Unsupported prerequisites, which the script does not enforce:

- no other root process, package script or mount changes these paths during the run;
- the app UID holds no capabilities (`CAP_DAC_OVERRIDE`, `CAP_FOWNER`, `CAP_CHOWN`) and has no
  root-equivalent helper.

Checks of paths that already exist under an app-owned directory are a point-in-time read only, because
the app can change its own tree afterwards.

## Open runtime facts (never closed by generation)

Each render lists these, plus input-specific ones (unverified siblings, unexamined handlers, unrouted
cron scripts, held config reads, unmeasured or mismatched paths):

- UID/GID values are prospective inputs, not measured identities.
- One root FPM master per app with empty `opcache.preload`/`opcache.file_cache`; separate opcache and
  PrivateTmp lifetimes must be proven on the target host.
- Crafted FastCGI requests (sibling `SCRIPT_FILENAME`, `PHP_VALUE`, `PHP_ADMIN_VALUE`) must prove that
  siblings and app workers cannot use the socket. A refused HTTP route is not an IPC test.
- `mod_php` can be disabled only after every vhost, alias, CLI and cron path has moved.
- The merged Apache configuration and real requests must be validated.
- Sessions migrate only with app-specific provenance or a bounded reauthentication.
- Pointing Milepost at its private cache is part of the held cache/config change.
- PHP-FPM reads `portal/public/.user.ini` (mod_php does not), so its migrated external-log value
  becomes effective under FPM and must be re-verified.
- `portal/lib/native_update.php` (root key owner) and the desktop-cleanup reader/runner take their
  identities only from the fixed selector record described below. The desktop-cleanup tmpfiles, mount
  and per-instance drop-ins are isolated cutover candidates. The `portal/cron` header comments still
  name `www-data`, and the live `/etc/cron.d/milepost` entries must be re-inventoried.
- Code ownership and frontend public-only ACLs belong to the protected receiver; that contract is a
  separate reviewed rollout gate.
- Metadata-preserving rollback must be rehearsed.
- The R2 cold window (`cold.first-transition`, `cold.fpm-process-control`, `cold.accepted-source-inverse`,
  `milepost.cold-receiver`, `milepost.cold-metadata-contract`) is described below; none of it is installed or
  exercised on the target.

## R2 cold window: first transition and every later FPM release

Historical: Milepost's side of the cold window lived in the old deploy scripts (`receiver.sh`,
`remote_apply.sh`, `lib.sh`), which were removed on 2026-10-19.

The Root-selected R2 contract replaces the earlier first-transition assumptions (universal zero work before
the first signal, an nft admission seal, a 120-second whole attempt, a new pre-update backup copy). The one
root carrier is ID's `deploy/cold_window.py`, installed by root as `/usr/local/libexec/8west/cold-window`.

- **Entry.** The forced-command key accepts the exact literals `milepost-cold-deploy` (release archive on
  stdin) and `milepost-cold-status`. `receiver.sh` handles them before it reads `lib.sh`, the deploy-owned
  `receiver.conf`, stdin, or creates a temp directory or cleanup trap, and only execs
  `sudo -n /usr/local/libexec/8west/cold-window enter|status milepost`. The carrier authenticates `mpdeploy`,
  binds the root permit (artifact digest/size, target, `expected_current`, the accepted current source, the
  selected metadata entries) and reports its terminal receipt. Client/SSH timeouts never stop it.
- **One operation.** 7200 seconds from the first host effect: 15 minutes to bind custody, adopt the
  maintenance generation and stop the cron dispatcher; 45 for the captured Apache generation, helpers and
  running scoped jobs to finish naturally; 90 for apply, candidate start, loopback acceptance, public
  reselection and commit; 90-120 reserved for the independent inverse; 120 is terminal EXPIRED. There is no
  extension, retry or reset, and a busy request at 45 minutes is a HOLD, never a kill.
- **Adoption and closure.** Two planned same-parent pidfd `USR1` reloads (each with a loaded-policy receipt),
  natural retirement of the finite captured set, one `WINCH`, full cgroup/listener closure. Cron receives one
  `TERM` to its dispatcher only; running jobs survive; skipped calendar ticks are recorded, never replayed.
- **MP adapter phases.** The carrier runs its root-installed copy of `remote_apply.sh` in fixed phases:
  `cold-prepare` (the ordinary archive, metadata, state, baseline and SNMP-pilot gates under the carrier's two
  token locks; writes the replace/create/delete plan; no mutation and no backup copy), `cold-apply` (after
  closure; touched leaves only, with the server-pinned target contract — fpm: `mpdeploy:eightwest-milepost`,
  0640 files, 0750 for Git 100755 and new directories; the baseline is compared under the CURRENT contract),
  `cold-commit` (receipt and state only after the carrier's acceptance) and `cold-inverse`. No cold phase
  reloads a runtime, runs the HTTPS probe, releases the carrier's locks or restores automatically on an error
  or signal.
- **Accepted current source inverse.** The carrier must pin the actual accepted CURRENT
  source tar and sidecar at execution. The historical `a0` preparation pinned
  `v2-mp-a0-current-source-inverse-20261015.tar` (19169280 bytes, `e9364bc2…`) and its
  `root-current-source-inverse-v1` sidecar (136513 bytes, `2a9b8133…`; source `a0c709ba…:portal`, tree
  `f8ff7fd2…`, scope `lib public resources cron`). It validates every member, joins each replaced/deleted
  leaf to the live baseline and records the exact prior owner/group/mode. `cold-apply` journals each leaf
  effect before it goes live (the installed dev/inode before the rename, a deletion before the removal).
  `cold-inverse` restores a leaf with its exact prior bytes and owner/group/mode, or removes a created leaf, only
  while it is still exactly that applied after-state: the target bytes, a regular single-link file with the
  target contract owner/group/mode and the journaled identity, or a deleted leaf still absent. A leaf the apply
  never reached keeps its verified prior state and is not rewritten. Any other later or foreign change is
  preserved and HOLDs (status 2). A directory `cold-apply` creates is journaled before it exists and, right
  after its creation, with its observed dev/inode, type, uid/gid and mode; `cold-inverse` removes it only while
  it is still exactly that directory, unchanged across a re-stat and empty. A replaced, drifted or non-empty
  directory, or one without its creation record, is preserved and HOLDs (status 2). Before any leaf or
  directory is decided or acted on, its parent chain must be physical (no symlinked component, and the parent
  canonically inside the portal root); under a moved ancestor replaced by a symlink each entry HOLDs (status 2)
  even when the leaf or directory behind it still matches, and the ancestor and everything under it stay
  untouched. It never rewrites a
  committed state. The archive covers source only:
  `tools/deploy/` and host control files outside it need their own exact selected inverse entry or recorded
  prior absence. That historical deployed marker was `a0`; `ae0` shared its portal
  tree but was never called deployed from source equality. These historical artifact
  pins cannot substitute for the current operation's verified running-source inverse.
- **Ordinary path.** `milepost-deploy`, `adopt`, migrations and the incident recovery refuse on a host with a
  dedicated Milepost FPM runtime (`8west-php-milepost.service`, `/etc/8west/php/milepost.conf`,
  `/run/8west-php-milepost`) or an unfinished cold-window operation; `remote_apply.sh` refuses any inherited
  cold value on its ordinary modes; the legacy backup/rollback behavior is unchanged everywhere else.

After acceptance, a separately identified post-update capture is an owner operation. Linux metadata,
actual root ownership and the installed carrier are later owner/finite-stage proof; the source scenarios
(`cold_adapter_*`, which ran on Linux CI from the renderer guard tests until their removal) used a private
non-root test root that stood in for the carrier. The old deploy library refused that test root for EUID 0,
so the test routed by identity (see Tests below).

## Runtime identity selector — installed in isolated mode on 2026-10-20

One fixed, non-secret host record, `/etc/8west/php/runtime-identities.json`, selects the PHP runtime
identities. Its schema is `8west-selected-runtime-identities-v1`, with root keys exactly `schema`/`apps`,
apps exactly `milepost`/`safeharbor`, and each app exactly `mode`/`user`/`group`/`uid`/`gid`. Both apps
have the same mode. Legacy is `www-data`/`www-data`/33/33 for both apps, even when the dedicated accounts
exist. Isolated is `eightwest-milepost`/`eightwest-safeharbor` with their actual resolved non-root, non-33
primary pairs, distinct from each other. Nothing is inferred from account, pool, key or file existence. An
absent, malformed or mixed record refuses and has no default.

- **Metadata.** The leaf is `root:root 0644`, base ACL only, one link, 1-4096 bytes. `/etc/8west/php` is
  `root:root 0755`, base ACL only. `/etc/8west` stays `root:root 0750`, with one added named `--x`
  traversal entry per selected UID (a single `user:33:--x` in legacy). Root may additionally install
  numeric named-user read/traverse entries (`r--`, `--x` or `r-x`); no write, named-group or default ACL
  is accepted. The inquiry-mail worker needs its own selected `--x` entry. ID records the exact full
  ACL and inverse. `/` and `/etc` are physical root-owned, non-group/other-writable, base-ACL-only
  ancestors. `portal/lib/private_runtime_identity.php` and `tools/deploy/desktop-cleanup/cleanup.py`
  read the leaf through one open descriptor, with full leaf identity checks before and after.
- **Parsing and accounts.** Both byte parsers reject duplicate decoded keys, including escaped-key
  duplicates, without consulting NSS. The selection entry separately validates both already-selected
  isolated fixed account primary UID/GID pairs and group GIDs. Account existence never selects a mode.
- **Ownership.** ID's carrier owns the record's installation, prior absence and inverse, together with
  its `php/` ancestor and the traversal entry. This source only consumes them. The record is installed
  before any reader of it; the inverse quiesces those readers before it removes the record.
- **Consumers.**
  - As root, `mp_native_release_key_bytes` accepts only the selected Milepost owner: staging exactly that
    owner, non-staging signing root or that owner. Without a usable record it accepts no owner.
    `tools/native-release/prepare-config.php` reaches this through its existing calls. There is no caller
    argument or test override. The non-root runtime path is unchanged.
  - The desktop-cleanup reader and runner require their own effective UID/GID to equal their selected
    pair and both receipt producer UID/GID pairs. They check legacy `0700`/`0600` receipts, or isolated exact peer ACLs (see
    [`WESTY_DESKTOP_CLEANUP_OPERATIONS.md`](../WESTY_DESKTOP_CLEANUP_OPERATIONS.md)).
- **Open gaps.**
  - Real Linux proof of the `getfacl -ncp -- /proc/self/fd/3` descriptor binding, the kernel ACL xattr
    writes and mount-time resolution of the `eightwest-milepost` uid/gid names.
  - Real UID/ACL/IPC/forward/inverse qualification of the joined route.
  - Joined qualification of Safeharbor's reader counterpart (source `1afb8a99`, [Safeharbor PR #238](https://github.com/Seckcey/8_west_helpdesk/pull/238), selected CI
    `38863119848` passed all nine jobs; this is component evidence, not the joined runtime result).
  - The directory ACL read relies on a trusted root namespace and a serialized carrier transition. It is
    not a directory-descriptor or malicious-root ABA proof.

The shared receipt parent is physical `root:root 0755`, base ACL only. Its and each job directory's
before/after checks retain physical identity, owner pair, type/mode/link count and exact ACL, not
directory size or timestamps changed by normal atomic receipt rotation. Regular read leaves retain
the full size/time and descriptor/current-name checks. The legacy PHP temporary-fixture seam does
not replace production's fixed-root ACL proof.

## SNMP controller runtime group — source ACK, not cutover readiness

**On this runtime-joined branch.** The six-path SNMP port below is applied here byte-identically to the
frozen runtime donor's port commit `b469fda9` (on donor `d0111e41`): this branch's six pre-images equaled
that commit's pre-images. The Milepost owner gave a **source-only** ACK for one coherent six-path port.
The SNMP controller's config, state and Stop checks require the dedicated `eightwest-milepost` group, with
no fallback to `www-data`, and are an unconditional, isolated-group-only cutover port:

- `portal/cron/snmp_health_pilot.php`, `portal/lib/snmp_health_pilot_stop.php` and
  `portal/tests/snmp_health_pilot_controller_test.php`: the C copy-ports, byte-identical to the source
  owner's isolated copies.
- `portal/lib/snmp_health_pilot.php`: the reader (`snmp_health_pilot_window_load`) and its doc comment,
  so the collector reads exactly what the controller writes.
- `tests/repo/snmp_foundation.test.js`: the matching ownership assertion.
- `docs/SNMP_HEALTH_PILOT_CONTROLLER.md`: the two ownership statements.

The exact-metadata checks, Stop, unknown-history handling, cross-deploy operation locks and
root-controller authority are otherwise unchanged. `portal/tests/snmp_health_pilot_test.php` uses
`gid 33` only in a same-metadata comparison fixture and stays as it is.

**This is not cutover readiness.** The live principal, config, state and Stop parent still use
`www-data`, and these checks fail closed. Shipped against that host, they would refuse the config,
refuse the window state and refuse the Stop-marker parent. So these hunks must **not** be merged into a
normal whole-portal release while any of those still use `www-data`. Before a coordinated cutover:

1. Finish or drain the existing pilot, or stop it, under its **original** runtime and metadata.
2. Preserve the Stop markers and operation locks.
3. Reconcile every writer and reader: the root controller, the collector, the Stop readers and config
   access.
4. Move the host group, the `/srv/8west/apps/milepost` parent and the existing state and config metadata
   in one reviewed step.
5. Rehearse a metadata-preserving rollback.
6. Verify under the dedicated synthetic or runtime identity.

A rendered group name or a passing source test does not prove any of these steps.

## Tests

Historical: until 2026-10-19, `node --test "tests/repo/*.test.js"` included the renderer guard. It covered malicious path, UID, socket,
owner and mode inputs; symlinks (observed and local) and broad roots; same-UID, sibling and frontend
exposure; immutable source (repository bytes unchanged, new output directory only, no output inside the
repository); deterministic and order-independent output; handler, cron and config omissions; the closed
schema and duplicate keys; and the CLI exit contract. These are source tests, not runtime evidence.

The `verify_code_tree` fixtures extract the rendered shell functions and run them with `bash` against
synthetic trees: one compliant tree, and negative trees with world-traversable, group-writable,
owner-only and setgid descendant directories, world-readable, group-writable and executable files, a
symlink and a FIFO. Foreign-group cases need a supplementary group, and foreign-owner and sibling-owned
cases need root; without those, the test prints a diagnostic and runs only the remaining cases. On
non-Linux hosts the whole fixture test is **skipped**. A skipped or partial run proves nothing about tree
metadata. The filesystem-boundary check and ACLs have no fixture.

The private-tree race fixtures also run the rendered shell functions. They intercept every
`/usr/bin/install` call and, immediately before it, act as the app UID through `setpriv` to swap each
target for a symlink to a root-owned sentinel directory. The cases are:

- a naive check-then-install control, which shows that the attack window and the hook are real;
- a fresh tree, where every swap must be blocked and the final metadata exact;
- a childless tree;
- verify mode, which creates nothing;
- an existing app-owned top, which must refuse and leave the planted symlink unfollowed;
- app-owned, sticky world-writable, group-writable and symlinked ancestors.

They run only as root on Linux with `setpriv`. Otherwise the test is **skipped**, which proves nothing
about the race.

Owner Linux checks, in a synthetic isolated environment with unique resources:

1. Run the rendered `provision-private-dirs-milepost.sh` in verify mode, then with `--apply-missing`,
   against synthetic accounts and an empty synthetic root. Confirm that it creates only absent private
   trees, and that it refuses existing mismatched or symlinked paths and a missing child under an
   existing app-owned top. Also run `bash -n` on it.
2. `php-fpm8.3 -t` against the rendered pool, then a dedicated master: the frontend user connects,
   `eightwest-milepost` workers and sibling UIDs cannot, including crafted FastCGI requests.
3. `apache2ctl -t` with the insert in a synthetic vhost; `.php` executes through FPM, files beside the
   DocumentRoot are denied, PHP source is never served from a static root.
4. (Removed with the renderer.) `node --test tests/repo/runtime_isolation.test.js` on Linux, once as an ordinary user with a
   supplementary group and once as root with util-linux `setpriv`, so that every metadata and
   private-tree race fixture runs. Then run the rendered
   `verify_code_tree` against a synthetic tree on a second mounted filesystem.
5. On the donor branch and this runtime-joined branch: `php portal/tests/snmp_health_pilot_controller_test.php` and
   `php portal/tests/snmp_health_pilot_test.php` for the six-path SNMP port.
6. (Removed with the old deploy path.) The `cold_adapter_*` scenarios of `tools/deploy/tests/run_scenarios.sh` on Linux (with PHP for the
   release metadata validator), then the exact-package finite guest stage for the real carrier.

Cold scenario lanes in step 4 (identity-aware; the EUID 0 refusal of `MP_COLD_TEST_ROOT` is unchanged):

| Lane | The four synthetic `cold_adapter_*` stand-ins | Root refusal check |
|---|---|---|
| non-Linux | skipped (proves nothing) | skipped |
| Linux, ordinary user | run as that user with its private 0700 test root; a `PASS (… enforced on Linux CI)` skip line FAILS the test | skipped (root lane only) |
| Linux, root | run NONROOT as uid 65534 (`nobody`) through `setpriv --reuid=65534 --regid=65534 --clear-groups`, with `TMPDIR=/tmp`; a missing `setpriv`, an unresolvable identity or a checkout that identity cannot read FAILS the test | `cold_adapter_root_refuses_test_root` runs as real root and must see "the cold test root is never honored for real root" |

Both Linux lanes prove the same synthetic apply/state/token/inverse/config/refusal behavior with a nonroot
carrier stand-in. Neither proves installed root ownership, ACLs, FPM process control or the 7200-second
operation; those stay with the finite guest stage and the owners.

## Provenance

The SNMP inputs are the source owner's isolated runtime copies recorded in the C runtime custody report
of October 13, 2026 (milepost-runtime checkout, base `054210ee`). Those three files, and the three
companion paths, have no intervening change on these lines between that base and the donor branch's base
(`da0c6ab4`). The renderer, templates, tests and this document were new for that task.

This cold-current-base branch (base `ae0b278c`, task run 19) starts the renderer, its four templates, the
renderer test and this document from the donor `d0111e41` bytes and adds only the R2 hunks: the explicit
`process_control_timeout = 0` warning in `app-pool.conf.tpl`, the uncertified R2 facts, their assertions and
the cold-window sections. `apache-site.conf.tpl`, `cron.env.tpl` and `provision-private-dirs.sh.tpl` are
retained unchanged donor leaves the renderer needs. A copied candidate is new proof, not the historical
accepted artifact.
