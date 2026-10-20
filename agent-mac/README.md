# Milepost macOS agent 0.6.1 — native operations, telemetry, health, Remote In, and Westy Companion

A lightweight macOS endpoint agent that makes a Mac **appear on the Milepost dashboard** (online/offline,
OS, IP, hardware, logged-in user), uploads a hardware/software **inventory** snapshot with bounded
read-only **host health**, and prepares
**RustDesk Remote In** through the existing 8 West relay. It speaks the same `enroll`, `heartbeat`, and
`inventory` API family as the Windows agent. Unattended Mac Remote In remains withheld until the
centralized readiness policy has both current local facts and a matching successful operator receipt.
0.6.0 adds a **managed unattended password**, **attended** Remote In (the person at the Mac clicks
Accept), and the local pairing broker for the bundled **Westy Companion** for Mac (chat and remote
support setup only). See [MACOS_REMOTE_IN_M2.md](../docs/MACOS_REMOTE_IN_M2.md) and
[MACOS_WESTY_COMPANION.md](../docs/MACOS_WESTY_COMPANION.md).
0.6.1 keeps the agent running when it cannot prove at startup that a previous user's RustDesk session
stopped. RustDesk stays off, the first heartbeat reports why, and each later setup pass proves every
previous session stopped before it starts anything. Once a user has signed out, launchctl answers
"Could not print domain: 125" for that user's GUI domain; that counts as stopped only when the same
user's background domain also confirms the service is gone.

**In scope:** enroll, heartbeat, inventory, bounded macOS host health, native operational telemetry,
durable native jobs with an isolated script identity, constrained locally allowlisted root operations,
RustDesk provisioning, and provider-neutral Remote In readiness. Signed future updates can be verified
and applied by an independent recovery watchdog that requires a nonce-bound authenticated heartbeat from
the candidate or restores the prior binary. Jamf is not required. The agent never claims it can inspect or bypass Apple's
privacy grants. See [MACOS_AGENT_OPERATIONS.md](../docs/MACOS_AGENT_OPERATIONS.md).

## What it reports
- **enroll** → `{enrollment_key, agent_uid (UUID), hostname, os_name:"macOS", os_version, agent_version}`; stores the returned bearer token and the RustDesk relay host/key from the response.
- **heartbeat** (every ~60s, `Authorization: Bearer`) → `{last_user, local_ip, agent_version, rustdesk_id, rustdesk_pass, rustdesk_version, rustdesk_status}`. `rustdesk_status.remote` is the bounded `milepost.remote_endpoint.v1` report. On 0.6.0 `rustdesk_pass` carries only a managed password this agent has just applied, beside a same-heartbeat `agent_managed` readiness fact, and only until the portal echoes its one-way digest; it is otherwise empty, and older plaintext state is removed on startup. Public IP is derived server-side.
- **inventory** (every ~30 min) → `system{manufacturer,model,serial,ram_gb,os,os_build,uptime}`, `cpu{name,cores}`, `disks[]`, `network[]`, `software[]`, plus the closed `macos_health` object documented in [MACOS_HOST_HEALTH.md](../docs/MACOS_HOST_HEALTH.md).

Host health is independent of RustDesk and Remote In readiness. It reports bounded uptime, load, memory,
FileVault, System Integrity Protection, and application-firewall observations. Unavailable or ambiguous
facts remain `null`; command output, usernames, paths, processes, and other private endpoint data are not
included. The agent continues to advertise `macos_host_health` and 0.5.0 adds capability-gated native
telemetry and jobs as documented in the operations runbook.

## Remote-in (RustDesk) — managed deployment plus controlled verification
The agent installs the reviewed **RustDesk 1.4.8** artifact (SHA-256 hash-pinned per architecture and copied
without re-signing). Before it executes RustDesk or mutates a service/configuration, it verifies the exact
version, lowercase bundle ID `com.carriez.rustdesk`, Developer ID team `HZF9JMC8YN`, deep/strict signature,
Gatekeeper acceptance, and actual Mach-O architecture. An installed artifact that fails any check is never
executed. Service setup uses embedded, reviewed 1.4.8 launchd definitions rather than RustDesk's ineffective
macOS `--install-service` path. The root daemon and current `gui/<uid>` agent are bootstrapped explicitly;
the user domain is a fallback. The definitions contain no shell wrapper and no root-owned `/tmp` log path.

