# Milepost — RMM platform (an 8 West IT, LLC product)

Open-source-first RMM (remote monitoring & management) SaaS for the MSP **8 West IT**.
Tagline: *"Every endpoint, every mile."* Live in production. **This GitHub repo is PUBLIC.**

## Repo layout
- `portal/` — PHP 8.x + MySQL web app (the dashboard/API). Docroot = `portal/public/`.
  - `portal/lib/` — shared helpers (`bootstrap.php`, `auth.php`, `render.php`, `realtime.php`, `policy.php`, …).
  - `portal/config/` — `config.sample.php` only; the real `config.php` is **gitignored** (secrets).
  - `portal/public/api/` — machine endpoints; `api/svc/*` = backend-only (HMAC service-signed).
  - `portal/cron/` — CLI-only maintenance scripts.
  - `portal/db/migrations/` — dated SQL migrations, run by hand via phpMyAdmin.
- `agent/EightWestAgent/` — C#/.NET Framework 4.8 Windows service; `agent/installer/Product.wxs` = WiX 5 MSI.
- `realtime/backend/` — Node + `ws` real-time backend (runs on a VPS). **Has NO DB driver** — it persists only by calling the portal's signed `/api/svc/*` endpoints.

## Where it runs (3 deploy targets)
1. **Portal** → HostGator shared hosting (cPanel). Live DB = `qygiabte_8westit_webapp`. Server layout:
   docroot `public_html/8westit/webapp` (= the app's `public/`); `lib/`, `config/`, `cron/`, `installers/`,
   `db/` are **siblings** under `public_html/8westit/` (that's how `../lib` paths resolve). Portal at
   `https://support.8westit.com`.
2. **Real-time backend (`milepost-rt`)** → a VPS that is the user's **BTCPay Server host**. Repo is cloned at
   `/opt/milepost`; container `milepost-rt`; behind BTCPay's nginx-proxy via
   `realtime/deploy/docker-compose.nginx-proxy.yml`. Agents connect `wss://rt.8westit.com/agent`.
3. **Agents** → Windows endpoints; service name `EightWestAgent`; config in registry
   `HKLM\SOFTWARE\8WestIT\Agent` (64-bit hive); state in `C:\ProgramData\8WestIT\Agent\` (survives MSI upgrade).

## Hard rules (read before changing code)
- **Never commit `config.php`** or any secret (DB creds, `app_secret`, `service_secret`, RustDesk relay key).
  The repo is PUBLIC. `.gitignore` covers `config.php`, `bin/obj`, `agent/dist`, `*.zip`.
- **SQL must be MySQL 8.0.46 (Percona) compatible.** No `ADD COLUMN IF NOT EXISTS` (MariaDB-only, fails live —
  use plain `ALTER`). `CREATE TABLE IF NOT EXISTS` is fine. **FK constraint names must be UNIQUE per database**
  (MySQL 8 enforces it; MariaDB does NOT, so local tests miss collisions — prefix them, e.g. `fk_<table>_<col>`).
  Write migrations with block `/* */` comments so a phpMyAdmin paste can't break on lost newlines.
- **Single-tenant portal:** every logged-in user is 8 West staff and may view any non-archived agent. There is
  intentionally NO per-client scoping on agent views — don't add it, and match the existing model.
- **The RT backend has no database.** Live data reaches MySQL only through the throttled, batched, HMAC-signed
  `POST /api/svc/metrics_snapshot.php`. Keep that pattern.

## Conventions
- Portal helpers: `db()`, `cfg()`, `e()`, `json_out()`, `json_err()`, `read_json_body()`, `audit()` in
  `lib/bootstrap.php`; `require_login()`, `current_user()`, `csrf_token()/csrf_check()` in `lib/auth.php`.
  `db()` pins the MySQL session to UTC (`+00:00`); all `DATETIME` columns store UTC.
- **JSON read endpoints** are session-authed top-level `public/*.php` pages (mirror `agent_live.php`): `enforce_https();
  if (!current_user()) json_err('Unauthorized', 401);` then `json_out([...])`. 404 (not 403) for missing/archived ids.
  `current_user()`/`csrf_check()` live in `auth.php` — a JSON/action endpoint must `require` `render.php` OR `auth.php`
  (NOT just a lib like `alerts.php` that only pulls `bootstrap.php`+`policy.php`), or you get a fatal undefined-function
  500 that `php -l` can't catch — verify new endpoints by actually hitting them, not just linting + lib-level tests.
- **Bump `MP_ASSET_VER`** in `lib/render.php` whenever you change `app.css`/`app.js` (cache-buster).
- **Agent version** is derived from the assembly (`Worker.Version` → `Assembly … GetName().Version`) — bump it in
  `EightWestAgent.csproj` **and** `Product.wxs` together; don't hardcode a version string anywhere.
- Front-end is vanilla JS (no build step); build DOM from server data with `textContent`/`createElement`
  (never inject server strings into `innerHTML`). UI follows the Milepost design language (calm, soft corners; navy/red/blue).
- **Alerting** (Phase 2 Step 3): metric thresholds live in policy `doc_json` under a `thresholds` key
  (inherited Client→Site→Group→Device by `lib/policy.php`, with a built-in floor in `lib/alerts.php`).
  `thresholds` is server-only — `agent_policy.php` strips it and `policy.php` excludes it from the policy etag
  (don't send it to agents / don't let it churn agent policy refetch). Detection runs best-effort in
  `metrics_snapshot.php` AFTER the sacred presence/metrics commit; it only enqueues into `alert_deliveries`.
  The 1-min `cron/alerts_dispatch.php` sends email (`lib/mailer.php`, a hand-rolled SMTP client — no composer)
  and runs the offline sweep. All gated by `config.php` `alerts.enabled` (default off).

## Build / test / run
- Agent: `dotnet build agent/EightWestAgent/EightWestAgent.csproj -c Release` (net48).
  MSI templates (for the portal to serve): `agent/build-templates.ps1` → `agent/dist/templates/agent-template-{lite,full}.msi`.
- RT backend tests: `cd realtime/backend && node --test`.
- Local test DB: **MariaDB 12.3** on port 3307 —
  `"C:\Program Files\MariaDB 12.3\bin\mariadbd.exe" --datadir=C:\mdbtest\data --port=3307` (passwordless root, no service).
  Validate migrations there, but remember MariaDB won't catch MySQL-8-only issues (see FK rule above).
- **Local PHP IS available** (winget `PHP.PHP.8.3`, 8.3.31) — usable for `php -l` lint + running lib code
  against the MariaDB test DB. No `php.ini` is loaded, so enable extensions on the CLI:
  `php -d extension_dir="<winget>\PHP.PHP.8.3_...\ext" -d extension=mbstring -d extension=pdo_mysql -d extension=openssl script.php`.
  Pattern: drop a temp `portal/config/config.php` pointing at `mp_alert_test` on :3307, run, then DELETE it
  (never leave a config.php behind — and never point tests at the live DB).

## Deploy gotchas (all bit us once)
- **cPanel File Manager does NOT overwrite on re-upload → delete-then-upload** (portal files and MSIs alike).
  For many portal files at once, zip with the `public_html/8westit/` structure and Extract (overwrites).
- **The `milepost-rt` backend must be redeployed for any backend change** — easy to forget, and flat metrics keep
  flowing so it hides the problem. On the VPS: `cd /opt/milepost && git checkout origin/main -- <changed file>`
  (a plain `git pull` aborts on the hand-created, later-committed `docker-compose.nginx-proxy.yml`), then
  `cd realtime/deploy && docker compose -f docker-compose.nginx-proxy.yml up -d --build milepost-rt`. If
  `rt.8westit.com` 503s: `docker kill -s HUP nginx-gen`.
- **Agent auto-update** is config-gated in `config.php` `agent_update{enabled,target_version,variant,fleet_wide}`.
  Ship order: (1) build templates, (2) DELETE-then-upload the **unversioned** `agent-template-{lite,full}.msi` to
  `installers/`, (3) bump `target_version`. A perMachine MSI upgrade needs SYSTEM/elevation (the agent's one-shot
  SYSTEM scheduled task); a non-elevated `msiexec` fails with Error 1730/1603.

## Git
- Single-developer backup repo: work on `main`, commit, push (`origin` = https://github.com/Seckcey/8westit_webapp).
- Commit/push only when asked. End commit messages with a `Co-Authored-By: Claude …` line.

## Status & roadmap
- **Phase 1** (real-time foundation) and **Phase 2** (monitoring + smart alerting) are DONE and LIVE.
- **Phase 2 "smart alerting" — Step 3 CORE: DONE + LIVE in production (2026-07-01)**, verified end-to-end (a real
  built-in-default disk alert emailed successfully). Portal-only. Threshold engine on the policy inheritance engine +
  alert lifecycle (open→ack→resolve) + email/in-app delivery + Alerts UI. Migration
  `db/migrations/2026-07-01_phase2_alerting.sql`. Mail via HostGator's local Exim (`alerts.smtp` host `localhost`:25,
  `secure`=`''`, no auth).
  GOTCHA burned in: `last_value` is a MySQL-8 reserved word (LAST_VALUE window fn) → column renamed `last_val`
  (MariaDB didn't flag it locally — audit new identifiers against the 8.0 reserved-word list, esp. window-fn words).
- **Phase 2 fast-follow — maintenance windows + webhook delivery: BUILT + tested, NOT yet deployed (2026-07-01).**
  Migration `db/migrations/2026-07-01_phase2_maint_webhook.sql` (maintenance_windows table + adds 'webhook' to
  alert_deliveries.channel). Maintenance windows (scoped like thresholds, one-off/daily/weekly, UTC) FULLY suppress
  alerting for matching devices (gated in `alerts_evaluate` + offline sweep + held in the dispatch cron); managed on the
  Alerts page. Webhooks in `config.php` `alerts.webhooks` (slack/discord/telegram/generic, https-only) sent by the cron via
  `lib/webhook.php` alongside email. DEPLOY = import migration → upload changed portal files → (optional) add `alerts.webhooks`.
- **Phase 3 (patch management) — MVP "scan & report" BUILT + DEPLOYED + LIVE (2026-07-02).** Windows-Update-direct
  patch VISIBILITY only (no installs yet). **Agent 1.2.0** `PatchManager` shells a WUA COM PowerShell scan (`IsInstalled=0`)
  on startup + a timer, POSTs to `api/patch_report.php`, gated by a heartbeat `patch` directive that appears only when
  `config.php` `patch.enabled` is on. Portal: `agent_patch_status` table (migration `2026-07-02_phase3_patch.sql`),
  `lib/patch.php`, a Patch card on `agent.php`, a fleet badge on `index.php`. Chosen rollback approach (built later) =
  best-effort per-KB DISM/wusa uninstall + honest "not reversible" flags.
- **Phase 3 increment 2a — manual, human-approved patch INSTALL: BUILT + DEPLOYED + LIVE (2026-07-02).** **Agent
  1.3.0** adds `PatchManager.Install(kbCsv)` (WUA COM download+install of selected KBs, runs on a BACKGROUND thread so a
  long install never stalls the heartbeat, re-scans + self-reports after) + on-demand `patch_scan`/`patch_install` job
  handling in `Worker.DrainJobs`. Portal: migration `2026-07-02_phase3_patch_install.sql` (appends `patch_scan`,`patch_install`
  to `jobs.job_type`); `agent.php` Patch card gains per-update checkboxes + "Install selected" (admin-only, KB-sanitized) +
  "Scan now". No automation, no auto-reboot (reboot stays a manual `restart` job) — the human click IS the approval; the
  actual WUA install is destructive so it's canary-validated, not locally testable. DEPLOY = import both patch migrations →
  upload portal files → ship the 1.3.0 templates → canary.
- **Phase 3 increment 2b — ring-rollout AUTOMATION (portal-only, NO agent change): BUILT + DEPLOYED + LIVE
  (2026-07-02).** Portal Phase 3 (all 3 migrations + files + `patch_rollout.php` cron) is deployed on live and
  `patch.enabled=true`; agent 1.3.0 is on the canary — the full patch subsystem is reachable in production. New
  server-only `patch_settings` policy key (ring `canary|early|broad|exclude` / `auto_approve[]`
  classifications / `reboot{policy,grace_min,prompt_user}`) inherited by the same engine as `thresholds`, stripped from the
  agent payload in `agent_policy.php` + excluded from the policy etag in `policy.php`. Migration
  `2026-07-02_phase3_patch_rollout.sql` (`patch_rollouts` + `patch_rollout_targets`). Engine = 1-min CLI cron
  `cron/patch_rollout.php`: per running rollout it enrolls each ring's in-scope agents as targets, then a per-target state
  machine (`pending→installing→installed→verified`, `failed` on error) that creates `patch_install` jobs ONLY for
  auto-approved KBs (from the agent's last scan matching `auto_approve`) and ONLY while the rollout is online + inside a
  maintenance window; reboots `if_required` in-window with grace; a ring auto-HALTs if `failure_pct ≥ max_failure_pct` and
  auto-advances to the next ring after the bake time (`advance_after_min`). Helpers live in `lib/patch.php`
  (`patch_default_settings`, `patch_settings_for_agent`, `patch_auto_approve_kbs`, `patch_ring_agents`, rollout list/get).
  UI = new `patches.php` — **login-viewable, admin-only mutations** (any logged-in user can view rollouts/policy/compliance;
  create/start/pause/halt/delete/rollback + policy edits are admin-gated in `patches_action.php`) (Rollouts card: create/start/pause/halt/delete + per-state progress; Patch policy card:
  ring / auto-approve / reboot per scope) with `patches_data.php` + `patches_action.php` (admin-only, CSRF), plus a Patches
  nav link. Validated locally: engine 16 assertions (happy path + window-gate + auto-halt + reboot) + UI 5 assertions.
  DEPLOY (portal-only) = import migration `2026-07-02_phase3_patch_rollout.sql` → upload portal files → add 1-min
  `cron/patch_rollout.php` cron.
- **Phase 3 increment 3 — patch ROLLBACK: BUILT + tested, NOT yet deployed (2026-07-02).** **Agent 1.4.0** adds
  `PatchManager.Rollback(kbCsv)` = best-effort per-KB uninstall (DISM `Remove-WindowsPackage` first, `wusa /uninstall`
  fallback) with HONEST per-KB reversibility — servicing-stack / feature / many cumulative updates can't be removed and
  come back `ok=false, reversible=false` (fix-forward stays primary); runs on the same BACKGROUND thread as install,
  re-scans + self-reports after. `Worker.DrainJobs` now handles `patch_rollback` alongside `patch_install`. Portal:
  migration `2026-07-02_phase3_patch_rollback.sql` (appends `patch_rollback` to `jobs.job_type`); `lib/patch.php` gains
  `patch_kb_sanitize` + `patch_installed_kbs_for_agent` (distinct KBs from this device's *done* `patch_install` jobs —
  both manual + rollout auto-installs); admin-only per-device rollback UI on `agent.php` (a "Roll back — updates Milepost
  installed here" details block with honest copy) + a rollout-level **Roll back ring** button on `patches.php` for
  halted/paused/completed rollouts (new `rollout_rollback` action in `patches_action.php`, admin-only, queues one
  `patch_rollback` job per installed target). **The auto-HALT (2b) IS the "automatic" safety** — literal auto-uninstall
  is impossible for many Windows updates, so the design = auto-halt on failure + fix-forward + manual best-effort rollback.
  Validated locally: migration chain clean; agent `dotnet build` 0/0; 6 real-endpoint/helper assertions (kb-sanitize,
  installed-KB lookup, admin per-device rollback + junk-KB drop, tech 403 blocked, rollout_rollback per-target). DEPLOY =
  import `2026-07-02_phase3_patch_rollback.sql` → upload portal files (lib/patch.php, agent.php, patches.php,
  patches_action.php) → ship the 1.4.0 templates → canary. **Phase 3 patch core (WU scan/install/ring-rollout/rollback)
  is now feature-complete. Next Phase-3 increment (recommended): third-party app patching via winget** (reuses the same
  job/install/ring machinery). Lower-priority Phase-3 fast-follows: per-client/site compliance report; software
  inventory + license tracking.
- **Phase 3 — third-party app patching via winget (scan/report + manual install): BUILT + tested, NOT yet deployed
  (2026-07-02).** **Agent 1.5.0** adds `WingetManager.cs`: resolves winget.exe from the per-machine WindowsApps
  `Microsoft.DesktopAppInstaller_*` folder (NOT on SYSTEM's PATH; the user PATH entry is a 0-byte alias that fails under
  LocalSystem), `Scan()` runs `winget upgrade --include-unknown --accept-source-agreements --disable-interactivity` and
  parses the fixed-width table by header column positions (stops at the "N upgrades available." summary so the
  "require explicit targeting" second table is excluded), `Install(idsCsv)` runs `winget upgrade --id <id> --exact
  --silent --accept-*` per Id on a BACKGROUND thread + re-scans. `Worker.DrainJobs` handles `winget_scan`
  (inline)/`winget_install` (background) + a `winget` heartbeat directive drives self-scans on a timer (mirrors the
  `patch` directive). **winget runs in MACHINE context (LocalSystem) → user-scoped installs may not appear** (honest
  limitation, surfaced in the UI copy). **English-locale table headers assumed.** Portal: migration
  `2026-07-02_phase3_winget.sql` (`agent_app_updates` table + appends `winget_scan`,`winget_install` to `jobs.job_type`);
  `lib/winget.php` (`winget_enabled`/`winget_scan_interval_hours`/`winget_id_sanitize`/`winget_upsert_status`/`winget_status`);
  `api/winget_report.php` (agent-bearer ingest, mirrors patch_report.php); `heartbeat.php` advertises the `winget`
  directive when enabled; `config.php` `winget{enabled:false,scan_interval_hours:12}` kill-switch; a **Third-party apps
  card on `agent.php`** (upgradable list + admin-only "Upgrade selected" + "Scan now"). Version bumped 1.4.0→1.5.0
  (csproj + Product.wxs + Worker fallback literal). VERIFIED: agent `dotnet build` 0/0; the fixed-width parser validated
  4/4 against a realistic `winget upgrade` sample (columns sliced, second table excluded, empty/no-header → []); migration
  chain clean; 6 endpoint/helper assertions (id-sanitize, upsert/status round-trip, tech winget_scan login-only, admin
  winget_install drops junk Ids, tech winget_install 403-blocked). 1.5.0 templates rebuilt; portal zip
  `Downloads/milepost-phase3-winget-portal.zip`. DEPLOY = import `2026-07-02_phase3_winget.sql` → upload portal files
  (lib/winget.php, api/winget_report.php, api/heartbeat.php, agent.php) → ship 1.5.0 templates → set `config.php`
  `winget.enabled=true`. **Scan-and-report + manual install only (no ring automation for winget yet)** — a future
  increment can fold winget into the ring rollout like WU.
- **Phase 3 — three portal-only fast-follows (winget-in-rollout + compliance report + software/licenses): BUILT +
  tested, NOT yet deployed (2026-07-02). NO agent change** (all reuse the 1.5.0 agent + existing inventory).
  **(A) winget folded into the ring rollout:** new server-only `patch_settings.winget` (`{auto_upgrade,include,exclude}`,
  default OFF, opt-in per policy, stripped from the agent payload + etag like the rest of patch_settings). Migration
  `2026-07-02_phase3_winget_rollout.sql` adds `patch_rollout_targets.app_list` + `winget_job_id`. `cron/patch_rollout.php`
  `patch_target_step` now runs a PARALLEL winget track: `pending` creates BOTH a `patch_install` (WU KBs) AND a
  `winget_install` (auto-upgrade app Ids from `winget_auto_upgrade_ids()`) job; `installing` waits for both; `installed`
  fails only if the SPECIFIC installed KBs/apps are still pending (intersection), else reboots (WU) → `verified`. Policy UI
  = a "Auto-upgrade third-party apps (winget)" toggle on the `patches.php` Patch-policy editor (persisted in
  `patches_action.php` `prule_save`). **(B) Patch-compliance report:** `patch_compliance_report()` in `lib/patch.php` (one
  aggregate query grouped by client→site over `agent_patch_status` + `agent_app_updates`, weighted avg compliance) rendered
  as a read-only card on `patches.php`. **(C) Software inventory + license tracking:** `lib/software.php`
  (`software_fleet_inventory()` aggregates installed apps across `inventory.data_json['software']` — already collected by
  the agent — with search; `licenses_list()` auto-counts license "seats used" by substring-matching `match_name` against
  fleet software) + new `software.php` page (Licenses card w/ admin CRUD + expiry flags; Software inventory card w/ search)
  + a Software nav link. Migration `2026-07-02_phase3_software_licenses.sql` (`software_licenses` table, FK `fk_swlic_user`).
  VERIFIED: migration chain clean; all files `php -l` clean; **A** engine 10 assertions (winget-ON drives both tracks
  pending→installing→installed→verified; winget-OFF creates 0 winget jobs) + prule_save winget round-trip; **B** 4
  aggregation asserts + 3 render asserts; **C** 5 aggregation asserts (fleet counts, versions, seats auto-count, search) +
  render/admin-save + tech-blocked. DEPLOY (portal-only) = import the 3 migrations (`…_winget_rollout`,
  `…_software_licenses`; the winget_rollout one ALTERs patch_rollout_targets) → upload changed portal files (cron/patch_rollout.php,
  lib/patch.php, lib/render.php, lib/software.php, public/patches.php, public/patches_action.php, public/software.php).
- **Phase 4 (Automation & Self-Healing) — STARTED on branch `phase-4-automation` (2026-07-03). NOTE: built on a git
  BRANCH (not main) — the user chose to "fork" for Phase 4 (feature branch off main; merge when stable). Phase 4 was
  chosen over Phase 5 after confirming Phase 4 was NOT already done (only groundwork existed: the jobs framework +
  unused `tool_actions`/`tool_invocations` tables + Phase-2 alert events; `agent/SelfHeal.cs` is agent-BINARY self-heal,
  NOT endpoint self-healing playbooks).** **Increment 1 = Script Library: BUILT + tested, NOT deployed.** Migration
  `2026-07-03_phase4_scripts.sql` (`scripts` table: name[unique]/description/language ENUM('powershell','cmd')/body/
  version/run_count/created_by; FK `fk_scripts_user`). `lib/scripts.php` = list/get/`script_save` (create or update with
  version++ + duplicate-name guard via uq_scripts_name catch + empty-body guard) / delete / `script_run_on_agent` (enqueue
  a job with the script's `language` as `job_type` + `body` as `payload`, run_count++ — reuses the existing agent
  JobRunner). New admin-only **`automation.php`** page (Script library card: table + CRUD editor w/ body textarea) + an
  **"Automation" nav link** in `render.php` (after Software). `agent.php` gains a "Run saved script" card (admin-only,
  `run_script` action → `script_run_on_agent`). VERIFIED (MariaDB 3307, temp config deleted): migration clean; **9
  CRUD/run assertions** (create/list/update+version-bump/dup-name-reject/empty-body-reject/run-creates-job-w-right-type+
  payload+agent/run_count++) + automation.php admin-save (count 1→2) + tech 403-blocked (stayed 2) + agent.php run_script
  admin (job created) + tech-blocked + render (Script library + saved script visible). Runs are POLL-queued (≤ heartbeat
  latency), single-device — RT-immediate + multi-device/scoped run are future polish.
  **Increment 2 = scheduled scripts: BUILT + tested, NOT deployed.** Migration `2026-07-03_phase4_scripts_schedules.sql`
  (`script_schedules`: script_id FK/scope(global/client/site/group/device)/recurrence ENUM('interval','daily','weekly')/
  at_time(UTC)/dow/interval_min/is_enabled/last_run_at; FKs `fk_sched_script`,`fk_sched_user`). `lib/scripts.php` +=
  `schedules_list`/`schedule_scope_agents`/`schedule_is_due` (interval since last_run; daily/weekly once/day when now
  passes at_time, weekly gated on dow; single catch-up if the cron was down)/`schedule_save`/`schedule_delete`/
  `schedule_set_enabled`, and `script_run_on_agent` now takes `?int $uid` (null = system run). New 1-min CLI cron
  **`cron/script_dispatch.php`** fires each enabled due schedule → one job per in-scope agent → stamps last_run_at. A
  Schedules card on `automation.php` (list + admin CRUD + on/off toggle; JS scope-target picker + recurrence field
  toggle). **MIGRATION-ORDER LESSON: name FK-child migrations so they sort AFTER the parent table** — `_script_schedules`
  sorted BEFORE `_scripts` (`_`<`s`) so the FK failed; renamed to `_scripts_schedules` (`.`<`_` puts `scripts.sql`
  first). VERIFIED: 12 unit asserts (is_due interval/daily/weekly due+not-due, save, scope, reject-missing-script) + cron
  fired a due schedule (1 job, last_run set) then did NOT re-fire + automation.php admin save & tech-block + render.
  DEPLOY adds a cPanel cron `* * * * * …/cron/script_dispatch.php`.
  **Increment 3 = event-driven automations + self-healing playbooks: BUILT + tested, NOT deployed.** Migration
  `2026-07-03_phase4_scripts_automations.sql` (`automations`: match_rule[substring on alert.rule_key]/match_severity/
  scope/script_id[action]/cooldown_min/max_per_day/is_enabled; `automation_runs`: automation_id/alert_id[BIGINT]/agent_id/
  job_id + `uq_autorun(automation_id,alert_id)` = fire-once-per-alert; FKs fk_autom_*/fk_autorun_*). `lib/automation.php` =
  `automation_enabled()` (config `automation.enabled`, DEFAULT-OFF master kill-switch), CRUD, `automation_matches($a,$alert)`
  (rule substring + severity + the alert agent's scope), `automation_playbook_templates()` (3 ready self-heal scripts:
  clear temp / flush DNS / restart Spooler). New 1-min CLI cron **`cron/automation_run.php`** (gated by automation_enabled;
  scans ALL OPEN alerts (NO age window — a chronically-open alert like a full disk must still self-heal; was
  incorrectly limited to last-24h, which prevented firing on a >24h-old disk alert — fixed 2026-07-03) × enabled
  automations → fires the script on the alerting device; guardrails: once-per-alert
  via uq_autorun, per-agent cooldown, per-automation daily cap). `automation.php` gains an **Automations card** (admin CRUD
  + on/off + gate-off notice) and a **Self-healing playbooks card** (one-click "Add to library" → script_save).
  `config.sample.php` gained the `automation` block. VERIFIED: migration clean; ~20 asserts — matcher 6 + engine
  end-to-end (fired on a disk alert, daily-cap stop, dedupe on re-run, cooldown blocked a 2nd alert, master-gate-off
  no-op) + playbook_add + admin save + tech-blocked + render. **Phase 4 core (script library → scheduled → event-driven/
  self-healing) is now feature-complete on branch `phase-4-automation`. Remaining: (4) AI-assisted scripting (Phase-9 AI
  track).** DEPLOY of the whole Phase-4 branch = merge → import the phase-4 migrations in filename order → upload portal
  files → add the `script_dispatch.php` + `automation_run.php` crons → (optionally, last) flip `automation.enabled`.
- **DEPLOYED + LIVE (2026-07-03):** the Phase 3 fast-follows (winget-in-rollout + patch-compliance report + software
  inventory/license tracking) AND Phase 4 core (script library → scheduled scripts → event-driven automations +
  self-healing playbooks) are on production — the **Automation** and **Software** nav links are confirmed live/working
  (so the 5 migrations imported + portal files uploaded). `main` @ merge `b86be17`. The **`config.php automation.enabled`
  master switch stays OFF** until automations are reviewed (nothing auto-runs a script until it's flipped on). Phase 4 was
  built on branch `phase-4-automation` (kept as a backup, fully merged into main). Remaining Phase 4: (4) AI-assisted
  scripting (Phase-9 AI track).
- **Phase 4 increment 4 — Automation Assistant v1 (AI-Assisted Scripting): BUILT + tested, NOT yet deployed
  (2026-07-04). Portal-only, NO agent change.** Natural-language → reviewed script + explain/triage an existing script,
  as the FIRST capability of an "Automation Assistant" (clean groundwork for the future AI Review Board / Phase-9 track —
  not a generic chat box). **Server-side only, config-gated, DEFAULT OFF.** New `config.php` `ai{enabled:false,provider:
  'anthropic',api_key:'',model:'claude-opus-4-8',effort:'medium',max_tokens,timeout,rate_limit:20,rate_window_min:60,
  allow_stub:false}` — the API key is server-side ONLY (never sent to the browser); all AI calls are raw-cURL from
  `lib/ai.php` (no composer, matching the hand-rolled mailer). Anthropic Messages API: adaptive thinking + `output_config`
  effort/`json_schema` structured review; NO temperature/top_p/top_k (they 400 on Opus 4.8); refusal + API/structured-output
  failures return an honest error (never fabricated output). Migration `2026-07-04_phase4_ai_scripting.sql` (dated 07-04 so
  it sorts AFTER the `_scripts` table it ALTERs) adds `scripts`.`platform`/`risk_level`/`generated_by_ai`/`ai_review_status`/
  `review_required` (NO new tables — generate/analyze/save events + the rate limit use the existing `audit_log`).
  `lib/scripts.php`: `script_save` gains an optional `$meta` (back-compat) for the AI/review columns; **`script_run_on_agent`
  now REFUSES non-`powershell`/`cmd` platforms** (a generated bash/terraform/etc. script is a library artifact, never
  dispatched). New `public/automation_assistant.php` (login-viewable, internal-only) + `public/assistant_action.php` (JSON:
  `generate`/`analyze` for any internal user, `save` ADMIN-only; CSRF). **Access model:** admins generate/analyze/save;
  internal techs generate/analyze; future client/customer roles denied (role check whitelists `admin`/`tech`). **Guardrails:**
  generated scripts NEVER auto-run; risk badge + safety-warnings block; **per-user sliding-window rate limit** (default
  20 generate+analyze / 60 min, over `audit_log`, reserve-then-act, 429 before any provider call, server-side — not the
  spinner); **stub provider is DEV/TEST ONLY, HARD-GATED behind `ai.allow_stub`** (inert otherwise, so production can never
  show canned output; stub output is `_stub`-marked → a loud "STUB" banner). **Review-status defaults (conservative):** AI-
  generated → `generated_by_ai=1`, `ai_review_status='pending'`, `review_required=1`; analyzed saves → `generated_by_ai=0`,
  `ai_review_status='none'`; medium/high risk (or unknown→medium) → `review_required=1`; **never `approved` on save**. New
  `.mp-rev-*`/`.mp-code` CSS + `MP_ASSET_VER` → `20260704a`; "Automation Assistant" nav link after Automation.
  DEPLOY (portal-only) = import `2026-07-04_phase4_ai_scripting.sql` → upload portal files (lib/ai.php, lib/scripts.php,
  lib/render.php, public/automation_assistant.php, public/assistant_action.php, assets/css/app.css) → add the `ai` block to
  `config.php` with a real `api_key` → flip `ai.enabled=true`. **Phase 4 is now feature-complete.**
- **Phase 5 (Modern Remote Tools & Technician UX) — Tier A: BUILT + tested, NOT yet deployed (2026-07-05). Portal-only,
  NO agent change, NO RT-backend change.** Three pieces: (1) Technician Device Console, (2) Governed Quick Actions,
  (3) near-real-time command output via POLLING (no browser WebSockets). Reuses the existing real-time command channel
  (`lib/realtime.php` `rt_dispatch_command`, RT-first→poll-fallback) and the ALREADY-EXISTING `tool_actions`/`tool_invocations`
  tables + `jobs.tool_action_id` (from `2026-06-30_phase1_realtime.sql`). **Config kill-switch `tools.enabled` (DEFAULT OFF).**
  **PERMISSION CHANGE (called out): raw "Run a command" on `agent.php` is now ADMIN-ONLY** (handler + card gated on
  `$isAdmin`); techs use Governed Quick Actions instead. Saved-script + patch/winget/remote-in behavior unchanged.
  **Governance:** `lib/tools.php` — strict server-side `params_schema` validation (reject unknown/extra keys, missing
  required, type/enum/regex/length/range; params are DATA, never command syntax) + job_type-aware escaping (`tool_escape`:
  PowerShell single-quoted literal; CMD strip-and-double-quote); tier→role gate (read/standard = admin+tech,
  elevated/destructive = admin-only; single-device blast_radius=1); the browser NEVER receives `payload_tmpl` (only safe
  display fields via `tool_action_display`). `tool_invoke()` writes a `tool_invocations` governance/audit row → mints the job
  (RT-first/poll-fallback, `tool_action_id` set) → links + audits (`audit()` 'tool_action', never the rendered command).
  **Invocation status closes to done/error** on the result: RT path already did it in `svc/job_result.php`; added the same
  defensive/idempotent close to the POLL path (`api/jobs.php` POST). Migration `2026-07-05_phase5_quickactions_seed.sql`
  adds `tool_actions.description` + idempotently seeds a fixed, code-reviewed **read/standard** starter catalog (NO
  destructive actions this pass): ipconfig-all, disk-space, last-boot, top-processes, logged-on-users, pending-reboot,
  service-status (enum param), flush-dns, gpupdate, sync-time. Endpoints: `tools_data.php` (safe catalog, gated),
  `tools_action.php` (run + admin enable/disable; CSRF/role/tier/kill-switch), `agent_jobs.php` (near-real-time job
  status/output poll). `agent.php` gains a Quick Actions card + live-output panel (vanilla JS, `textContent` only) — additive.
  `MP_ASSET_VER` → `20260705a` + `.qa-*` CSS. VERIFIED locally (see harnesses). Out of scope (deferred): browser WS,
  interactive PTY/terminal, portal file transfer, multi-device fan-out, two-person approval, custom action authoring,
  destructive catalog entries. DEPLOY (portal-only) = import `2026-07-05_phase5_quickactions_seed.sql` → upload portal files
  (lib/tools.php, lib/render.php, public/agent.php, public/tools_data.php, public/tools_action.php, public/agent_jobs.php,
  public/api/jobs.php, assets/css/app.css) → add `tools` block to `config.php` → flip `tools.enabled=true` after reviewing
  the seeded catalog. **Techs lose the raw command box on deploy — brief them that Quick Actions replace it.**
- **Post-deploy hardening (2026-07-03), portal-only, NOT yet deployed:** a user "commands run twice" report was
  root-caused (live `jobs` data all `created_by=1`/`poll` + a 5-agent code audit) to **NOT a double-insert** — it's the
  browser re-submitting because `agent.php` had **no Post/Redirect/Get**. Fixes: (1) **PRG in `agent.php`** — every
  mutating POST now stashes `$flash` in `$_SESSION['mp_flash']` and `header('Location: agent.php?id=…'); exit;` (GET reads+
  clears it), so refresh/Back/double-click can't re-fire an action (protects destructive ones like patch_install). (2)
  **`cron/automation_run.php` reserve-then-act** — INSERT the `automation_runs` guard row (uq_autorun) BEFORE enqueuing the
  self-heal job, then UPDATE it with the job_id, so overlapping cron ticks can't orphan a duplicate run. (3) **Automation
  activity log** — `automation_recent_runs()` in `lib/automation.php` + a "Recent activity" card on `automation.php` (when/
  automation/device/triggering-alert/job) so "did the self-heal fire?" is visible (a self-heal job is `created_by=NULL`).
  Verified on MariaDB: automation fires once (cooldown blocks a 2nd simultaneous disk alert), job_id set, re-run dedupes,
  PRG creates one job + exits, activity card renders. DEPLOY = upload agent.php, automation.php, lib/automation.php,
  cron/automation_run.php (no migration/config change). **KNOWN LIMITATION (driver updates): the Patch card checkbox is
  gated to `^KB\d{4,10}$`, so no-KB updates (e.g. driver updates) can't be selected — WUA install is KB-targeted. Proper
  fix = install by Update Identity (UpdateID GUID): agent reports Update.Identity.UpdateID in the scan, pending_json stores
  it, checkbox keys on it when KB absent, PatchManager.Install accepts UpdateIDs (agent change → version bump) — NOT built.
  STOPGAP DONE (agent.php, portal-only): no-KB rows render greyed (opacity:.5) with a "—" + tooltip instead of a checkbox,
  plus a footnote ("Greyed rows have no KB … Windows Update installs those automatically") — no longer a confusing dead row.**
- **RustDesk reliability fix ("Wrong password" root cause): BUILT + tested, NOT yet deployed (2026-07-09).**
  ROOT CAUSE: `RustDeskManager.EnsurePassword` ran `rustdesk.exe --password` fire-and-forget (exit code
  unread — and RustDesk 1.4.8 ALWAYS exits 0; success is only the literal `Done!` on stdout, which needs the
  RustDesk SERVICE running for the IPC daemon-ack) ~5s after install with no service check, then the password
  was persisted + heartbeat-reported REGARDLESS — so Milepost stored passwords that never applied. **Agent
  1.6.0**: `TryApplyPassword` = ensure service Running (ServiceController, start+wait) → run captured →
  require `Done!` AND/OR observed change of the encrypted `password` value in the LocalService-profile
  `RustDesk.toml` (SYSTEM's config path remaps there; fresh random pw ⇒ value must change) → only then
  persist/report; failures persist a sanitized `failed` status (visible on agent.php + remote.php) and NEVER
  the password. Passwords now 24 chars from the 64-char `A-Za-z0-9_-` set (bias-free). Provisioning is
  idempotent (`RustDeskPasswordApplied`; pre-1.6.0 state.json passwords grandfathered as `legacy`, never
  re-applied/rotated); heartbeat sends `rustdesk_pass` ONLY when verified (`AgentState.ReportablePassword`),
  `''` = portal keeps stored value. Setup runs on a background thread (no heartbeat stalls). **Repair** =
  admin-only `rustdesk_repair` action on agent.php → existing `rustdesk_refresh` job (EMPTY payload — the
  password is generated ON the endpoint, never traverses the job queue) → verified apply → immediate
  check-in. **Inventory**: heartbeat adds `rustdesk_version` + `rustdesk_status` (installed/exe/service/
  provision/update/config-warnings; sanitized) → `agents.rustdesk_version` + `rustdesk_status_json`
  (migration `2026-07-09_rustdesk_reliability.sql`, also appends `rustdesk_update` to jobs ENUM).
  **Controlled updates**: config `rustdesk_update{enabled:false,target_version,installer_url,sha256}` →
  admin per-device button mints a `rustdesk_update` job (pinned payload); agent stops the RustDesk service +
  kills processes first (silent-install over a running install is a known no-op), SHA-256-verifies the
  download (https-only; refused without a hash pin — incl. the `RustDeskUrl` registry override, which now
  needs `RustDeskSha256`), skips if a session is active (`rustdesk.exe --cm` process), preserves ID+password,
  fails the job on version mismatch, 2h same-target backoff. Bundled 1.4.8 installer hash verified against
  the official GitHub asset (`F0053229…B112D1B2` = `RustDeskManager.DefaultInstallerSha256`); build scripts
  now re-download on version mismatch + print SHA-256 (stale-cache trap fixed). **Guards**: remote.php 404s
  archived agents + warns when stale/provision-failed. Post-review hardening (4-agent adversarial pass):
  RustDesk setup serialized behind `JobRunner.ExecGate` (setup vs repair/update can't cross-verify each
  other's `--password`); heartbeats use CACHED id/version while a `rustdesk_update` swaps the install
  (spawning `--get-id` mid-install re-triggers the no-op-upgrade bug); an `"applying"` crash marker makes an
  interrupted apply re-provision instead of trusting unknown state; heartbeat.php whitelist-scalarizes the
  status blob at ingest + falls back to the legacy UPDATE on SQLSTATE 42S22 (deploy-order slip can't 500 the
  fleet); `--get-id` parses stdout-only last-line (stderr digits can't corrupt the ID); `AgentState.Save`
  is lock-serialized. **Pre-deploy hardening pass (2026-07-10):** (a) SERVER-SIDE agent-version gate —
  `lib/rustdesk.php` `rustdesk_agent_supported()` (regex-validated, >= 1.6.0; missing/malformed/1.5.x =
  refused) enforced in agent.php's `rustdesk_repair` + `rustdesk_update` handlers BEFORE any job insert
  (button visibility is only a courtesy; old-agent device pages show plain-English "update the agent first"
  text). (b) SECOND active-session gate in `TryUpdate` after SHA-256 verification and immediately before
  stop-service/kill/installer — a session that begins during the download POSTPONES the update (nothing
  touched; `postponed` out-param → Worker records status "postponed" and CLEARS the 2h backoff so retry
  works; `SessionProbe`/`DownloadFunc` test seams prove the gate order). **RC-review fix set (2026-07-10,
  post multi-agent release review):** (1) update SUCCESS now requires the RustDesk service to reach
  Running (`EvaluateUpdateOutcome` pure seam: version + service + ID all gate; a stopped service fails the
  job honestly); (2) config reads are TRI-STATE (`TryReadServicePasswordValue`: null = not definitively
  read — missing/locked/torn/malformed — vs "" = definitively no password), and the no-ack "config changed"
  success path requires BOTH snapshots definitive + after non-empty + different — an unreadable before can
  never be satisfied by a later read (closes the false-verify race); a definitively-observed no-change now
  overrules even a daemon ack; (3) `IsValidVersionShape` (regex `\z`, not `$` — trailing-newline trap)
  rejects any non-dotted-version before it can reach the temp-file path; (4) agent.php shows visible-by-
  default banners for update `postponed`/`failed` (never only inside Advanced details); (5) the Repair form
  renders INSIDE the credential-failure banner (single `$render_rd_repair` closure — same POST gates) and
  its copy states the endpoint must be online + that the saved password changes; (6) `applying`/
  `interrupted` get accurate copy (no more misleading "agent 1.6.0+ required"); (7) provisioned-branch
  startup recovery best-effort restarts a stopped RustDesk service WITHOUT touching credentials.
  VERIFIED: agent build 0/0;
  **95 agent assertions**
  (`agent/EightWestAgent.Tests`, pure seams — safe on any machine) + **47 portal assertions**
  (`portal/tests/rustdesk_reliability_test.php` on MariaDB :3307 w/ temp config, deleted after; needed a
  CLI-only `read_json_body` seam in bootstrap.php — php://input is empty under CLI). DEPLOY ORDER: import
  `2026-07-09_rustdesk_reliability.sql` FIRST, then upload portal files (api/heartbeat.php, api/jobs.php,
  agent.php, remote.php, agent_timeline.php, lib/bootstrap.php, lib/rustdesk.php) — heartbeat.php now degrades gracefully
  pre-migration, but don't rely on it — then (3) add `rustdesk_update` block to config.php (optional until
  updates wanted), (4) build + ship 1.6.0 templates, canary first. Existing broken endpoints: update agent →
  click "Repair remote-access credentials" per endpoint (no automatic fleet rotation by design).
- Roadmap doc: `8 West IT/Milepost-Product-Roadmap.docx` (9 phases). Phase 3 = patch management (ring rollout + rollback).
- Deep project history, deploy specifics, and lessons live in the Claude memory files (`8west-rmm-project.md`).
