# Milepost — Phase 1A Verified Current State

> ## ⚠️ SUPERSEDED FOR CURRENT STATUS — HISTORICAL PHASE 1A BASELINE
>
> **This document is a historical Phase 1A baseline, produced 2026-07-12 during a documentation-and-test-only
> sprint. It is preserved as historical evidence and is NO LONGER AUTHORITATIVE for current Git, CI, PR,
> phase, deployment, or production state.** Every "current" fact recorded below — the baseline commit
> `5a468f5…`, the repository-visibility label, the "no CI exists" note, version numbers, and the Git
> ahead/behind counts — reflects the repository **as it stood on 2026-07-12** and must not be read as current
> truth.
>
> **For current phase, release, CI, PR, and production status, read
> [`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md)** — the authoritative source for current
> status. (The live repository is now **private**; the permanent secret-handling rules remain strict
> regardless of repository visibility.)

**Status:** HISTORICAL Phase 1A baseline — **superseded for current status** (see the banner above).
**Produced:** 2026-07-12, Phase 1A documentation-and-test-only sprint.
**Repository:** `Seckcey/8westit_webapp` (public).
**Baseline commit:** `5a468f5972da8eb3075fa858b44f7b9016da08af` — *"Fix RustDesk credential provisioning and controlled updates"*.
**Branch:** `phase-1a-documentation-test-baseline` (cut from `main` @ `5a468f5`).

> **What this document is.** The single place to read for *what Milepost actually is right now*, with an
> evidence source for every material claim. It replaces the status narrative that used to live in
> `CLAUDE.md` (now archived at
> [`archive/CLAUDE_STATUS_HISTORY_PRE_PHASE_1A.md`](archive/CLAUDE_STATUS_HISTORY_PRE_PHASE_1A.md)).
>
> **What this document is NOT.** It is not proof that anything is running in production. **No production
> system, server, database, or endpoint was accessed to produce it.** Every statement about production is
> therefore labeled `REPOSITORY-VERIFIED, PRODUCTION-UNVERIFIED` at best.

---

## 0. Official Phase 1 status

> **Phase 1: Real-Time Foundation and Core Hardening.** Significant Phase 1 functionality has already been
> implemented in code and exercised in production, while verification, documentation, architectural
> consolidation, security hardening, and rollout controls remain in progress.

This is the authoritative wording. Phase 1 is **not** unbuilt, and **not** complete-and-ready-for-unrestricted-rollout. <!-- allow-status-phrase -->

---

## 1. Evidence labels used in this document

| Label | Meaning |
|---|---|
| **VERIFIED** | Directly confirmed by a command I ran or a repository file I read, at the named commit. Applies to *repository and Git facts*, which are fully checkable. |
| **REPOSITORY-VERIFIED, PRODUCTION-UNVERIFIED** | A repository file states it (source intent, or a documented deploy fact). It has **not** been confirmed against a running production system. |
| **SUPPLIED EVIDENCE** | Provided by Mary/Frankie (founder decisions in the sprint brief, or a decision record committed in `docs/`). Authoritative as a *decision*, not as a runtime observation. |
| **UNKNOWN** | Cannot be determined from permitted evidence. **Not filled with an inference.** |
| **CONFLICTING DOCUMENTATION** | Two or more repository documents disagree, and the conflict was not resolvable from permitted evidence. |

**Documentation is never treated as proof that a service is running.**

---

## 2. Repository identity and Git state — VERIFIED

| Fact | Value | Evidence |
|---|---|---|
| Remote | `https://github.com/Seckcey/8westit_webapp.git` | `git remote -v` |
| Default branch | `main` | `git symbolic-ref refs/remotes/origin/HEAD` → `refs/remotes/origin/main` |
| Baseline commit (local `main` = `origin/main`) | `5a468f5972da8eb3075fa858b44f7b9016da08af` | `git rev-parse HEAD` and `git rev-parse origin/main` — identical |
| Ahead / behind | `0 / 0` | `git rev-list --left-right --count origin/main...HEAD` |
| Working branch | `phase-1a-documentation-test-baseline` | `git branch --show-current` |
| Repo is public | Yes | Stated in `CLAUDE.md`; also the standing project rule |
| CI configured | **None.** No `.github/workflows`, no CI config anywhere | `ls .github/workflows` → absent |

### 2.1 Pre-existing uncommitted work (disclosed, untouched)

The working tree was **already dirty** when Phase 1A began. These changes are **not mine**, were **not
committed**, **not staged**, and **not reverted**:

```
 M portal/lib/render.php
 M portal/public/alerts.php
 M portal/public/assets/css/app.css
 M portal/public/assets/js/app.js
 M portal/public/clients.php
 M portal/public/software.php
 M portal/public/users.php
```

(7 files, +91 / −6 — small in-progress UX edits continuing the `240da5f` "reusable UX clarity components"
line.) **Label: VERIFIED (that they exist and are uncommitted).** Their intent is **UNKNOWN**.
They are runtime files; Phase 1A may not touch them. **Frankie must decide what to do with them.**

Also pre-existing and previously untracked: `docs/MILEPOST_STOPPING_POINT_AND_MISSION_CONTROL_HANDOFF.md`
and `docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md` (both dated 2026-07-07, both documentation-only
decision records). Phase 1A **commits them**, because they are the source of several founder-approved facts
this sprint depends on. If Mary/Frankie do not want them in the repo, drop them from the PR.

---

## 3. Commit `5a468f5` — RustDesk credential repair verification

**Claim (founder-supplied):** the RustDesk credential repair is already present in commit `5a468f5`, and must
not be recreated.

**Verification — CONFIRMED. Label: VERIFIED.**

| Check | Result | Evidence |
|---|---|---|
| Commit exists and is HEAD of `main` | Yes | `git rev-parse HEAD` = `5a468f5972da8eb…` |
| Commit subject | "Fix RustDesk credential provisioning and controlled updates" | `git log --oneline -1` |
| The fix is in the tree | Yes | `agent/EightWestAgent/RustDeskManager.cs` contains `TryApplyPassword`, `EvaluateApplyResult`, `EvaluateUpdateOutcome`, `TryUpdate`, `IsValidVersionShape`, tri-state `ClassifyTomlPasswordRead` |
| Portal side present | Yes | `portal/lib/rustdesk.php` (`rustdesk_agent_supported()`); migration `portal/db/migrations/2026-07-09_rustdesk_reliability.sql` |
| Agent test harness covers it | Yes | `agent/EightWestAgent.Tests/Program.cs` — **95** `Assert(` call sites, all on pure seams |

**No part of this fix was recreated, rewritten, or recommitted during Phase 1A.**

> **Correction (2026-07-13) — the historical "95 agent assertions" was CORRECT, and this sprint briefly
> "corrected" it into an error.** An earlier revision of this document claimed the actual count was **96**.
> It is **95**. The 96 came from a naive `grep -c "Assert("`, which counts **line 18 — the method
> *declaration*** `private static void Assert(bool cond, string name)` — as though it were a call. There are
> **95 call sites**, and running the harness prints `ALL 95 ASSERTIONS PASSED` (exit 0). The 96 has been
> withdrawn everywhere in active documentation. *(The archive was annotated with the wrong 96 at the time;
> that annotation is historical and is superseded by this note.)*
>
> Worth stating plainly, because it is the cheapest lesson in this sprint: a `grep -c` is not a count of
> anything except matching lines. The bad number then propagated into a **fabricated defect** — a supposed
> "one-assertion discrepancy … unexplained" queued for a future runtime sprint. There was no discrepancy.
> 95 call sites, 95 executed, 95 passed.

---

## 4. Versions

| Artifact | Version | Evidence | Label |
|---|---|---|---|
| Agent source | **1.6.0** | `agent/EightWestAgent/EightWestAgent.csproj:14` → `<Version>1.6.0</Version>` | VERIFIED (source) |
| Agent MSI package | **1.6.0.0** | `agent/installer/Product.wxs:30` → `Version="1.6.0.0"` | VERIFIED (source) |
| Agent runtime fallback literal | **1.6.0** | `agent/EightWestAgent/Worker.cs:24-36` — version resolved from the assembly, fallback `"1.6.0"` | VERIFIED (source) |
| Installer template filenames | `agent-template-full.msi`, `agent-template-lite.msi` | `agent/build-templates.ps1:7-8,70-71`; `portal/installers/README.txt:5-6` | VERIFIED (source) |
| **Agent version actually deployed on endpoints** | — | Requires fleet inspection | **UNKNOWN** |

All three source locations agree on 1.6.0. **The founder-stated agent source version 1.6.0 is CONFIRMED.**

---

## 5. Production paths

**Founder-approved (SUPPLIED EVIDENCE, authoritative):**

| Term | Value | Label |
|---|---|---|
| **Approved Milepost production portal path** | `public_html/8westit/webapp/portal` | SUPPLIED EVIDENCE |
| **Approved production installer directory** | `public_html/8westit/webapp/portal/installers` | SUPPLIED EVIDENCE |
| **Repository source-tree public web directory** | `portal/public` | VERIFIED (from the repo) |
| **Actual web-server vhost DocumentRoot** | **UNKNOWN when this baseline was produced** — no server had been inspected. **Since MEASURED (2026-07-17): `public_html/8westit/webapp/portal/public`**, from the live LiteSpeed PHP SAPI; `U10` is resolved. | **UNKNOWN** *(as of 2026-07-12; superseded)* |

**These four are different things and must not be used interchangeably.** The first two are approved
server-side deployment locations; the third is a directory in this repository; the fourth is a live-server
configuration fact that **was not verified, because no server was inspected.** See `U10`.

These are corroborated by the two committed decision records
(`MILEPOST_STOPPING_POINT_AND_MISSION_CONTROL_HANDOFF.md` §7,
`MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md` §8).

**Finding — the repository disagrees, almost everywhere. Label: CONFLICTING DOCUMENTATION.**

Every operational file in the repo that mentions a portal path states the **old** layout. Exhaustive list
of stale-path sites found by grepping `public_html` across the whole repo:

| File:line | Stale path stated | Corrected in Phase 1A? |
|---|---|---|
| `CLAUDE.md:18-19` (pre-sprint) | docroot `public_html/8westit/webapp`; `lib/ config/ cron/ installers/ db/` as siblings under `public_html/8westit/` | ✅ **Yes** — `CLAUDE.md` rewritten <!-- allow-stale-path --> |
| `CLAUDE.md:76` (pre-sprint) | zip with the `public_html/8westit/` structure | ✅ **Yes** |
| `README.md:70` | generic "upload contents of `portal/public/` into `public_html`…" — does not state the approved path | ✅ **Yes** — corrected |
| `agent/build-templates.ps1:4,105` | `public_html/8westit/installers/` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/installers/README.txt:3` | `public_html/8westit/installers/` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/cron/script_dispatch.php:10` | `public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/cron/patch_rollout.php:15` | `public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/cron/metrics_rollup.php:10` | `public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/cron/automation_run.php:11` | `public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/cron/alerts_dispatch.php:18` | `public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/config/config.sample.php:126` | `/home/qygiabte/public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/db/migrations/2026-07-03_phase4_scripts_schedules.sql:8` | `/home/qygiabte/public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |
| `portal/db/migrations/2026-07-03_phase4_scripts_automations.sql:10` | `/home/qygiabte/public_html/8westit/cron/…` | ❌ **No — runtime file, out of scope** <!-- allow-stale-path --> |

**All of these are comments/documentation strings, not executing code** — a cron path in a header comment
does not change behavior. But they are actively misleading and they contradict the founder decision. They
are runtime-tree files, which Phase 1A is forbidden to modify. **They are logged as required work for the
next runtime sprint** ([`PHASE_1A_GAPS_AND_NEXT_SPRINT.md`](PHASE_1A_GAPS_AND_NEXT_SPRINT.md)).

A regression test now enforces the approved paths in **active documentation**:
`tests/repo/docs_paths.test.js`.

**Which path is actually in effect in production: UNKNOWN.** The founder decision is authoritative as a
*decision*; it was not verified against the live server (no production access).

---

## 6. Architecture — polling, heartbeat, jobs, commands, results, fallback

Full treatment: [`architecture/PHASE_1_REALTIME_COMPATIBILITY_BOUNDARY.md`](architecture/PHASE_1_REALTIME_COMPATIBILITY_BOUNDARY.md).
Summary of the implemented flow (all **REPOSITORY-VERIFIED, PRODUCTION-UNVERIFIED**, reflecting source intent):

| Element | Behavior | Evidence |
|---|---|---|
| Heartbeat (poll) | `POST /api/heartbeat.php`, default 60 s, floor 30 s | `agent/EightWestAgent/Worker.cs:383`, `:46`, `:309` |
| Heartbeat directives | `pending_jobs`, `realtime_url`, `update`, `patch`, `winget` | `portal/public/api/heartbeat.php:99-127`; parsed `Worker.cs:385-407` |
| Job poll (claim) | `GET /api/jobs.php` — `WHERE agent_id=? AND status="queued"`, then atomic `UPDATE … SET status="running" … WHERE id=? AND status="queued"` | `portal/public/api/jobs.php:42-53` |
| Job result (poll) | `POST /api/jobs.php` — `UPDATE … WHERE id=? AND agent_id=? AND status IN ("running","expired")` | `portal/public/api/jobs.php:72-77` |
| Canonical `job_id` | Minted by MySQL `AUTO_INCREMENT`; returned by `job_create.php` via `lastInsertId()` | `portal/public/api/svc/job_create.php:62`; `portal/db/schema.sql:107` |
| RT channel | WebSocket, subprotocol `milepost.v1`, `wss://rt.8westit.com/agent` | `realtime/backend/src/protocol.js:20`; `agent/EightWestAgent/RealtimeClient.cs:36` |
| RT auth | Bearer token inside the first `hello` frame — **never in the URL** | `RealtimeClient.cs:530-542`; `realtime/PROTOCOL.md:58-60` |
| RT → portal persistence | Only via HMAC-signed `/api/svc/*`; **the RT backend has no DB driver** | `realtime/backend/package.json` (deps: `ws` only); `src/portalClient.js`, `src/serviceSign.js` |
| No double execution (portal side) | RT jobs are minted **already `running`** (`dispatch:"realtime"`), so the poller's `status="queued"` claim structurally cannot grab them | `portal/public/api/svc/job_create.php:44-51` |
| No double execution (agent side) | `AgentState.SeenJobIds` LRU (cap 256) — `HasSeenJob`/`MarkJobSeen`; job marked seen **before** execution. Plus `JobRunner.ExecGate` semaphore(1,1) shared by both paths | `AgentState.cs:100,105,208-223`; `RealtimeClient.cs:464-481`; `JobRunner.cs:24`; `Worker.cs:504-544,660-662` |
| Result ack | Backend persists to `job_result.php`, then sends `cmd_result_ack`; on persist failure it does **not** ack | `realtime/backend/src/dispatch.js:93-147` |
| Result fallback | Agent re-sends the result over REST if unacked (`RESULT_FALLBACK_GRACE_SECS`, default 30 s) | `realtime/backend/.env.sample:16`; `Worker.cs:320` (`DrainResultOutboxViaRest`) |
| Undeliverable RT command | Requeued to poll (`job_requeue.php`: `running` → `queued`, `delivered_via='poll'`) | `portal/public/api/svc/job_requeue.php:23-27`; `dispatch.js:150-172` |
| Stale in-flight command | Swept and requeued after `timeout_secs*2 + 60 s` | `dispatch.js:194-211` |
| **Polling never stops** | `Heartbeat()` and `DrainJobs()` run **unconditionally** every cycle, with no gate on RT state; RT start failure is caught and logged ("polling continues") | `Worker.cs:312-315`, `:324`, `:178`; `RealtimeClient.cs:24-26` |
| Idempotent result persist | `job_result.php` updates only `status IN ('queued','running')`; 0 rows → `{ok:true, already:true}` (never an error) | `portal/public/api/svc/job_result.php:29-35,50` |

---

## 7. Real-time implementation inventory

| Component | Location | Notes |
|---|---|---|
| Wire protocol spec | `realtime/PROTOCOL.md`, `realtime/PHASE1-SPEC.md` | The contract. Subprotocol `milepost.v1`; 5-field envelope `{t,id,ts,ref,d}`. |
| Backend source | `realtime/backend/src/` — `server.js`, `connection.js`, `hub.js`, `dispatch.js`, `liveStore.js`, `portalClient.js`, `protocol.js`, `serviceSign.js`, `wsAuth.js`, `config.js`, `logger.js` | Node + `ws`. |
| Backend deps | `ws` only (+ optional `better-sqlite3`) | `realtime/backend/package.json` — **no MySQL driver.** Confirms the "no DB" rule. |
| Agent RT client | `agent/EightWestAgent/RealtimeClient.cs` | `System.Net.WebSockets.ClientWebSocket`; `wss://` enforced (`Worker.cs:202-224`). |
| Subprotocol enforcement | `realtime/backend/src/server.js:60-63` (`handleProtocols` → reject if not `milepost.v1`), `:75-78` (mismatch → close 1002) | |
| Close codes | `1002` protocol, `1003` binary, `1009` too large, `1011` internal, `4401` auth failed, `4408` no hello, `4409` duplicate | `realtime/backend/src/connection.js:27-33` |
| Service auth (backend ⇄ portal) | Headers `X-Milepost-Service`, `X-Milepost-Timestamp`, `X-Milepost-Nonce`, `X-Milepost-Sign`; HMAC-SHA256 over `METHOD\nPATH\nTS\nNONCE\nsha256(body)`; ±300 s replay window; single-use nonce in `service_nonces` | `portal/lib/svc_auth.php:19-65`; `realtime/backend/src/serviceSign.js` |
| Service endpoints | `verify_agent`, `job_create`, `job_result`, `job_requeue`, `metrics_snapshot`, `agent_policy` (6 files) | `portal/public/api/svc/` |
| Sole presence/metrics writer | `metrics_snapshot.php` — the only place `agents.presence` is written | `portal/public/api/svc/metrics_snapshot.php:5,28-36` |

**Is `milepost-rt` currently running in production? UNKNOWN.** Not probed (forbidden). Flat metrics would
hide a dead backend, and polling would mask it — so absence of complaints is not evidence.

---

## 8. Hierarchy and policy inheritance

**Chain: Client → Site → Group → Device.** All **REPOSITORY-VERIFIED**.

| Table | Key columns | Evidence |
|---|---|---|
| `clients` | `id INT UNSIGNED` | `portal/db/schema.sql` |
| `sites` | `id`, `client_id INT UNSIGNED NOT NULL` (FK `fk_sites_client` → `clients.id`, CASCADE) | `2026-06-30_phase1_realtime.sql:22-32` |
| `device_groups` | `id`, `client_id NOT NULL`, `site_id NULL` (FK `fk_group_site`, SET NULL), `parent_id NULL` | `…:34-49` |
| `agents` | `site_id NULL` (FK `fk_agents_site`), `group_id NULL` (FK `fk_agents_group`) | `…:53-54, 64-65` |
| `policies` | `id`, `doc_json JSON` | `…:70-80` |
| `policy_assignments` | `policy_id`, `scope_type ENUM('global','client','site','group','device')`, `scope_id`, `priority`, `is_enabled` | `…:82-94` |

- **Resolution:** `effective_policy_for_agent()` walks `[global, client?, site?, group?, device]`, deep-merging
  each level onto the previous, starting from `policy_defaults()`. Within a level, entries sort by `priority`
  ascending so higher priority applies last. `deny` arrays are **unioned**, never overwritten.
  — `portal/lib/policy.php:87-143`, merge at `:36-53`.
- **Server-only keys stripped from the agent payload:** `unset($effective['thresholds'], $effective['patch_settings']);`
  — `portal/public/api/svc/agent_policy.php:34-38`.
- **Server-only keys excluded from the policy etag** (so they can't churn agent refetch):
  `$forEtag = $eff; unset($forEtag['thresholds'], $forEtag['patch_settings']);`
  — `portal/lib/policy.php:137-142`. Etag = `'p-' . substr(sha256(json), 0, 10)` (`:146-150`).
- **Archived filtering:** the column is **`agents.is_archived TINYINT(1) NOT NULL DEFAULT 0`**
  (`portal/db/schema.sql:82`). **There is no `archived_at` column anywhere in the repo.** The predicate is
  uniformly `is_archived = 0`, applied in at least 16 files including `lib/auth.php:133`,
  `api/svc/verify_agent.php:29`, `api/svc/job_create.php:40`, `api/svc/agent_policy.php:23`.

---

## 9. Authentication, enrollment, tokens, and secret storage

| Path | Mechanism | Evidence | Rejection |
|---|---|---|---|
| Human session | PHP session cookie `EIGHTWEST_RMM`, `httponly`, `SameSite=Lax`, `secure` tied to `force_https`. Roles `ENUM('admin','tech')`. CSRF via `hash_equals` on a 32-byte session token. | `portal/lib/auth.php:14-21,25-58,96-113`; `portal/db/schema.sql:15` | 403 |
| Agent bearer | `Authorization: Bearer <token>` → `hash('sha256',$token)` → `SELECT * FROM agents WHERE auth_token_hash = ? AND is_archived = 0` | `portal/lib/auth.php:120-136` | 401 |
| Service (backend ⇄ portal) | Static secret header **plus** HMAC signature, ±300 s skew, single-use nonce (`service_nonces`) | `portal/lib/svc_auth.php:19-65` | 401 |
| Enrollment | `POST /api/enroll.php` with a 64-hex `enrollment_key` (validated `/^[a-f0-9]{64}$/i`) → mints `bin2hex(random_bytes(32))`, stores only `sha256` as `agents.auth_token_hash`, returns the raw token **once** | `portal/public/api/enroll.php:27,31-41,50-51,91` | — |
| RT WS auth | Backend has no DB → calls `POST /api/svc/verify_agent.php`; caches on **sha256(token)**, never the raw token; TTL `VERIFY_CACHE_TTL_SECS` | `realtime/backend/src/wsAuth.js:57-101` | `error{not_authenticated}` then close **4401** |

**Secret storage on the endpoint:**

- **Enrollment key** → registry `HKLM\SOFTWARE\8WestIT\Agent\EnrollKey`, 64-bit hive
  (`agent/installer/Product.wxs:99-103`; read at `Config.cs:68-84`). **Plaintext**; protection is the default
  `HKLM\SOFTWARE` ACL — no explicit ACL is set by the installer.
- **Bearer token** and **RustDesk password** → `C:\ProgramData\8WestIT\Agent\state.json`, **plaintext JSON**
  (`AgentState.cs:38-39,111-116,192-201`). No DPAPI, no encryption. No explicit ACL-hardening code exists in
  the repo. **Whether the on-disk ACL is adequate in practice is UNKNOWN** (would require a live host check).

**Secrets in the repo:** `config.php` is gitignored (`.gitignore:2`) and **absent** — `git ls-files portal/config`
returns only `.htaccess` and `config.sample.php`. **VERIFIED.**
Config key names (names only, never values): `db`, `app_secret`, `base_url`, `force_https`, `rustdesk`,
`rustdesk_update`, `service_secret`, `service_replay_window`, `realtime`, `agent_update`, `telemetry`,
`alerts`, `patch`, `winget`, `automation`, `ai`, `tools`, `workspace`.

---

## 10. Update, signing, rollback, and rollout controls

| Control | State | Evidence |
|---|---|---|
| **Authenticode signing of the MSI** | ❌ **NONE. The MSI is unsigned.** | No `signtool`/`SignFile`/certificate/timestamp reference exists anywhere in `agent/**` (`build-agent.ps1`, `build-templates.ps1`, `Product.wxs`, `.csproj`). The source itself acknowledges it: `RustDeskManager.cs:100-103` — *"the MSI is unsigned"*. **Label: VERIFIED (absence).** |
| **Authenticode signing of `EightWestAgent.exe`** | ❌ **NONE.** | Same search; no post-build signing step exists. **VERIFIED (absence).** |
| Agent self-update | Config-gated `agent_update{enabled,…}`, DEFAULT OFF. Guards: version-increase-only (`System.Version` compare), SHA-256 verify, https-only + host pinned to the portal host, `AllowAutoRedirect=false` (a 3xx is a hard error, to stop bearer-token leakage), `Content-Length` truncation check, 6 h same-target backoff + escalating verify-failure backoff, never mid-job (non-blocking `ExecGate` try-acquire), launched via a one-shot SYSTEM scheduled task so the MSI's service-stop can't kill the installer | `agent/EightWestAgent/Updater.cs:42-133,149-276` |
| RustDesk controlled update | Config-gated `rustdesk_update{…}`. Guards: **two** active-session gates (pre-download **and** post-SHA-256/pre-destructive), SHA-256-pinned https-only download (refused without a hash pin), `IsValidVersionShape` regex (`\z`-anchored), service stop + process kill before install, 2 h same-target backoff, `postponed` distinguished from `failed`. Success requires **version match AND service Running AND device ID preserved** | `RustDeskManager.cs:617-724`; `Worker.cs:871-913` |
| Server-side agent-version gate | `rustdesk_agent_supported()` — refuses repair/update job creation for agents below 1.6.0 | `portal/lib/rustdesk.php` |
| Patch rollback | Best-effort per-KB uninstall (DISM → `wusa` fallback) with **honest** `reversible=false` reporting; auto-HALT on ring failure is the real safety, fix-forward is primary | `agent/EightWestAgent/PatchManager.cs`; `portal/cron/patch_rollout.php` |
| RT rollback | Two documented mechanisms: set `realtime.enabled=false` in `config.php` (agents drop the WS within one heartbeat), or stop the container (agents detect a dead socket in ~45 s). Nothing in MySQL depends on the backend | `DEPLOYMENT.md:384-389`; `realtime/backend/README.md:171-176` |
| Rollout control | Ring rollout (`canary`/`early`/`broad`/`exclude`) via `patch_settings` policy; auto-halt at `max_failure_pct`; auto-advance after bake time | `portal/cron/patch_rollout.php`; `portal/lib/patch.php` |

**Integrity today rests entirely on SHA-256 pinning, not code signing.** A user installing the MSI cannot
verify it came from 8 West IT, and Windows will show SmartScreen/unknown-publisher warnings.
See [`security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md).

---

## 11. Tests and CI — current reality

**Results are reported as SEPARATE CATEGORY totals.** They are deliberately **not** summed into a single
grand total: node tests, C# assertions, PHP files linted, and build warnings are unlike units, and adding
them produces a number that means nothing. Each row stands on its own.

| Suite | Location | Runs how | DB needed? | Status in Phase 1A |
|---|---|---|---|---|
| RT backend Node tests | `realtime/backend/test/*.js` (8 files at baseline, **9 now**) | `cd realtime/backend && node --test` | No | ✅ **Ran. 53 passed**, 0 failed, 0 skipped (baseline was 40; this sprint added 13) |
| Repository guard Node tests (**new**) | `tests/repo/*.test.js` (3 files) | `node --test "tests/repo/*.test.js"` | No | ✅ **Ran. 15 passed**, 0 failed, 0 skipped |
| Agent build | `agent/EightWestAgent/EightWestAgent.csproj` (net48, Release) | `dotnet build -c Release` | No | ✅ **Ran. 0 warnings, 0 errors** |
| Agent pure harness | `agent/EightWestAgent.Tests/Program.cs` | build, then run the exe | No (pure seams) | ✅ **Ran. 95 assertions passed**, exit 0 |
| PHP lint | all `portal/**/*.php` | `php -l` (syntax only) | No | ✅ **Ran. 71 files passed**, 0 failed |
| Portal functional tests | `portal/tests/run_page.php`, `portal/tests/rustdesk_reliability_test.php` | PHP CLI | **YES — requires MariaDB/MySQL + a real `portal/config/config.php`** | ⏭️ **SKIPPED — Phase 1A forbids creating or connecting to any database.** (PHP itself *is* installed — 8.3.32 — so the lint above did run; the DB is the blocker, not the runtime.) |
| CI | — | — | — | ❌ **None exists.** No `.github/workflows`. |

**Failures across every category run: 0.**

> **Updated 2026-07-13.** This table previously reported the repository guards as *"12/12 passed"*, and the
> agent harness and PHP as *SKIPPED — no .NET SDK / no PHP runtime installed*. All three were stale: the
> toolchain is now installed (.NET SDK 8.0.422 + 10.0.301; PHP 8.3.32), the guard count rose to **15** when
> this sprint's guard self-tests landed, and the agent build, harness, and PHP lint all ran. The one
> genuinely skipped suite is the **portal functional tests**, and the reason is the database prohibition —
> not a missing runtime.

**Existing RT coverage (baseline):** envelope encode/decode + forward-compat at the *unit* level; hello/welcome;
unknown-token → 4401; portal-unreachable → 1011; no-hello → 4408; duplicate connection → 4409; verify caching;
full command round-trip; offline dispatch → `delivered:false`; refused-command requeue; disconnect requeue;
redelivered result → `already:true`; persist-failure → no ack; presence; service-signature verification.

**Gaps this sprint filled with new tests** (test-only, no runtime change):
subprotocol **required** at the handshake; wrong subprotocol rejected; binary frame → 1003; unknown message
type over a live socket is **ignored** (connection survives); unknown fields inside `d` survive end-to-end;
`ts` is advisory (an absurd clock still authenticates); `bye` → 1000; canonical `job_id` passes through
dispatch → result → portal unchanged; `cmd_result_ack` gating; stale-command sweep requeues to poll;
plus documentation-path, Phase-1-status-wording, and secret-pattern guards.

**Gaps this sprint could NOT fill — see §13.**

---

## 12. Documentation conflicts found and how they were resolved

| # | Conflict | Resolution |
|---|---|---|
| 1 | **Milepost production portal path / installer directory.** Founder-approved `…/webapp/portal` + `…/webapp/portal/installers` vs. **13 repo files** stating `public_html/8westit/webapp` and `public_html/8westit/installers/` | **Founder decision wins.** Corrected in active docs (`CLAUDE.md`, `README.md`); enforced by `tests/repo/docs_paths.test.js`. Runtime-file comments remain stale → next sprint. <!-- allow-stale-path --> |
| 2 | **Phase 1 status.** `CLAUDE.md` said "Phase 1 … DONE and LIVE" | **Replaced with the official wording.** Enforced by `tests/repo/docs_status.test.js`, which fails on both "Phase 1 … done/complete" and "Phase 1 … not built" phrasings in active docs. <!-- allow-status-phrase --> |
| 3 | **RT checkout path.** `CLAUDE.md` says `/opt/milepost`; `DEPLOYMENT.md:274,280` says `/opt/milepost-rt` | **UNRESOLVED — CONFLICTING DOCUMENTATION.** Recorded in the deployment record. Cannot be adjudicated without read-only output from the host, which Phase 1A may not obtain. |
| 4 | **RT reverse proxy.** `CLAUDE.md` says nginx-proxy (BTCPay host); `DEPLOYMENT.md:299-340` presents Caddy as the default with nginx-proxy as the alternative. Both compose files exist in `realtime/deploy/` | **UNRESOLVED — CONFLICTING DOCUMENTATION.** Recorded, not guessed. |
| 5 | **RT physical host identity.** `CLAUDE.md:21` says "a VPS that is the user's BTCPay Server host" | **Recorded as a documentation claim only, PRODUCTION-UNVERIFIED.** Phase 1A explicitly declines to assert the host's identity. |
| 6 | **Status claims generally.** Dozens of "BUILT / DEPLOYED / LIVE" assertions in `CLAUDE.md` | **Archived** with a header stating they are historical, potentially stale, and not authoritative. |
| 7 | Agent assertion count "95" | **NOT A CONFLICT — WITHDRAWN 2026-07-13.** The historical "95" was **correct**. This sprint briefly asserted 96, from a `grep -c "Assert("` that counted the method *declaration* (line 18) as a call. There are **95** call sites; the harness prints `ALL 95 ASSERTIONS PASSED`. There was never anything to correct. |

---

## 13. Production-unverified facts and unresolved unknowns

**Nothing below was inferred. These are the honest edges of what the repository can prove.**

| # | Unknown | Why | What would resolve it (sanitized, read-only) |
|---|---|---|---|
| 1 | Is `milepost-rt` actually running? | No probing allowed; polling masks a dead backend | `docker ps` output for the RT container, supplied by Frankie |
| 2 | RT host, IP, checkout path, proxy | **No IP for the RT host exists anywhere in the repo** (verified by repo-wide IPv4 grep — every hit is loopback, RFC1918 sample data, `8.8.8.8` used as a route-discovery trick, or a static UI mockup). Docs conflict on the path and proxy | `pwd` + `docker compose config --services` + the compose file path, supplied read-only |
| 3 | Which portal path is live; and what the actual web-server vhost DocumentRoot is | Founder decision is authoritative as a *decision*; the server was not inspected. The vhost DocumentRoot is **UNKNOWN — requires read-only evidence supplied by Frankie** | A directory listing of the live vhost root, or the cPanel vhost config |
| 4 | Agent versions deployed across the fleet | Requires DB/fleet inspection | A sanitized `SELECT agent_version, COUNT(*) FROM agents GROUP BY 1` |
| 5 | Which kill-switches are ON in live `config.php` | `config.php` is gitignored and absent (correctly) | A sanitized key-only dump of the enabled flags |
| 6 | `state.json` / registry ACLs in practice | No code sets them; OS defaults apply | An `icacls` listing from one endpoint |
| 7 | Whether the RustDesk repair has been applied per-endpoint | Repair is a deliberate manual per-device action | Portal report of `rustdesk_status` per agent |
| 8 | Mission Control's exact read field list | Not supplied, and Mission Control may not be inspected | See §14 |
| 9 | Whether MySQL 8 vs MariaDB behavioral divergences exist in un-run migrations | No DB may be created this sprint | A migration dry-run on a throwaway MySQL 8 instance (future sprint) |

---

## 14. Controlled dependency — the Mission Control read contract

[`contracts/MISSION_CONTROL_READ_CONTRACT_V1.md`](contracts/MISSION_CONTROL_READ_CONTRACT_V1.md) exists as a
**complete structure with no invented fields.**

**BLOCKED. Label: CONTROLLED DEPENDENCY.** Two required artifacts were **not supplied** and could not be
obtained (obtaining them from Mission Control directly is forbidden):

1. **`milepost_schema_only_20260707.sql.sql`** — searched for across the entire `Businesses` tree; **not
   present on this workstation.**
2. **A sanitized, field-only Mission Control read contract** (tables/columns Mission Control actually reads),
   and/or sanitized adapter test mappings, from Mary, Frankie, or Billy.

Until both are supplied, the contract's field map stays empty by design. What Milepost *offers* (its
`is_archived` semantics, identity/join keys, and the "never write" list) is documented from repository
evidence and is safe to rely on.

---

## 15. Blockers on runtime development

1. **Authenticode signing is unimplemented and is a hard gate on wider rollout.** (§10)
2. **There is no CI.** Nothing prevents a regression from reaching `main`. (§11)
3. **The most safety-critical agent guarantee — no double execution across the RT and poll paths — has zero
   automated test coverage,** and cannot get any without a new test seam in runtime code. (Documented, not
   fixed; see the gaps doc.)
4. **The Mission Control field map is missing.** (§14)
5. **RT deployment facts are unverified and internally contradictory.** (§12 #3–#5)
6. **Portal tests cannot run without a database**, so the portal has no test coverage in any environment that
   forbids DB creation — including this one.

---

## 16. What Phase 1A did NOT do

No runtime source file was modified. No production or server resource was accessed. No Mission Control
resource was accessed. No database was created, connected to, or written. No migration was run. No MSI was
rebuilt. No deployment, no endpoint enrollment, no remote command, no secret rotation. Nothing was merged.
