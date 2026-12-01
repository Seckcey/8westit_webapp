# S2: agent module fetcher (agent release N)

Slice 2 of the [install overhaul](AGENT_INSTALL_OVERHAUL_SLICES.md). Highest review weight: the
SYSTEM service downloads executables it will later run. Facts about today's code are in the lead's
inventory (`S2-inventory.md` in the lead's notes folder); line numbers below are from 0d84a6e4.

## 1. What it is for

Today the MSI carries `codex.exe` (327 MB) and `cua-driver.exe` (35 MB) and installs them to
`C:\Program Files\8 West IT\Agent\Runtime\` and `...\Cua\`. S2 teaches the agent to keep those two
runtimes in a **module folder** it fills itself, so that release N+1 can ship without them. N still
bundles both: after S2 nothing gets smaller yet, and nothing is lost if the fetcher fails.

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

Authenticode is not added for the runtimes: with an exact hash pin it adds failure modes
(revocation lookups from SYSTEM) and no protection.

## 3. Scope

In:
1. Agent: module store, fetcher, adoption of the bundled copy, runtime resolution from the store
   first, heartbeat module state, capability `modules_v1`, validation of the v2 `core` update
   directive, prefetch for a pending update, cleanup of unused versions, uninstall cleanup.
2. Portal: module download endpoint with `Range`; heartbeat stores module state; device page shows
   it; capability registry; drift check covers the module files.
3. One additive migration: `agents.modules_json`.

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
constants go. A build test fails if the table disagrees with `agent/EndpointRuntime/runtime.json`
or `agent/CuaRuntime/runtime.json`.

### 4.2 Module store

`C:\Program Files\8 West IT\Agent\modules\<name>\<version>\<file>`, derived from the service's own
base directory (not a new hard-coded path). Program Files is deliberate: executables there are
writable only by SYSTEM, Administrators and TrustedInstaller, readable and executable by users
(the Companion runs the runtimes as the signed-in user), and allowed by default AppLocker rules.

- Created by the service. Before every write and before reporting `ready` the service checks the
  chain `Agent\modules\<name>\<version>`: no reparse point at any level, owner SYSTEM or
  Administrators, no ACE that lets a non-admin write, delete or change permissions. A failed check
  is state `blocked`, error `store_acl`; nothing is written or adopted.
- Download target is `<file>.part` in the same folder; promotion is one rename to `<file>` after
  the size and SHA-256 match. Nothing is ever executed from a `.part` file, and resolution (4.4)
  re-verifies the hash under a lock before every launch, so a wrong file can never run.
- Versions kept: the build's own pins and the pins of a pending update (4.6). Everything else under
  `modules\` is deleted at service start, before the terminal peer starts (the peer holds the
  runtime and its folders open for as long as it runs).
- Uninstall removes the whole `modules` tree; a major upgrade does not. Windows Installer does not
  know these files, so the MSI gets an explicit removal that runs only on a real uninstall
  (`REMOVE="ALL" AND NOT UPGRADINGPRODUCTCODE`).

### 4.3 Fetcher

Runs in the service on the same pattern as RustDesk provisioning (`Worker.cs:883`,
`QueueRustDeskProvisioningIfDue`): only after the core is healthy (first good heartbeat), on its
own background thread, one module at a time, with persisted state and back-off in `AgentState`.

For each module the build needs, in order `execution`, `computer_use`:
1. Already in the store with the right size and hash: `ready`.
2. **Adopt:** the bundled file exists and matches the pin: copy it to `.part`, verify, promote.
3. **Fetch:** `GET <PortalUrl>/api/agent_module.php?name=<name>&sha256=<pin>` with the agent's
   Bearer token. The URL is built by the agent from its own configuration; no URL comes from the
   server. No redirects (a 3xx is an error, as in `Updater.cs:159`). TLS 1.2 or later.
   - Resume: if `.part` exists and is shorter than the pinned size, send `Range: bytes=<len>-` and
     require `206` with a matching `Content-Range`; a `200` restarts from zero. Never write past
     the pinned size.
   - Free space: require the remaining bytes plus 500 MB, else `failed` / `disk_space`.
   - After the last byte: size, then SHA-256. A mismatch deletes `.part` (error `hash_mismatch`).
4. Back-off after any failure: 5 minutes, doubling to 6 hours, reset on success; persisted, so a
   restart does not hammer the portal. A `404` (the portal does not have that file yet) uses the
   same back-off with error `not_published`.

The fetcher never stops or delays the heartbeat, jobs, RustDesk provisioning or the update check,
and takes no job gate.

### 4.4 Runtime resolution

- `execution`: `TerminalPeer.InstalledRuntime` (`TerminalPeer.cs:99`) becomes a resolver: the
  store path if that file exists, else the bundled path. `LockVerifiedImage` is unchanged and still
  decides whether the file may run.
- `computer_use`: `CuaMcpClient.InstalledPath` resolves the same way. `VerifyBinary` gains the
  same reparse-point and hold-open-while-starting behaviour as the Codex check, closing today's gap
  between verify and start.
- Neither path nor any other part of the launch changes.
- With no runtime anywhere the terminal peer already reports `unsupported` without calling the
  portal; that stays, and the fetcher's state explains why.

### 4.5 Heartbeat and portal state

Agent adds to the heartbeat body (`Worker.BuildHeartbeatBody`):

```json
"modules": [ { "name": "execution", "version": "0.160.1", "state": "ready", "error": "", "pct": 100 } ]
```

- `state`: `absent`, `adopting`, `downloading`, `verifying`, `ready`, `failed`, `blocked`.
- `error`: empty or one of `not_published`, `http`, `network`, `range`, `disk_space`,
  `hash_mismatch`, `size_mismatch`, `store_acl`, `io`.
- `pct`: 0 to 100.
- Capability `modules_v1` is added to `AdvertisedCapabilities` and to `mp_capabilities_registry()`.

Portal (`api/heartbeat.php`): a sanitizer keeps at most 4 entries, known names only, version
`^\d+\.\d+\.\d+$`, known state and error slugs, integer `pct`, and stores the re-encoded JSON in
`agents.modules_json`. The existing unknown-column fallback covers the time between the code deploy
and the migration. Older agents send no `modules` key and the column keeps its value (`NULL`).

Device page: one line per module in the existing Westy area, in plain words ("Westy tools: ready",
"downloading, 40%", "waiting to retry", "blocked: this computer's Milepost folder is not
protected"). No new page. Mission Control reads none of this.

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
| `package.modules` | array of `{ name, version, bytes, sha256 }`, names from the closed set, each at most once |
| `authenticode`, URL, `source_commit`, `target_version` | unchanged from v1 |
| MSI seal | `MP_PACKAGE_LAYOUT = core-v2`; the sealed features, versions and modules equal the directive |

**Prefetch:** before applying a v2 directive the agent brings every entry of `package.modules`
into the store (adopt or fetch, same code as 4.3, keyed by the directive's version, size and
hash) and applies the update only when all are present and verified. The hashes here come from the
server, which is safe because nothing runs on them: the new agent re-verifies against its own
compiled-in pins before launching anything. This is what makes the move to a core-only MSI free of
a Westy or terminal gap, on the agent's own evidence rather than the server's timing.

S3 builds the MSI seal to this table and S4 serves it. **Agent N is not released until S3 and S4
are merged and the N to N+1 upgrade test passes in CI**, so this contract is proven against a real
core MSI before any device depends on it.

### 4.7 Portal module endpoint

`GET /api/agent_module.php?name=<name>&sha256=<64 hex>`, class agent-token (`require_agent()`),
`enforce_https()`, GET only, exact query keys.

- Serves `APP_ROOT/installers/modules/<name>/<sha256>/<file>` where `<file>` is fixed per name.
  The path is built from validated parts only; the file must be a regular file, not a symlink,
  inside the modules root. Anything else is a generic `404`.
- `Accept-Ranges: bytes`; a single `Range: bytes=N-` gives `206` with `Content-Range`; any other
  range form gives `416`. `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`.
- The endpoint does not hash the file per request (the agent verifies; hashing 327 MB per range
  request would be the bottleneck). The daily drift check (`cron/installer_drift_check.php`)
  hashes every published module and reports a file whose content does not match its folder name.
- Audit: one `agent_module_fetch` row per agent, module and hash when a request starts at byte 0.
- No new config key and no feature switch. Publishing a module is a release step: place the
  pinned file from the signed release artifact in `installers/modules/...` (the coordinator;
  `deploy.sh` does not touch `installers/`).
- Rate limit: none beyond what `api/agent_update.php` has today (an enrolled agent can already
  pull the same bytes there). Accepted; revisit if the audit rows show abuse.

### 4.8 Migration (approved through the coordinator: additive only)

`portal/db/migrations/2026-12-xx_agent_modules.sql`:

```sql
-- up
ALTER TABLE agents ADD COLUMN modules_json TEXT NULL;
-- down (manual, only if the release is abandoned)
-- ALTER TABLE agents DROP COLUMN modules_json;
```

MySQL 8.0 notes: no `IF NOT EXISTS` on `ADD COLUMN`; a trailing nullable `TEXT` column is an
`ALGORITHM=INSTANT` change on 8.0.29 and later, so it takes no table lock while 1.27.0 agents keep
heartbeating (state the server's exact version in the test notes; on an older 8.0 it is `INPLACE`
with no lock on writes). No CHECK constraint: the JSON is validated in PHP like
`rustdesk_status_json`. `modules_json` is not a reserved word. Mission Control's read contract does
not include the column and is unaffected. Tested on the lab against the production schema shape
before the PR is handed over.

## 5. Threats

| # | Threat | Closed by | Test |
|---|---|---|---|
| 1 | Tampered or wrong module served (portal compromise, MITM, bad upload) | Compiled-in size + SHA-256; verify before promote and again under lock before launch | Fetch a file with one byte changed: `hash_mismatch`, never promoted, never run |
| 2 | Swap between verify and launch (TOCTOU) | Store writable only by admins; `LockVerifiedImage` holds the file and its folders open and hashes under that lock; Cua check gains the same | Replace-after-verify attempt fails with a sharing violation |
| 3 | Module folder or a parent is a junction, or writable by a user | Chain check before every write and before `ready`; `blocked` / `store_acl` | Junction fixture and a user-writable ACE fixture |
| 4 | Downgrade to an older runtime | One exact pin per build | Older genuine build refused |
| 5 | Path escape through name or version | Names from a closed set; version matched by `^\d+\.\d+\.\d+$`; paths built from those only, containment asserted | `..`, slashes, long names in a directive and in the endpoint query |
| 6 | Prefetch poisons the store with server-chosen bytes | Prefetched files are data until the new agent verifies them against its own pins | Directive with a wrong hash: prefetch stores it, new build refuses it and refetches |
| 7 | Agent token leaves the portal | URL built from the agent's own portal setting; no redirects; HTTPS only | 3xx and non-HTTPS refused |
| 8 | Disk fill | Size capped at the pin; free-space check; unused versions deleted; `.part` deleted on mismatch | Oversized response cut at the pin and failed |
| 9 | Fetch loop hammers the portal | Persisted back-off, one stream | Clock-driven back-off test |
| 10 | Fetcher failure takes the device offline | Fetcher isolated from heartbeat, jobs, RustDesk, updater | Fetcher throwing in every step leaves a healthy heartbeat cycle |
| 11 | Uninstall leaves 360 MB and an orphaned tree; upgrade wipes modules | Removal on real uninstall only | Uninstall leaves no install tree; major upgrade keeps the store |
| 12 | Endpoint serves a file outside the modules root | Validated parts, regular-file and containment checks, generic 404 | Symlink and traversal fixtures |
| 13 | Heartbeat field abused to store junk | Closed-set sanitizer, bounded size | Oversized and unknown values dropped |

## 6. Acceptance criteria

1. Fresh install of bundled N on a clean `windows-2022` runner: both modules reach `ready` by
   adoption, with no module download, and the terminal and Cua resolve from the store.
2. With the store emptied and the bundled files removed (the N+1 situation), the agent fetches
   both modules from a test portal, resumes after the connection is cut mid-file, reaches `ready`,
   and the terminal and Cua work. Heartbeats continue throughout.
3. Each threat row's test passes.
4. A v2 `core` directive is accepted only in the exact form of 4.6, and applied only after its
   modules are in the store; every v1 directive behaves as before (existing tests unchanged).
5. Upgrade 1.27.0 to N and rollback of N keep identity, token, registry key and service name; the
   existing cross-architecture upgrade test passes, extended with a populated store.
6. Uninstall of N leaves no `8 West IT\Agent` tree.
7. Portal: `modules_json` stored and shown; a 1.27.0 heartbeat is unaffected before and after the
   migration; the endpoint serves full and ranged responses byte-exact; the drift check flags a
   changed module file.
8. Agent version bumped in `EightWestAgent.csproj` and `Product.wxs` together.

## 7. Tests

| Test | Where |
|---|---|
| Agent harness (`EightWestAgent.Tests`): fetcher state machine, resume, back-off, adoption, ACL and reparse fixtures, cleanup, directive validator vectors (v1 unchanged, v2 accept and refuse), prefetch gate, heartbeat body | `windows-agent.yml`, `agent-windows` |
| `EndpointRuntime.Tests` and `WestyDesktop.Windows.Tests`: resolver order, Cua verify-under-lock | `windows-agent.yml` |
| Installer: `Test-InstallerArchitecture.ps1`, `Invoke-CrossArchitectureUpgradeTest.ps1` extended (store survives upgrade, gone after uninstall) | `authenticode-readiness` |
| Portal hermetic: heartbeat sanitizer, endpoint query validation, range arithmetic | CI `php` |
| Portal MySQL: migration applies to the schema shape, heartbeat with and without `modules`, endpoint over real HTTP with ranges, audit row, tenant never taken from the body | CI `mysql`, lab |
| Repository guards: capability count (`phase6_r3_capabilities`), control-plane contract row, one-source-of-truth for the pins | CI `guards` |
| Lead's product check: runner job that installs N, deletes the runtimes, serves modules from a local test portal, and shows the device page states | Actions `windows-latest` |

## 8. Release notes for the coordinator

- Portal first: migration (`deploy.sh --migrate`), then the portal deploy, then publish the two
  module files under `installers/modules/`. Agent N is built and signed but **not rolled out**
  until S3 and S4 are merged (4.6). Rollout is Frank's approval per rule 7.
- AV submissions: the N MSI and `EightWestAgent.exe`, `WestyDesktop.exe`.
- Help articles: none for customers; staff note on the new module lines on the device page.
- Open for the coordinator: schedule S2b (terminal poll rate) after S2.
