# Milepost — Authoritative Product Roadmap

**This is the single authoritative roadmap.** It records founder-approved product decisions and phase
status. Status prose does not live in `CLAUDE.md` (which holds only permanent rules and gates); it lives
here, with evidence. When a phase's status changes, update this document.

Last revised: Sprint 1E.2 (EC2 production re-baseline + protected-deployment retargeting — repository +
operator procedure only; no deploy, no adoption, no activation).

---

## ✅ v1.0 RELEASED (2026-07-18) — EC2 re-baseline COMPLETE; protected deployments live on EC2

**Milepost v1.0 shipped 2026-07-18.** Phase 1E.2 completed in full (receiver retargeted to EC2, read-only
audit reconciled and green, controlled adoption performed), followed the same day by three protected
production deployments (`e053b2f…` v1.0 feature base → `710f8e9…` Phase 5.3 UI redesign → `d0055d7…` polish
increment 2), founder acceptance of Phase 5.1 and Phase 5.2 on the live redesigned UI, and the
founder-executed `terminal.enabled` activation release (stays ON). Complete evidence (run IDs, receiver
verdicts, reconciliation record, acceptance statements):
[`docs/releases/V1_0_RELEASE_2026_07_18.md`](releases/V1_0_RELEASE_2026_07_18.md).
v1.0 does **not** open the Authenticode wider-rollout gate, activate any automation switch, or resolve the
two tracked compromised secrets — see §5 of the release record.

## EC2 migration COMPLETE — feature freeze LIFTED (2026-07-17); Phase 1E.2 re-baseline COMPLETE (2026-07-18)

**The HostGator → AWS EC2 production migration is complete (founder-confirmed 2026-07-17), and the EC2
migration feature freeze is LIFTED.** Production now runs on **AWS EC2 — Ubuntu 24.04 LTS, Apache, PHP 8.3.x,
MySQL 8.0.46 — at `https://support.8westit.com`**; there is no cPanel and no LiteSpeed. The EC2 data volume is
mounted beneath `/srv/8west`; MySQL and operational logs use the data-volume design established during
migration. Mission Control's read-only database connection to the EC2 MySQL service is operational.

**Phase 1E.2 is COMPLETE (2026-07-18).** The protected deployment workflow was retargeted, installed, and
bootstrapped on EC2: dedicated `mpdeploy` receiver identity (forced command, pinned host key), receiver +
`receiver.conf` installed outside the app root, `milepost-production` environment repointed, first EC2 audit
fail-closed on 104 discrepancies (103 mode-only + `.user.ini`) which were reconciled by approved plan, then
`AUDIT OK` (run 29640186108) and the controlled adoption `ADOPT OK` (run 29640303064) recorded accepted
baseline `28b8d537…`. **The EC2 tree IS the accepted protected-deployment baseline**, and protected deploys
are live (current production: `d0055d78fa6ddc289d566c49fa1618efb2278c8f`). Evidence:
[`docs/releases/V1_0_RELEASE_2026_07_18.md`](releases/V1_0_RELEASE_2026_07_18.md). Feature development is
unblocked.

**Unresolved — do not mark either resolved without evidence:** `service_secret` rotation and realtime-host
coordination (blocked on identifying/authorizing the RT host); and replacement/rotation of the production
database credential (a **new** credential is created at EC2 cutover; the exposed HostGator credential is
**never** copied, and any DB credential change must be coordinated with Mission Control). All automation gates
remain Off / fail-closed, and `automation_approval_decisions` had **zero rows** at the last verified stopping
point — nothing is approved for activation.

> **🧊 Historical evidence — the EC2-migration feature freeze this supersedes (declared 2026-07-17, now
> LIFTED).** Milepost was frozen at the EC2 migration stopping point: no Script Library v1 or new product
> increment; no schema, agent, or installer change; no automation activation; and no deployment except an
> emergency security fix approved by Mary and Frankie. That freeze is preserved here as **dated history** and
> **no longer governs** — the migration it was waiting on is complete. It is recorded, not active.

