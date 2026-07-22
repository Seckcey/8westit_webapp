# Milepost macOS agent — Slices 7.1 + 7.2 (presence, inventory, remote-in)

A lightweight macOS endpoint agent that makes a Mac **appear on the Milepost dashboard** (online/offline,
OS, IP, hardware, logged-in user), uploads a hardware/software **inventory** snapshot, and provisions
**RustDesk remote-in** through the existing 8 West relay so the Dashboard "Remote In" button works. It
speaks the **same portal API the Windows agent uses** — `enroll` / `heartbeat` / `inventory` — so it needs
**no server, database, or Windows-agent change** (see `docs/PHASE_7_MAC_COVERAGE_PLAN.md`).

**In scope (7.1 + 7.2):** enroll, heartbeat (presence), inventory, RustDesk provisioning (hash-pinned
official build, relay config, verified unattended password). **Not yet (later slices):** job/command
execution, patching, self-update, MDM/TCC pre-grant (7.3). Written in Go, standard library only (no
third-party dependencies), and runs as a launchd **LaunchDaemon** (root).

## What it reports
- **enroll** → `{enrollment_key, agent_uid (UUID), hostname, os_name:"macOS", os_version, agent_version}`; stores the returned bearer token and the RustDesk relay host/key from the response.
- **heartbeat** (every ~60s, `Authorization: Bearer`) → `{last_user, local_ip, agent_version, rustdesk_id, rustdesk_pass, rustdesk_version, rustdesk_status}` (public IP is taken from the connection server-side; `rustdesk_pass` is `''` unless the password **verifiably applied** — the server keeps prior values on `''`, the same reliability rule as Windows).
- **inventory** (every ~30 min) → `system{manufacturer,model,serial,ram_gb,os,os_build,uptime}`, `cpu{name,cores}`, `disks[]`, `network[]`, `software[]` — the exact keys `portal/lib/inventory_view.php` renders.

## Remote-in (RustDesk) — automated parts + a one-time manual admin step per Mac
The agent **automates** the reliable pieces: installs the **official RustDesk 1.4.8** (SHA-256 hash-pinned
per-arch, signature preserved with `ditto` — 8 West never re-signs a third-party binary), points it at the
8 West relay, restarts it so it registers, and reports its **Device ID** + status to the portal.

**macOS forces two admin actions that cannot be scripted headlessly** (Apple's design), so on macOS these are
a documented **one-time setup per Mac**, done by the technician/owner at the machine:

1. **Set the unattended password** — open RustDesk → **Settings → Security** → set a permanent password.
   (RustDesk's `--password` CLI requires admin *and* an installed service, and the password belongs to the
   user-session instance that serves the screen — a root/user split that isn't reliably scriptable; see
   upstream issue #11932. The agent makes one best-effort attempt and otherwise reports `manual_password`.)
2. **Grant TCC permissions** — **System Settings → Privacy & Security → Screen Recording** (add RustDesk)
   **and → Accessibility** (add RustDesk).

Until done, the device page's RustDesk status carries these as `config_warnings`, and the Remote-In page
shows the password as "not set — applied on the computer itself." Once done, **Remote In** connects through
the relay using the Device ID + that password. **Slice 7.3 (MDM) removes both manual steps at fleet scale**
(a PPPC/TCC profile pre-grants the permissions and can push the install/config).

## Files on disk
| Path | Purpose |
|---|---|
| `/usr/local/bin/milepost-agent` | the binary |
| `/Library/LaunchDaemons/com.8westit.agent.plist` | the daemon definition |
| `/Library/Application Support/8WestIT/Agent/config.json` | portal URL + enrollment key (root-only, `0600`) |
| `/Library/Application Support/8WestIT/Agent/state.json` | agent UUID + bearer token (root-only, `0600`) |
| `/Library/Logs/8WestIT/agent.log` | logs |

## Build
Requires the Go toolchain (`brew install go` or the official installer). From `agent-mac/`:
```bash
./build.sh          # → dist/milepost-agent (universal arm64 + x86_64)
```
Cross-building from another OS works too (`GOOS=darwin GOARCH=arm64 go build .`).

## Install — hosted one-liner (preferred; Slice 7.1b Stage 1)
When `mac_agent.enabled` is on and the arch binaries are staged in `installers/mac/`, the portal's
**Add Computers** page shows a copyable macOS line per deployment. On the Mac, open Terminal and paste it:
```bash
curl -fsSL "https://support.8westit.com/mac-install.php?t=<share-token>" | sudo bash
```
No build tools, no key to copy — the URL carries only a signed share token; the enrollment key is fetched
over a short-lived ticket (never in the URL). Served by `portal/public/mac-install.php`; guarded by
`tests/repo/mac_install.test.js`.

## Install — manual (technician fallback, on the Mac, as root)
Build first (previous section), then:
```bash
sudo ./install.sh --portal https://support.8westit.com --key <64-hex-enrollment-key>
```
Generate the enrollment key in the portal (**Agents & Enrollment Keys**, `enroll-keys.php` → Generate →
Copy). Within ~1 minute the Mac appears on the Dashboard. Verify immediately:
```bash
sudo /usr/local/bin/milepost-agent -once   # one enroll+heartbeat+inventory cycle, prints results
tail -f /Library/Logs/8WestIT/agent.log
```

## Uninstall
```bash
sudo ./uninstall.sh            # add --purge-logs to also remove /Library/Logs/8WestIT
```

## Security notes
- The enrollment key and bearer token live only in root-only (`0600`) files under Application Support —
  never in the repo, never sent to the browser. Written atomically (temp file + rename).
- The portal URL must be `https://`; the agent refuses `http://`.
- The agent runs no jobs and opens no listening ports in 7.1 — it only makes outbound HTTPS calls to the
  portal. Inventory commands are read-only (`sw_vers`, `system_profiler`, `df`, `sysctl`, `defaults read`).

## Tests
`go test ./...` covers the pure logic (UUID shape vs the portal contract, enroll/heartbeat body builders,
enroll-response parsing, and the `system_profiler`/`df` parsers) with no macOS calls, so it runs on any OS.
`tests/repo/agent_mac.test.js` runs `go vet` + `go test` in CI and pins the slice's invariants.

## What's next
**Slice 7.2 — Mac Remote-In:** bundle RustDesk-for-Mac (reusing the existing relay and the
`rustdesk_id`/`rustdesk_pass` heartbeat fields the portal already accepts), with a one-time TCC permission
grant per Mac for dogfood. See `docs/PHASE_7_MAC_COVERAGE_PLAN.md`.
