# Milepost Core — an 8 West IT product

**Bitdefender installation authority:** Only a tenant-owned, active admin or technician may deliberately authorize installation on a selected managed Windows computer, after package review and exact confirmation. Client mapping, enrollment, scheduled receipt checks, policy evaluation and page reads must never trigger installation across a client's fleet. Company mapping remains admin-only. Preserve the actual requester role in private-link audit requests; recheck current authority before job delivery. Operational instructions: [Bitdefender operations](docs/BITDEFENDER_OPERATIONS.md).

Proprietary, closed-source RMM (remote monitoring & management) SaaS for the MSP **8 West IT**
(a DBA of **8 West Ventures, LLC**, the registered California legal entity — the name that appears
on the Authenticode certificate subject and all agent/installer publisher metadata).
**Milepost is a commercial, subscription/licensed product — NOT open source. The source is
proprietary and all rights are reserved; no open-source license is applied and the repository stays
private.** (Founder decision 2026-07-20, superseding the earlier "open-source-first" strategy — see
[`docs/MONETIZATION_STRATEGY.md`](docs/MONETIZATION_STRATEGY.md).)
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

> **Product-version rule:** an infrastructure migration, production deployment, UI redesign, or bounded
> phase slice must never be labeled product v1.0 by itself. Product v1.0 remains undeclared until the
> founders approve a release boundary and acceptance criteria against the original June 29 strategic
> roadmap. The current capability baseline is
> [`docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md`](docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md).
>
---

## Official Phase 1 status (authoritative wording — do not paraphrase)

> **Phase 1: Real-Time Foundation and Core Hardening.** Significant Phase 1 functionality has already been
> implemented in code and exercised in production, while verification, documentation, architectural
> consolidation, security hardening, and rollout controls remain in progress.

Phase 1 must **never** be described as *unbuilt*, and **never** as *complete and ready for unrestricted <!-- allow-status-phrase -->
rollout*. Both are wrong.

---

## Product boundaries — current suite and historical Mission Control

