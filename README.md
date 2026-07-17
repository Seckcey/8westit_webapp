# Milepost — RMM (Remote Monitoring & Management)

**Milepost** is an open-source RMM by **8 West IT, LLC** — a self-hosted platform to track client
computers and remote into them for support. *Every endpoint, every mile.*

> **Deploying it? Follow [DEPLOYMENT.md](DEPLOYMENT.md)** — a detailed, step-by-step guide
> (DNS → relay → portal → agent → remote-in). This README is the architecture overview.

```
   Client PCs                 HostGator (cPanel)            Your $5 VPS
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
| **`portal/`** | HostGator (PHP 7.4+/8.x + MySQL) | Dashboard: online/offline, inventory, run commands, launch remote sessions |
| **`agent/`** | Client PCs (.NET 4.8 Windows Service, MSI) | Checks in, reports inventory, runs your commands, manages RustDesk |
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
  HostGator's MySQL isn't reachable from the VPS — so it persists results and presence by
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

### A. Database (HostGator cPanel)
1. **cPanel → MySQL Databases**: create a database (e.g. `youracct_8westrmm`) and a user, and add the user to the database with **All Privileges**.
2. **cPanel → phpMyAdmin** → select the DB → **Import** → upload `portal/db/schema.sql`.

### B. Portal (HostGator)
1. Copy `portal/config/config.sample.php` → `portal/config/config.php` and fill in the DB credentials, a random `app_secret` (`php -r "echo bin2hex(random_bytes(32));"`), your `base_url`, and (later) the RustDesk relay settings.
2. Upload the portal.

   **The sole approved production layout (8 West IT, `support.8westit.com`):**

   | Term | Value |
   |---|---|
   | **Approved Milepost production portal path** | `public_html/8westit/webapp/portal` |
   | **Approved production installer directory** | `public_html/8westit/webapp/portal/installers` |
   | **Repository source-tree public web directory** | `portal/public` |
   | **Actual web-server vhost DocumentRoot** (`support.8westit.com`) | **`public_html/8westit/webapp/portal/public`** — **VERIFIED 2026-07-17** |

   **These are not the same thing — do not treat them as synonyms.** The first two are founder-approved
   server-side deployment locations. The third is where the web-facing PHP lives *in this repository*. The
   fourth — which directory the web server is actually configured to serve — was left UNKNOWN rather than
   guessed until it was **measured** on 2026-07-17 from the live LiteSpeed PHP SAPI (`$_SERVER['DOCUMENT_ROOT']`).
   It nests inside the portal path; it is still not a synonym for it. If the vhost is ever reconfigured, the
   only acceptable correction is a fresh measurement — see `U10` in
   [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md).

   What *is* verified from the source: the app resolves shared code relative to `APP_ROOT`, which
   `portal/lib/bootstrap.php` defines as the parent of `portal/lib/`. So the deployed tree must preserve the
   relative layout — `lib/`, `config/`, `cron/`, and `db/` sitting alongside `public/` under
   `public_html/8westit/webapp/portal/`. Preserve that level when zipping/uploading, or the includes and the
   gitignored `config.php` will not resolve. **Whether the vhost serves `…/webapp/portal` or
   `…/webapp/portal/public` is the open question (`U10`)** — and it matters, because if it serves the former
   then `lib/`, `config/` and `db/` sit inside the web root, protected only by their `.htaccess` files.

   > ⚠️ Some **runtime files still contain an older, stale path in their header comments**
   > (`portal/cron/*.php`, `portal/config/config.sample.php`, `agent/build-templates.ps1`,
   > `portal/installers/README.txt`). **Those comments are wrong.** Trust the table above. They are tracked
   > for correction in [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md).

   *(For a generic self-host that is not 8 West's production: put the project above the web root and point
   the web server's DocumentRoot at the repository's public web directory, `portal/public`. That is the
   recommended layout for a fresh install; it is **not** a claim about how 8 West's production vhost is
   currently configured — that remains UNKNOWN.)*
3. Make sure the subdomain has SSL (cPanel → SSL/TLS, free Let's Encrypt). The app forces HTTPS.
4. Visit `https://support.8westit.com/setup.php` and create your admin login. (Setup self-disables afterward; you may delete the file.)

### C. RustDesk relay (VPS)
Follow **`relay/README.md`** — spin up a $5 VPS, run `docker compose up -d`, open the firewall, copy the generated public key into `config.php`.

### D. Build & deploy the agent (this Windows machine)

> ⚠️ **STOP — the agent MSI and the `EightWestAgent.exe` service binary are currently UNSIGNED.**
>
> **Authenticode signing is MANDATORY before any wider 8 West rollout or any additional client-endpoint
> onboarding.** Existing, explicitly controlled internal **dogfood / canary** endpoints may keep running —
> they are the only exception.
>
> This gate applies **even though the agent SHA-256-verifies its downloads.** Hash pinning proves a file was
> not altered in transit; **Authenticode proves who published it.** They are not substitutes, and passing one
> does not satisfy the other.
>
> The steps below are **build documentation, not authorization to distribute.** Requirements, definitions,
> and the open decisions: [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).
> Widening rollout needs Mary + Frankie approval **and** signing.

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

Every pull request and every push to `main` runs **[Milepost CI](.github/workflows/ci.yml)**: the repository
guards (documentation, stale paths, secrets, mobile UX, CI safety, Authenticode readiness, immutable
enrollment delivery), the real-time backend tests, a PHP syntax lint plus the DB-free immutable-delivery
unit tests, the Windows agent build plus its 95-assertion harness, and an **Authenticode readiness** job
that signs + verifies the agent and a Lite MSI with a **disposable self-signed certificate** (no production
certificate, nothing published), proves that byte-patching a signed MSI breaks its signature, and runs the
Pester tests for the immutable installer bootstrap. A final `ci-gate` job fails unless every one of them
succeeded.

**Immutable enrollment delivery (Phase 1D)** adds an optional installation path that delivers the agent MSI
**byte-for-byte unmodified** (signed-artifact compatible): a deployment-share token → a short-lived install
ticket → a verbatim artifact stream → `msiexec ENROLLKEY=<key> PORTAL=<url>`. It ships **default-off**;
production stays in the legacy byte-patch mode, no production certificate exists, and the Authenticode
wider-rollout gate remains closed. Details:
**[`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md)**.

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
streaming the portal release to a **restricted SSH forced command** on HostGator with automatic rollback.
(The current private-repo GitHub plan does not expose a required-reviewer rule, so there is no independent
reviewer gate — deployment is gated by manual dispatch, the exact-SHA/green-CI checks, and the deploy
confirmation phrase.) It deploys only `portal/{lib,public,resources,cron}` and never touches `config.php`,
installers, the database, or a feature flag. See
**[`docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`](docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md)** and
the authoritative **[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md)**.

## Local development / verification
PHP isn't required to *edit* this, but to run the portal locally you'd need PHP + MySQL
(e.g. XAMPP). In production it runs on HostGator's PHP/MySQL. The agent needs the .NET SDK
to build and a Windows machine to run.

## Repo layout
```
web_app/
├─ portal/         PHP + MySQL app (HostGator)
│  ├─ public/      repository source-tree public web directory (pages, API consumed by browser)
│  ├─ api/         agent-facing API (enroll, heartbeat, inventory, jobs)
│  ├─ lib/         bootstrap, auth, rendering
│  ├─ config/      config.sample.php → copy to config.php
│  └─ db/schema.sql
├─ agent/          .NET 4.8 Windows Service + WiX MSI
│  ├─ EightWestAgent/   C# source
│  ├─ installer/        Product.wxs
│  └─ build-agent.ps1
├─ relay/          RustDesk self-host (docker-compose + guide)
└─ realtime/       (optional) real-time backend — live presence/metrics + instant commands
   ├─ PHASE1-SPEC.md   full contract
   ├─ PROTOCOL.md      WebSocket wire protocol + service auth
   ├─ backend/         Node + ws server (runs on the VPS, ws://127.0.0.1:8090)
   └─ deploy/          Caddyfile + docker-compose snippet (TLS at rt.8westit.com)
```
