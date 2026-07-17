# Milepost Core — an 8 West IT, LLC product

Open-source-first RMM (remote monitoring & management) SaaS for the MSP **8 West IT**.
Tagline: *"Every endpoint, every mile."* Live in production. **This GitHub repo is currently PRIVATE.** The
secret-handling rules below are absolute regardless of repository visibility — treat every commit as if the
repository were public.

> **This file contains only permanent rules, boundaries, and gates.**
> It deliberately contains **no status narrative**. Status claims go stale and were being read as
> current truth, so they were split out.
>
> - **Current phase / release / CI / PR / production status → [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md)** (authoritative for current status)
> - **Historical Phase 1A verified baseline (produced 2026-07-12 — historical evidence, NOT current status) → [`docs/PHASE_1A_VERIFIED_CURRENT_STATE.md`](docs/PHASE_1A_VERIFIED_CURRENT_STATE.md)**
> - **Historical status (stale, audit only) → [`docs/archive/CLAUDE_STATUS_HISTORY_PRE_PHASE_1A.md`](docs/archive/CLAUDE_STATUS_HISTORY_PRE_PHASE_1A.md)**
>
> **Do not add "DONE / LIVE / DEPLOYED" status claims to this file.** Record current status in
> [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md), with evidence, using its labels.

---

## Official Phase 1 status (authoritative wording — do not paraphrase)

> **Phase 1: Real-Time Foundation and Core Hardening.** Significant Phase 1 functionality has already been
> implemented in code and exercised in production, while verification, documentation, architectural
> consolidation, security hardening, and rollout controls remain in progress.

Phase 1 must **never** be described as *unbuilt*, and **never** as *complete and ready for unrestricted <!-- allow-status-phrase -->
rollout*. Both are wrong.

---

## Product boundaries — Milepost vs Mission Control

Milepost and Mission Control are **separate products, repositories, applications, databases, deployments,
and identity systems.** The identity/tenancy model is settled (Option C) and recorded in
[`docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md`](docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md).

| | **Milepost** | **Mission Control** |
|---|---|---|
| Audience | Internal / operator-facing (8 West staff; later, scoped technicians) | Customer / business-owner facing |
| Owns | Devices, agents, RMM telemetry, alerts, patching, scripts/automation, remote actions | Customer identity & accounts, billing, the executive UX |
| System of record for | **Devices / endpoints** | **Business / customer identity** |

### Mission Control protection rules (hard)

- **Do not access, inspect, modify, enter, query, restart, or deploy any Mission Control resource** — its
  repo, checkouts, containers, databases, users, grants, backups, credentials, reverse-proxy config,
  env files, logs, queues, caches, crons, deploy scripts, auth, sessions, roles, or agent-bus artifacts.
- **Do not infer Milepost infrastructure from Mission Control**, or vice versa.
- **No customer logins in Milepost.** Customer/business-owner identity never lands in Milepost's `users`
  table or any Milepost auth store.
- **Mission Control's database access to Milepost — read-only, preserved, and frozen.**
  - Mission Control **retains its existing read-only connection to Milepost source data.** That connection
    **must remain operational and read-only.**
  - **No Milepost write permission.**
  - **No job-creation, command, remote-action, or autonomous-remediation path.**
  - **Do not modify** its database user, grants, connection method, integration path, or the meanings of
    the fields it consumes.
  - **Future API migration is a separate Mission Control project and is not authorized here.**

  This is a *preservation* rule, not an access grant — it constrains what Milepost may change underneath an
  existing consumer, and does not permit touching Mission Control itself (the do-not-access rule above still
  governs). Field contract:
  [`docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`](docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md).
  Superseded wording and the contradiction history:
  [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md) §1.
- **No customer device actions.** Customers can never trigger a device action through Mission Control.
- **No raw internals to customers.** No raw logs, KB lists, script bodies, job payloads, tokens, or
  secrets — summaries only.

---

## Approved production paths (sole approved values)

**These are three different things. Do not use them as synonyms, and do not call any of them "the
document root" — that word is what made the earlier documentation ambiguous.**

| Term | Value |
|---|---|
| **Approved Milepost production portal path** (server-side deployment location) | `public_html/8westit/webapp/portal` |
| **Approved production installer directory** (server-side) | `public_html/8westit/webapp/portal/installers` |
| **Repository source-tree public web directory** (in *this repo*, not a server path) | `portal/public` |
| **Actual web-server vhost DocumentRoot** (`support.8westit.com`) | **`public_html/8westit/webapp/portal/public`** — **VERIFIED 2026-07-17** |
| Marketing / front site (separate product) | `public_html/8westit` |

