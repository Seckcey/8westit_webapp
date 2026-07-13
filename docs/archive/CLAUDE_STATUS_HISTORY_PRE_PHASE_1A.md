# ARCHIVED — Milepost status history (pre Phase 1A)

> ## ⚠️ HISTORICAL. NOT AUTHORITATIVE. POTENTIALLY STALE.
>
> - This file is **retained for audit and engineering context only.**
> - It is a **historical snapshot** of the running "Status & roadmap" narrative that used to live in
>   the active `CLAUDE.md` up to and including commit `5a468f5` (2026-07-12).
> - **Nothing in this file may be treated as a statement of current deployed reality.** Many entries
>   say "DEPLOYED + LIVE" or "BUILT, NOT yet deployed". Those claims were written at the time by the
>   engineer/assistant doing the work and were **never independently verified against production.**
> - **Several statements here are known to be WRONG.** In particular the production path claims
>   (docroot and installer directory) contradict the founder-approved paths. See
>   [`../PHASE_1A_VERIFIED_CURRENT_STATE.md`](../PHASE_1A_VERIFIED_CURRENT_STATE.md).
> - **For current state, read** [`../PHASE_1A_VERIFIED_CURRENT_STATE.md`](../PHASE_1A_VERIFIED_CURRENT_STATE.md).
> - **For current rules, read** [`../../CLAUDE.md`](../../CLAUDE.md).
>
> Why this file exists: the historical narrative contains genuinely useful engineering context —
> burned-in gotchas, migration lessons, design rationale, and the order in which subsystems were
> built. Discarding it would lose that. Leaving it mixed into the active instructions was causing
> stale status claims to be read as current truth. So it was **split out**, not deleted.

**Archived on:** 2026-07-12, during the Phase 1A documentation-and-test-only sprint.
**Source:** the `## Status & roadmap` section (and adjacent deploy-gotcha notes) of `CLAUDE.md` @ `5a468f5`.

---

## Known-defective claims in this archive (do not repeat them)

| Historical claim (below) | Why it is wrong / suspect |
|---|---|
| docroot `public_html/8westit/webapp`; `lib/`, `config/`, `cron/`, `installers/`, `db/` as siblings under `public_html/8westit/` | **Superseded.** Founder-approved docroot is `public_html/8westit/webapp/portal` and the sole installer directory is `public_html/8westit/webapp/portal/installers`. <!-- allow-stale-path --> |
| Repeated per-phase "DONE + LIVE" / "DEPLOYED + LIVE" assertions | These are **documentation claims, never production-verified** in this repo. Documentation is not proof that a service is running. |
| "Phase 1 … DONE" | Contradicts the official Phase 1 status. Phase 1 is **implemented and exercised in production, with verification, documentation, architectural consolidation, security hardening, and rollout controls still in progress.** |
| RT backend checkout path `/opt/milepost` | Conflicts with `DEPLOYMENT.md`, which says `/opt/milepost-rt`. Unresolved — see the deployment record. |
| "a VPS that is the user's BTCPay Server host" | A documentation claim only. The physical host was **not** verified during Phase 1A. Do not assert it as fact. |

---

## Archived narrative (verbatim from `CLAUDE.md` @ `5a468f5`)

> Everything from here down is the preserved historical text. Read it as *"what an engineer believed
> and wrote down at the time"*, not as *"what is true now"*.

### Deploy gotchas (as historically recorded)

- **cPanel File Manager does NOT overwrite on re-upload → delete-then-upload** (portal files and MSIs alike).
  For many portal files at once, zip with the historical `public_html/8westit/` structure and Extract (overwrites). <!-- allow-stale-path -->
- **The `milepost-rt` backend must be redeployed for any backend change** — easy to forget, and flat metrics keep
  flowing so it hides the problem. On the VPS: `cd /opt/milepost && git checkout origin/main -- <changed file>`
  (a plain `git pull` aborts on the hand-created, later-committed `docker-compose.nginx-proxy.yml`), then
  `cd realtime/deploy && docker compose -f docker-compose.nginx-proxy.yml up -d --build milepost-rt`. If
  `rt.8westit.com` 503s: `docker kill -s HUP nginx-gen`.
- **Agent auto-update** is config-gated in `config.php` `agent_update{enabled,target_version,variant,fleet_wide}`.
  Ship order: (1) build templates, (2) DELETE-then-upload the **unversioned** `agent-template-{lite,full}.msi` to
  the installers directory, (3) bump `target_version`. A perMachine MSI upgrade needs SYSTEM/elevation (the agent's
  one-shot SYSTEM scheduled task); a non-elevated `msiexec` fails with Error 1730/1603.

