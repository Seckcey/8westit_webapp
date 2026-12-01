# Milepost Windows agent install overhaul: slice design

Date: 2026-12-01. Owner: Fable design-and-review lead. Builder: Astra. Releases: coordinator.
Why and what was measured: [diagnosis](AGENT_INSTALL_OVERHAUL_DIAGNOSIS.md). This file holds the
slice map and the contracts slices share. Each slice has its own spec (`AGENT_INSTALL_S<n>_*.md`)
with the detail, the acceptance criteria and the tests. Where a slice spec and this file disagree,
fix this file in the same PR.

## 1. Decided (Frank, 2026-12-01)

- **Option B.** The download link serves the signed MSI itself. The `.cmd` stays for one release
  behind "Other options", then is removed in S7.
- **Core MSI = agent + RustDesk installer + Companion** (about 26 MB), one variant. Lite is retired.
- **First start:** enroll and heartbeat (device online), then install RustDesk silently from the
  bundled installer, then fetch Codex and Cua in the background. A blocked RustDesk never stops the
  device from showing up.
- **Two-release upgrade.** N still bundles the runtimes and adds the module fetcher and the relaxed
  catalog check. N+1 is core-only. Same service name, registry key, upgrade code and component GUIDs.
- No hard time target. S1 telemetry reports real numbers.

## 2. Slice map

| Slice | Ships | Changes | Depends on | Review |
|---|---|---|---|---|
| **S1** Funnel telemetry + bootstrap quick fixes | Portal deploy | Audit rows for manifest, artifact, enrollment check; stage beacon; funnel view; four bootstrap fixes | none | Normal |
| **S2** Module fetcher | Agent N (bundled) + portal | Agent fetches `execution` and `computer_use` modules; module folder; heartbeat module state; portal module manifest endpoint; terminal and Companion resolve runtimes from the module folder first | S1 live | **Highest** |
| **S3** Core MSI | Agent N+1 build (not released) | `core` layout in WiX, build, catalog and signing workflow; size gate; upgrade tests N to N+1 | S2 merged | High |
| **S4** Portal serving + update path | Portal deploy | Catalog schema v2; capability-gated update directive; drift check | S3 merged | High |
| **S5** Direct MSI delivery | Portal + agent N+1 | Link serves the MSI; file-name token; token exchange; `ENROLLTOKEN`; deploy page; agent reports into the S1 funnel | S3 merged | **Highest** |
| **S6** Updater without scripts | Agent (N or N+1) | No `.cmd`, no `schtasks.exe`; long back-off for a refused key | S2 merged | High |
| **S7** Rollout and cleanup | Releases | N to canary then fleet, then N+1; remove `.cmd`, modular cabs, legacy byte-patch; EKU pin; LAN deploy to `msiexec ENROLLTOKEN`; docs | all | Normal |

Order: S1, then S2, S3, S4 in sequence. S5 after S3. S6 any time after S2 (second Astra worktree).

Side items and where they land:

| Item | Slice |
|---|---|
| Refused enrollment for a deleted or archived key: the server answers a definitive "stop" and counts it instead of writing one audit row per attempt; agents that understand "stop" back off for days (Frank, 2026-12-01) | S6 (it changes `enroll.php`'s failure throttle, so it is not in S1) |
| `endpoint_terminal.php` polled every 2 s per device | S2 (it touches the agent's terminal runtime resolution; if the fix is not small, its own slice S2b) |
| LAN deploy uses WMI (ASR blocks it) | S5 adds the `msiexec ENROLLTOKEN` path; S7 switches LAN deploy to it |
| `SharpSnmpLib.dll` not signed by us | S3 |
| Prune old `.bak` MSIs | coordinator, at the S7 release |

## 3. Shared contracts

### 3.1 Install funnel (S1 defines; S5 extends)

One funnel for every way an install can happen. S1 fills it from the `.cmd` bootstrap; S5 adds the
MSI and agent path. Storage is `audit_log` (no migration): one row per event, written with the
tenant of the enrollment key's client, never with a ticket, token or key.

Detail grammar (space-separated `key=value`, fixed order, every value from an allow-list or a
bounded integer; the client name is the only free text and goes last):

```
dl=<16 hex> ... client=<client name>
```

| Action | Written by | Extra keys |
|---|---|---|
| `agent_download_immutable` (exists) | `download.php` | `variant` (S1 adds `dl`) |
| `installer_manifest` | manifest endpoint | `layout`, `variant`, `result` |
| `installer_artifact` | artifact endpoint | `module`, `bytes`, `sent`, `aborted` |
| `installer_enrollment_check` | enrollment-check endpoint | `phase`, `result` |
| `installer_stage` | stage beacon | `src`, `stage`, `status`, `exit`, `detail`, `ms`, `dur`, `bytes`, `http`, `os`, `av` |

- `dl` is the **attempt id**: 16 hex characters derived by HMAC from the credential's own random
  part (S1: the install ticket's nonce). It is not a credential and cannot be turned back into one.
- `src` names who reported: `bootstrap` (S1); `agent`, `msi` (S5). Server-written rows carry no `src`.
- The `.cmd` chain's unelevated stage never reports (it never touches the ticket or the network),
  so "never run", "UAC declined" and "blocked before the bootstrap" are one bucket until S5.
- Stage beacon: `POST /installer_stage.php`, small strict JSON, one credential in the
  `Authorization` header. S1 accepts `Milepost-Install <ticket>`. S5 adds a second scheme for the
  MSI path (decided in the S5 spec) and reuses the same stages from `installer_launch` onward, plus
  `enroll_exchange`, `rustdesk_install` and `module_fetch`. The endpoint, the row grammar and the
  funnel view do not change in S5; only the accepted credentials and the stage list grow.
- Telemetry never blocks: a failed audit write or a refused beacon changes nothing about the install.

### 3.2 Package catalog schema v2 (S3 builds it, S4 serves it)

`milepost.windows-packages.v1` stays published, byte for byte, for agents older than N. Agents on N
or later read `milepost.windows-packages.v2`:

- `packages[]` has one layout, `core`, and no variant. `features.included` is
  `["agent", "remote", "companion"]`. `payloads` is always empty (no external cabinets).
- Size gate: the core MSI is under 30,000,000 bytes, checked by the build, the catalog validator
  and the agent.
- Runtimes are no longer part of a package. They are listed in the module manifest (3.3), pinned on
  their own, so a Codex or Cua update is not an agent release.
- The update directive is capability-gated (3.5).

### 3.3 Module manifest (S2)

`GET /api/agent_modules.php`, authenticated with the agent token like every agent call. Response:

```json
{ "schema": "milepost.agent-modules.v1",
  "modules": [ { "name": "execution", "version": "0.160.1", "filename": "codex.exe",
                 "bytes": 326875440, "sha256": "<64 hex>", "url": "https://<portal>/api/agent_module.php?name=execution&sha256=<64 hex>" } ] }
```

- Module names are a closed set compiled into the agent: `execution` (Codex) and `computer_use`
  (Cua). RustDesk ships inside the MSI and is not a module.
- The server supplies version, size and hash. The agent supplies what the server cannot change: a
  compiled-in **publisher pin per module name** (Authenticode chain valid by `WinVerifyTrust`,
  subject equal to the pinned publisher), a compiled-in **minimum version** per module, and the rule
  that a module is never replaced by a lower version. A compromised portal can therefore make an
  agent run only a genuine, publisher-signed, not-older build of the named runtime.
- Module files are fixed-length immutable downloads served with `Range` support so the agent can
  resume. The URL carries no secret; the agent token goes in the header.
- Module folder: `<install dir>\modules\<name>\<version>\`, under Program Files so it inherits
  "SYSTEM and Administrators write, Users read and execute". The agent downloads to a staging name
  in the same folder, verifies size, SHA-256 and publisher, then renames. Nothing is ever executed
  from staging. Runtime resolution order for the terminal and the Companion: module folder first,
  the bundled Program Files copy second.

### 3.4 Heartbeat module state (S2)

The agent adds to its heartbeat body:

```json
"modules": [ { "name": "execution", "version": "0.160.1", "state": "ready", "error": "" } ],
"remote":  { "state": "ready", "error": "" }
```

- `state`: `absent`, `downloading`, `verifying`, `ready`, `failed`, `blocked` (publisher or hash
  refused). `error` is a slug from a fixed list, never free text.
- Capability `modules_v1` in the agent's capabilities tells the server the agent has the fetcher.
- The portal shows "Preparing Westy" or "Preparing remote support" instead of a failure while a
  state is not `ready`. Storing the state needs a column or table: **a migration, which needs
  Frank's go through the coordinator before S2 is built.**

### 3.5 Update directive (S4)

| Agent reports | Directive offers |
|---|---|
| older than 1.26.19 | the existing embedded bridge to N |
| 1.26.19 up to N-1 | N from the v1 catalog (bundled) |
| N or later with `modules_v1` | N+1 from the v2 catalog (core) |

An agent on N is offered N+1 only after it has reported both modules `ready` from the module
folder, so Westy and the terminal never lose their runtime during the upgrade.

### 3.6 File-name token and token exchange (S5)

- File name: `Milepost-<ClientSlug>-k<id>-<mac>.msi`. `<id>` is the enrollment-key row id in base
  36; `<mac>` is 26 lowercase Crockford base-32 characters (130 bits) of an HMAC over the id with its
  own purpose label. Lowercase and case-insensitive on purpose: Windows and browsers do not preserve
  case reliably. The agent finds the token with one anchored pattern anywhere in the base name, so
  `Milepost-Acme-k1z-….msi`, `… (1).msi` and `… - Copy.msi` all work.
- The MSI records `OriginalDatabase` (the path it was run from) in the agent's registry key with a
  plain registry row: no custom action. `msiexec /i <msi> /qn ENROLLTOKEN=<token>` is the documented
  silent path and wins over the file name.
- Exchange: `POST /api/enroll_exchange.php` with the token and the same device fields `enroll.php`
  takes. The server resolves the key row from the token and runs the **same enrollment transaction
  and the same checks** as today's ticket path: active key, expiry, customer guard, tenant gate,
  failure throttle. It returns what `enroll.php` returns. The raw enrollment key never reaches the
  endpoint, the MSI, the registry or a log.
- The token is the same class of secret as today's share link (it is in the link already). It can
  be revoked by turning off or expiring the key; every exchange is audited and rate-limited.

## 4. Security model for the two highest-risk slices

Each spec carries the full threat list with the test that covers each line. The rules that will not
bend:

**S2 (SYSTEM runs downloaded executables)**
1. Trust comes from the publisher's signature and the agent's compiled-in pins, not from the server.
2. Verify in staging, promote by rename, execute only from the promoted path. The module folder is
   never user-writable; the agent checks the folder's ACL and refuses a module whose folder or file
   is a reparse point or is writable by a non-admin.
3. No downgrade below the compiled-in minimum or below the installed version.
4. A refused module is `blocked`, reported in the heartbeat, retried with back-off, and never
   stops the service.
5. Download is resumable, size-capped by the manifest, and rate-limited by back-off on failure.

**S5 (enrollment authority)**
1. The token proves "someone with the link", exactly as today. It never becomes more than that:
   exchange applies every check the ticket path applies, on every request.
2. Token leakage paths are accepted and bounded: file name, MSI log, browser history, Downloads
   folder. Bounds: revocable, expiring, rate-limited, audited, customer guard unchanged.
3. Replay: an exchange is an enrollment, so replay equals re-running the installer; the existing
   reattach rules decide the outcome. No new authority is created.
4. A renamed file with no token and no property enrolls nowhere, reports why through the funnel
   when it can, and the portal shows the reason.

## 5. The N and N+1 sequence

1. **N** (S2, optionally S6): today's bundled package plus the fetcher. On first start after the
   upgrade the agent adopts the bundled runtimes into the module folder (copy, verify, pin) or
   fetches them, switches the terminal and the Companion to the module folder, and reports
   `modules_v1`. Rollback is the current package.
2. Canary (8WV-FRANKIE), then fleet, each with Frank's rollout approval.
3. **N+1** (S3, S4, S5): core-only MSI. Offered only per 3.5. The major upgrade removes the bundled
   runtime files from Program Files; the module folder is not an MSI component, so it stays.
4. New installs after N+1: MSI download, one UAC prompt, enroll by token exchange, RustDesk from
   the bundled installer, modules in the background.
5. S7 removes the `.cmd`, the modular cabinets and the legacy byte-patch mode once the fleet is on N+1.

## 6. Gates that need a decision before the slice starts

| Gate | Slice | Who |
|---|---|---|
| Migration for heartbeat module state | S2 | Frank, through the coordinator |
| Rollout of agent N and of N+1 (named clients or all) | S7 | Frank |
| Pin on the signing-profile EKU plus subject instead of per-release thumbprints | S7 | **Approved** (Frank, 2026-12-01); thumbprints stay as a fallback for one release |
| AV false-positive submissions for each new signed MSI and EXE | S3 onward | **Approved**; coordinator and Frank submit, the slice report lists the files |
| Any migration S5 turns out to need (none planned) | S5 | Frank, through the coordinator |