Relay configuration is merged narrowly: only Milepost-owned relay keys and `stop-service` are changed;
unknown TOML fields and sections remain intact. User configuration is written atomically with the exact
console user's UID/GID, while root configuration and launchd files are hardened separately. Heartbeat relay
rotations, including explicit clears, are persisted and invalidate in-flight readiness/provisioning results.

A separate cancelable worker observes the same artifact facts, machine and console-user launchd services,
serving-context configuration/credential/ID presence, and TCP reachability to rendezvous `21116` and relay
`21117`. Heartbeat only copies the worker's cached snapshot, and the five-minute provisioning path runs as
serialized background work so it cannot hold presence hostage.

**Managed unattended password (0.6.0).** When the portal accepts the `macos_rustdesk_managed_credential`
capability, the agent generates a random 32-character password and applies it with RustDesk 1.4.8's
root-only `--password` command. That command line is briefly visible to root and to endpoint-security
tools that record process arguments; the founder accepted this exposure on 2026-10-18 (the Windows agent
has the same property). The password is never written to the agent's state, status, or logs. It travels
once in the authenticated heartbeat's `rustdesk_pass` field, and only until the portal returns its
one-way digest; the agent keeps only a non-reversible fingerprint. A failed apply is retried at most
every ten minutes, never restarts RustDesk, and an administrator reset rotates it. Older agents keep the
M1 workflow, in which an administrator sets the password locally in RustDesk and records it through
Milepost's protected admin form. Both RustDesk's local encrypted password and salt must be present.
Their values are used only as private HMAC inputs and never treated as proof of a successful operator
session.

**Attended Remote In (0.6.0).** RustDesk's default approval mode lets the person at the Mac click Accept.
The agent reports whether that click approval is allowed (`approval`) and whether the permanent password
is enabled (`permanent_password`); the portal offers an attended connection whenever the current setup
facts pass, without a stored password or a prior test receipt.

**Verification lifetime.** A successful unattended test stays valid until the Mac's remote setup
generation changes (artifact, relay, ID, credential, approval or verification options, or agent token),
for at most 30 days; `remote_access.mac_verification_max_age_hours` can shorten it.

Apple privacy consent is not asserted by the daemon. Public preflight APIs describe the calling process,
not RustDesk, and managed profiles do not justify a blanket promise that all current/future macOS releases
silently grant every permission. Jamf is an optional future deployment/profile channel, not a runtime
dependency of this agent and not part of the license-free M1 pilot. Milepost requires a matching,
controlled real-session receipt before normal Remote In is allowed.

The readiness object never includes the raw ID, relay/key, signature fingerprint, username, filesystem
path, PID, password, encrypted credential, command output, Jamf state, or agent token. Its opaque
generation changes with the tested artifact, identity, relay configuration, local encrypted credential,
or agent token generation. No console user means no ID query: root identity is never reported as serving.