### Status & roadmap (as historically recorded)

- **Phase 1** (real-time foundation) and **Phase 2** (monitoring + smart alerting) were recorded as DONE and LIVE.
- **Phase 2 "smart alerting" — Step 3 CORE: recorded DONE + LIVE in production (2026-07-01)**, described as verified
  end-to-end (a real built-in-default disk alert emailed successfully). Portal-only. Threshold engine on the policy
  inheritance engine + alert lifecycle (open→ack→resolve) + email/in-app delivery + Alerts UI. Migration
  `db/migrations/2026-07-01_phase2_alerting.sql`. Mail via HostGator's local Exim (`alerts.smtp` host `localhost`:25,
  `secure`=`''`, no auth).
  GOTCHA burned in: `last_value` is a MySQL-8 reserved word (LAST_VALUE window fn) → column renamed `last_val`
  (MariaDB didn't flag it locally — audit new identifiers against the 8.0 reserved-word list, esp. window-fn words).
- **Phase 2 fast-follow — maintenance windows + webhook delivery: BUILT + tested, NOT yet deployed (2026-07-01).**
  Migration `db/migrations/2026-07-01_phase2_maint_webhook.sql` (maintenance_windows table + adds 'webhook' to
  alert_deliveries.channel). Maintenance windows (scoped like thresholds, one-off/daily/weekly, UTC) FULLY suppress
  alerting for matching devices (gated in `alerts_evaluate` + offline sweep + held in the dispatch cron); managed on
  the Alerts page. Webhooks in `config.php` `alerts.webhooks` (slack/discord/telegram/generic, https-only) sent by the
  cron via `lib/webhook.php` alongside email.
- **Phase 3 (patch management) — MVP "scan & report" recorded BUILT + DEPLOYED + LIVE (2026-07-02).** Windows-Update-direct
  patch VISIBILITY only (no installs yet). **Agent 1.2.0** `PatchManager` shells a WUA COM PowerShell scan (`IsInstalled=0`)
  on startup + a timer, POSTs to `api/patch_report.php`, gated by a heartbeat `patch` directive that appears only when
  `config.php` `patch.enabled` is on. Portal: `agent_patch_status` table (migration `2026-07-02_phase3_patch.sql`),
  `lib/patch.php`, a Patch card on `agent.php`, a fleet badge on `index.php`. Chosen rollback approach (built later) =
  best-effort per-KB DISM/wusa uninstall + honest "not reversible" flags.
- **Phase 3 increment 2a — manual, human-approved patch INSTALL: recorded BUILT + DEPLOYED + LIVE (2026-07-02).**
  **Agent 1.3.0** adds `PatchManager.Install(kbCsv)` (WUA COM download+install of selected KBs, runs on a BACKGROUND
  thread so a long install never stalls the heartbeat, re-scans + self-reports after) + on-demand `patch_scan`/`patch_install`
  job handling in `Worker.DrainJobs`. Portal: migration `2026-07-02_phase3_patch_install.sql`; `agent.php` Patch card gains
  per-update checkboxes + "Install selected" (admin-only, KB-sanitized) + "Scan now". No automation, no auto-reboot —
  the human click IS the approval; the actual WUA install is destructive so it was canary-validated, not locally tested.
- **Phase 3 increment 2b — ring-rollout AUTOMATION (portal-only, NO agent change): recorded BUILT + DEPLOYED + LIVE
  (2026-07-02).** New server-only `patch_settings` policy key (ring `canary|early|broad|exclude` / `auto_approve[]`
  classifications / `reboot{policy,grace_min,prompt_user}`) inherited by the same engine as `thresholds`, stripped from the
  agent payload in `agent_policy.php` + excluded from the policy etag in `policy.php`. Migration
  `2026-07-02_phase3_patch_rollout.sql` (`patch_rollouts` + `patch_rollout_targets`). Engine = 1-min CLI cron
  `cron/patch_rollout.php`: per running rollout it enrolls each ring's in-scope agents as targets, then a per-target state
  machine (`pending→installing→installed→verified`, `failed` on error) that creates `patch_install` jobs ONLY for
  auto-approved KBs and ONLY while the rollout is online + inside a maintenance window; reboots `if_required` in-window
  with grace; a ring auto-HALTs if `failure_pct ≥ max_failure_pct` and auto-advances to the next ring after the bake time.
  UI = `patches.php` — login-viewable, admin-only mutations.
- **Phase 3 increment 3 — patch ROLLBACK: recorded BUILT + tested, NOT yet deployed (2026-07-02).** **Agent 1.4.0** adds
  `PatchManager.Rollback(kbCsv)` = best-effort per-KB uninstall (DISM `Remove-WindowsPackage` first, `wusa /uninstall`
  fallback) with HONEST per-KB reversibility — servicing-stack / feature / many cumulative updates can't be removed and
  come back `ok=false, reversible=false` (fix-forward stays primary). Portal: migration
  `2026-07-02_phase3_patch_rollback.sql`; `lib/patch.php` gains `patch_kb_sanitize` + `patch_installed_kbs_for_agent`;
  admin-only per-device rollback UI on `agent.php` + a rollout-level **Roll back ring** button on `patches.php`.
  **The auto-HALT (2b) IS the "automatic" safety** — literal auto-uninstall is impossible for many Windows updates.
- **Phase 3 — third-party app patching via winget (scan/report + manual install): recorded BUILT + tested, NOT yet
  deployed (2026-07-02).** **Agent 1.5.0** adds `WingetManager.cs`: resolves winget.exe from the per-machine WindowsApps
  `Microsoft.DesktopAppInstaller_*` folder (NOT on SYSTEM's PATH), `Scan()` parses the fixed-width `winget upgrade` table
  by header column positions, `Install(idsCsv)` runs per-Id silent upgrades on a BACKGROUND thread. **winget runs in
  MACHINE context (LocalSystem) → user-scoped installs may not appear** (honest limitation). **English-locale table headers
  assumed.** Portal: migration `2026-07-02_phase3_winget.sql`; `lib/winget.php`; `api/winget_report.php`; a Third-party apps
  card on `agent.php`; `config.php` `winget{enabled:false,scan_interval_hours:12}` kill-switch.
- **Phase 3 — three portal-only fast-follows (winget-in-rollout + compliance report + software/licenses): recorded BUILT +
  tested, NOT yet deployed (2026-07-02). NO agent change.** (A) winget folded into the ring rollout via a new server-only
  `patch_settings.winget` key + migration `2026-07-02_phase3_winget_rollout.sql`. (B) Patch-compliance report
  (`patch_compliance_report()` in `lib/patch.php`). (C) Software inventory + license tracking (`lib/software.php`,
  `software.php`, migration `2026-07-02_phase3_software_licenses.sql`).
- **Phase 4 (Automation & Self-Healing) — started on branch `phase-4-automation` (2026-07-03).**
  **Increment 1 = Script Library.** Migration `2026-07-03_phase4_scripts.sql`. `lib/scripts.php`; admin-only
  `automation.php` page; `agent.php` "Run saved script" card. Runs are POLL-queued, single-device.
  **Increment 2 = scheduled scripts.** Migration `2026-07-03_phase4_scripts_schedules.sql`; 1-min CLI cron
  `cron/script_dispatch.php`. **MIGRATION-ORDER LESSON: name FK-child migrations so they sort AFTER the parent table** —
  `_script_schedules` sorted BEFORE `_scripts` so the FK failed; renamed to `_scripts_schedules`.
  **Increment 3 = event-driven automations + self-healing playbooks.** Migration
  `2026-07-03_phase4_scripts_automations.sql` (`automations` + `automation_runs` with `uq_autorun` =
  fire-once-per-alert). `lib/automation.php`; 1-min CLI cron `cron/automation_run.php` (scans ALL OPEN alerts — NO age
  window, because a chronically-open alert like a full disk must still self-heal). Guardrails: once-per-alert,
  per-agent cooldown, per-automation daily cap. Master kill-switch `automation.enabled`, DEFAULT OFF.
- **Recorded DEPLOYED + LIVE (2026-07-03):** the Phase 3 fast-follows AND Phase 4 core. The **`config.php
  automation.enabled` master switch stays OFF** until automations are reviewed. `main` @ merge `b86be17`.
- **Phase 4 increment 4 — Automation Assistant v1 (AI-Assisted Scripting): recorded BUILT + tested, NOT yet deployed
  (2026-07-04). Portal-only.** Server-side only, config-gated, DEFAULT OFF. New `config.php` `ai{...}` block — the API key
  is server-side ONLY (never sent to the browser); all AI calls are raw-cURL from `lib/ai.php`. Migration
  `2026-07-04_phase4_ai_scripting.sql` adds `scripts`.`platform`/`risk_level`/`generated_by_ai`/`ai_review_status`/
  `review_required`. `script_run_on_agent` REFUSES non-`powershell`/`cmd` platforms. Guardrails: generated scripts NEVER
  auto-run; risk badge; per-user sliding-window rate limit; stub provider HARD-GATED behind `ai.allow_stub`;
  never `approved` on save.
- **Phase 5 (Modern Remote Tools & Technician UX) — Tier A: recorded BUILT + tested, NOT yet deployed (2026-07-05).
  Portal-only.** Technician Device Console, Governed Quick Actions, near-real-time command output via POLLING (no browser
  WebSockets). Config kill-switch `tools.enabled` (DEFAULT OFF). **PERMISSION CHANGE: raw "Run a command" on `agent.php`
  became ADMIN-ONLY**; techs use Governed Quick Actions instead. `lib/tools.php` does strict server-side `params_schema`
  validation + job_type-aware escaping; the browser NEVER receives `payload_tmpl`. Migration
  `2026-07-05_phase5_quickactions_seed.sql` seeds a read/standard starter catalog (NO destructive actions).
- **Post-deploy hardening (2026-07-03), portal-only:** a "commands run twice" report was root-caused to **NOT a
  double-insert** — it was the browser re-submitting because `agent.php` had **no Post/Redirect/Get**. Fixes: PRG in
  `agent.php`; `cron/automation_run.php` reserve-then-act (INSERT the `automation_runs` guard row BEFORE enqueuing);
  an Automation activity log. **KNOWN LIMITATION (driver updates): the Patch card checkbox is gated to `^KB\d{4,10}$`,
  so no-KB updates (e.g. driver updates) can't be selected — WUA install is KB-targeted. Proper fix = install by Update
  Identity (UpdateID GUID) — NOT built. STOPGAP: no-KB rows render greyed with a footnote.**
- **RustDesk reliability fix ("Wrong password" root cause): recorded BUILT + tested (2026-07-09/10); the fix is present in
  commit `5a468f5`.** ROOT CAUSE: `RustDeskManager.EnsurePassword` ran `rustdesk.exe --password` fire-and-forget (exit code
  unread — RustDesk 1.4.8 ALWAYS exits 0; success is only the literal `Done!` on stdout, which needs the RustDesk SERVICE
  running for the IPC daemon-ack), then the password was persisted + heartbeat-reported REGARDLESS — so Milepost stored
  passwords that never applied. **Agent 1.6.0**: `TryApplyPassword` = ensure service Running → run captured → require
  `Done!` AND/OR observed change of the encrypted `password` value in the LocalService-profile `RustDesk.toml` → only then
  persist/report; failures persist a sanitized `failed` status and NEVER the password. Provisioning is idempotent;
  heartbeat sends `rustdesk_pass` ONLY when verified. **Repair** = admin-only `rustdesk_repair` action → `rustdesk_refresh`
  job (EMPTY payload — the password is generated ON the endpoint, never traverses the job queue). **Inventory**: heartbeat
  adds `rustdesk_version` + `rustdesk_status` → migration `2026-07-09_rustdesk_reliability.sql`. **Controlled updates**:
  config `rustdesk_update{enabled,target_version,installer_url,sha256}` → admin per-device button mints a `rustdesk_update`
  job; agent stops the service + kills processes first, SHA-256-verifies the download (https-only; refused without a hash
  pin), skips if a session is active, fails the job on version mismatch, 2h same-target backoff. **Guards** from a
  multi-agent adversarial pass: RustDesk setup serialized behind `JobRunner.ExecGate`; cached id/version during an update;
  an `"applying"` crash marker; heartbeat whitelist-scalarizes the status blob + falls back on SQLSTATE 42S22;
  `--get-id` parses stdout-only last line; `AgentState.Save` is lock-serialized. Server-side agent-version gate
  (`rustdesk_agent_supported()`, >= 1.6.0). Second active-session gate in `TryUpdate` after SHA-256 verification.
  Update SUCCESS requires the RustDesk service to reach Running; config reads are TRI-STATE; `IsValidVersionShape`
  uses `\z` (trailing-newline trap).

### Historical validation notes (as recorded — not re-run during Phase 1A)

These counts were claimed by the historical narrative. **They were NOT re-run in Phase 1A** (no .NET SDK and no PHP
runtime are installed on the current workstation, and Phase 1A forbids creating a test database):

- "agent build 0/0"; "**95 agent assertions**" in `agent/EightWestAgent.Tests` (the actual `Assert(` call count in
  `Program.cs` at `5a468f5` is **96**).
- "**47 portal assertions**" in `portal/tests/rustdesk_reliability_test.php` — requires a live MariaDB/MySQL and a
  temporary `portal/config/config.php`.
- Various per-phase assertion counts (16 engine + 5 UI; ~20 automation; 12 schedule; 9 CRUD; etc.).

---

## Historical roadmap pointer

- Roadmap doc: `8 West IT/Milepost-Product-Roadmap.docx` (9 phases).
- Deep project history and lessons were also kept in Claude memory files (`8west-rmm-project.md`).