See [`docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md),
[`docs/deployment/EC2_MIGRATION_INVENTORY.md`](deployment/EC2_MIGRATION_INVENTORY.md), and
[`docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`](security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md).

---

## Phase status (authoritative)

| Phase | Title | Status |
|---|---|---|
| Real-Time Foundation & Core Hardening | (see official status wording below) | in progress — verification/consolidation ongoing |
| 1B | CI baseline | implemented (CI green on `main`) |
| 1C | Authenticode readiness | implemented (readiness only; production signing NOT done; gate CLOSED) |
| 1D | Immutable enrollment delivery | implemented, DEFAULT-OFF; production remains legacy |
| **1E** | **Protected GitHub production deployment** | **implemented, configured, and previously in controlled production use on HostGator (historical).** First controlled bootstrap: run `29347326080`, SHA `596a2906447de0b465c7e665d7930adce124a591` (historical); prior accepted production `f89a31e944fc1a3a58f3990fbef3f2d3da68875b` (historical). prior accepted production `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` and `8888f50278d4a34349461f98b6064630d430965f` (both **historical**). **Current accepted production SHA `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; next `expected_current_sha=28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`.** The deploy target is now EC2 — see 1E.2. |
| **1E.2** | **EC2 production re-baseline & protected-deployment retargeting** | **immediate priority — in progress; NOT complete.** Retargets the protected deployment tooling from the obsolete HostGator/cPanel layout to the founder-confirmed EC2 layout (application root `/srv/8west/apps/milepost/current`, Apache DocumentRoot `…/current/public`), adds a fail-closed first-EC2 **adopt** (state-only bootstrap), and closes out the migration inventory. **Prompt 1 prepares the repository + operator procedure only — no receiver install, no GitHub-config change, no audit, no adoption, no deploy.** The EC2 tree is **not** an accepted protected-deployment baseline until the read-only audit + controlled adoption run (Prompt 2). See [`docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md). |
| 2 | Telemetry / time-series | implemented |
| **3** | **Patch & Software Management** | **implemented** (hardening backlog below) |
| **4** | **Automation & Self-Healing** | **implemented in code; completeness, production deployment, kill-switch state, and controlled activation UNVERIFIED pending Phase 4A** |
| **4A** | **Automation production audit & controlled activation** | **next priority after Phase 1E.2 — in progress; NOT complete** (Phase 1E.2 is the single immediate priority; see the priority order below) |
| **4A.1** | **Automation production-readiness audit surface** | **released and visually accepted — read-only visibility slice (no activation)** |
| **4A.2** | **Automation execution containment & safe defaults** | **released and visually accepted — DEFAULT-OFF scheduled-script gate, saves never activate, toggles gated server-side (no activation)** |
| **4A.3** | **Automation safety inventory & review packet** | **released and visually accepted — read-only review surface deployed to production at `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`; `production_ready`=false; activated nothing** |
| **4A.4** | **Version-bound automation approval gate** | **RELEASED and browser-accepted; activates nothing; `production_ready`=false.** Approval bound to the exact current revision; ON toggle + both autonomous dispatchers require version-bound approval; append-only decisions. **The migration WAS applied** (adopted via the incident-bound recovery after deploy `29515119556` failed its verifier; an incident-bound recovery receipt exists under the deploy-state backups). `automation_approval_decisions` exists with **zero rows** — no approval and no activation has ever occurred. Deployed to production at `8888f50278d4a34349461f98b6064630d430965f`; accepted production has since advanced to `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`. |
| **4A.5** | **Script Library Safety Audit** | **implemented in code; read-only; activates nothing; `production_ready`=false.** Classifies every saved script by content-risk signals (destructive / elevation / remote-exec, etc.), AI-review status, declared risk, and reachability by an enabled schedule/automation — the script body is read only to derive signals and is never shown. No engine/migration/config change; Phase 4A remains NOT complete. See [`docs/PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md`](PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md). |
| **4A.6** | **Automation Review Closeout** | **implemented in code; read-only; activates nothing; `production_ready`=false.** Closes the last two `audit_pending` surfaces: a self-healing-playbook review (actions classified via the 4A.5 catalogue, operational impact, library presence, enabled references) and an activity-history verification that classifies each run strictly from real job evidence (`done`=success only; a missing/absent job is never success; counts are the recent window not all-time; an empty result is ambiguous — no activity OR unavailable — never "nothing dispatched"). Readiness reports all three non-gated audit surfaces (`script_library`, `self_healing_playbooks`, `activity_history`) as `review_available`; no engine/migration/schema change; Phase 4A remains NOT complete. See [`docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md`](PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md). |
| **Runtime consolidation** | **Cron split-brain elimination + PHP diagnostics relocation** | **released to production at `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; activated nothing. Detail below.** |
| 5.1 | Technician Workspace | **CODE-COMPLETE — founder visual acceptance pending.** Work Queue delivered (read-only cross-fleet queue, prioritized + filterable, deep-linked); completion sprint enabled the per-device Workspace UI by default (founder-directed; `workspace.enabled` stays an operator kill-switch forcing the classic layout), added the device work-summary strip (alerts/updates/failed-jobs chips → the right tab), queue→tab deep links, a most-urgent banner, and visible-only 60 s refresh with hash-persisted filters. Presentation only — no automation/AI/schedule activation, no new schema, no write-back. Mark complete only after founder authenticated visual acceptance. See [`docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md`](PHASE_5_1_TECHNICIAN_WORK_QUEUE.md). |
| 5.2 | Live background terminal | **implemented in code; DEFAULT-OFF (`terminal.enabled`); NOT activated.** Admin-only sequential command console on the device Console tab over the EXISTING job transport (real-time-first, poll fallback; results via the unchanged `agent_jobs.php`; `api/jobs.php`/`api/svc/*`/agent/realtime backend byte-untouched; no schema change). Honest lifecycle (queued/running/done/error/expired + connection loss; no invented cancel — closing the view never cancels a queued/running command), bounded polling labeled as such (never "streaming"), bounded rendered output, command text/output never in logs or audit detail. Flipping the switch is a release (Mary + Frankie) after founder visual acceptance. See [`docs/PHASE_5_2_LIVE_TERMINAL.md`](PHASE_5_2_LIVE_TERMINAL.md). |
| 5 (remaining) | — | not started |
| 6, 7, 8, 9 | — | not started |

### Runtime consolidation (2026-07-16 → 2026-07-17)

Operational correction only. It **activated no feature, flipped no switch, and changed no application
behaviour**; every gate stayed Off and `production_ready` remains **false**.

- **The cron split-brain is eliminated.** The live crontab had been executing
  `public_html/8westit/cron/{metrics_rollup,alerts_dispatch,patch_rollout}.php` <!-- allow-stale-path --> —
  a **stale duplicate tree** running 2026-06-28..07-01 code against the **live production database**, while
  the deploy pipeline updated a tree nothing executed. **All five Milepost crons now run the canonical
  portal tree** (`script_dispatch` and `automation_run` were corrected earlier; the other three in this
  work). The three obsolete root copies are quarantined outside `public_html` — moved intact, nothing
  deleted. Root cause was the scripts' own `cPanel cron:` header comments, which an operator had copied
  verbatim into crontab; those comments are now canonical and guarded by
  `tests/repo/core_cron_canonicalization.test.js`.
- **PHP errors are routed outside the deployable tree.** cPanel's system php.ini sets a **relative**
  `error_log`, so PHP wrote its log into the erroring script's own directory. One transient database blip
  created `public/api/error_log`, which the protected deploy correctly flagged as drift and refused —
  **blocking every deployment**. Fixed at the source by the tracked `portal/public/.user.ini` (effective
  because the vhost DocumentRoot is exactly `portal/public` — see U10), plus explicit `-d error_log=` flags
  on all five cron commands, since `.user.ini` is not read by the PHP CLI.
- **The deployment drift gate remains strict — and was deliberately NOT weakened.** It was not taught to
  ignore `error_log`, and no exclusion was added; blinding it would let a genuinely unexpected file hide
  behind the allowance. `tests/repo/php_error_log_relocation.test.js` enforces that it keeps refusing on
  **any** discrepancy, in both audit and deploy mode.
- **The vhost DocumentRoot is now verified** (`public_html/8westit/webapp/portal/public`), measured from the
  live PHP SAPI. This closes **U10**, the longest-standing production unknown.
- **Remaining root compatibility cleanup is in progress** and is deliberately incomplete: the root
  `metrics_history.php` compatibility redirect, and the classification of the root `lib/`, `config/`,
  `installers/`, backups and `README_DEPLOYMENT.md`. **The public root installer directory is UNCHANGED and
  its retirement is NOT complete** — access logs cover only ~1.5 days, far short of the evidence window
  needed to prove no live direct-download dependency, so it was left in place rather than guessed at.

> **Official Phase status wording (do not paraphrase):** the earliest phase is
> *"Real-Time Foundation and Core Hardening. Significant functionality has already been implemented in code
> and exercised in production, while verification, documentation, architectural consolidation, security
> hardening, and rollout controls remain in progress."* See `CLAUDE.md` and
> `docs/PHASE_1A_VERIFIED_CURRENT_STATE.md`.

---

## Phase 3 — Patch & Software Management: IMPLEMENTED

Phase 3 (Windows Update patch scan/report and winget third-party app patching) is **implemented**. **Do
not schedule another full Phase 3 build.** Instead, keep a **Phase 3 hardening backlog** (incremental,
not a rebuild):

- **Driver / no-KB targeting** — updates without a KB id (drivers, some cumulative packages) are not
  precisely targetable yet.
- **Machine-context winget limitations** — the agent runs winget as LocalSystem, so user-scoped installs
  may not appear or update.
- **Broader rollout evidence** — more fleet-wide validation data before treating patch actions as
  low-risk at scale.
- **Rollback limitations** — patch/winget actions are fix-forward; there is no automatic uninstall/rollback.

These are tracked as hardening items, addressed opportunistically; none blocks other phases.

---

## Phase 4 — Automation & Self-Healing: IMPLEMENTED IN CODE; ACTIVATION UNVERIFIED

**Phase 4 is implemented in code, but completeness, production deployment, production kill-switch state,
and controlled activation remain unverified pending Phase 4A.** A later **Phase 4A** sprint must **audit
and safely activate** each of the following, one controlled step at a time, behind its existing
DEFAULT-OFF `config.php` kill-switch:

- the **script library**;
- **scheduled scripts**;
- **event-driven automation**;
- **self-healing playbooks**;
- the **AI Automation Assistant**;
- **automation activity history**;
- the relevant production `config.php` **kill switches** (`automation.enabled`, `ai.enabled`, `tools.enabled`, …).

**Do not claim the script library, scheduled scripts, event-driven automation, self-healing playbooks, the
AI Automation Assistant, or activity history are production-ready until Phase 4A audits them.** Until Phase
4A completes its audit + controlled activation, these features remain code-present but not
production-activated. Flipping any of these switches is a release and requires Mary + Frankie approval.

**Phase 4A is in progress and is NOT complete.**

**Phase 4A.1 — released and visually accepted.** It added a read-only production-readiness surface on the
*Automatic Fixes* page (`portal/public/automation.php`, driven by `phase4_readiness_snapshot()` in
`portal/lib/automation.php`). It changes no configuration, enables nothing, enqueues no work, contacts no AI
provider, and reports overall production-readiness as **false**. It was deployed through the protected Phase
1E workflow (production advanced to `d699c26e3a02fd0698bf45975408a6b2046cb1cf`) and Frankie confirmed the
panel by authenticated visual check. That check revealed a **pre-existing** condition: `automation.enabled`
was ON in production and one event rule (*Low disk → clear temp*) was ON and had already run successfully
several times. Frankie **manually turned that rule off**; it was not deleted or edited. This is
founder-supplied visual evidence, **not a complete database inventory**.

**Phase 4A.2 — released and visually accepted (containment slice).** It was the direct response to that
finding: a new DEFAULT-OFF `automation.scheduled_enabled` master gate for scheduled dispatch (checked before
any database access), new schedules and rules that always save OFF, edits that can never activate, and both
master gates enforced server-side on the toggles (turning OFF always remains available). It was deployed to
production in the combined Sprint 2.2 + Phase 4A.2 release at `f89a31e944fc1a3a58f3990fbef3f2d3da68875b`;
visual acceptance confirmed the scheduled gate displayed Off (fail-closed), the event gate displayed
truthfully, the contained rule remained Off, and no activation occurred. It **activates nothing** and
completes neither Phase 4 nor Phase 4A. See `docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md` and
`docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md`.

**Phase 4A.3 — released and visually accepted (automation safety inventory / review packet).** A read-only
Automation Safety Inventory (`portal/public/automation_review.php`, driven by the pure
`automation_review_snapshot()` in `portal/lib/automation_review.php`) that lets an operator understand the
current automation posture — contained, execution-capable, broad, or unreviewed — before any future
controlled activation. It changes nothing, runs nothing, and approves nothing; `production_ready` is always
false. It was **merged as PR #15 (merge commit `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`) and deployed to
production through the protected Phase 1E workflow**, advancing production from the prior
`f89a31e944fc1a3a58f3990fbef3f2d3da68875b` to `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` (merge push CI
`29446616605`, read-only production audit `29447507663`, protected production deployment `29447870277`;
`config.php` unchanged, no rollback). **Frankie confirmed authenticated visual acceptance ("all green")** —
Automatic Fixes operational, *Review automation safety* loaded, gate states truthful, the inventory
read-only, `production_ready` false, no editable fields / forms / toggles / save / delete / activation
controls, navigation back to Automatic Fixes working, and the accepted client-dashboard route operational;
this is founder-supplied authenticated acceptance evidence. The release **activated nothing**: no schedule,
automation, event rule, AI feature, or tool gate was enabled, and no script, job, playbook, AI request, or
endpoint action ran. The accepted Mission Control client route
`/client.php?id=<canonical-positive-client-id>` remains byte-identical and operational. Historical
successful automation runs do **not** constitute approval, and enabling any event rule or schedule requires a
separate future release authorization. See `docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md`.

**Phase 4A.4 — installed in code; activates nothing (version-bound automation approval gate).** A separate,
explicit, version-bound production-approval layer (`portal/lib/automation_approval.php`,
`portal/public/automation_approvals.php`, and an append-only `automation_approval_decisions` migration).
Approval is bound to the **exact current revision** via a canonical SHA-256 fingerprint over whitelisted
material fields (the script fingerprint binds a hash of the body; the schedule/automation fingerprint binds
the script fingerprint), so a material edit invalidates a prior approval automatically. The schedule and
event-automation ON toggles — **and both autonomous dispatchers** — now require the master gate **and**
version-bound approval of the exact current subject and its referenced script (AI-generated scripts also
require `ai_review_status = approved`); everything else fails closed, and turning OFF stays unconditional.
Only `approved` satisfies the gate. This slice **turns nothing on** — it approves nothing, enables nothing,
runs nothing, keeps `production_ready` false, and does not apply the migration (a separate Frankie-authorized
database change). Manual technician/admin script execution is unchanged. Accepted production has since advanced to
`28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` is historical. See `docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`.

**Phase 4A.5 — implemented in code; read-only; activates nothing (Script Library Safety Audit).** A read-only
GET-only surface (`portal/public/script_audit.php`, driven by the pure `script_safety_snapshot()` in
`portal/lib/script_audit.php`) that classifies every saved library script by content-risk signals (destructive
file operations, service disruption, shutdown/reboot, registry writes, security-tooling changes, remote
download / dynamic execution, elevation, account management, encoded commands), AI-generated-and-not-approved
status, declared risk level, and reachability by an ENABLED schedule or automatic fix. It fills the
`script_library` `audit_pending` gap the readiness snapshot flags, which Phase 4A.3 did not cover. **The
script body is read only to derive fixed risk signals and is never shown, logged, or emitted** (proven by the
hermetic PHP test's no-leak assertion). It changes no execution engine, applies no migration, flips no switch,
approves nothing, and keeps `production_ready` false. See `docs/PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md`.

**Phase 4A.6 — implemented in code; read-only; activates nothing (Automation Review Closeout).** One bounded
GET-only surface (`portal/public/automation_closeout.php`, driven by the pure `playbook_review_snapshot()` and
`activity_history_snapshot()` in `portal/lib/automation_closeout.php`) that closes the last two `audit_pending`
surfaces. It reviews every built-in self-healing playbook (actions classified via the reused 4A.5 catalogue,
operational impact, library presence, and enabled references) and verifies automation activity strictly from
real job evidence (`jobs.status` = queued/running/done/error/expired plus the two NULL cases): **success is
reported only for status `done`, and a missing or absent job is never counted as a success**. Counts are the
returned recent-history window only, not all-time totals; and because the engine reader returns `[]` for both
"no rows" and a failed query, an **empty result is ambiguous** (no recorded activity OR unavailable history —
indistinguishable) and is never reported as "nothing dispatched." The readiness snapshot now reports **all
three** non-gated audit surfaces — `script_library`, `self_healing_playbooks`, and `activity_history` — as
`review_available` (a read-only review surface exists — not reviewed, approved, safe, or production-ready;
explicit review + controlled activation still required). The SHA-frozen engine functions stay byte-identical;
no migration, schema, cron, or config changed; `production_ready` stays false. See
`docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md`.

**No automation is approved for unrestricted production use, and Phase 4A remains NOT complete.** Until Phase
4A completes, no event rule or scheduled task should be re-enabled, and flipping either master gate remains a
release requiring Mary + Frankie approval.

---

## Current priority order (authoritative)

**Phase 1E is implemented and was in controlled production use on HostGator (historical).** After the EC2
migration, the protected deployment path must be **retargeted, installed, and bootstrapped on EC2 (Phase
1E.2)** before any further production deployment; the migrated EC2 tree is not an accepted protected-deployment
baseline until its read-only audit + controlled adoption complete. The first controlled
production bootstrap was GitHub Actions run `29347326080` at SHA
`596a2906447de0b465c7e665d7930adce124a591`, with bootstrap baseline snapshot commit
`5432d572232aef300be20e2a9beeb84886e4b08e` — these remain **historical evidence only**. The prior accepted
production `f89a31e944fc1a3a58f3990fbef3f2d3da68875b` (the combined Sprint 2.2 + Phase 4A.2 release) is now
also **historical release evidence only**. `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` (the Phase 4A.3 release
— merge push CI `29446616605`, audit `29447507663`, deployment `29447870277`) and
`8888f50278d4a34349461f98b6064630d430965f` (the Phase 4A.4 release) are **also historical now**. The
**current accepted production SHA is `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`** (the runtime-consolidation
release — protected deployment `29564956411`, post-deploy audit `29565382559` AUDIT OK), so the **next
production deployment must use `expected_current_sha=28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`**. The snapshot commit
`5432d572232aef300be20e2a9beeb84886e4b08e` remains evidence-only and must never be merged. Merging a
documentation-only closeout PR does **not** deploy production or change `expected_current_sha`. See
`docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`.

1. **Phase 1E.2** — EC2 production re-baseline & protected-deployment retargeting: **COMPLETE (2026-07-18)**.
   Receiver retargeted/installed on EC2, audit reconciled to `AUDIT OK`, controlled adoption performed
   (`ADOPT OK` at `28b8d537…`), and three protected deploys shipped the same day. Evidence:
   [`docs/releases/V1_0_RELEASE_2026_07_18.md`](releases/V1_0_RELEASE_2026_07_18.md).
2. **Phase 4A** — Phase 4 production audit and controlled activation (**resumes only after 1E.2; NOT complete**).
   **Phase 4A.1** added the read-only automation readiness surface (released; visually accepted).
   **Phase 4A.2** contains execution: a DEFAULT-OFF scheduled-script master gate, safe-by-default saves, and
   server-side gated toggles (released and visually accepted at `f89a31e…`).
   **Phase 4A.3** adds a read-only Automation Safety Inventory / review packet; it activates nothing. It is
   **released and visually accepted** — merged (PR #15, merge commit
   `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`) and deployed to production via the protected Phase 1E workflow,
   with Frankie's founder-supplied "all green" authenticated visual acceptance; `production_ready` stays
   false and it activated nothing.
   **Phase 4A.4** installed the version-bound automation approval gate (approval bound to the exact current
   revision; the ON toggle and both autonomous dispatchers require approval of the exact subject + referenced
   script; append-only decisions). It activates nothing and keeps `production_ready` false. **The migration
   has since been applied** (adopted via the incident-bound recovery); `automation_approval_decisions` exists
   with **zero rows**, so nothing has ever been approved or activated. Each remaining slice — and any controlled activation, which is a switch flip and therefore a
   release — needs separate Mary + Frankie approval. See `docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`,
   `docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md`, `docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md`, and
   `docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md`.
3. **Phase 5.1** — Technician Workspace: **COMPLETE — founder-accepted 2026-07-18** on the live redesigned
   UI (Work Queue + Workspace default-ON with the kill-switch retained + chips + navigation + refresh).
   See `docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md` and the v1.0 release record.
4. **Phase 5.2** — live background terminal: **COMPLETE — founder-accepted 2026-07-18**, and its activation
   release was performed: `terminal.enabled` is **ON** by explicit founder decision ("Everything worked as
   advertised"; config backup taken; OFF remains a one-line, always-honored change).
   See `docs/PHASE_5_2_LIVE_TERMINAL.md` and the v1.0 release record.
5. **Phase 5.3** — founder-directed UI/UX redesign: **shipped 2026-07-18** (PR #32 sidebar shell +
   plain-language + clarity components; PR #33 polish increment 2) — presentation-only; deployed as
   `710f8e9…` then `d0055d7…`.
6. **remaining Phase 5**;
7. **Phases 6, 7, 8, and 9.**

---

## Production Authenticode — separate track

Production code-signing (Authenticode) work continues on its own track. It **does not block feature
development**, but it **still blocks wider agent rollout**: the agent MSI and service binary remain
UNSIGNED, and the wider-rollout gate stays **CLOSED** until a real certificate is procured and production
signing is performed. See `docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`,
`docs/PHASE_1C_AUTHENTICODE_READINESS.md`, and `docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`.
