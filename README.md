<p align="center">
  <img src="portal/public/assets/brand/milepost-logo-horizontal-20260907.png" alt="Milepost, part of 8 West IT 365" width="760">
</p>

# Milepost

The [independent customer access guide](docs/customer-subject-access.md) describes
existing ID accounts in Westy, the executable schema/grant packet and rollback.

The [customer workspace candidate](docs/customer-workspace.md) documents the
reviewed Safeharbor device-tool boundary, exact temporary-file preview/approval,
cancellation, additive constraint migration and separate activation/acceptance gates.

**Remote monitoring and management for IT teams, within 8 West IT 365.** Milepost brings managed-device status, alerts, inventory, diagnostics, and technician-led remote support into one workspace. It is built and used by **8 West IT**.

- [Explore 8 West IT 365](https://8westit.com/8-west-it-365/) for the suite and Milepost overview.
- [Sign in to Milepost](https://support.8westit.com/login.php) if you already have access.
- [Contact 8 West IT](https://8westit.com/#contact) about the product or managed IT services.

This is proprietary commercial software. The repository is private; access and deployments are managed by 8 West IT. Closed source, all rights reserved.

> **IT 365 checkpoint — September 24, 2026 UTC:** automatic MSP onboarding is enabled.
> Read the [suite stopping point](docs/IT_365_STOPPING_POINT_2026_09_24.md) for current scope,
> accepted releases, remaining customer inputs and separate follow-up work.

For Bitdefender client setup, role permissions, installation and verification, use the [operations runbook](docs/BITDEFENDER_OPERATIONS.md). Current release evidence belongs in the [authoritative roadmap](docs/MILEPOST_PRODUCT_ROADMAP.md).

> **Shipping a portal update? Run `bash deploy/deploy.sh`** — see [deploy/README.md](deploy/README.md).
> [DEPLOYMENT.md](DEPLOYMENT.md) is the original first-time setup walkthrough (DNS → relay → portal →
> agent → remote-in). This README is the architecture overview.

```
   Client PCs                 AWS EC2 (Apache)              Your $5 VPS
 ┌────────────┐  HTTPS POST  ┌──────────────────┐        ┌──────────────┐
 │ 8West Agent│ ─heartbeat─▶ │  PHP + MySQL     │        │ RustDesk     │
 │ (.NET svc) │ ─inventory─▶ │  Portal + API    │        │ relay        │
 │ + RustDesk │ ◀──jobs──    │  online/offline  │        │ (hbbs/hbbr)  │
 └─────┬──────┘  poll/result │  inventory/cmds  │        └──────▲───────┘
       │                     │  Remote-In button│───────────────┘
       └──────────── RustDesk remote session via your relay ──────────
```

## What each piece does
| Component | Lives on | Purpose |
|-----------|----------|---------|
| **`portal/`** | AWS EC2 (Ubuntu 24.04, Apache, PHP 8.3.x + MySQL 8.0.46; HostGator/cPanel historical) | Dashboard: online/offline, inventory, run commands, launch remote sessions |
| **`agent/`** | Client PCs (.NET 4.8 Windows Service, MSI) | Checks in, reports inventory, runs your commands, manages RustDesk |
| **`agent-mac/`** | Managed Macs (Go LaunchDaemon, 0.5.0 pilot) | Presence, inventory, native telemetry, durable isolated operations, and signed watchdog updates; physical Mac and Apple Remote In consent remain acceptance gates |
| **`agent-linux/`** | Debian/Ubuntu hosts (Go systemd agent) | 0.2.4 native jobs, isolated scripts, policy-gated service/package operations, telemetry, and signed updates for the approved customer pilot; see the [agent contract](agent-linux/README.md) and [recorded endpoint acceptance](docs/deployment/ENDPOINT_UX_SWEEP_2026_09_24.md) |
| **`relay/`** | A small Linux VPS | Relays the actual remote-desktop sessions (the one thing HostGator can't host) |
| **`realtime/`** | The same Linux VPS | *(optional)* Real-time backend — live presence/metrics + instant commands over WebSocket |

---

## Real-time backend (optional, additive)

By default the agent **polls** the portal every ~60 s over HTTPS — that's the always-on floor
and it never goes away. The optional **`realtime/`** backend adds a WebSocket channel for live
presence, live CPU/RAM/disk metrics, and instant "Run now" command delivery — with **automatic
fallback to polling** whenever the backend or a socket is unavailable.

```
  .NET Agent ──HTTPS poll (unchanged)──►  PHP Portal + MySQL  ◄──HTTPS service secret──┐
       ╚═══════════ WSS (new) ═══════════►  Milepost RT Backend (Node + ws, on the VPS)┘
```

Key design points (full contract in [`realtime/PHASE1-SPEC.md`](realtime/PHASE1-SPEC.md), wire
protocol in [`realtime/PROTOCOL.md`](realtime/PROTOCOL.md)):

- **The portal + MySQL stay the single source of truth.** The backend has **no DB driver** —
  the portal's MySQL isn't reachable from the VPS — so it persists results and presence by
  calling the portal's `/api/svc/*` HTTPS API with a shared secret, and keeps live data in its
  own in-memory store.
- **Reuses the existing agent bearer token** for WS auth (no re-enrollment); the backend asks
  the portal to verify it.
- **Fewer DB writes than polling**, not more — live metrics stay in backend memory; only a
  batched, throttled snapshot reaches MySQL.
- **Purely additive & reversible** — flip one portal config flag (or stop the container) and
  every machine falls back to exactly today's 60 s polling behavior.

It also lays groundwork the roadmap depends on: a `Client → Site → Group → Device` policy /
inheritance model, and a governed "tool action" concept (approval-gated actions for future
AI/automation). Deploy it with **[DEPLOYMENT.md](DEPLOYMENT.md) → Part 6**.

---

## Setup, start to finish

> **Platform note.** 8 West's production runs on **AWS EC2** (Ubuntu 24.04, Apache, PHP 8.3.x, MySQL 8.0.46)
> since the 2026-07-17 migration. The cPanel/phpMyAdmin steps below describe the **historical HostGator**
> green-field setup and remain useful as generic self-host mechanics; on EC2 the equivalents are Apache
> vhosts, a MySQL 8 database + account, and the EC2 paths in the table above.

### A. Database (historical HostGator cPanel / generic self-host)
1. **cPanel → MySQL Databases**: create a database (e.g. `youracct_8westrmm`) and a user, and add the user to the database with **All Privileges**.
2. **cPanel → phpMyAdmin** → select the DB → **Import** → upload `portal/db/schema.sql`.

### B. Portal (historical HostGator / generic self-host)
1. Copy `portal/config/config.sample.php` → `portal/config/config.php` and fill in the DB credentials, a random `app_secret` (`php -r "echo bin2hex(random_bytes(32));"`), your `base_url`, and (later) the RustDesk relay settings.
2. Upload the portal.

   **The sole approved production layout (8 West IT, `support.8westit.com`) — AWS EC2 since 2026-07-17
   (Ubuntu 24.04, Apache, PHP 8.3.x, MySQL 8.0.46; no cPanel, no LiteSpeed):**

   | Term | Value (EC2 — current) |
   |---|---|
   | **Repository source-tree public web directory** | `portal/public` |
   | **EC2 application root** (contains `lib/ public/ resources/ cron/ config/`) | `/srv/8west/apps/milepost/current` |
   | **Apache DocumentRoot** (`support.8westit.com`) | **`/srv/8west/apps/milepost/current/public`** — the app root plus `/public` (founder-confirmed 2026-07-17; the read-only EC2 audit re-verifies it) |
   | **External application-log location** | `/srv/8west/logs/applications` |
   | **Deployment state / backups / locks** (outside the app root) | `/srv/8west/apps/milepost/deploy-state/` |

   **These are not the same thing — do not treat them as synonyms.** The first is where the web-facing PHP
   lives *in this repository*; the second is the deployed application root; the third is the only web-served
   directory (the app root's `public/` child), so `lib/`, `config/`, `cron/` sit **beside** `public/`, never
   inside it. Preserve that relative layout, or the includes and the gitignored `config.php` will not resolve.

   > **HostGator (historical — pre-2026-07-17 migration; no longer the production target).** The portal
   > formerly ran on HostGator (cPanel + LiteSpeed): approved portal path `public_html/8westit/webapp/portal`,
   > installer directory `public_html/8westit/webapp/portal/installers`, and a vhost DocumentRoot **measured**
   > as `public_html/8westit/webapp/portal/public` (VERIFIED 2026-07-17 from the live LiteSpeed PHP SAPI; `U10`
   > RESOLVED in [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md)). Preserved as
   > measured history — not the current target.

   > ⚠️ Some **runtime files still contain an older, HostGator path in their header comments**
   > (`portal/cron/*.php`, `portal/config/config.sample.php`, `agent/build-templates.ps1`,
   > `portal/installers/README.txt`). Retargeting them to the EC2 layout is a tracked post-adoption runtime
   > change. Trust the EC2 table above. See [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md).

   *(For a generic self-host that is not 8 West's production: put the project above the web root and point the
   web server's DocumentRoot at the repository's public web directory, `portal/public`.)*
3. Make sure the subdomain has SSL (cPanel → SSL/TLS, free Let's Encrypt). The app forces HTTPS.
4. Visit `https://support.8westit.com/setup.php` and create your admin login. (Setup self-disables afterward; you may delete the file.)

### C. RustDesk relay (VPS)
Follow **`relay/README.md`** — spin up a $5 VPS, run `docker compose up -d`, open the firewall, copy the generated public key into `config.php`.

### D. Build & deploy the agent (this Windows machine)

> ⚠️ **The wider-rollout gate is OPEN client-by-client, not fleet-wide.** Since 2026-07-19 the served
> installer templates and agent service binary have been Authenticode-signed
> (`CN=8 West Ventures, LLC`) and delivered through the immutable path. Since Frankie's 2026-08-10
> ruling, expansion is permitted only for a client Frankie names and explicitly approves. Approval for
> one client grants nothing for another; signing remains necessary and never authorizes distribution.
>
> This gate applies **even though the agent SHA-256-verifies its downloads.** Hash pinning proves a file was
> not altered in transit; **Authenticode proves who published it.** They are not substitutes, and passing one
> does not satisfy the other.
>
> The steps below are **build documentation, not authorization to distribute.** Requirements and the
> client-by-client ruling:
> [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).
> Each named client needs Frankie's approval **and** a compliant signed release.
>
> **Multi-tenancy is live.** Production runs in `tenancy.mode = 'pool'` with multiple active tenants.
> Customer tenant creation is accepted only through the HMAC-authenticated 8 West ID provisioning
> endpoint and its durable idempotency receipt; the former browser-based one-slug admission doorway
> has been retired. Reverting to `single` is forbidden. See
> [`docs/PHASE_7_POOL_ACTIVATION_READINESS.md`](docs/PHASE_7_POOL_ACTIVATION_READINESS.md).

1. Install the **.NET SDK** and **WiX Toolset v3** (see top of `agent/build-agent.ps1`).
2. In the portal: **Agents & Keys → Generate** an enrollment key.
3. Build the MSI:
   ```powershell
   cd agent
   ./build-agent.ps1 -EnrollKey <paste-key> -PortalUrl https://support.8westit.com
   ```
   Output: `agent/dist/EightWestAgent.msi` (+ a ready-to-run `install.bat`).
4. On a client PC (as admin):
   ```
   msiexec /i EightWestAgent.msi ENROLLKEY=<key> PORTAL=https://support.8westit.com /qn
   ```
   The computer appears on the Dashboard within ~1 minute.
5. **RustDesk installs itself automatically.** A few minutes after the agent installs, it
   downloads + silently installs RustDesk, points it at your relay, and **Remote In** activates.

---

## Daily use
- **Dashboard** — live online/offline, who's logged in, public IP, last-seen. Auto-refreshes.
- **Computer page** — full hardware/software inventory, run PowerShell/CMD (as SYSTEM), restart, view command output.
- **Remote In** — opens a RustDesk session through your relay using the agent's reported ID + unattended password.

## Security notes
- All agent ↔ portal traffic is HTTPS with a per-agent bearer token (only a hash is stored).
- Enrollment requires a pre-shared key you generate; keys can be disabled anytime.
- Portal logins are `password_hash`/`password_verify` with CSRF-protected forms and an audit log.
- `config.php` is git-ignored and blocked from web access via `.htaccess`.
- Commands run as SYSTEM — this is a powerful tool; keep your portal password strong and unique.

## Continuous integration

Every pull request and every push to `main` runs **[Milepost CI](.github/workflows/ci.yml)**.
The [change planner](tools/ci/plan.js) selects the affected application and deployment checks;
repository guards and ShellCheck always run. Pull requests run selected application checks, while
native agent/package, Authenticode and onboarding-browser checks run when selected on `main`.
Main compares against the last successful ancestor CI so changes from a failed or cancelled run
remain covered; a manual workflow run selects all components.

Selected Windows verification includes an **Authenticode readiness** job that signs and verifies
the agent and a Lite MSI with a **disposable self-signed certificate** (no production certificate,
nothing published), checks that byte-patching a signed MSI breaks its signature, and runs the
immutable installer bootstrap tests. The final `ci-gate` requires every selected job to succeed
and accepts skipped jobs only when the verified plan does not require them.

**Immutable enrollment delivery (Phase 1D)** supplies the production installation path that delivers the
agent MSI **byte-for-byte unmodified**: a deployment-share token → a short-lived install ticket → a
verbatim artifact stream → `msiexec ENROLLKEY=<key> PORTAL=<url>`. The code default remains `legacy` as
the documented rollback, but production flipped to `immutable` with a real certificate and signed
artifacts on 2026-07-19. The Authenticode gate is now open client-by-client under the ruling above. Details:
**[`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md)**.

**Normal Windows 1.26.19 (October 10, 2026 Pacific):** the
[release receipt](docs/deployment/NORMAL_WINDOWS_12619_RELEASE_2026_10_10.md) records the published
Agent 1.26.19 / Companion 0.1.15 packages and serving checks. The
[modular packaging guide](docs/WINDOWS_MODULAR_PACKAGING.md) explains the small core, required
cabinets and older-agent embedded bridge. Fleet-wide rollout remains disabled for Frankie testing;
both the actual Milepost update and package-creator installation paths still need acceptance.

**Westy Cua source candidate:** the [integration and release handoff](docs/WESTY_CUA_INTEGRATION.md)
describes the MIT desktop driver, preserved Westy authority, package provenance,
isolated validation and remaining signing/laptop acceptance. It is not a published release.

**Windows install and Remote In release record (2026-08-21):** revision
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e` introduced the ticket-expiry fix described here;
it is a historical release identity, not the current production marker. A downloaded Windows bootstrap may be transferred to the target
computer and started within four hours; an expired ticket now says to download a fresh copy instead of looking
like a generic server failure. Milepost-managed endpoints receive the private RustDesk relay configuration
automatically. A separately installed stock RustDesk technician viewer uses the public RustDesk network and
will show an 8 West private ID as offline until the protected 8 West viewer profile is installed. The protected
profile and credentials are never stored in this repository. Full release and acceptance evidence:
**[`docs/deployment/WINDOWS_INSTALLER_TICKET_EXPIRY_HOTFIX_2026_08_21.md`](docs/deployment/WINDOWS_INSTALLER_TICKET_EXPIRY_HOTFIX_2026_08_21.md)**.

**CI is test-only.** It references no repository or environment secret, runs only on GitHub-hosted runners
with a read-only token, and contains no deployment step — **passing CI does not authorize deployment, and
merging is not deployment.** Design,
rationale, exact commands, and what is deliberately excluded (anything needing a database, credentials, a
live server, or Mission Control): **[`docs/PHASE_1B_CI_BASELINE.md`](docs/PHASE_1B_CI_BASELINE.md)**.

**Production deployment is a separate, manual workflow** (Phase 1E,
[`.github/workflows/deploy-production.yml`](.github/workflows/deploy-production.yml)): `workflow_dispatch`
only, from `main`, deploying the current tip **only** after the exact-SHA + green-push-CI gate (the `main`
tip is read via the authenticated GitHub REST API, as the checkout carries no git credentials) and the
`milepost-production` environment that scopes the SSH secrets and limits deployment to `main`, then
streaming the portal release to a **restricted SSH forced command** on the **AWS EC2 production host** with
automatic rollback. (Phase 1E.2 retargeted the tooling off the historical HostGator layout to the EC2
application root `/srv/8west/apps/milepost/current`; the protected path is installed + bootstrapped on EC2 —
read-only audit → controlled adopt — before the first deploy.) (The current private-repo GitHub plan does not
expose a required-reviewer rule, so there is no independent reviewer gate — deployment is gated by manual
dispatch, the exact-SHA/green-CI checks, and the deploy confirmation phrase.) It deploys only
`portal/{lib,public,resources,cron}` and never touches `config.php`, installers, the database, or a feature
flag. See
**[`docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`](docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md)** and
the authoritative **[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md)**.

## Local development / verification
Container builds, test copies and previews run on **`ssh coastline`**, in a separate task checkout
with a unique Compose project, synthetic data, separate volumes and unused loopback ports.
Keep the Windows desktop for editing and browser access; do not start Docker Desktop or reuse a
production/rollback stack for tests. Stop the task's test containers after use.

PHP isn't required to *edit* this, but to run the portal locally you'd need PHP + MySQL
(e.g. XAMPP). In production it runs on AWS EC2 (Ubuntu 24.04, Apache, PHP 8.3.x + MySQL 8.0.46;
HostGator is the historical pre-migration platform). The agent needs the .NET SDK
to build and a Windows machine to run.

## Repo layout
```
web_app/
├─ portal/         PHP + MySQL app (AWS EC2; HostGator historical)
│  ├─ public/      repository source-tree public web directory (pages, API consumed by browser)
│  ├─ api/         agent-facing API (enroll, heartbeat, inventory, jobs)
│  ├─ lib/         bootstrap, auth, rendering
│  ├─ config/      config.sample.php → copy to config.php
│  └─ db/schema.sql
├─ agent/          .NET 4.8 Windows Service + WiX MSI
│  ├─ EightWestAgent/   C# source
│  ├─ installer/        Product.wxs
│  └─ build-agent.ps1
├─ agent-mac/      Go macOS agent candidate (release-gated; see docs/MACOS_LINUX_AGENT_GAMEPLAN.md)
├─ agent-linux/    Go Linux native agent (customer-gated; see agent-linux/README.md)
├─ relay/          RustDesk self-host (docker-compose + guide)
└─ realtime/       (optional) real-time backend — live presence/metrics + instant commands
   ├─ PHASE1-SPEC.md   full contract
   ├─ PROTOCOL.md      WebSocket wire protocol + service auth
   ├─ backend/         Node + ws server (runs on the VPS, ws://127.0.0.1:8090)
   └─ deploy/          Caddyfile + docker-compose snippet (TLS at rt.8westit.com)
```

### Agent automatic updates and holds

Reviewed, signed agent releases can update eligible Windows, Linux and macOS devices automatically. Persistent per-device holds override automatic and manual update selection until an administrator resumes them. Publication remains separate from a code merge; existing explicit canary configuration is preserved until activation. See [agent update policy, platform coverage and rollout](docs/AGENT_AUTOMATIC_UPDATES.md).
