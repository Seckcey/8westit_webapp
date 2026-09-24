# macOS and Linux agent game plan

**2026-09-23 owner update:** Linux activation and the next Mac/Android slice are authorized together
on `codex/device-agents-next-slice-20260923`, with one combined deployment. Linux installer publication,
reviewed package pins, and `linux_agent.enabled = true` are required release deliverables. Mac health
work proceeds independently of Jamf and Remote In. The older sequencing and separate approval language
below is historical; current scope and acceptance are in [DEVICE_AGENTS_NEXT_SLICE.md](DEVICE_AGENTS_NEXT_SLICE.md).

**Status (2026-08-16): the safety foundation and Mac M1 code are merged; Linux L1 remains a default-off
implementation candidate, and neither platform is released.** This document supersedes the forward-looking
parts of `PHASE_7_MAC_COVERAGE_PLAN.md`. It does not authorize an agent rollout, a database migration, a
production deployment, or activation of a new capability. Each rollout still needs signed artifacts,
dogfood evidence, and an approval gate. Linux L1's exact implementation/release contract is in
[`LINUX_AGENT_L1.md`](LINUX_AGENT_L1.md).

The current managed-Mac and remote-transport decision is recorded in
[`MACOS_JAMF_REMOTE_ACCESS_DECISION.md`](MACOS_JAMF_REMOTE_ACCESS_DECISION.md). It selects Jamf Pro for a
controlled MSP/trial evaluation and Jamf-managed RustDesk as the leading production Remote In candidate,
with Jamf Remote Assist tested alongside it. The no-license M1 implementation contract is in
[`MACOS_REMOTE_READINESS_M1.md`](MACOS_REMOTE_READINESS_M1.md); neither record authorizes a purchase or
rollout.

## Executive decision

Milepost should not try to bypass macOS security controls. There is no supportable bypass. The product
should make Apple's consent boundary visible and easy to complete, use MDM where it legitimately helps,
and refuse to advertise remote readiness until the complete path has been verified.

The recommended order is:

1. Land the portal-side closed platform/capability contract in this branch. It prevents a Mac, Linux host,
   re-enrolled device, or ambiguous OS label from receiving any of today's Windows-only jobs.
2. Recover macOS Remote In end to end before expanding Mac automation. Fix both endpoint readiness and the
   technician-side RustDesk relay/key setup, and expose one honest readiness checklist in Milepost.
3. Make the Mac package fleet-grade: stable identity, Developer ID signing, notarization, signed updates,
   and OS-aware MDM payloads plus guided consent.
4. Extract the reusable Go protocol/runtime core from `agent-mac` and add a Linux system service with
   native packages, presence, inventory, and health telemetry.
5. Add platform-native Mac and Linux actions only as new job types with new capabilities. Never map a
   non-Windows agent onto an existing PowerShell, WinGet, Windows Update, LAN-deploy, or isolation job.

## What exists today

- The merged Mac 0.3.0 agent enrolls, heartbeats, uploads inventory, provisions a pinned RustDesk
  build, and advertises `heartbeat_presence`, `inventory`, and the separately gated
  `macos_rustdesk_remote_in` readiness surface. It still executes no portal jobs.
- Mac Remote In is no longer authorized by a reported ID/password alone. Normal GET pages are
  secret-free; launch and credential disclosure require current local facts plus a matching controlled-test
  receipt for the server-bound endpoint generation. The code is merged, but it is not deployed or
  acceptance-proven.
- The controlled test still must prove that the technician client has the correct 8 West relay/public key
  and that a real screen-and-input session works. The older dogfood failure remains evidence to retest, not
  a claim that the new path is working.
- The Mac agent has no job runner, patching, metrics stream, or self-update. A Linux L1 implementation
  candidate exists in PR #353, but no Linux artifact or public delivery route is released.