## Files on disk
| Path | Purpose |
|---|---|
| `/Library/Application Support/8WestIT/AgentRuntime/milepost-agent` | root-owned, user-traversable daemon/helper binary (`0755`) |
| `/Library/Application Support/8WestIT/AgentRuntime/milepost-agent-watchdog` | independent root-owned recovery watchdog executable (`0755`) |
| `/Library/LaunchDaemons/com.8westit.agent.plist` | the daemon definition |
| `/Library/LaunchDaemons/com.8westit.agent-update-watchdog.plist` | periodic update transaction/recovery watchdog |
| `/Library/Application Support/Milepost/update-public-key` | pinned Ed25519 release public key (`0600`) |
| `/Library/Application Support/Milepost/updates/` | root-only transaction, receipt, outcome, candidate, and retained prior-binary backup |
| `/Library/LaunchDaemons/com.carriez.RustDesk_service.plist` | embedded RustDesk 1.4.8 system service definition (`root:wheel`, `0644`) |
| `/Library/Application Support/8WestIT/AgentRuntime/com.carriez.RustDesk_server.plist` | package-private Aqua-only definition, explicitly bootstrapped only for the observed console UID (`root:wheel`, `0644`) |
| `/var/root/Library/Preferences/com.carriez.RustDesk/RustDesk2.toml` | root relay configuration (`root:wheel`, `0600`) |
| `~/Library/Preferences/com.carriez.RustDesk/RustDesk2.toml` | serving user's atomically merged relay configuration |
| `/Library/Application Support/8WestIT/Agent/config.json` | portal URL + enrollment key (root-only, `0600`) |
| `/Library/Application Support/8WestIT/Agent/state.json` | agent UUID, bearer token, and bounded active/ever-managed UID ownership ledgers (root-only, `0600`) |
| `/Library/Logs/8WestIT/agent.log` | logs |
| `/var/run/com.8westit.agent/westy.sock` | 0.6.0 local Westy Companion broker socket in a root-owned `0755` directory (recreated at each start; reset at boot) |
| `/Applications/Westy Companion.app` | optional bundled companion (installed only when its notarized zip is pinned) |
| `/Library/LaunchAgents/com.8westit.westy-companion.plist` | starts the companion in each GUI login session (`root:wheel`, `0644`) |

## Build
Requires the Go toolchain (`brew install go` or the official installer). From `agent-mac/`:
```bash
./build.sh          # → dist/milepost-agent (universal arm64 + x86_64)
```
Cross-building from another OS works too (`GOOS=darwin GOARCH=arm64 go build .`).

## Install — hosted one-liner (preferred)
When `mac_agent.enabled` is on and the arch binaries are staged in `installers/mac/`, the portal's
**Add Computers** page shows a copyable macOS line per deployment. On the Mac, open Terminal and paste it:
```bash
curl --proto '=https' --proto-redir '=https' -fsSL "https://support.8westit.com/mac-install.php?t=<share-token>" | sudo bash
```
No build tools, no key to copy — the URL carries only a signed share token; the enrollment key is fetched
over a short-lived ticket (never in the URL). Served by `portal/public/mac-install.php`; guarded by
`tests/repo/mac_install.test.js`.

## Install — manual (technician fallback, on the Mac, as root)
Build first (previous section), then:
```bash
sudo ./install.sh --portal https://support.8westit.com --key-stdin
```
Generate the enrollment key in the portal and paste it into the hidden prompt. This keeps the secret out
of shell history and process listings. For unattended packaging, use `--key-file /absolute/path` with a
root-owned, non-linked regular file at exactly `0600`; the installer opens it once, verifies the descriptor
identity, and accepts only a bounded 64-hex value. Within ~1 minute the Mac appears on the Dashboard. The
installer runs its one-shot check before starting the resident daemon. Afterward, inspect the daemon without
starting a competing stateful process:
```bash
sudo launchctl print system/com.8westit.agent
tail -f /Library/Logs/8WestIT/agent.log
```

## Uninstall
```bash
sudo ./uninstall.sh            # add --purge-logs to also remove /Library/Logs/8WestIT
```
Uninstall first proves the Milepost daemon absent, then reads the bounded durable UID ledger so the
resident reconciler cannot add or start a user between the ownership snapshot and cleanup. It next
proves the RustDesk helper and every bounded ever-managed user job absent, then uses the protected agent
helper to remove only the managed
relay fields and the password/salt that could recreate Milepost's unattended endpoint, executing user
file cleanup as each cleanup-owned UID and re-reading every file for proof. The current console user is
never inferred to be Milepost-owned. Unknown TOML, unsafe or
unreadable files, missing/malformed ownership state, unresolved users, or unverified launchd targets abort
before definitions, state, or the cleanup helper are deleted. `RustDesk.app` and unrelated RustDesk
preferences are preserved.

Milepost 0.2.x never installed or owned the generic vendor path
`/Library/LaunchAgents/com.carriez.RustDesk_server.plist`. If that path exists, provisioning and uninstall
fail closed without deleting it. On a development Mac that ran an unshipped pilot, a technician must
validate and remove that residue manually, reboot to retire any old session-type job, and retry. A
pre-existing user/vendor RustDesk deployment is not silently claimed as Milepost state.