Current suite ownership is documented in the active product handoffs:
[8 West ID](https://github.com/Seckcey/8_west_id/blob/master/README.md) owns identity and access;
[Coastmark](https://github.com/Seckcey/coastmark/blob/main/docs/CURRENT_STATUS.md) owns billing;
[Cloudline](https://github.com/Seckcey/8_west_cloudline/blob/main/README.md) owns Microsoft 365 management;
and [Milepost](docs/MILEPOST_PRODUCT_ROADMAP.md) owns devices and endpoint operations.

### Historical Mission Control architecture

The retired Mission Control product's table below and Option C identity/tenancy model describe
historical ownership, not the current suite split above. That design treated Milepost and Mission
Control as **separate products, repositories, applications, databases, deployments, and identity systems**,
as recorded in
[`docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md`](docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md).

| | **Milepost** | **Mission Control** |
|---|---|---|
| Audience | Internal / operator-facing (8 West staff; later, scoped technicians) | Customer / business-owner facing |
| Owns | Devices, agents, RMM telemetry, alerts, patching, scripts/automation, remote actions | Customer identity & accounts, billing, the executive UX |
| System of record for | **Devices / endpoints** | **Business / customer identity** |

The existing integration preservation contract below remains in force until a replacement is separately
verified. Historical product labeling does not revoke its connection, grant or no-write restrictions.
This documentation correction authorizes no API or database change.

### Mission Control protection rules (hard)

- **Mission Control may be viewed and developed** — the former do-not-access ban was lifted by founder
  directive on 2026-07-28. Its repo, host, and deploys get the same discipline as any production system:
  changes ship through its own repository and review path, never ad hoc, and its production state is
  verified, never assumed. What Mission Control reads from Milepost is recordable fact, not forbidden
  knowledge.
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

  This is a *preservation* rule — it constrains what Milepost may change underneath an existing consumer,
  and it survives the 2026-07-28 ban lift unchanged. Field contract:
  [`docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`](docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md).
  Superseded wording and the contradiction history:
  [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md) §1.
- **No customer device actions.** Customers can never trigger a device action through Mission Control.
- **No raw internals to customers.** No raw logs, KB lists, script bodies, job payloads, tokens, or
  secrets — summaries only.

---

## Approved production paths (EC2 — sole approved values)

**Production runs on AWS EC2 (Ubuntu 24.04 LTS, Apache, PHP 8.3.x, MySQL 8.0.46) since the 2026-07-17
migration — NOT HostGator, NOT cPanel, NOT LiteSpeed.** These are **distinct things**. Do not use them as
synonyms, and do not call any of them "the document root" — that word is what made the earlier documentation
ambiguous.

| Term | Value (EC2 — current) |
|---|---|
| **Repository source-tree public web directory** (in *this repo*, not a server path) | `portal/public` |
| **EC2 application root** (server-side deployment location; contains `lib/ public/ resources/ cron/ config/`) | `/srv/8west/apps/milepost/current` |
| **Apache DocumentRoot** (`support.8westit.com`) | **`/srv/8west/apps/milepost/current/public`** — the application root plus `/public` (founder-confirmed 2026-07-17; the read-only EC2 audit must re-verify from the live SAPI) |
| **External application-log location** (outside every deployable + web-served tree) | `/srv/8west/logs/applications` |
| **Deployment state / backups / locks** (outside the application root) | `/srv/8west/apps/milepost/deploy-state/` |
| **Canonical cron definition** | `/etc/cron.d/milepost` (reviewed scripts run from `…/current/cron/`; exact accepted entries belong in deployment closeout evidence rather than a stale count here) |
| **Installer storage** (repo tree; served OUTSIDE the DocumentRoot on EC2) | `portal/installers/` |
| Marketing / front site (separate product) | on the EC2 host, separate from the Milepost application root |

The EC2 data volume is mounted beneath `/srv/8west`; MySQL and operational logs use that data-volume design.
The **application root** is where the deployed tree lives; the **DocumentRoot** is its `public/` child (the
only web-served directory) — so `lib/`, `config/`, `cron/`, and `db/`-adjacent code sit **beside** `public/`,
never inside it. The deploy tooling **fails closed** if the DocumentRoot is not exactly
`<application-root>/public`, if either resolves to a broad/critical path (`/`, `/srv`, `/srv/8west`, `/home`,
…), or if deploy state/backups/locks resolve inside the application root.

> **HostGator (historical — pre-2026-07-17 migration; no longer the production target).** The portal formerly
> ran on HostGator shared hosting (cPanel + LiteSpeed). Approved Milepost production portal path
> `public_html/8westit/webapp/portal`; approved installer directory `public_html/8westit/webapp/portal/installers`;
> marketing/front site `public_html/8westit`. The HostGator **vhost DocumentRoot was measured** as
> `public_html/8westit/webapp/portal/public` — VERIFIED 2026-07-17 from the live **LiteSpeed PHP SAPI**
> (`$_SERVER['DOCUMENT_ROOT']` reported `/home1/qygiabte/public_html/8westit/webapp/portal/public`, SAPI
> `litespeed`, PHP 8.3.32, via a temporary token-authenticated probe removed immediately; recorded as `U10`
> RESOLVED in [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md)). These are
> **historical facts, preserved as measured** — they are not the current production target and must not be
> reintroduced as one.

**The DocumentRoot is not a synonym for the application root.** It nests inside it (the `public/` child); it
is not the application root. Keep the terms distinct. The current EC2 DocumentRoot is **founder-confirmed**;
the Prompt-2 read-only EC2 audit must re-verify it from the running server, and the only acceptable correction
is a fresh measurement — never a guess, and never an inference from the application-root row.

> **Why the DocumentRoot is load-bearing (and a pending EC2 audit item).** PHP reads a per-directory
> `.user.ini` only from the script's directory *up to the DocumentRoot* — nothing above it is ever read.
> `portal/public/.user.ini` (tracked; it routes PHP diagnostics out of the deployable tree) was effective on
> HostGator's LiteSpeed **because** DocumentRoot was exactly `portal/public`. On EC2/Apache, whether
> `.user.ini` is honored is **UNVERIFIED** — the read-only audit must measure it; the EC2 inventory recommends
> a global php.ini `error_log` as the primary mechanism (covering web + CLI), keeping `.user.ini` as defense
> in depth. Retargeting `.user.ini`'s external-log path from the HostGator `/home1/…` value to
> `/srv/8west/logs/applications` is a tracked, audit-gated **runtime** change, deliberately NOT made in the
> Phase 1E.2 repository-preparation sprint (it would create a deployable delta and complicate the clean
> re-baseline). Until then the live `.user.ini` carries its migrated-verbatim HostGator value.

**Any other Milepost production application root or installer directory appearing in active documentation as
the CURRENT target is stale.** Production installer template filenames are exactly `agent-template-full.msi`
and `agent-template-lite.msi`.

> Several **runtime files** still carry the **old HostGator** path in comments (`config.sample.php`, some
> migration comments, `agent/build-templates.ps1`, `portal/installers/README.txt`, and the `portal/cron/*.php`
> `cron:` header comments). They were correct for HostGator and are now stale; **retargeting them to the EC2
> layout (`/etc/cron.d/milepost` → `…/current/cron/…`, the log path, etc.) is a tracked runtime change** for a
> post-adoption sprint, deliberately out of scope here. They are tracked in
> [`docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md). **Trust this table, not
> those comments.** (Split-brain history: a live HostGator crontab once executed stale duplicate copies under
> `public_html/8westit/cron` rather than the deployed tree — which is why cron header comments are guarded. <!-- allow-stale-path -->)

---

## Repo layout

- `portal/` — PHP 8.x + MySQL web app (dashboard + API). The **repository source-tree public web
  directory** is `portal/public` (see the approved-paths table — a repo path, still not the same *term* as
  the server's Apache DocumentRoot, which is the deployed `…/current/public`).
  - `portal/public/.user.ini` — **tracked on purpose.** It routes PHP diagnostics to a private log outside
    every deployable and public tree. HostGator's cPanel system php.ini set a **relative** `error_log`, so PHP
    otherwise wrote into the erroring script's own directory; a single uncaught error then registered as
    deploy drift and **blocked every deployment** (`tools/deploy/remote_apply.sh` refuses in *both* audit and
    deploy mode). Untracked it would itself be that drift. Never "fix" this by relaxing the drift gate. On
    EC2/Apache its effectiveness is a **pending audit item** (see the approved-paths note); it still carries
    its migrated-verbatim HostGator external-log value until a post-adoption runtime sprint retargets it.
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

1. **Portal** → **AWS EC2** (Ubuntu 24.04 LTS, Apache, PHP 8.3.x, MySQL 8.0.46; no cPanel, no LiteSpeed).
   Portal at `https://support.8westit.com`. Paths: see the approved-paths (EC2) table above. HostGator/cPanel
   is the historical pre-migration platform. The protected deployment path is being **retargeted to EC2 in
   Phase 1E.2** and must be installed + bootstrapped there (read-only audit → controlled adoption) before any
   production deploy — see [`docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md).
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
- **Tenancy boundary:** `single` is the legacy house-only mode: every logged-in user is 8 West staff
  (`admin` or `tech`) and may view any non-archived house agent, with no client acting as a security
  boundary inside tenant 1. `pool` is the implemented multi-MSP mode: each technician belongs to one
  tenant and every read/write must carry that tenant boundary; Milepost still has no customer login.
  Never add client-only filtering as a substitute for tenant isolation.
- **Pool mode and automatic provisioning are live.** New customer tenants may be created only by the
  HMAC-authenticated 8 West ID provisioning endpoint, which atomically records a durable idempotency
  receipt. The former browser/config one-slug admission mechanism is retired and must not return.
  Reverting to `single` is forbidden. Follow
  [`docs/PHASE_7_POOL_ACTIVATION_READINESS.md`](docs/PHASE_7_POOL_ACTIVATION_READINESS.md).
- **Every new table, feature, or config surface must remain tenant-safe:** no new global singleton for
  tenant-owned state, no cross-tenant aggregation without an explicit scoped seam, and no assumption
  that exactly one tenant exists. Shared catalogue/platform rows must be deliberate and documented.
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
- **The app drawer and the account menu are the shared suite package.** They are the vendored w365
  package under `portal/public/assets/w365/` (record and bump procedure:
  [`docs/SHARED_SUITE_UI.md`](docs/SHARED_SUITE_UI.md)); every 8 West IT 365 app renders them in the
  same place, top right, squares then avatar. Never edit those files in place —
  `tests/repo/w365_vendored.test.js` pins them to the tagged release; change the package repo, tag,
  and re-run `tools/w365/sync-suite-ui.sh`.
- **Agent version** is derived from the assembly — bump it in `EightWestAgent.csproj` **and** `Product.wxs`
  together; don't hardcode a version string anywhere else.
- Front-end is vanilla JS (no build step); build DOM from server data with `textContent`/`createElement`
  (never inject server strings into `innerHTML`). UI follows the Milepost design language.
- **Server-only policy keys** (`thresholds`, `patch_settings`, `alert_dependency`) are excluded from
  the agent-facing policy etag in `lib/policy.php` (`policy_agent_etag()` is the single seam). Keep it.
  (The former agent-payload endpoint `api/svc/agent_policy.php` was retired 2026-08-09 — caller-less;
  no channel serves the full effective doc to a machine, and `heartbeat.php` hands agents only
  specific sanitized directive keys.)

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
  separately approved architecture and security sprint. **Green CI is required but does not by itself prove
  a release is safe; use the standing safe-deployment authorization below.** Design and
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
  **restricted SSH forced command** on the **EC2 production host** (Phase 1E.2 retargeted the tooling off the
  historical HostGator layout to the EC2 application root `/srv/8west/apps/milepost/current`; a `public/`
  DocumentRoot; and external deploy state/backups under `/srv/8west/apps/milepost/deploy-state/`). It deploys
  only `portal/{lib,public,resources,cron}`;
  it **never** touches `config.php`, installers, `db/`/migrations, the database, or a feature flag, and it
  auto-rolls-back on failure. A read-only **audit** and a state-only **adopt** (first-EC2 bootstrap) run
  before the first deploy. Environment/secrets/SSH-key/receiver are configured by Frankie, not in the
  repo. Design + operator runbook:
  [`docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`](docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md).
- **The authoritative product roadmap is [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md)**
  (phase status, priority order, Phase 3 hardening backlog, Phase 4 activation-pending). Status prose lives
  there, not in this file.

---

## Deployment baseline — Phase 1E.2 SATISFIED (2026-07-18); the protected workflow is the only deploy path

**The Phase 1E.2 gate is satisfied.** The protected deployment workflow is retargeted, installed, and
bootstrapped on EC2: the read-only audit ran green after an approved reconciliation, the **controlled
adoption recorded the accepted baseline**, and protected deployments now run against
`/srv/8west/apps/milepost/current` (status + current production SHA live in
[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md); the evidence trail is
[`docs/releases/PRE_V1_0_MILESTONE_2026_07_18.md`](docs/releases/PRE_V1_0_MILESTONE_2026_07_18.md)). Feature development
is unblocked. **Permanent rules unchanged:** the manual protected workflow (audit-gated, fail-closed,
auto-rollback) is the ONLY production deploy path; no schema, agent, or installer change and no automation
activation are approved by this gate. Safe portal releases may be merged and deployed under Frankie's
standing authorization below, without another approval prompt.

Both incident secrets are **RESOLVED with evidence (2026-07-20, founder-authorized)** — the paragraph that
previously stood here predated the resolution and was corrected 2026-08-09. `service_secret` was rotated for
real: the RT host was identified (Linode `173.255.206.232`, distinct from Mission Control), a portal-first
hard cutover to a fresh secret executed, both sides fingerprint-verified, no post-cutover 401s, live
telemetry resumed ([`docs/security/SERVICE_SECRET_ROTATION_RUNBOOK.md`](docs/security/SERVICE_SECRET_ROTATION_RUNBOOK.md)
§6-outcome — that runbook remains the standing procedure for any future rotation, which still needs
founder authorization). The production database credential was **replaced by a newly created credential at
EC2 cutover, never copied** (the retired HostGator value was `localhost`-only and died with that host; any
DB-credential change must be coordinated with Mission Control). Scope, history and evidence:
[`docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md),
[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md),
[`docs/deployment/EC2_MIGRATION_INVENTORY.md`](docs/deployment/EC2_MIGRATION_INVENTORY.md),
[`docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`](docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md).

> **Historical — the EC2-migration feature freeze this replaces (declared 2026-07-17, now LIFTED).** Milepost
> was frozen at the EC2 migration stopping point: no Script Library v1 or new increment; no schema, agent, or
> installer change; no automation activation; no deployment except an emergency security fix approved by Mary
> and Frankie. That freeze is preserved as dated history and no longer governs — the migration is complete.

---

## Workflow and approval gates

- **Single-developer repo.** Branch off `main`; commit; open a PR. Once implementation is authorized,
  commit and push the scoped work, then use the safe-deployment rule below for routine release completion.
  End commit messages with a `Co-Authored-By: Claude …` line.
- **New features launch ENABLED (founder rule, Frankie, 2026-10-18).** A new feature ships turned on by
  default. It may have an operator kill-switch so it can be turned OFF, but it must not need a switch flip,
  config edit or separate approval to start working once its release is approved. The switches listed in
  the next item are older surfaces; this rule does not flip them, and turning any of them on is still
  its own release. The automation rule below is unchanged: an individual schedule or automation a person
  creates still saves OFF.
- **Kill-switches are the safety model for older subsystems.** These shipped behind DEFAULT-OFF `config.php` switches
  (`alerts.enabled`, `patch.enabled`, `winget.enabled`, `automation.enabled`, `automation.scheduled_enabled`,
  `ai.enabled`, `tools.enabled`, `terminal.enabled`, `agent_update.enabled`, `realtime.enabled`).
  **Code presence ≠ running feature.** **Flipping a switch is a release** — it ships a previously-unreviewed
  surface. Treat it as one, and get approval first. Exception recorded: `workspace.enabled` (the Technician
  Workspace **presentation shell** — same data, same server-side permission gates, no execution surface)
  became **DEFAULT-ON** in the founder-directed Phase 5.1 completion sprint; it remains an operator
  kill-switch (`'workspace' => ['enabled' => false]` forces the classic device layout, and turning it OFF is
  always honored).
- **Creating or editing a schedule or automation must NEVER activate it.** A new row always saves OFF
  (whatever the form or a crafted POST submits), and an edit must never write `is_enabled`. Activation is a
  **separate, explicit toggle**, and that toggle is refused server-side unless its master switch is on
  (`automation.scheduled_enabled` for scheduled scripts, `automation.enabled` for event-driven fixes).
  Turning something **OFF is always permitted**, regardless of the master switch — containment must never be
  blocked. A browser confirmation is an operator speed bump, never the boundary. This rule exists because a
  pre-checked "Enabled" box and an enabled-by-default save path put an unreviewed automation into production.
  Rationale: [`docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md`](docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md).
- **Frankie approves** feature work, switch flips, identity/tenancy decisions, and rollout.
  **Post-v1.0 governance (founder decision, Frankie, 2026-07-21): approvals are Frankie-only — Mary is no
  longer a required approver.** Pre-v1.0 records that say "Mary + Frankie approved" are historical fact and
  stay as written; forward-looking gates in active docs now require Frankie's approval alone.
- **High-risk actions still need explicit approval:** destructive or irreversible changes, database
  migrations, agent fleet expansion, secret rotation, endpoint enrollment, remote commands, billing or
  financial changes, and material identity/tenancy or feature-activation changes. Read-only production
  inspection and safe portal releases within the requested scope have standing authorization.
- **Roles.** The assistant implements Milepost work and completes safe merges, deployments and acceptance.
  **Frankie** sets scope, reviews results, requests changes and approves high-risk exceptions. Earlier
  Mary + Frankie approval records remain historical. **A separate milestone-audit pass remains an optional tool** — used only when
  Frankie explicitly asks for a milestone audit between major updates; it is **not** a per-PR or per-sprint
  merge prerequisite, and Milepost CI or a merge must never be made conditional on one. (Audits already
  performed remain valid history.)
- **Safe-deployment authorization (Frankie, 2026-09-09): the assistant is allowed to deploy if safe,
  without requesting another approval.** For requested, bounded work, review the final diff, pass focused
  tests and required PR/main CI, verify the exact production host and current revision, and confirm the
  release has a working backup/rollback path and no unexplained drift. Then merge, dispatch the existing
  protected workflow, verify production and signed-in behavior when relevant, and close out the records.
  This is standing permission to dispatch a safe release, not permission to remove the workflow's
  exact-SHA, CI, audit, locking, backup or rollback checks, or to add automatic deployment triggers.
  Preserve the separate read-only inspection and implementation-confirmation gate for new development.
  **Documentation-, test-, and
  CI-only work is deployed when it is merged to `main` and its push-to-`main` CI is green** (no application
  server step). **Do not build ceremonial approval loops.** Stop for an explicit decision only on a **material
  blocker**: changed/unexpected scope, unreviewed head movement, red CI without an isolated diagnosis,
  destructive or irreversible database work, credential exposure or rotation, an uncertain production
  destination, a missing rollback for a risky runtime deployment, Mission Control boundary risk, endpoint
  fleet expansion, or another genuinely high-impact action.

## The Authenticode wider-rollout gate — OPEN as of 2026-08-10, client-by-client

**Production signing is LIVE (2026-07-19): the served installer templates and the agent service binary are
Authenticode-signed** under `CN=8 West Ventures, LLC` (Azure Trusted Signing, HSM-held key), delivered via
the Phase 1D immutable path — verified end-to-end by a founder dogfood enrollment.

**FOUNDER RULING (Frankie, 2026-08-10): the gate is OPEN.** The opening condition (the Phase 7 T-SR
adversarial leak drills passing) was met: the drill returned GO and its remediation is deployed.
**FOUNDER RULING (Frankie, 2026-10-18): Frankie may approve a release for named clients or for all
clients at once.** An approval covers only the release and clients it names; never infer permission from
an approval for a different release, and never read the absence of a refusal as an approval. Recorded:
Mac agent 0.6.0 with Westy Companion for Mac 0.1 is approved for all clients (2026-10-18). Authenticode signing stays MANDATORY for every release (§3): **signing is
necessary and still not sufficient.** D8 (signing the PowerShell scripts the agent executes) remains
deferred. Requirements, the ruling in full, and what it does *not* authorize:
[`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).

> **Do not "fix" the signing pipeline to match this.** `agent/signing/signing-manifest.json`
> (`signingPolicy.gateStatus`), `.github/workflows/sign-release.yml` and their guards still assert the gate
> CLOSED **on purpose**. That is a safety interlock — the guard is named *"no code claims the wider-rollout
> gate is open"* — keeping the signing machinery from ever being read as rollout authorization. Authorization
> lives in the gate doc and here; signing only ever certifies that something was signed.

- **Phase 1C's original slice was signing READINESS; that is historical scope, not current posture.**
  `agent/signing/` implements the fail-closed Authenticode pipeline, and ordinary CI still proves it only
  with a **disposable self-signed** certificate — no production credential, secret or published artifact is
  exposed to CI. Production signing subsequently went LIVE through the separate protected signing workflow
  on 2026-07-19 under `CN=8 West Ventures, LLC`. A signed MSI is **immutable** — `download.php`'s
  `ENROLLKEY` byte-patch would break the signature, so signed installers deliver the key through
  `msiexec ENROLLKEY=<key>`. RustDesk is third-party and is **never** re-signed by 8 West. See
  [`docs/PHASE_1C_AUTHENTICODE_READINESS.md`](docs/PHASE_1C_AUTHENTICODE_READINESS.md).

- **Phase 1D's original DEFAULT-OFF implementation is now active in production.** The immutable path
  (`installer_delivery.mode = 'immutable'`) delivers a **byte-for-byte unmodified** MSI via a signed
  deployment-share token → short-lived install ticket → verbatim artifact stream →
  `msiexec ENROLLKEY=<key> PORTAL=<url>`; the raw enrollment key never appears in a URL, generated `.cmd`,
  HTML/JS, logs or audit details. Production flipped to `immutable` on 2026-07-19 and a fresh dogfood
  enrollment proved the signed installed binary. `legacy` remains the CODE default and documented rollback
  path, not the current production mode. The wider-rollout gate is **OPEN client-by-client only** under the
  ruling above. Token logic lives only in `portal/lib/installer_delivery.php`. See
  [`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md).

## Phase 7 pool activation and automatic provisioning — live

Phase 7's tenant schema, scoping, auth/enrollment/service/RT routing, explicit SQL predicates and T-SR
remediation are deployed, and production now runs in `tenancy.mode = 'pool'` with multiple active tenants.
Customer tenant creation is signed, automatic, and receipt-bound. The current production baseline
and its protected-deployment evidence live only in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md).
The atomic lifecycle/reclaim behavior first
released at `55d6575987c6e36871aa7e82bc0709cee709331f` (protected deploy `31460685148`,
post-deploy audit `31460737023`) and the per-tenant cron/metrics containment first released at
`2d6a5f7` remain part of that baseline.
The activation and provisioning contract is governed by
[`docs/PHASE_7_POOL_ACTIVATION_READINESS.md`](docs/PHASE_7_POOL_ACTIVATION_READINESS.md).

- **The one-slug manual doorway is retired.** `tenants.php` retains lifecycle and alert-recipient
  administration but cannot create a tenant, and `tenancy.admission` is not a supported config surface.
- **The automatic-provisioning receiver is live.** Its dedicated HMAC boundary, durable idempotent
  receipt, atomic audit transaction, and receipt-bound Westy onboarding are the supported path.
- **Westy's shared browser layout follows the suite-wide v1 channel.** Milepost loads only
  `https://westy.8westit.com/v1/westy-layout.js` and the stylesheet it injects; CSP permits that
  origin for scripts and styles only. Chat endpoints, prompts, permissions, data, tutorial logic,
  local onboarding poses, and product actions remain Milepost-owned and ship through this repo.
  See [`docs/SHARED_WESTY_LAYOUT.md`](docs/SHARED_WESTY_LAYOUT.md).
- **Endpoint software rollout remains separately approved client-by-client.** Provisioning a tenant
  does not grant Authenticode rollout approval for its endpoints.
- **After any non-house tenant data exists, reverting to `single` is forbidden.** Single mode deliberately
  treats every device as tenant 1 for legacy compatibility, tolerates claim-less service traffic and ignores
  tenant suspension on that channel. Recovery must keep `pool` and fail closed or restore known pool-safe
  application code; it must never collapse ownership by changing the mode back to `single`.
