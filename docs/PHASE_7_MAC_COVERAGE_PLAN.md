# Phase 7 — Broader Coverage: macOS endpoint support (PLAN)

> **Historical plan only.** All status, password-handling, automation, and TCC/PPPC instructions below are
> obsolete unless the current contracts explicitly repeat them. Use `docs/MACOS_LINUX_AGENT_GAMEPLAN.md`
> and `docs/MACOS_REMOTE_READINESS_M1.md` (2026-08-14), which reflect Apple's current constraints and the
> fail-closed verification boundary. Do not use this file to authorize or operate new Mac agent work.

**Status: Slice 7.1 IMPLEMENTED (agent code, merged PR #114 — dogfood on a Mac pending); 7.1b, 7.2, 7.3
remain PLAN.** This is a forward plan for founder approval; only 7.1's agent code has landed. Phase 7 overall is *Broader coverage* (macOS, Linux, network/SNMP, broader inventory). Founder-chosen
build order (2026-07-21): **macOS → Linux → network/SNMP → broader inventory**. This document scopes the
macOS track into three additive slices; each is its own approval-gated increment.

Guiding constraint (why this is low-risk): the portal API is already **agent-agnostic**. `enroll` /
`heartbeat` / `inventory` are token-based JSON over HTTPS with no Windows assumptions, and the `agents` table
keys off `os_name` / `os_version` (there is **no** "platform" column to add). A Mac appears on the dashboard
with **zero server or schema change** — see the verified contract in slice 7.1. Remote access is purely
**additive** on top of that, reusing the existing RustDesk relay and the `agents.rustdesk_id` /
`rustdesk_pass` columns the heartbeat already accepts.

The macOS wider-rollout gate is the analog of the Windows Authenticode gate
(`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`): dogfood on one Mac needs no signing; a fleet needs
Apple **Developer ID signing + notarization** and a founder go-decision.

---

## Runtime decision (applies to all macOS slices)

Recommended: **Go** — a single self-contained universal binary (arm64 + x86_64), no runtime to install,
easy to sign/notarize later. Alternatives: **Swift** (most native; revisit if a later slice needs deep
macOS/MDM hooks) or **cross-platform .NET** (reuses the team's C#, but the current agent is net48/Windows-only
so a cross-platform rewrite is a bigger lift than the first slice warrants). To be confirmed by the founder
before build.

---

## Slice 7.1 — macOS presence agent ("Macs show up")

**Status: IMPLEMENTED** (agent code in `agent-mac/`, merged PR #114). It is a real compiled program (a Go
binary) that runs as a launchd **daemon** — the macOS analog of the Windows service — not "just a script."
The current `install.sh` is a **command-line** installer for dogfood/technicians; a **client-friendly
double-click installer served from "Add Computer"** is Slice 7.1b below. End-to-end dogfood on a real Mac
is still pending.

**Goal.** A macOS endpoint enrolls, heartbeats, and reports basic inventory to the existing portal, so Macs
appear on the Dashboard as online/offline with OS, IP, hardware basics, and logged-in user.

**Non-goals (each a later slice):** remote-in, jobs/command execution, patching, self-update, Apple
signing/notarization for wide rollout. Dogfood on **one** 8 West Mac only.

**Architecture (mirrors the Windows agent):**
- A **launchd LaunchDaemon** running as root at boot (`KeepAlive`) — the macOS analog of the Windows SYSTEM
  service.
- State in `/Library/Application Support/8WestIT/Agent/` — `agent_uid` (GUID) + bearer `token`, root-only
  (chmod 600) — paralleling `C:\ProgramData\8WestIT\Agent\`.
- Install parallels `msiexec ENROLLKEY=… PORTAL=…`: an install script (later a signed `.pkg`) takes the
  enrollment key + portal URL, generates the GUID, enrolls, stores the token, loads the daemon.

**Exact API it calls (verified against the live contract — proves no server change):**
- `POST /api/enroll.php` → `{enrollment_key, agent_uid, hostname, os_name:"macOS", os_version,
  agent_version}` → stores the returned `token` (ignores the `rustdesk` block).
- `POST /api/heartbeat.php` (Bearer) every ~60s → `{last_user, public_ip, local_ip, agent_version}` (omits
  the RustDesk fields — all optional server-side). Returns `{ok, pending_jobs}`.
- `POST /api/inventory.php` (Bearer) periodically → a JSON snapshot from `sw_vers`, `system_profiler`,
  `sysctl`, `scutil` (model, CPU, RAM, disks, OS, logged-in user via `stat -f%Su /dev/console`).

**Deliverables / repo layout:** a new `agent-mac/` (sibling of `agent/`) — Go source, the LaunchDaemon
plist, `install.sh` / `uninstall.sh`, `README.md`. Optional test-only CI job (macOS runner or linux
cross-compile + `go vet`), no secrets. **No change** to `portal/`, the DB, or the Windows agent.

**Acceptance:** install on one Mac → online on the Dashboard within ~1 min with correct macOS version + IP;
the device page shows its inventory; stopping the daemon flips it offline; **zero** impact on Windows agents
or the portal. Cosmetic follow-up (not blocking): the device page offers Windows-centric actions
(Run PowerShell, etc.) that don't apply to a Mac — per-OS hiding/adapting is a later polish slice.

---

## Slice 7.1b — Client-friendly `.pkg` installer + "Add Computer" integration

**Status: STAGE 1 (hosted one-liner) IMPLEMENTED — 2026-07-21.** The founder-chosen interim delivery is a
**hosted one-liner**: `portal/public/mac-install.php` (behind the DEFAULT-OFF `mac_agent.enabled`
kill-switch) serves a bash installer whose shareable URL carries only a **signed share token** — the
enrollment key travels solely over a short-lived, ticket-authenticated sub-request (the Phase 1D pattern),
never in a URL. The Add Computers page shows a copyable
`curl -fsSL "…/mac-install.php?t=<token>" | sudo bash` line per deployment when the switch is on. The
pre-built arch binaries live in `installers/mac/` (outside the DocumentRoot, placed out-of-band like the MSI
templates). Guard: `tests/repo/mac_install.test.js`. The `.pkg` double-click experience below remains the
**Stage 2** end-state and still needs the Apple Developer ID.

**Goal.** A non-technical client downloads a Mac installer from the portal's **Add Computer** menu and
**double-clicks** it — no Terminal, no CLI — the macOS analog of the served Windows MSI. (Slice 7.1's
`install.sh` is fine for 8 West technicians dogfooding; this slice is what clients use.)

**What it takes:**
- **A `.pkg`** (Apple's native double-click installer) that bundles the 7.1 agent binary + launchd plist,
  with a `postinstall` script that writes `config.json` (portal URL + enrollment key) and loads the daemon.
  Built with `pkgbuild`/`productbuild` — mechanically straightforward.
- **The real gate — Gatekeeper.** A **downloaded** `.pkg` must be **Apple Developer ID-signed AND
  notarized**, or macOS blocks it with a scary "unidentified developer / can't be opened" message — exactly
  what breaks the client experience. So this slice depends on an **Apple Developer ID** (the same identity
  needed for 7.3) — it is the macOS analog of the Windows Authenticode gate, and its own approval-gated step.
- **Carrying the enrollment key** (like the Windows MSI carries `ENROLLKEY`): the **Add Computer → macOS**
  flow generates/selects an enrollment key and produces a `.pkg` with that key embedded, `productsign`-signed
  and notarized. A site reuses one key across many Macs, so notarize **once per key** and cache the `.pkg`
  (notarization takes a few minutes; cached for every later download) — mirroring Milepost's existing Windows
  installer-delivery discipline. *Alternative that avoids per-key notarization:* notarize **one generic**
  `.pkg` and deliver the key via a downloadable **configuration profile** (`.mobileconfig`) the client
  double-clicks and approves in System Settings — two double-clicks, still no CLI, simpler signing.
- **Portal work (new — unlike 7.1, which touched no portal):** add a **macOS** option to the Add Computer /
  installers page that serves the notarized `.pkg`, plus a small build/signing pipeline (the analog of the
  Windows template + signing pipeline).

**Dependency note:** 7.1b needs the Apple Developer ID before it can ship a clean double-click experience;
until then, technicians can still install via 7.1's `install.sh`. Standing up the Developer ID here also
satisfies the signing half of 7.3.

**Acceptance:** from the portal, an operator picks Add Computer → macOS, downloads a `.pkg`, and a
non-technical user double-clicks it (no Gatekeeper block) → the Mac enrolls and appears on the Dashboard.

## Slice 7.2 — macOS Remote-In (the important one)

**Status: AGENT-SIDE IMPLEMENTED; end-to-end remote SESSION PAUSED / not yet working — 2026-07-21 (agent
0.2.5); dogfood on SCOTTs-Mac-mini.** The agent automation below all works (install, relay config +
restart-to-register, Device ID, presence, inventory; password = documented manual step). **But clicking
"Connect to this computer" still fails with RustDesk "Failed to secure tcp: deadline has elapsed."** The
relay VPS is healthy (ports 21116–21119 all reachable), so the remaining blocker is **operator/connecting-side
relay+Key config** (the machine you connect FROM must have `relay.8westit.com` + the matching Key) — untested
this round because the operator was inside another remote session and couldn't change that machine's RustDesk
network settings. **Remote-in is paused as "unable to complete this round"; revisit deliberately (verify the
connecting client's relay Key), not by churning agent versions.** Details/breadcrumbs in the session memory
note `mac-72-rustdesk-password-open`.

`agent-mac/rustdesk.go` **automates** the reliable pieces: installs the
**official, hash-pinned** RustDesk 1.4.8 (SHA-256 verified per-arch; never re-signed), writes the relay TOML
matching the Windows `WriteToml()`, **restarts** RustDesk so it registers with the relay, reads the
**Device ID** in the console-user (serving) context, and reports `rustdesk_id / rustdesk_version /
rustdesk_status` on the heartbeat — the same fields the Windows agent sends, so the portal needed **zero
changes**. Agents enrolled before 7.2 backfill the relay host/key by re-enrolling (same row).

**The unattended password is a documented ONE-TIME MANUAL step on macOS, not a defect.** Confirmed in the
2026-07-21 dogfood (RustDesk error `Installation and administrative privileges required!` + upstream issue
#11932): `--password` needs admin **and** an installed service, while the serving instance runs in the user
session — a root/user split that isn't reliably scriptable headlessly. The agent makes ONE best-effort root
attempt and otherwise reports `manual_password` (no churn), surfacing both this and the TCC grants in
`config_warnings`. **Per-Mac one-time setup (technician/owner at the machine):** (1) RustDesk → Settings →
Security → set a permanent password; (2) grant Screen Recording + Accessibility. Then **Remote In** connects
via Device ID + password. This is the same class of manual admin action Apple already forces for TCC; **full
automation of both is Slice 7.3 (MDM: PPPC/TCC profile + pushed install)** — the honest boundary for 7.2.
Guard: `tests/repo/agent_mac.test.js`.

**Goal.** The Dashboard "Remote In" button works for a Mac, through the **existing** RustDesk relay, with
the same operator experience as Windows.

**Why it's mostly reuse (no new server/relay):**
- The **RustDesk relay** (`hbbs`/`hbbr`) already runs and is OS-agnostic — Macs connect to the *same* relay.
- The `agents` table already has `rustdesk_id` / `rustdesk_pass`, and `heartbeat.php` already accepts
  `rustdesk_id` / `rustdesk_pass` / `rustdesk_status`. The "Remote In" button reads those. **The server side
  already works for any OS** — a Mac just has to populate those fields.

**The Mac-agent work:**
- Bundle + install **RustDesk for macOS** (hash-pinned `.dmg` / `.pkg`, same pinning discipline as the
  Windows agent's pinned RustDesk), point it at the relay, set a strong **unattended password**, enable
  unattended access.
- Report the RustDesk **ID + password + status** up via the heartbeat fields the portal already consumes →
  the button lights up for that Mac.

**The genuinely Mac-specific hurdle — TCC permissions.** Unattended remote control on macOS requires the
RustDesk helper to be granted, in System Settings → Privacy & Security: **Screen Recording** and
**Accessibility** (sometimes **Full Disk Access**). By Apple's design these cannot be silently auto-granted.
Two paths:
- **Managed (fleet):** push a **PPPC / TCC configuration profile via MDM** that pre-grants those permissions
  to the RustDesk helper's stable signed bundle ID → fully unattended, no user interaction. This is the
  at-scale answer.
- **Manual (dogfood / a few Macs):** grant the two toggles by hand once per Mac at install.

**8 West reality (2026-07-21):** no MDM is in place today; adopting one is a near-term goal. So the practical
sequencing is: **7.2 ships with the manual TCC grant** (fine for the first Macs), and full unattended remote
is gated on 7.3.

**Acceptance:** on the dogfood Mac, after granting Screen Recording + Accessibility to the RustDesk helper,
"Remote In" opens a working unattended session through the relay; the Mac's RustDesk ID/status show on the
device page.

---

## Slice 7.3 — Fleet-ready Mac remote (unattended at scale)

**Goal.** Unattended Mac remote with no per-machine hand-clicking, safe to roll out beyond dogfood.

**What it takes:**
- **Adopt an MDM** (Jamf / Kandji / Mosyle / Apple Business Manager + profiles) — 8 West has none yet; this
  is the prerequisite decision. The MDM pushes:
  - a **PPPC/TCC profile** pre-granting Screen Recording + Accessibility to the RustDesk helper's signed
    bundle ID (removes the manual step from 7.2), and
  - optionally the agent `.pkg` itself for zero-touch install.
- **Apple Developer ID signing + notarization** of the agent and a **stable signed bundle ID** for the
  RustDesk helper (the TCC profile targets that bundle ID). This is the macOS analog of the Authenticode
  wider-rollout gate — its own approval-gated step.
- A **founder go-decision** to widen the Mac install base (parallels the Windows wider-rollout gate).

**MDM options (all can push the PPPC/TCC profile we need). Every MDM — open-source or commercial — pushes
through Apple's APNs, so an Apple Push certificate via Apple Business Manager is required regardless:**

| Option | What it is | Fit |
|---|---|---|
| **Fleet** (fleetdm) | Open-source, osquery-based; real MDM (profile delivery incl. PPPC/TCC) **with a UI**; self-host or cloud | **Evaluate first** — has a UI, doubles as Mac inventory/telemetry (complements Milepost), does exactly the TCC-profile job |
| **NanoMDM** | Minimal, modern, scalable MDM server (Go), self-hosted | Lean/self-hosted; you build tooling around it |
| **MicroMDM** | The original open-source macOS MDM server (Go) | Proven but bare-bones; you build the UX |
| Commercial (if not self-hosting) | Mosyle (cheap/free small-fleet tier), Kandji, Jamf | Turnkey; license cost |

Adjacent, often paired (not MDMs): **Munki** (software deployment), **osquery** (telemetry).

**Recommendation:** stand up **Fleet** (open-source) + an **Apple Business Manager** account for the APNs
cert when 7.3 arrives — no license cost, a UI, and useful Mac inventory alongside the RustDesk TCC profile.

**Strategic note (build-vs-buy, future):** an MDM is a whole platform (enrollment, config profiles, app
deployment, FileVault escrow, lock/wipe, compliance), and parts of that overlap with what Milepost itself
is. Long term there is a path where Milepost's own agent + Apple's MDM protocol (APNs, becoming an MDM
vendor) handles this natively — a large separate bet, **not** part of 7.3. For now a third-party MDM is the
pragmatic route to unattended Mac remote.

**Open decision for the founder (not needed until 7.3):** which MDM to standardize on. It shapes the TCC
profile and the zero-touch install path; it does **not** block 7.1 or the manual-TCC form of 7.2.

---

## Dependency summary

| Slice | You get | New moving parts | Gate |
|---|---|---|---|
| **7.1** | Macs on the dashboard (presence + inventory) | none server-side; new `agent-mac/` | founder go for build |
| **7.1b** | Double-click `.pkg` installer in Add Computer (client-friendly, no CLI) | `.pkg` build + portal Add Computer integration; **Apple Developer ID (sign + notarize)** | founder go + macOS signing gate |
| **7.2** | "Remote In" works for Macs | RustDesk-for-Mac in the agent; report ID/pass; **manual TCC** | founder go; dogfood Mac only |
| **7.3** | Unattended Mac remote at scale | **MDM** + TCC profile; Developer ID signing + notarization | founder go + macOS rollout gate |

7.1 is the foundation; 7.2 and 7.3 are additive and add **no new server or relay** — only RustDesk-on-Mac in
the agent plus the macOS permission story. Nothing here is built yet.