The teardown ownership boundary is explicit: a UID enters the durable cleanup ledger before its Milepost
provisioning worker may mutate configuration or start a job, and it is never pruned from that ledger even
after its job is verified stopped. For such a UID, the unattended password/salt pair and Milepost relay
keys are cleanup-owned even if the credential was typed through RustDesk's UI. A separate active-job
ledger may be pruned only after exact launchd absence is proved. Uninstall does not claim or delete the
app, user identity, comments, NAT state, or any unrelated preference.

## Security notes
- The enrollment key and bearer token live only in root-only (`0600`) files under Application Support —
  never in the repo, never sent to the browser. Written atomically (temp file + rename).
- The portal URL must be `https://`; the agent refuses `http://`.
- Relay configuration is never authorization: if the portal bearer token is absent after startup,
  revocation, or failed re-enrollment, normal RustDesk provisioning is denied at scheduling,
  coordinator, and worker boundaries. Exact endpoint-disable work remains allowed.
- There is no server on any network port: the agent opens no listening TCP or UDP port. Its only
  listener is the 0.6.0 local Unix socket for Westy Companion, which serves only the current console
  user (kernel-attested UID and login session) and only two requests: mint one chat-only pairing through
  `/api/desktop_pair.php`, or read enum-only RustDesk setup facts. The agent bearer token never crosses
  it. Native jobs arrive only through outbound HTTPS polling; it makes outbound HTTPS calls to the portal and
  bounded TCP reachability checks to the configured relay on `21116`/`21117`. Inventory and readiness
  observation are bounded; the trusted per-user RustDesk `--get-id` call may initialize RustDesk's own
  ID/salt on first use. Provisioning remains a serialized, watchdog-bounded background path.
- An independent one-second local console supervisor treats login, logout/LoginWindow, and fast user
  switching as authorization boundaries even while portal HTTP or inventory work is blocked. Every edge
  raises a persistent monotonic barrier, cancels old normal provisioning, performs an initial stop, waits
  for the canceled worker, and proves absence again. The portal loop persists its own final proof before
  acknowledging that exact latest epoch; stale and A-to-B-to-A completions cannot reopen the barrier.
  The installer-time one-shot uses a temporary watcher with the same monotonic fail-closed posture; any
  observed edge disables the endpoint, republishes blocked readiness, and fails until a stable retry.
- RustDesk command output and config reads are size-bounded. Config reads reject symlinks and special
  files; no global process search/kill, `sudo open`, or runtime service script is used. The only password
  argument is the managed unattended password passed to RustDesk's root-only `--password` command
  described above.
- The embedded launchd definitions are attributed to the RustDesk 1.4.8 sources beside the templates.
  Upstream's tag identifies its license as AGPLv3; third-party notice/license review remains an explicit
  distribution gate rather than a conclusion made by this pilot.

## Tests
`go test ./...` covers the portal payloads, bounded health commands and parsers, explicit health unknowns/timeouts, exact launchd templates/plans, artifact-validation plan and
actual architecture fold, TOML preservation/injection defense, bounded/special-file-safe reads, relay
rotation epochs, password-plus-salt generation, nonblocking serialized provisioning, the managed
credential handoff, the companion broker's kernel peer check and reply allowlist, and inventory parsers.
The suite has no Mac dependency and runs on any OS; the darwin-only socket tests run in CI's native
macOS job, which also builds and tests Westy Companion (`agent-mac/companion`). CI vets and cross-builds
Darwin arm64 and amd64.

## Pilot boundary
This build supplies M1 readiness infrastructure plus the 0.6.0 managed-credential, attended, and Westy
Companion code, not proof of production-ready unattended Mac support.
The Apple-silicon/Intel, current/N-1 macOS, user-switch, lock, logout, reboot, permission-revocation,
network-failure, secret-inspection, and rollback matrix still requires real lab evidence before customer
rollout. If Jamf is later selected, its packaging/profile behavior needs its own separate validation.
