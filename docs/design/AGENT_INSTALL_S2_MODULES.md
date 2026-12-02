# S2: agent module fetcher (agent release N)

Slice 2 of the [install overhaul](AGENT_INSTALL_OVERHAUL_SLICES.md). Highest review weight: the
SYSTEM service downloads executables it will later run. Line numbers below are from fc6ec8d2.
Status: **final for build** (2026-12-01). The five questions the first draft left open are settled
in section 4.9.

## 1. What it is for

Today the MSI carries `codex.exe` (327 MB) and `cua-driver.exe` (35 MB) and installs them to
`C:\Program Files\8 West IT\Agent\Runtime\` and `...\Cua\`. S2 teaches the agent to keep those two
runtimes in a **module folder** it fills itself, so that release N+1 can ship without them. N still
bundles both: after S2 nothing gets smaller yet, and nothing is lost if the fetcher fails.

N is agent **1.28.0** with Companion **0.1.22**.

## 2. The trust decision

**A module is trusted only if its SHA-256 and size equal constants compiled into the signed agent
and Companion binaries.** That is the rule the runtimes already follow (`CodexExecutionRuntime.cs:23`,
`CuaMcpClient.cs:22`); S2 keeps it and does not add a weaker one.

- The server never tells an agent what to run. It only serves bytes the agent asks for by hash.
- A compromised portal, a hostile network or a tampered download can at worst waste bandwidth: the
  file fails the compiled-in hash and is never executed.
- There is no downgrade: one agent build accepts exactly one build of each runtime.
- Cost, accepted: a runtime update is still an agent release, as it is today. What changes is that
  an agent release whose runtime pins did not change downloads nothing but the 26 MB core MSI.

**This holds for modules, not for agent updates.** The update path is unchanged by S2 and still
trusts the portal more than that: the legacy single-MSI path runs an MSI on a hash the portal
supplies with no signature check, and the package path takes its expected signer from the
directive it verifies. The independent review of S2 raised both. They are closed by the
compiled-in signer pin (approved for S7; the lead recommends doing it in S6 with the updater
rework), not by this slice.

Authenticode is not added for the runtimes: with an exact hash pin it adds failure modes
(revocation lookups from SYSTEM) and no protection.

## 3. Scope

In:
1. Agent: module store, fetcher, adoption of the bundled copy, runtime resolution from the store
   first, heartbeat module state, capability `modules_v1`, validation of the v2 `core` update
   directive, prefetch for a pending update, cleanup of unused versions, uninstall cleanup.
2. Portal: module download endpoint with `Range` and limits; heartbeat stores module state; device
   page shows it; capability registry; drift check covers the module files.
3. One additive migration: `agents.modules_json`.
4. A product-check job on a GitHub Windows runner (section 7.1).

Out:
- The core MSI and the v2 catalog themselves (S3, S4). S2 only teaches agent N to accept them.
- Any change to how the runtimes are launched, their arguments, environment or sandboxing.
- The terminal's 2-second poll (12.3 M POSTs in 14 days). Slowing it changes the 15-second
  presence rule the portal uses for "terminal available", so it is its own slice, **S2b**.
- RustDesk: it ships inside the MSI in every layout.

## 4. Design

### 4.1 Module identity (compiled in, one source of truth)

One new shared source file in `agent/EndpointRuntime/` (compiled into both the service and the
Companion) declares the closed set:

| Name | File | Version | Size | SHA-256 | Bundled path |
|---|---|---|---|---|---|
| `execution` | `codex.exe` | 0.160.1 | 326,875,440 | existing const | `Runtime\codex.exe` |
| `computer_use` | `cua-driver.exe` | 0.34.0 | 35,312,976 | existing const | `Cua\cua-driver.exe` |

`CodexExecutionRuntime` and `CuaMcpClient` read their pins from this table; the duplicated
literals go, but the existing member names stay (4.9, decision 5). A build test fails if the table
disagrees with `agent/EndpointRuntime/runtime.json` or `agent/CuaRuntime/runtime.json`.

### 4.2 Module store

`C:\Program Files\8 West IT\Agent\modules\<name>\<version>\<file>`, derived from the service's own
base directory (not a new hard-coded path). Program Files is deliberate: executables there are
writable only by SYSTEM, Administrators and TrustedInstaller, readable and executable by users
(the Companion runs the runtimes as the signed-in user), and allowed by default AppLocker rules.

- Only the service creates or writes the store. The Companion only reads it.
- **Store check.** Before every write, before adoption and before reporting `ready`, the service
  checks every level from the install folder down to `modules\<name>\<version>`:
  - no reparse point at any level, and the module file itself is a regular file;
  - owner is SYSTEM, Administrators or TrustedInstaller;
  - no allow ACE for any other principal that grants write, append, delete, delete-child, change
    permissions or take ownership (generic rights included);
  - the version folder holds nothing but `<file>` and `<file>.part`. A runtime loads DLLs from its
    own folder first, so a stray file next to it is treated like a wrong ACL.

  A failed check is state `blocked` (error `store_acl`, or `store_content` for a stray file).
  Nothing is written, adopted or reported `ready` while the check fails. The check runs again on
  the next cycle, so a repaired folder recovers by itself.
- **The promotion rule:** a file gets its final name only if its content was verified (size, then
  SHA-256) while no one could write to it. Downloads and copies go to `<file>.part` in the same
  folder, are verified there through a handle that denies writers, and are promoted with one
  rename. Nothing is ever executed from a `.part` file. Resolution (4.4) verifies again under a
  lock before every launch, so a wrong file can never run even if this rule were broken.
- Versions kept: the build's own pins and the pins of a pending update (4.6). Everything else under
  `modules\` is deleted at service start, before the terminal peer starts (the peer holds the
  runtime and its folders open for as long as it runs).
- **Deleting never follows a link.** Cleanup removes a reparse point as the link it is and never
  walks into it. It deletes only inside the store root, with containment asserted on every path.
- Uninstall removes the whole `modules` tree; a major upgrade does not (4.9, decision 1).

### 4.3 Fetcher

Runs in the service on the same pattern as RustDesk provisioning (`Worker.cs:883`,
`QueueRustDeskProvisioningIfDue`): only after the core is healthy (first good heartbeat), on its
own background thread at below-normal priority, one module at a time, with persisted state and
back-off in `AgentState`.

Order on a first start (Frank's decision): heartbeat, then RustDesk, then modules. The fetcher
starts once the first RustDesk provisioning attempt of this service run has ended in any outcome
(ready, failed, deferred, not due), or five minutes after the first good heartbeat, whichever comes
first. A stuck or blocked RustDesk install therefore cannot hold the modules back for long.

For each module the build needs, in order `execution`, `computer_use`:
1. Already in the store with the right size and hash: `ready`.
2. **Adopt** (no network), when the bundled file exists:
   - open the bundled file denying writers, refuse a reparse point, check size then SHA-256 against
     the pin, and keep that handle open;
   - create a **hard link** from the store's final name to it (4.9, decision 2). This is the one
     case where a file gets its final name without passing through `.part`: the link is the very
     file just verified, still write-locked. (A link cannot be renamed while the terminal peer
     holds the bundled file open, which is why it is not created as `.part` first.) Then open the
     store path, confirm it is the same file (volume serial and file index equal the held
     handle's) and not a reparse point; anything else deletes the link and fails with `io`;
   - if the link cannot be created (another volume, a file system without hard links, a refusal):
     **copy** from the held handle to `.part`, verify, promote. The copy needs the free space of
     step 3; without it the state is `failed` / `disk_space` and the runtime keeps running from
     the bundled copy.
3. **Fetch:** `GET <PortalUrl>/api/agent_module.php?name=<name>&sha256=<pin>` with the agent's
   Bearer token. The URL is built by the agent from its own configuration; no URL comes from the
   server. No redirects (a 3xx is an error, as in `Updater.cs:159`). TLS 1.2 or later.
   - The request: `https` only (the scheme of the agent's own portal setting is checked, as
     `UpdateGuards.IsAllowedUpdateUrl` does), no automatic decompression, a response with a
     `Content-Encoding` is refused, 120-second read timeout. Error bodies and the token are never
     logged.
   - Resume: a `.part` that is a regular file shorter than the pinned size is continued with
     `Range: bytes=<len>-`. The answer must be `206` with exactly
     `Content-Range: bytes <len>-<size-1>/<size>` and a `Content-Length` equal to the rest. A `200`
     truncates and starts from zero. Anything else, a `.part` that is a reparse point, or a `.part`
     at or over the pinned size, deletes `.part` and fails with `range`.
   - A full response (`200`) must carry a `Content-Length` equal to the pinned size.
   - Never write past the pinned size: one byte too many ends the stream with `size_mismatch`.
   - Free space: require the remaining bytes plus 500 MB before starting, else `failed` /
     `disk_space`. A write that fails because the disk is full deletes `.part`, so a full disk is
     never made worse.
   - After the last byte: size, then SHA-256 through a handle that denies writers. A mismatch
     deletes `.part` (`size_mismatch` or `hash_mismatch`); a file that failed is never resumed.
4. Back-off, persisted, so a restart does not hammer the portal:
   - `network`, `http`, `io`, `range`, `disk_space`, `not_published` (a `404`: the portal does not
     have that file yet): 5 minutes, doubling to 6 hours;
   - `hash_mismatch`, `size_mismatch` (a full download was thrown away): 1 hour, doubling to
     24 hours;
   - `busy` (the portal answered `503` or `429`, see 4.7): wait the `Retry-After` value, held to
     between 60 seconds and 15 minutes, plus up to 60 seconds of random delay. It is not a failure
     and does not lengthen the other back-offs;
   - success resets everything. `.part` is kept across `network`, `http`, `busy` and a service
     stop, so the next attempt resumes.

The fetcher never stops or delays the heartbeat, jobs, RustDesk provisioning or the update check,
and takes no job gate. An exception anywhere in it is caught, logged without secrets and turned
into `failed` / `io`.

### 4.4 Runtime resolution

- `execution`: the service and the Companion give the terminal peer a **resolver** instead of the
  fixed `TerminalPeer.InstalledRuntime` path. Each time the peer has no image lease it asks the
  resolver: the store path if that file exists, else the bundled path. The resolver only checks
  that the file exists; `LockVerifiedImage` is unchanged in what it checks and still decides
  whether the file may run. A peer that already holds a lease keeps it (on N a running service
  stays on the bundled copy until its next start; on N+1 the peer picks the store up within one
  poll of the fetcher promoting the file).
- A store file that fails `LockVerifiedImage` with a digest mismatch is reported to the fetcher,
  which sets the module to `failed` / `hash_mismatch`, deletes the file on its next cycle and gets
  it again. The peer does not hash a known-bad file again for 60 seconds (today it would re-hash
  327 MB every 2 seconds).
- `computer_use`: `CuaMcpClient.InstalledPath` resolves the same way (store first, bundled second).
  `VerifyBinary` gains the Codex check's behaviour: no reparse point on the file or any folder
  above it, size and SHA-256 checked through a handle that denies writers, and that handle is held
  until the process has exited. That closes today's gap between verify and start.
- The Companion never writes the store and never fetches.
- The launch itself does not change: same arguments, environment, working folder (never the
  store), job object and user. The executable is started by its full path, never through a search
  path.
- With no runtime anywhere the terminal peer already reports `unsupported` without calling the
  portal; that stays, and the fetcher's state explains why.

### 4.5 Heartbeat and portal state

Agent adds to the heartbeat body (`Worker.BuildHeartbeatBody`):

```json
"modules": [ { "name": "execution", "version": "0.160.1", "state": "ready", "error": "", "pct": 100 } ]
```

- `state`: `absent`, `adopting`, `downloading`, `verifying`, `ready`, `failed`, `blocked`.
- `error`: empty or one of `not_published`, `http`, `network`, `range`, `disk_space`,
  `hash_mismatch`, `size_mismatch`, `store_acl`, `store_content`, `busy`, `io`.
- `pct`: 0 to 100.
- Capability `modules_v1` is added to `AdvertisedCapabilities` and to `mp_capabilities_registry()`
  (Windows only, minimum version 1.28.0).

Portal (`api/heartbeat.php`): a sanitizer keeps at most 4 entries, known names only, each name at
most once, version `^\d+\.\d+\.\d+$`, known state and error slugs, integer `pct` 0 to 100, and
stores the re-encoded JSON in `agents.modules_json`. Anything else in an entry drops that entry.
The existing unknown-column fallback covers the time between the code deploy and the migration.
Older agents send no `modules` key and the column keeps its value (`NULL`).

Device page (`public/agent.php`; 4.9, decision 3): one row, **Westy tools**, in the "Computer
details" card (`$render_system`), next to the remote-access rows. It is shown only for a Windows
device whose `modules_json` is not `NULL`. The words come from one helper in a new
`portal/lib/agent_modules.php` (which also holds the sanitizer and the endpoint's helpers):

| State of the two modules | The row says |
|---|---|
| both `ready` | Ready |
| any `adopting`, `downloading`, `verifying` | Getting ready (downloading, 40%) |
| any `absent` | Not downloaded yet |
| any `failed` | Waiting to try again, with the reason in plain words (no connection, not enough disk space, the download did not match, not published yet, the server is busy) |
| any `blocked` | Blocked: the Milepost folder on this computer is not protected. Westy tools stay off until that is fixed. |

`blocked` wins over `failed`, which wins over the rest. `blocked` also shows that sentence as a
warning banner at the top of the card, in the style of the remote-access banner at `agent.php:946`.
No new page, no polling (`agent_live.php` is unchanged). Mission Control reads none of this.

### 4.6 The v2 `core` update directive (agent side only)

Agent N must be able to take N+1, so its validator (`WindowsPackageUpdate.Validate`, `VerifySeal`)
accepts, next to today's v1 forms, exactly this:

| Field | v2 `core` rule |
|---|---|
| `package.schema` | `milepost.windows-packages.v2` |
| `package.layout`, `package.variant` | `core`, `core` |
| `package.versions` | `agent`, `msi` (= agent + `.0`), `companion`; no `executor` |
| `package.features.included` | exactly `["agent", "companion", "remote"]` |
| `package.features` hashes | `agent_exe_sha256`, `companion_exe_sha256`, `source_inventory_sha256` |
| `package.payloads` | empty |
| `package.bytes` | under 30,000,000 |
| `package.modules` | array of `{ name, version, bytes, sha256 }`: names from the closed set, each exactly once, version `^\d+\.\d+\.\d+$` of at most 32 characters, `bytes` from 1 to 536,870,912, `sha256` 64 lowercase hex |
| `authenticode`, URL, `source_commit`, `target_version` | unchanged from v1 |
| MSI seal | `MP_PACKAGE_LAYOUT = core-v2`; the sealed features, versions and modules equal the directive |

Unknown keys anywhere in a v2 `package` refuse the directive. A v1 directive is validated exactly
as today.

**Prefetch:** before applying a v2 directive the agent brings every entry of `package.modules`
into the store (adopt or fetch, same code as 4.3, keyed by the directive's version, size and
hash) and applies the update only when all are present and verified against the directive.
- An entry whose name and version equal one of this build's own pins must also equal that pin's
  size and hash; otherwise the directive is refused. Prefetch can therefore never touch a file the
  running build uses.
- For any other version the hashes come from the server. That is safe because nothing runs on
  them: the new agent verifies against its own compiled-in pins before launching anything, and
  refetches a file that does not match.
- One pending set at a time. A changed directive replaces it, and the next cleanup removes what
  no longer belongs to the build's pins or the pending set.
- A prefetch that cannot finish leaves the device on N, healthy, with the reason in the heartbeat.

This is what makes the move to a core-only MSI free of a Westy or terminal gap, on the agent's own
evidence rather than the server's timing.

S3 builds the MSI seal to this table and S4 serves it. **Agent N is not released until S3 and S4
are merged and the N to N+1 upgrade test passes in CI**, so this contract is proven against a real
core MSI before any device depends on it.

### 4.7 Portal module endpoint

`GET /api/agent_module.php?name=<name>&sha256=<64 lowercase hex>`, class agent-token
(`require_agent()`), `enforce_https()`, GET only, exact query keys.

- Serves `APP_ROOT/installers/modules/<name>/<sha256>/<file>` where `<file>` is fixed per name.
  The path is built from validated parts only; the file must be a regular file, not a symlink,
  inside the modules root. Anything else is a generic `404`.
- `Accept-Ranges: bytes`; a single `Range: bytes=N-` with N inside the file gives `206` with
  `Content-Range` and the right `Content-Length`; any other range form gives `416`.
  `Content-Type: application/octet-stream`, `Cache-Control: no-store`,
  `X-Content-Type-Options: nosniff`.
- Streaming: a chunked read loop that stops when the client goes away, no time limit, no output
  buffering, never the whole file in memory. Production is Apache with php-fpm (18 workers on 2
  CPUs), so one download holds one worker for minutes.
- **Limits** (4.9, decision 4), with advisory file locks in the private volatile directory, as
  `lib/desktop_hold.php` does: at most **4** module downloads at once for the whole portal and
  **1** per agent. Over either limit the answer is `503` with `Retry-After: 120`. The two numbers
  are constants in `lib/agent_modules.php`. A lock is released when the request ends, however it
  ends. If the volatile directory is unavailable the endpoint answers `503` (heartbeats matter
  more than a module download).
- The endpoint does not hash the file per request (the agent verifies; hashing 327 MB per range
  request would be the bottleneck). The daily drift check (`cron/installer_drift_check.php`)
  hashes every published module and reports a file whose content does not match its folder name.
- Audit: one `agent_module_fetch` row per agent, module and hash when a request starts at byte 0,
  with the device's tenant. No token and no free text from the request.
- No new config key and no feature switch. Publishing a module is a release step: place the
  pinned file from the signed release artifact in `installers/modules/...` (the coordinator;
  `deploy.sh` does not touch `installers/`).

### 4.8 Migration (approved through the coordinator: additive only)

`portal/db/migrations/2026-12-01_agent_modules.sql`:

```sql
-- up
ALTER TABLE agents ADD COLUMN modules_json TEXT NULL;
-- down (manual, only if the release is abandoned)
-- ALTER TABLE agents DROP COLUMN modules_json;
```

Production is MySQL 8.0.46. No `IF NOT EXISTS` on `ADD COLUMN`; a trailing nullable `TEXT` column
is an `ALGORITHM=INSTANT` change on 8.0.29 and later, so it takes no table lock while 1.27.0
agents keep heartbeating. No CHECK constraint: the JSON is validated in PHP like
`rustdesk_status_json`. `modules_json` is not a reserved word. Mission Control's read contract does
not include the column and is unaffected. Tested on the lab against the production schema shape
(every migration applied in order on MySQL 8.0.46, then this one, with the algorithm confirmed)
before the PR is handed over.

### 4.9 Decisions on the five open questions

1. **Uninstall cleanup: `util:RemoveFolderEx`, not an agent verb.** A property is set to
   `[ProgramFiles64Folder]8 West IT\Agent\modules\` only when `REMOVE="ALL" AND NOT
   UPGRADINGPRODUCTCODE`, and `RemoveFolderEx On="uninstall"` reads it (with its own `Condition`
   too, where WiX 5.0.2 offers one). No registry value carries the path: `Test-MilepostMsi.ps1`
   already proves the install folder resolves through `ProgramFiles64Folder`. Why not a verb:
   Windows Installer already handles a file that is still running (it finishes the removal at the
   next restart) and rolls the removal back if the uninstall fails; a verb would leave the folder
   behind for good with nobody left to retry, and would add SYSTEM code that deletes trees. The
   old product's removal during a major upgrade runs with `UPGRADINGPRODUCTCODE` set, so the store
   survives upgrades. `Test-MilepostMsi.ps1` gains a check that the removal exists and carries
   that exact condition and path. If a real run on the runner shows the store is removed on
   upgrade or left on uninstall, that is a blocker, not a tuning item.
   Accepted leftover: a first install that rolls back after the service has already adopted may
   leave an empty-product store behind; the next install adopts it again.
2. **Adoption on N: hard link first, copy as the fallback.** A hard link costs no disk space,
   takes no time and writes no new 327 MB executable for antivirus to scan on every computer in the
   fleet. With the N+1 pins equal to N's, the fleet then reaches N+1 without ever copying or
   downloading a runtime. It is safe because the linked file was verified while write-locked,
   every launch verifies again under a lock, and the bundled name is removed by the installer only
   while the service is stopped (old-product removal runs before the new files are installed, as
   `Test-MilepostMsi.ps1:179` asserts). The copy path stays for volumes where a link cannot be
   made, and is the same code a download uses.
3. **Device page:** one "Westy tools" row in the "Computer details" card (4.5).
4. **Rate limit: yes, a small one.** Four downloads at once for the portal and one per agent
   (4.7), because production has 18 PHP workers and a 327 MB download holds one for minutes; ten
   new installs at one client could otherwise starve heartbeats. The agent treats the refusal as
   `busy`, not as a failure.
5. **Guards that pin agent strings:** the rule for the builder is "do not rename or move what a
   guard pins unless this spec changes its meaning". `TerminalPeer.InstalledRuntime` and
   `CuaMcpClient.InstalledPath` keep their names and keep meaning the bundled path; the resolvers
   are new members. `ExecutableSha256`, `BuildIdentity`, `Release`, `BinarySha256` and
   `BinarySize` keep their names and places and read from the shared table. The guards S2 changes
   on purpose are the capability count (43 to 44 rows, 32 to 33 recorded minimums, with a history
   line), the version pins (1.27.0 to 1.28.0, Companion 0.1.21 to 0.1.22), the control-plane
   contract list, and the MSI checks for the new removal. Every other guard must pass unchanged;
   a guard that fails for another reason is reported, not edited.

### 4.10 Decisions made during the build

1. **The bundled copy keeps today's rules.** A launch from `Runtime\codex.exe` or
   `Cua\cua-driver.exe` needs what 1.27.0 needs (the verified-image lock; for Cua the lock is now
   held until the process exits). The store check gates the store only: writing, adoption,
   `ready`, and launching from the store. When the store fails its check the resolver falls back to
   the bundled copy, so on N a computer with an unusual owner or ACL on the Milepost folder keeps
   Westy and the terminal and reports `blocked`. That report is how such computers are found and
   fixed before N+1, where there is no bundled copy to fall back to.
2. **Prefetched files and `.part` files cannot be executed.** They carry a deny-execute entry for
   Everyone from before their first byte. A build removes that entry only from a file that matches
   its own compiled-in pin, after verifying it again with writers excluded. A file adopted by hard
   link never gets the entry (its permissions are shared with the bundled file). So bytes a server
   chose can sit in Program Files without ever being runnable, and the resolver skips a store file
   that still carries the entry.
3. **The service holds every ready module open** (writers and deletion refused) for as long as it
   runs, so a store file cannot change under a running service. There is no cross-process signal
   from the Companion; a file that is wrong at service start is found by the service itself.
4. **The launch check for the store is repeated at every start of a runtime**, not only when the
   peer takes its lease, because the verified executable is not the only file its folder could hold.
5. **Contract details for S3 and S4:** a v2 directive carries top-level `variant: "core"`; the MSI
   seal carries the module list in the property `MP_PACKAGE_MODULES` (JSON, same shape as
   `package.modules`); `New-PrivateAcceptanceReceipt.ps1` has a closed list of MSI tables that
   does not know `Wix4RemoveFolderEx`, so S3 must extend that list for the next private-acceptance
   candidate.
6. **Cua's working folder** is the bundled `Cua` folder when it exists, else the install folder;
   never the store.
7. **The product check uploads nothing** (a repository guard forbids uploads from the Windows
   workflow). It prints the redacted heartbeat ledger and the end of the service log to the job log.
8. **Uninstall and a planted link (measured in round 3).** WiX's `RemoveFolderEx` removes every
   ordinary folder and file of the store and skips a junction without scheduling it or anything
   beneath it. So a normal uninstall leaves no `8 West IT\Agent` tree, and an uninstall on a
   computer where an administrator planted a link inside `modules\` leaves that link and the
   empty folders above it, and touches nothing outside. That residue is accepted: following or
   deleting a foreign link during uninstall is the worse failure.
9. **Hardening from the independent review (round 4).** From the vendor folder down, every folder
   of the store is held so that it cannot be renamed while in use, and its owner and permissions
   are read through that held handle. A `.part` file is created with its deny-execute entry in
   place. Activating a prefetched file needs only the right to change permissions, so a reader
   cannot block it. A changed pending plan is taken up at most once every 6 hours, and a saved
   plan does not download until the updater has accepted a directive in the current run. A
   runtime started from the store uses the install folder as its working folder.
10. **Empty folders after uninstall.** The install folder and the vendor folder are listed for
    removal when empty, so that Windows Installer comes back to them after the store is gone.

## 5. Threats

| # | Threat | Closed by | Test |
|---|---|---|---|
| 1 | Tampered or wrong module served (portal compromise, MITM, bad upload) | Compiled-in size + SHA-256; verified write-locked before promotion and again under lock before launch | A file with one byte changed: `hash_mismatch`, never gets its final name, never runs |
| 2 | Swap between verify and launch (TOCTOU) | Store writable only by admins; `LockVerifiedImage` holds the file and its folders open and hashes under that lock; the Cua check gains the same and holds the handle for the life of the process | A write or replace after verification fails with a sharing violation, for Codex and for Cua |
| 3 | Module folder or a parent is a junction, or writable by a user | Store check before every write, before adoption and before `ready`: `blocked` / `store_acl` | Junction fixture at each level; a Users-modify ACE fixture; the junction's target stays untouched |
| 4 | A DLL or other file planted next to a runtime in the store | The version folder may hold only the module file and its `.part`: `blocked` / `store_content`; strays removed at service start | Stray `version.dll` fixture |
| 5 | Downgrade to an older runtime | One exact pin per build | An older genuine build is refused |
| 6 | Path escape through name or version | Names from a closed set; version matched by `^\d+\.\d+\.\d+$`; paths built from those only, containment asserted | `..`, slashes, drive letters, long names in a directive and in the endpoint query |
| 7 | Prefetch poisons the store with server-chosen bytes | Prefetched files are data until the new agent verifies them against its own pins; an entry for the running build's own version must equal its pin | A directive with a wrong hash for another version: stored, the new build refuses it and refetches. A directive with a wrong hash for the current version: refused |
| 8 | Partial or resumed download used to smuggle bytes | The whole file is hashed after the last byte, whatever was resumed; strict `206` / `Content-Range` / `Content-Length` rules; a failed file is never resumed; a `.part` that is a link or too long is deleted | Wrong `Content-Range`, `200` on a range request, short and long bodies, a tampered `.part`, a `.part` that is a junction or symlink |
| 9 | Disk fill | Size capped at the pin; free-space check before download or copy; unused versions deleted; `.part` deleted on a full disk and on mismatch; at most the build's pins plus one pending set | An oversized response is cut at the pin and failed; too little free space gives `disk_space` and writes nothing |
| 10 | Agent token leaves the portal | URL built from the agent's own portal setting; `https` only; no redirects; token and error bodies never logged | A 3xx and a non-HTTPS portal setting are refused; the log holds no token |
| 11 | Fetch loop hammers the portal or burns bandwidth | Persisted back-off (longer after a thrown-away download), one stream per agent, four for the portal | Clock-driven back-off test; a fifth concurrent download gets `503` |
| 12 | Module downloads starve the portal (PHP workers) | The limits of 4.7; chunked streaming | Lock test: the fifth and a second-per-agent request get `503` with `Retry-After`; a finished request frees its place |
| 13 | Fetcher failure takes the device offline | Fetcher isolated from heartbeat, jobs, RustDesk, updater; every exception caught | A fetcher that throws in every step leaves a healthy heartbeat cycle |
| 14 | SYSTEM starts a program from a path a user controls | The store and the bundled folders are under Program Files and checked; the runtime is started by full path; the working folder is never the store; the Companion (a user process) never writes the store; a Companion copied elsewhere still accepts only the pinned hash | Launch path assertions in the runtime tests; the store check tests of rows 3 and 4 |
| 15 | Cleanup or uninstall deletes outside the store | Cleanup never follows a reparse point and asserts containment; the uninstall path is a fixed Program Files path, not a registry value | A junction inside `modules\` pointing at a canary folder. Service cleanup: the junction goes, the canary stays. Uninstall: the junction and the empty folders above it are left, nothing is followed, the canary stays |
| 16 | Uninstall leaves 360 MB and an orphaned tree; upgrade wipes modules | Removal on a real uninstall only (4.9, decision 1) | Uninstall leaves no install tree; a major upgrade keeps the store |
| 17 | Endpoint serves a file outside the modules root | Validated parts, regular-file and containment checks, generic 404 | Symlink and traversal fixtures |
| 18 | Heartbeat field abused to store junk | Closed-set sanitizer, bounded size | Oversized, duplicate and unknown values dropped |
| 19 | A stopped or crashed download leaves a half file that later runs | Only the final name is ever resolved; `.part` is never executed; promotion is one rename after verification | Kill the service mid-download: no file under the final name, the next start resumes |

## 6. Acceptance criteria

1. Fresh install of bundled N on a clean `windows-2022` runner: both modules reach `ready` by
   adoption with no module download; the store files are hard links to the bundled files; the
   service's terminal peer holds its lease on a verified runtime.
2. With the store emptied and the bundled files removed (the N+1 situation), the agent fetches
   both modules from a test portal, resumes after the connection is cut mid-file, reaches `ready`,
   and the terminal runtime and Cua pass their runtime tests from the store path. Heartbeats
   continue throughout, never more than two intervals apart.
3. A tampered module from the test portal is refused: `failed` / `hash_mismatch` in the heartbeat,
   no file under the final name, nothing started.
4. Each threat row's test passes.
5. A v2 `core` directive is accepted only in the exact form of 4.6, and applied only after its
   modules are in the store; every v1 directive behaves as before (existing tests unchanged).
6. Upgrade 1.27.0 to N and rollback of N keep identity, token, registry key and service name; the
   existing cross-architecture upgrade test passes, extended with a populated store that survives
   a major upgrade.
7. Uninstall of N leaves no `8 West IT\Agent` tree.
8. Portal: `modules_json` stored and shown; a 1.27.0 heartbeat is unaffected before and after the
   migration; the endpoint serves full and ranged responses byte-exact and enforces its limits;
   the drift check flags a changed module file.
9. Agent version bumped in `EightWestAgent.csproj` and `Product.wxs` together; Companion version
   bumped.
10. Every repository guard passes; the only guard edits are the ones 4.9 (decision 5) lists.

## 7. Tests

| Test | Where |
|---|---|
| Agent harness (`EightWestAgent.Tests`): fetcher state machine, resume rules, back-off classes, adoption by link and by copy, store check (ACL, reparse, stray file), cleanup without following links, directive validator vectors (v1 unchanged, v2 accept and refuse), prefetch gate and own-pin rule, heartbeat body, fetcher isolation | `windows-agent.yml`, `agent-windows` |
| `EndpointRuntime.Tests` and `WestyDesktop.Windows.Tests`: resolver order, bad-file pause, Cua verify-under-lock held for the process | `windows-agent.yml` |
| Installer: `Test-MilepostMsi.ps1` (removal row, condition, path), `Test-InstallerArchitecture.ps1`, `Invoke-CrossArchitectureUpgradeTest.ps1` extended (store survives upgrade, gone after uninstall) | `authenticode-readiness` |
| Portal hermetic: heartbeat sanitizer, endpoint query validation, range arithmetic, page words | CI `php` |
| Portal MySQL: migration applies to the schema shape, heartbeat with and without `modules`, endpoint over real HTTP with ranges and limits, audit row, tenant never taken from the request | CI `mysql`, lab |
| Repository guards: capability count, control-plane contract row, one source of truth for the pins | CI `guards` |
| Product check (7.1) | `windows-agent.yml`, new job |

### 7.1 Product check on a Windows runner

A new job in `windows-agent.yml` on `windows-2022`, driven by one script
(`agent/installer/tests/Invoke-ModuleFetcherProductTest.ps1`). It builds the bundled N MSI the way
the upgrade test does, starts a local HTTPS test portal (a self-signed certificate trusted on the
runner only; it answers enroll, heartbeat, the terminal poll with "nothing to do", and the module
endpoint with ranges, a "cut once mid-file" switch and a "flip one byte" switch, and records every
heartbeat body), and proves, in order:

1. **Bundled install.** Install N. Within the time limit both modules report `ready` in a recorded
   heartbeat; the test portal saw no module request; each store file has the same file index as
   its bundled file; the pinned runtime tests pass against the store paths.
2. **Runtimes deleted.** Stop the service, delete the store and both bundled runtimes, start the
   service. The modules are fetched; the first `execution` response is cut mid-file and the next
   request carries the right `Range`; both reach `ready`; heartbeats never paused; the runtime
   tests pass against the store paths; the service holds the store's `codex.exe` open (a write
   attempt fails with a sharing violation).
3. **Tampered module.** Empty the store again and switch on "flip one byte": the heartbeat shows
   `failed` / `hash_mismatch`, there is no file under the final name and no `.part`, and no
   runtime process started.
4. **Unprotected store.** Replace `modules\execution` with a junction to a canary folder, then (a
   second pass) add a Users-modify ACE: `blocked` / `store_acl`, nothing written through, the
   canary untouched.
5. **Uninstall.** Uninstall N: no `8 West IT\Agent` tree is left.

The job prints the redacted heartbeat ledger and the end of the service log to its own log. It never contacts
production and uses no secrets.

## 8. Release notes for the coordinator

- Portal first: migration (`deploy.sh --migrate`), then the portal deploy, then publish the two
  module files under `installers/modules/<name>/<sha256>/`. Agent N is built and signed but **not
  rolled out** until S3 and S4 are merged and the N to N+1 upgrade test passes (4.6). Rollout is
  Frank's approval per rule 7.
- **Disk space on production:** the root volume had 1.8 GB free of 14 GB (88% used) on
  2026-12-01. The two module files add 362 MB. Prune the old `.bak` MSIs (about 700 MB) before
  publishing them, not at S7.
- N+1 must keep N's runtime pins, or the fleet downloads 362 MB per computer at the upgrade.
- For S3: the core MSI must keep shipping the Codex and Cua licence and notice files, because the
  runtimes will then arrive without them.
- AV submissions: the N MSI and `EightWestAgent.exe`, `WestyDesktop.exe`.
- Help articles: none for customers; a staff note on the new "Westy tools" row on the computer page.
- Open for the coordinator: schedule S2b (terminal poll rate) after S2.