- The database has `os_name`, not a protected canonical platform field. This first safety slice therefore
  derives a closed `windows | macos | linux | unknown` value conservatively and quarantines `unknown`.

## macOS findings

### Apple permissions are a product workflow, not a code obstacle

RustDesk's own deployment guide says its auto-start service setup does **not** grant Screen Recording,
Accessibility, or Input Monitoring; without them, remote control does not work correctly. Those permissions
must be handled separately through System Settings or device management. See the
[RustDesk macOS service/MDM guide](https://github.com/rustdesk/rustdesk/wiki/macOS-Auto%E2%80%90Start-Service-Setup-%28for-Remote---MDM-Deployment%29).

Apple's current legacy PPPC contract is narrower than the old Milepost plan claimed:

- A PPPC profile cannot grant Screen Capture; it can deny it, or use
  `AllowStandardUserToSetSystemService` so a standard user can make the choice. See Apple's
  [PPPC services](https://developer.apple.com/documentation/devicemanagement/privacypreferencespolicycontrol/services-data.dictionary)
  and [identity authorization values](https://developer.apple.com/documentation/devicemanagement/privacypreferencespolicycontrol/services-data.dictionary/identity).
- The legacy PPPC ability to grant Accessibility is deprecated as of macOS 26.2 and removed in macOS 27.
  Apple directs MDM vendors to the declarative app-settings Privacy configuration instead.
- Apple's macOS 27 declarative Privacy API can set an Accessibility default for a signature-matched app,
  but it is beta documentation and requires organization-justification text shown in the user's consent
  prompt. It must be tested against final OS releases, not treated as a silent evergreen grant. See
  [AppSettings privacy](https://developer.apple.com/documentation/devicemanagement/appsettingsprivacyobject)
  and [per-app privacy defaults](https://developer.apple.com/documentation/devicemanagement/appsettingsappdictionaryobject).

Therefore, Milepost should promise **guided and managed consent**, not “zero-click permission bypass.” MDM
is still valuable: it can install the package, register services, pin the exact signed app identity, reduce
which users need admin rights, deliver the correct OS-generation payload, and make compliance visible.

### Distribution identity is load-bearing

The production Mac artifacts need a stable bundle/package identity, Developer ID signatures, hardened
runtime where applicable, notarization, and stapling. The signature/designated requirement used by any MDM
privacy payload must be generated from the exact shipped artifact and verified in CI. Apple's supported
distribution path is documented in
[Notarizing macOS software before distribution](https://developer.apple.com/documentation/security/notarizing-macos-software-before-distribution).

RustDesk remains a third-party artifact and must retain its vendor signature. Milepost may hash-pin and
verify it, but must not re-sign it as an 8 West binary. If an MDM payload targets RustDesk, the build/release
record must capture and validate its bundle ID, Team ID/designated requirement, architecture, version, and
hash before widening rollout.

## Recommended Mac architecture

Keep the existing Go daemon, but make remote access a two-context subsystem:

- **System daemon (root):** enrollment, heartbeat, inventory, update verification, RustDesk service state,
  and durable machine state.
- **Signed user-session helper:** launches only in an interactive console session; presents the permission
  and unattended-access setup, opens the exact System Settings panes, and returns explicit completion state
  to the daemon. It must never scrape or modify the TCC database.
- **Portal readiness model:** report separate locally observable facts for agent health, RustDesk artifact
  identity, relay match/reachability, service and serving-session state, device-ID presence, and local
  credential generation. Do not claim that the Milepost daemon can inspect RustDesk's Apple privacy
  grants. A matching controlled-session receipt supplies the screen-view, input-control, and unattended
  evidence. “Remote In ready” is true only when current local facts and that receipt agree.
- **Technician-side bootstrap:** distribute or configure the supported RustDesk client with the 8 West
  relay and key, then add a local preflight so the portal does not merely open a URI and hope the operator
  client is configured. Never put the unattended password or private material in the URI.

### Mac implementation slices

#### M1 — Remote-session recovery and readiness

- Freeze one supported RustDesk version per architecture and reproduce the failure on a controlled Mac and
  technician workstation.
- Prove relay reachability, exact relay/key configuration on both ends, daemon/session process state,
  unattended-password generation, and a real attended then unattended session. Treat that controlled
  session as the permission evidence rather than inspecting another app's TCC state from the daemon.
- Replace generic warning strings with structured readiness fields and an operator checklist.
- Keep the secret-free Remote In readiness page available, but withhold the normal launch and credential
  handoff until the checklist and exact-generation controlled test pass.

Acceptance: Intel and Apple Silicon dogfood Macs can be remotely viewed and controlled after reboot and
user login; a missing permission, credential, relay key, or session helper is identified correctly; no
credential is logged or embedded in a link.

#### M2 — Fleet-grade package and permission flow

- Ship a Developer ID-signed and notarized `.pkg` with an immutable version manifest and rollback receipt.
- Install the root daemon and signed login helper with stable identities; verify launchd ownership,
  permissions, and upgrade behavior.
- Provide two install tracks: guided local consent for unmanaged Macs and MDM templates for managed Macs.
- Generate separate legacy-PPPC and declarative-app-settings payloads from the shipped signatures. The
  portal must select by measured OS capability and never claim a profile can silently grant Screen Capture.
- Add signed, hash-pinned, monotonic self-update only after anti-brick and rollback tests.

Acceptance: clean install, upgrade, reboot, user switch, no-user-at-login, uninstall, and re-enrollment pass
on the supported macOS matrix; Gatekeeper/notarization and MDM signature matching are proven from release
artifacts; the portal accurately reports permission readiness.

#### M3 — Useful Mac management

Add read-only telemetry first: CPU, memory, per-volume disk, uptime, process/service health, FileVault state,
OS update availability, and richer software inventory. Then add narrowly scoped native actions as new job
types, for example `macos_restart`, `macos_message`, `macos_update_scan`, and a curated signed-script action.
Each action gets a Mac-specific capability, schema, timeout, idempotency rule, audit trail, and UI gate.

Do not add a generic root shell until the policy, approval, payload-signing, output-redaction, duplicate-run,
and rollback threat model has been reviewed separately.

## Recommended Linux architecture

Extract protocol, enrollment, state, scheduling, HTTP, and inventory-model code from `agent-mac` into a small
shared Go module. Keep OS integrations behind adapters. The Windows C# agent does not need to be rewritten.

The Linux process should run as a dedicated, hardened `systemd` service with only the privileges needed by
the enabled capability set. Native packaging should own the service lifecycle; Debian policy expects
service packages to include a systemd unit. See the
[Debian service-package policy](https://www.debian.org/doc/debian-policy/ch-opersys.html#starting-system-services).

### Initial support matrix

- Primary: Ubuntu 24.04 LTS and 26.04 LTS; Debian 13; `amd64` and `arm64`.
- Compatibility lane if customer inventory requires it: Ubuntu 22.04 LTS and Debian 12.
- Defer RPM-family packaging until the `.deb` path and shared contract are acceptance-proven.

These versions reflect the current upstream support windows: Canonical lists 24.04 and 26.04 as supported
LTS releases, while Debian 13 is current stable and Debian 12 is oldstable. See the
[Ubuntu release cycle](https://ubuntu.com/about/release-cycle) and
[Debian releases](https://www.debian.org/releases/).

### Linux implementation slices

#### L1 — Presence, inventory, and health

- Reuse the existing enrollment/heartbeat/inventory API and advertise only implemented capabilities.
- Report `/etc/os-release`, kernel, architecture, uptime, logged-in sessions, CPU, memory, mounts, disks,
  network interfaces, package inventory, service state, and reboot-required/update counts.
- Produce versioned `.deb` packages, signed apt-repository metadata, a hardened non-root systemd unit,
  service-owned `0600` bearer state, root-owned/group-readable configuration, journald guidance, and
  explicit identity-preserving uninstall versus operator-authorized purge semantics.
- Add CPU/memory/disk time series only after the portal registry deliberately permits a Linux telemetry
  capability; do not inherit today's Windows-only `metrics_stream` advertisement by renaming the OS.

Acceptance: clean install, upgrade, reboot, network loss, token reset/re-enrollment, and uninstall pass on
every primary OS/architecture; inventory renders without Windows labels; zero jobs are claimable. Code and
portal tests are only the integration gate; signed package evidence and real `amd64`/`arm64` canaries remain
separate release gates.

#### L2 — Governed operations

Add explicit job types and capabilities for Linux operations—package scan/install, service restart, reboot,
message, and curated signed scripts—one family at a time. Use distro-native tools and structured payloads;
never send a PowerShell/WinGet/Windows Update job. Package operations need locking awareness, dry-run/readiness
checks, bounded output, reboot reporting, and idempotency tests.

#### L3 — Remote access

Treat desktop remote as an optional capability, not a requirement for server monitoring. RustDesk recommends
native distro packages, but its current Linux documentation says Wayland support is experimental and remote
access to the login screen still requires X11. See the
[RustDesk Linux guide](https://rustdesk.com/docs/en/client/linux/).

The portal should therefore report `x11`, `wayland`, `headless`, or `no_graphical_session` and show Remote In
only when that measured stack is supported. Do not silently disable Wayland across customer machines merely
to make a remote tool work. Evaluate a separate audited SSH/terminal path for headless servers.

## Cross-platform acceptance and security gates

Every new agent release must prove:

- canonical platform and capabilities are reported from the binary and revalidated at job mint, real-time
  delivery, poll claim, and requeue;
- a missing, empty, malformed, stale, conflicting, or newly cleared capability report fails closed;
- tenant suspension, archival, reassignment, token reset, and re-enrollment cannot race a job into execution;
- packages and updates are signed, hash-verified, version-increasing, rollback-safe, and reproducible enough
  to tie portal policy to a specific artifact;
- duplicate delivery cannot run an action twice, and late results cannot resurrect a refused action;
- secrets never appear in URLs, command lines, audit detail, logs, crash output, or test fixtures;
- a real endpoint on every supported OS/architecture proves install, online status, inventory, upgrade,
  reboot recovery, failure diagnosis, and uninstall before any wider rollout.

## Branch and worktree discipline

The foundation merged through PR #338 at `7e3c5b6`. M1 was checkpointed as `802f73b`, replayed onto
`codex/macos-remote-readiness-m1`, reconciled with the later SNMP work, and merged through PR #349. Linux L1
remains isolated in `codex/linux-agent-l1` and must be reconciled with that merged Mac contract before its
own merge. Subsequent slices should each start from the then-current
`origin/main` in their own branch and worktree—for example `codex/macos-signed-package` and
`codex/linux-agent-l1`. A developer must not reuse another developer's working directory, branch, index, or
uncommitted changes. Any later SNMP branch remains independent and merges through its own PR.

## Remaining decision and release gates

1. Pick the supported macOS versions and obtain/confirm the 8 West Apple Developer ID signing identity.
2. Use M1's license-free lab workflow to prove the remote transport first. Run the Jamf Pro/MSP comparison
   only when demand justifies a trial or quote. Do not purchase, enroll customer Macs, or add a Jamf
   runtime/API dependency until its commercial, tenant-isolation, consent, locked-Mac, and support-session
   gates pass.
3. Inventory the first Linux pilot systems to confirm distro, version, architecture, desktop/headless use,
   and whether remote desktop is actually required.
4. Keep Mac jobs and Linux jobs out until their telemetry and lifecycle foundations are acceptance-proven
   on real endpoints. Mac M1's merge is a code milestone, not rollout approval; review Linux L1 separately.