The first two are **founder-approved deployment locations.** The third is **where the web-facing PHP lives
in the source tree.** The fourth is **which directory the web server is actually configured to serve.**

**The fourth was UNKNOWN for a long time and is now VERIFIED.** It is the *approved Milepost production
portal path* plus `/public` — i.e. the repository's `portal/public` as deployed. **Evidence:** the value was
read from the **live LiteSpeed PHP SAPI** on `https://support.8westit.com` — `$_SERVER['DOCUMENT_ROOT']`
reported `/home1/qygiabte/public_html/8westit/webapp/portal/public` (SAPI `litespeed`, PHP 8.3.32), via a
temporary token-authenticated probe that was removed immediately. That is first-party evidence from the
running server, **not** an inference from the other three rows — which is exactly why it was left UNKNOWN
until someone measured it. Resolution recorded as `U10` in
[`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md).

**This row is still not a synonym for the other three.** It happens to nest inside the portal path; it is
not the portal path. Keep the terms distinct. If the vhost is ever reconfigured this row becomes wrong, and
the only acceptable correction is a fresh measurement — never a guess, and never an inference from row 1.

> **Why this row is load-bearing.** PHP reads a per-directory `.user.ini` only from the script's directory
> *up to the DocumentRoot* — nothing above it is ever read. `portal/public/.user.ini` (tracked; it routes
> PHP diagnostics out of the deployable tree) is therefore effective **because** DocumentRoot is exactly
> `portal/public`. Change one and the other silently stops working.

**Any other Milepost production portal path or installer directory appearing in active documentation is
stale.** Production installer template filenames are exactly `agent-template-full.msi` and
`agent-template-lite.msi`.

> Several **runtime files** (`config.sample.php`, some migration comments, `agent/build-templates.ps1`,
> `portal/installers/README.txt`) still carry the **old, stale** path in comments. They were not corrected
> during the Phase 1A documentation sprint because runtime files were out of scope. They are tracked in
> [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md) and must be corrected
> in a runtime sprint. **Trust this table, not those comments.**
>
> The **two automation cron headers** (`portal/cron/script_dispatch.php`, `portal/cron/automation_run.php`)
> **have been corrected**: they now point at the `cron/` directory beneath the **approved Milepost production
> portal path** (first row of the table above), which is the **only** approved automation-cron execution
> root. This is operational, not editorial — a live crontab was found executing stale duplicate copies under
> `public_html/8westit/cron`, not the deployed portal, so a misleading header becomes a real execution path. <!-- allow-stale-path -->

---

## Repo layout

- `portal/` — PHP 8.x + MySQL web app (dashboard + API). The **repository source-tree public web
  directory** is `portal/public` (see the approved-paths table — a repo path, still not the same *term* as
  the server's vhost DocumentRoot, which is **verified** to be that directory as deployed).
  - `portal/public/.user.ini` — **tracked on purpose.** It routes PHP diagnostics to a private log outside
    every deployable and public tree. cPanel's system php.ini sets a **relative** `error_log`, so PHP
    otherwise writes into the erroring script's own directory; a single uncaught error then registers as
    deploy drift and **blocks every deployment** (`tools/deploy/remote_apply.sh` refuses in *both* audit and
    deploy mode). Untracked it would itself be that drift. Never "fix" this by relaxing the drift gate.
  - `portal/lib/` — shared helpers (`bootstrap.php`, `auth.php`, `render.php`, `realtime.php`, `policy.php`, `svc_auth.php`, …).
  - `portal/config/` — `config.sample.php` only; the real `config.php` is **gitignored** (secrets).
  - `portal/public/api/` — machine endpoints; `api/svc/*` = backend-only (HMAC service-signed).
  - `portal/cron/` — CLI-only maintenance scripts.
  - `portal/db/migrations/` — dated SQL migrations. **Applying one in production requires a separately
    approved, protected, and auditable migration mechanism.** Manual phpMyAdmin, pasted SQL, hosting-panel
    procedures, and direct database sessions are **not authorized**. A migration artifact existing in this
    repo is **not** authorization to apply it — the artifact and its application are separate decisions.
- `agent/EightWestAgent/` — C#/.NET Framework 4.8 Windows service; `agent/installer/Product.wxs` = WiX 5 MSI.
- `realtime/backend/` — Node + `ws` real-time backend. **Has NO DB driver** — it persists only by calling
  the portal's signed `/api/svc/*` endpoints.

## Deploy targets

1. **Portal** → HostGator shared hosting (cPanel). Portal at `https://support.8westit.com`.
   Paths: see the approved-paths table above.
2. **Real-time backend (`milepost-rt`)** → a VPS; agents connect `wss://rt.8westit.com/agent`.
   **The host, IP, checkout path, and proxy are NOT verified.** Do not assert them from memory — read
   [`docs/deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](docs/deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md),
   which marks each field VERIFIED or UNKNOWN.
3. **Agents** → Windows endpoints; service `EightWestAgent`; config in registry
   `HKLM\SOFTWARE\8WestIT\Agent` (64-bit hive); state in `C:\ProgramData\8WestIT\Agent\`.

---

## Hard engineering rules (read before changing code)

- **Never commit `config.php` or any secret** (DB creds, `app_secret`, `service_secret`, RustDesk relay key,
  AI `api_key`). The repo is currently PRIVATE, but this rule is absolute regardless of repository
  visibility — treat every commit as if the repository were public. `.gitignore` covers `config.php`,
  `bin/obj`, `agent/dist`, `*.zip`.
- **Never commit binaries or installers** — no `.msi`, `.exe`, `.pfx`, `.snk`, DB dumps, logs, or backups.
- **SQL must be MySQL 8.0.46 (Percona) compatible.** No `ADD COLUMN IF NOT EXISTS` (MariaDB-only — fails live).
  `CREATE TABLE IF NOT EXISTS` is fine. **FK constraint names must be UNIQUE per database** (MySQL 8 enforces
  it; MariaDB does not, so local tests miss collisions — prefix them: `fk_<table>_<col>`). Audit new
  identifiers against the MySQL 8.0 reserved-word list (window-function words especially — `last_value` bit us).
  Name an FK-child migration so it **sorts after** its parent table's migration.
  Write migrations with block `/* */` comments so a phpMyAdmin paste can't break on lost newlines.
- **Single-tenant portal:** every logged-in user is 8 West staff (`admin` or `tech`) and may view any
  non-archived agent. There is intentionally **no per-client scoping** on agent views — don't add it.
- **The RT backend has no database.** Live data reaches MySQL only through the throttled, batched,
  HMAC-signed `POST /api/svc/metrics_snapshot.php`. Keep that pattern.
- **The portal + MySQL are the single source of truth.** `jobs.id` is the canonical, portal-minted
  end-to-end idempotency key. Real-time is **purely additive** — every real-time feature must degrade to
  HTTPS polling, and polling must never be removed. See
  [`docs/architecture/PHASE_1_REALTIME_COMPATIBILITY_BOUNDARY.md`](docs/architecture/PHASE_1_REALTIME_COMPATIBILITY_BOUNDARY.md).

## Conventions

- Portal helpers: `db()`, `cfg()`, `e()`, `json_out()`, `json_err()`, `read_json_body()`, `audit()` in
  `lib/bootstrap.php`; `require_login()`, `require_admin()`, `current_user()`, `csrf_token()`/`csrf_check()`
  in `lib/auth.php`. `db()` pins the MySQL session to UTC; all `DATETIME` columns store UTC.
- **JSON read endpoints** are session-authed top-level `public/*.php` pages (mirror `agent_live.php`):
  `enforce_https(); if (!current_user()) json_err('Unauthorized', 401);` then `json_out([...])`. 404 (not 403)
  for missing/archived ids. A JSON/action endpoint must `require` `render.php` **or** `auth.php` (not just a
  lib that only pulls `bootstrap.php`), or you get a fatal undefined-function 500 that `php -l` can't catch —
  verify new endpoints by hitting them, not just linting.
- **Bump `MP_ASSET_VER`** in `lib/render.php` whenever you change `app.css`/`app.js` (cache-buster).
- **Agent version** is derived from the assembly — bump it in `EightWestAgent.csproj` **and** `Product.wxs`
  together; don't hardcode a version string anywhere else.
- Front-end is vanilla JS (no build step); build DOM from server data with `textContent`/`createElement`
  (never inject server strings into `innerHTML`). UI follows the Milepost design language.
- **Server-only policy keys** (`thresholds`, `patch_settings`) are stripped from the agent payload in
  `api/svc/agent_policy.php` and excluded from the policy etag in `lib/policy.php`. Keep both.

## Build / test / run

- Agent: `dotnet build agent/EightWestAgent/EightWestAgent.csproj -c Release` (net48). Requires a .NET SDK.
  net48 reference assemblies come from NuGet, so restore needs a package source. If the machine has none
  configured (`dotnet nuget list source` → "No sources found"), the build fails `NU1100`; pass the feed
  explicitly: `dotnet restore … --source https://api.nuget.org/v3/index.json`.
- Agent pure test harness: build `agent/EightWestAgent.Tests` and run the produced exe (exit 0 = pass).
- MSI templates: `agent/build-templates.ps1` → `agent/dist/templates/agent-template-{lite,full}.msi`.
- RT backend tests: `cd realtime/backend && node --test`.
- Repo-level documentation/secret guard tests: `node --test "tests/repo/*.test.js"` from the repo root.
- **CI: pull requests must keep [Milepost CI](.github/workflows/ci.yml) green.** CI is **test-only** and must
  stay that way: it must not gain deployment, production access, secrets, or Mission Control access without a
  separately approved architecture and security sprint. **Green CI is not authorization to deploy.** Design and
  rationale: [`docs/PHASE_1B_CI_BASELINE.md`](docs/PHASE_1B_CI_BASELINE.md).
  **Use the glob, and keep the quotes.** `node --test tests/repo/` (and `tests/repo`) does not run the
  guard — it fails `MODULE_NOT_FOUND` and reports `pass 0 / fail 1`, which is easy to misread as a
  passing suite. A guard that never executes protects nothing.
- Portal tests (`portal/tests/`) **require a local throwaway MariaDB/MySQL and a temporary
  `portal/config/config.php`.** Never point them at the live DB; always delete the temp config afterward.
- **Production deployment is a SEPARATE, manual workflow** (`.github/workflows/deploy-production.yml`,
  Phase 1E) — `ci.yml` stays completely test-only. The deploy workflow is `workflow_dispatch`-only,
  main-only, deploys `github.sha` behind the exact-SHA + green-push-CI gate (the `main` tip is read via the
  authenticated GitHub REST API, since the checkout uses `persist-credentials: false`) and the
  `milepost-production` environment (secrets/variables scoped to the environment, deployment branch limited
  to `main`; the current private-repo plan does **not** expose a required-reviewer rule, so there is no
  independent reviewer gate), and streams the release to a
  **restricted SSH forced command** on HostGator. It deploys only `portal/{lib,public,resources,cron}`;
  it **never** touches `config.php`, installers, `db/`/migrations, the database, or a feature flag, and it
  auto-rolls-back on failure. Environment/secrets/SSH-key/receiver are configured by Frankie, not in the
  repo. Design + operator runbook:
  [`docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`](docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md).
- **The authoritative product roadmap is [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md)**
  (phase status, priority order, Phase 3 hardening backlog, Phase 4 activation-pending). Status prose lives
  there, not in this file.

---

## 🧊 Active gate — MILEPOST FEATURE FREEZE FOR EC2 MIGRATION

**Milepost is frozen at the EC2 migration stopping point (declared 2026-07-17).** Only EC2 migration
preparation and cutover work may proceed. **Do not start Script Library v1 or any new product increment.**
No schema, agent, or installer change; no automation activation; no deployment except an emergency security
fix approved by Mary and Frankie. Documentation- and test-only work that changes no deployable runtime is
permitted.

Two compromised secrets remain live: `service_secret` (blocked on identifying/authorizing the realtime host)
and the production database credential (deliberately **not** rotated here — it is `localhost`-only and is
**replaced by a newly created credential at EC2 cutover, never copied**). The freeze holds until Mary and
Frankie lift it. Scope, blockers and evidence:
[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md),
[`docs/deployment/EC2_MIGRATION_INVENTORY.md`](docs/deployment/EC2_MIGRATION_INVENTORY.md),
[`docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`](docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md).

---

## Workflow and approval gates

- **Single-developer repo.** Branch off `main`; commit; open a PR. **Commit and push only when asked.**
  End commit messages with a `Co-Authored-By: Claude …` line.
- **Kill-switches are the safety model.** Advanced subsystems ship behind DEFAULT-OFF `config.php` switches
  (`alerts.enabled`, `patch.enabled`, `winget.enabled`, `automation.enabled`, `automation.scheduled_enabled`,
  `ai.enabled`, `tools.enabled`, `workspace.enabled`, `agent_update.enabled`, `realtime.enabled`).
  **Code presence ≠ running feature.** **Flipping a switch is a release** — it ships a previously-unreviewed
  surface. Treat it as one, and get approval first.
- **Creating or editing a schedule or automation must NEVER activate it.** A new row always saves OFF
  (whatever the form or a crafted POST submits), and an edit must never write `is_enabled`. Activation is a
  **separate, explicit toggle**, and that toggle is refused server-side unless its master switch is on
  (`automation.scheduled_enabled` for scheduled scripts, `automation.enabled` for event-driven fixes).
  Turning something **OFF is always permitted**, regardless of the master switch — containment must never be
  blocked. A browser confirmation is an operator speed bump, never the boundary. This rule exists because a
  pre-checked "Enabled" box and an enabled-by-default save path put an unreviewed automation into production.
  Rationale: [`docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md`](docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md).
- **Mary + Frankie approve** feature work, switch flips, identity/tenancy decisions, and rollout.
- **A destructive or outward-facing action needs explicit approval**: production access, migrations,
  deploys, agent rollout, secret rotation, endpoint enrollment, remote commands.
- **Roles.** Opus implements Milepost work. **Mary and Frankie** review it, request changes, approve merges,
  and authorize deployments. **Fable is an optional milestone-audit tool** — used only when Mary and Frankie
  explicitly ask for a milestone audit between major updates. Fable is **not** a per-PR or per-sprint merge
  prerequisite; do not make Milepost CI or a merge conditional on a Fable review. (Fable audits already
  performed remain valid history.)
- **Two-prompt deployment workflow.** Once an approved sprint is pushed to GitHub, routine completion should
  take at most two Opus prompts: **(1)** implement, push, and get green PR CI; **(2)** merge, deploy, and
  complete acceptance. Mary may authorize the routine merge and deployment after reviewing the result —
  without a repeated Frankie approval for the **same unchanged head and scope**. **Documentation-, test-, and
  CI-only work is deployed when it is merged to `main` and its push-to-`main` CI is green** (no application
  server step). **Do not build ceremonial approval loops.** Stop for another approval only on a **material
  blocker**: changed/unexpected scope, head movement after review, red CI without an isolated diagnosis,
  destructive or irreversible database work, credential exposure or rotation, an uncertain production
  destination, a missing rollback for a risky runtime deployment, Mission Control boundary risk, endpoint
  fleet expansion, or another genuinely high-impact action.

## The Authenticode wider-rollout gate (blocking)

**The agent MSI and the `EightWestAgent.exe` service binary are currently UNSIGNED.**
**Authenticode signing is MANDATORY before any wider agent rollout.** Existing dogfood/canary endpoints are
the only exception. Requirements, definitions, and the open decisions are in
[`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).
Do not implement production signing without Mary + Frankie approval; do not widen rollout without signing.

- **Phase 1C shipped signing READINESS, not production signing.** `agent/signing/` implements a fail-closed
  Authenticode pipeline that CI proves with a **disposable self-signed** certificate — no production
  certificate, no secrets, nothing published. See
  [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](docs/PHASE_1C_AUTHENTICODE_READINESS.md). **The gate is still
  CLOSED.** A signed MSI is **immutable** — `download.php`'s `ENROLLKEY` byte-patch would break the
  signature, so signed installers must deliver the key via the existing `msiexec ENROLLKEY=<key>` property.
  A third-party binary (RustDesk) is **never** re-signed by 8 West IT. **CI test signing is not production
  signing**, and a self-signed test cert creates no public trust. Two things still block wider rollout:
  procuring a real certificate (Artifact Signing recommended) and the **enrollment-delivery migration** off
  the byte-patched path — each its own approval-gated sprint.

- **Phase 1D implemented the enrollment-delivery migration behind a DEFAULT-OFF switch.** The immutable
  path (`installer_delivery.mode = 'immutable'`) delivers a **byte-for-byte unmodified** MSI via a signed
  deployment-share token → short-lived install ticket → verbatim artifact stream →
  `msiexec ENROLLKEY=<key> PORTAL=<url>`; the raw enrollment key never appears in a URL, the generated
  `.cmd`, HTML/JS, logs, or audit details. **Production stays in `legacy` byte-patch mode by default**
  (flipping to immutable is a release — Prompt-2, approval-gated). No production certificate exists;
  production installers are unsigned; **the wider-rollout gate remains CLOSED.** Token logic lives only in
  `portal/lib/installer_delivery.php`. See
  [`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md).
