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
| **S2** Module fetcher | Agent N (bundled) + portal | Agent fetches `execution` and `computer_use` modules; module folder; heartbeat module state; portal module download endpoint; terminal and Companion resolve runtimes from the module folder first; agent N accepts the v2 `core` update directive | S1 live | **Highest** |
| **S3** Core MSI | Agent N+1 build (not released) | `core` layout in WiX, build, catalog and signing workflow; size gate; upgrade tests N to N+1 | S2 merged | High |
| **S4** Portal serving + update path | Portal deploy | Catalog schema v2; capability-gated update directive; drift check | S3 merged | High |
| **S5** Direct MSI delivery | Portal + agent N+1 | Link serves the MSI; file-name token; token exchange; `ENROLLTOKEN`; deploy page; agent reports into the S1 funnel | S3 merged | **Highest** |
| **S5b** Stored enrollment credential | Portal in round A and Windows agent 1.29.1 in round B | Record the accepted setup link and credential fingerprint. Refresh a stale code for a signed-in computer. Keep the previous credential until the exchange accepts the replacement. [S5b design](AGENT_INSTALL_S5B_CREDENTIAL_REFRESH.md) | S5. Round A and its migration precede the first core MSI rollout. Publish round B before removing the `.cmd`. Keep the signed 1.29.0 unpublished. | **Highest** |
| **S6** Updater without scripts | Agent N+1 (1.29.0, with S3) and a portal deploy | No `.cmd`, no `schtasks.exe`; compiled-in signer check (EKU plus subject plus root) on every package, pulled forward from S7; "stop" answer and counted refusals for a refused key; spec in [AGENT_INSTALL_S6_UPDATER.md](AGENT_INSTALL_S6_UPDATER.md) | S2 merged | **Highest** (security review by Fable and a second Astra read) |
| **S7a** Portal cleanup before rollout | Portal | Retire raw-key downloads and MSI patching. Report fleet version bands and download counts. [S7 split, §3](AGENT_INSTALL_S7_SPLIT.md#3-s7a-safe-before-any-rollout) | S5b round B merged. Verify immutable mode before deploying. | Normal |
| **S7b** Cleanup after rollout | Portal and agent N+2 | Retire the .cmd and modular media after the core rollout. Update signer checks and LAN deployment in N+2, then retire the remaining v1 paths. [S7 split, §4](AGENT_INSTALL_S7_SPLIT.md#4-s7b-what-must-wait-and-for-exactly-what) | Fleet, publication, install and download gates for each step in §4 | Normal |

Order: S1, then S2, S3, S4 in sequence. S5 after S3. S6 any time after S2 (second Astra worktree).

Side items and where they land:

| Item | Slice |
|---|---|
| Refused enrollment for a deleted or archived key: the server answers a definitive "stop" and counts it instead of writing one audit row per attempt; agents that understand "stop" back off for days (Frank, 2026-12-01) | S6 (it changes `enroll.php`'s failure throttle, so it is not in S1) |
| `endpoint_terminal.php` polled every 2 s per device | **S2b**, its own slice after S2: slowing the poll changes the 15-second presence rule the portal uses for "terminal available", so it is not a small fix |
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

- The ticket's nonce supplies the 16-hex attempt ID `dl` for the bootstrap. On the direct MSI path,
  the first six hex digits come from the key-row HMAC and the next ten from the HMAC of the key ID
  and lowercase agent UID. Agent and exchange rows carry `kid=<key row id>` immediately after `dl`.
- The bootstrap reports `src=bootstrap` and the installed service reports `src=agent`. The MSI has
  no reporting action. Server-written rows omit `src`.
- The `.cmd` chain's unelevated stage never reports (it never touches the ticket or the network),
  so "never run", "UAC declined" and "blocked before the bootstrap" are one bucket until S5.
- Stage beacon: `POST /installer_stage.php`, small strict JSON, one credential in the
  `Authorization` header. The service uses `Milepost-Enroll-Token <token>` for `agent_start`,
  `enroll_exchange`, `rustdesk_install`, `module_fetch` and `complete`. The bootstrap uses
  `Milepost-Install <ticket>`.
- Telemetry never blocks: a failed audit write or a refused beacon changes nothing about the install.

### 3.2 Package catalog schema v2 (S3 builds it, S4 serves it)

`milepost.windows-packages.v1` stays published, byte for byte, for agents older than N. Agents on N
or later read `milepost.windows-packages.v2`:

- `packages` has one entry, `core`, and no variant level. `features.included` is exactly
  `["agent", "companion", "remote"]` (the order agent N checks). `payloads` is always empty (no
  external cabinets). The file is `agent-template-core.msi`.
- Size gate: the core MSI is under 30,000,000 bytes, checked by the build, the MSI validator, the
  release interlock and agent N. From S6 on the agent's own hard limit is 60,000,000 bytes
  (coordinator, 2026-12-02), so a later release can grow without first replacing the updater that
  has to install it; the build and release gates stay at 30,000,000.
- Runtimes are not in the package. The catalog and the MSI seal (`MP_PACKAGE_MODULES`) list the
  build's two runtime pins, so agent N can bring them into its store before it applies the update.
- The exact catalog, the seal and the catalog-to-directive mapping are in the
  [S3 spec](AGENT_INSTALL_S3_CORE_MSI.md), section 3. `main` builds only this package from S3 on;
  N's v1 packages are built from bc82f05d.
- The update directive is capability-gated (3.5).

### 3.3 Modules (S2)

Detail: [S2 spec](AGENT_INSTALL_S2_MODULES.md).

- Module names are a closed set compiled into the agent: `execution` (Codex) and `computer_use`
  (Cua). RustDesk ships inside the MSI and is not a module.
- **Trust is the size and SHA-256 compiled into the signed agent and Companion**, the rule the
  runtimes already follow today. The server never tells an agent what to run; it serves bytes the
  agent asks for by hash: `GET /api/agent_module.php?name=<name>&sha256=<64 hex>` with the agent
  token, `Range` supported so a download can resume. There is no manifest endpoint and no
  server-supplied hash to trust, so a compromised portal can waste bandwidth and nothing more, and
  there is no downgrade. The cost, accepted: a runtime update is still an agent release, but an
  agent release whose runtime pins did not change downloads only the core MSI.
- Module store: `<install dir>\modules\<name>\<version>\<file>` under Program Files (writable by
  SYSTEM and Administrators only, executable by users, allowed by default AppLocker rules). The
  agent downloads to `<file>.part`, verifies, then renames. Runtime resolution for the terminal and
  the Companion: module store first, the bundled Program Files copy second; the existing
  verify-under-lock check still decides whether a file may run.
- A real uninstall removes the store; a major upgrade does not.

### 3.4 Heartbeat module state (S2)

The agent adds to its heartbeat body:

```json
"modules": [ { "name": "execution", "version": "0.160.1", "state": "ready", "error": "", "pct": 100 } ]
```

- `state`: `absent`, `adopting`, `downloading`, `verifying`, `ready`, `failed`, `blocked` (the
  module folder is not protected). `error` is a slug from a fixed list, never free text.
- Remote support keeps reporting through the existing `rustdesk_status`; there is no new key for it.
- Capability `modules_v1` in the agent's capabilities tells the server the agent has the fetcher.
- The computer page shows one "Westy tools" row (ready, getting ready, waiting to try again,
  blocked). Storing the state is one additive migration, `agents.modules_json TEXT NULL`
  (approved through the coordinator, 2026-12-01: additive only).

### 3.5 Update directive (S4)

| Agent reports | Directive offers |
|---|---|
| older than 1.26.19 | the existing embedded bridge to N |
| 1.26.19 up to N-1 | N from the v1 catalog (bundled) |
| N or later with `modules_v1` | N+1 from the v2 catalog (core) |

The v2 directive lists the runtime pins of the build it offers (`package.modules`). Agent N
prefetches those into its module store and applies the update only when they are all present and
verified, so Westy and the terminal never lose their runtime during the upgrade. The prefetched
files are data until the new agent verifies them against its own compiled-in pins.

### 3.6 File-name token and token exchange (S5)

- File name: `Milepost-<ClientSlug>-k<id>-<mac>.msi`. `<id>` is the enrollment-key row id in base
  36; `<mac>` is 26 lowercase Crockford base-32 characters (130 bits) of an HMAC over the id with its
  own purpose label. Lowercase and case-insensitive on purpose: Windows and browsers do not preserve
  case reliably. The agent finds the token with one anchored pattern anywhere in the base name, so
  `Milepost-Acme-k1z-….msi`, `… (1).msi` and `… - Copy.msi` all work.
- The MSI records `OriginalDatabase` (the path it was run from) in the agent's registry key with a
  plain registry row: no custom action. `msiexec /i <msi> /qn ENROLLTOKEN=<token>` is the documented
  silent path and wins over the file name. At startup the service puts the instruction in the
  protected `EnrollKey` slot and clears both intake values. The slot accepts a token or a 64-hex key.
- `portal/lib/installer_delivery.php` owns the token functions. `portal/lib/enroll_exchange.php`
  resolves the verified key ID and constructs the closed input for the enrollment handler.
- `POST /api/enroll_exchange.php` accepts the token and the ordinary device fields. `enroll.php`
  handles the transaction, customer and tenant checks, shared refusal window and response. The raw
  enrollment key stays on the server. Turning off or expiring the key also disables its MSI token.

## 4. Security model for the two highest-risk slices

Each spec carries the full threat list with the test that covers each line. The rules that will not
bend:

**S2 (SYSTEM runs downloaded executables)**
1. Trust comes from the size and SHA-256 compiled into the signed agent, never from the server.
2. Verify in staging, promote by rename, execute only from the promoted path. The module folder is
   never user-writable; the agent checks the folder's ACL and refuses a module whose folder or file
   is a reparse point or is writable by a non-admin.
3. One agent build accepts exactly one build of each runtime, so there is no downgrade.
4. A refused module is `blocked`, reported in the heartbeat, retried with back-off, and never
   stops the service.
5. Download is resumable, size-capped by the compiled-in pin, and limited on both sides: back-off
   in the agent, and at most four downloads at once for the portal and one per agent.
6. On N the bundled runtime is adopted by hard link (copy as the fallback), so adoption costs no
   disk space and no download.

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
   upgrade the agent adopts the bundled runtimes into the module folder (verify, then hard link;
   copy where a link cannot be made) or fetches them, switches the terminal and the Companion to the module folder, and reports
   `modules_v1`. Rollback is the current package.
2. **N is not rolled out until S3 and S4 are merged and the N to N+1 upgrade test passes in CI**,
   so the update contract N carries is proven against a real core MSI before any device depends on
   it. Then canary (8WV-FRANKIE), then fleet, each with Frank's rollout approval.
3. **N+1** (S3, S4, S5): core-only MSI. Offered only per 3.5. The major upgrade removes the bundled
   runtime files from Program Files; the module folder is not an MSI component, so it stays.
4. New installs after N+1: MSI download, one UAC prompt, enroll by token exchange, RustDesk from
   the bundled installer, modules in the background.
5. S7a removes the legacy byte-patch mode before the rollout. S7b removes the `.cmd` and the modular cabinets once the fleet is on N+1, under the conditions in the S7 split.

## 6. Gates that need a decision before the slice starts

| Gate | Slice | Who |
|---|---|---|
| Migration for heartbeat module state | S2 | **Approved** through the coordinator (2026-12-01), additive only; up and down SQL in the S2 spec, tested on the lab against the production schema shape |
| Rollout of agent N and of N+1 (named clients or all) | S7 | Frank |
| Pin on the signing-profile EKU plus subject instead of per-release thumbprints | S6 (pulled forward from S7 by the coordinator, 2026-12-02) | **Approved** (Frank, 2026-12-01); thumbprints stay as a fallback for one release and S7 removes that route |
| AV false-positive submissions for each new signed MSI and EXE | S3 onward | **Approved**; coordinator and Frank submit, the slice report lists the files |
| Any migration S5 turns out to need (none planned) | S5 | Frank, through the coordinator |
| Six nullable credential columns on `agents` | S5b round A | Frank approves the migration through the coordinator. Deploy the portal code first, apply the migration, and run the credential report before rolling out the 1.29.1 core MSI. |
