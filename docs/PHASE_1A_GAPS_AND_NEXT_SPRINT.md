# Phase 1A — Gaps, Unknowns, and the Recommended Next Sprint

**Produced:** 2026-07-12, Phase 1A documentation-and-test-only sprint. Baseline commit `5a468f5`.
**Status of the recommendation in §6: NOT APPROVED. It is a proposal for Mary and Frankie.**

---

## 1. Contradictions resolved by this sprint

| # | Contradiction | Resolution | Enforced by |
|---|---|---|---|
| 1 | **Milepost production portal path / installer directory.** 13 repository files stated the old layout (`public_html/8westit/webapp`, `public_html/8westit/installers/`), contradicting the founder-approved paths. <!-- allow-stale-path --> | Founder decision applied. Active docs corrected. | `tests/repo/docs_paths.test.js` |
| 2 | **Phase 1 status.** `CLAUDE.md` asserted Phase 1 was "DONE and LIVE" — which invites unrestricted rollout of an unsigned agent. | Replaced with the official wording everywhere. | `tests/repo/docs_status.test.js` <!-- allow-status-phrase --> |
| 3 | **Status narrative mixed into active instructions.** ~200 lines of "BUILT / DEPLOYED / LIVE" claims sat in `CLAUDE.md` and were being read as current truth. | Split: `CLAUDE.md` = permanent rules only; history moved to `docs/archive/`, loudly marked stale. | `tests/repo/docs_status.test.js` (archive must self-label) |
| 4 | **Agent version.** Claimed 1.6.0. | **Confirmed** in all three source locations (csproj, Product.wxs, Worker fallback). | — |
| 5 | **Commit `5a468f5`.** Claimed to contain the RustDesk credential repair. | **Confirmed.** Not recreated. | — |
| 6 | **Assertion count — THIS ROW WAS ITSELF THE ERROR. WITHDRAWN 2026-07-13.** The sprint claimed history's "95 agent assertions" was wrong and the real figure was **96**. | **The history was right: it is 95.** The 96 came from `grep -c "Assert("`, which counts line 18 — the *declaration* `private static void Assert(bool cond, string name)` — as a call. There are **95 call sites**; the harness prints `ALL 95 ASSERTIONS PASSED` (exit 0). There was never a contradiction here. The bad number then spawned a **fabricated defect** in T4 (an "unexplained one-assertion discrepancy" queued for a future sprint) — also withdrawn. | — |
| 7 | **Mission Control database access.** The docs contradicted themselves *and reality*: `CLAUDE.md` forbade "direct database access" while requiring the existing read-only connection to survive, and three documents denied the connection exists at all. | **Withdrawn and replaced (2026-07-13)** with the authoritative read-only/frozen rule, applied across every active document. **Detail: §1.1 below.** | Founder rule; `docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md` |
| 8 | **Production-path terminology.** "Portal document root" named two different things, while the *actual* vhost DocumentRoot had never been verified. | **Resolved (2026-07-13)** — three terms now distinct; the vhost DocumentRoot was labelled **UNKNOWN**, not guessed. **It has since been MEASURED (2026-07-17): `public_html/8westit/webapp/portal/public` — see U10 §2.1.** **Detail: §1.2 below.** | `tests/repo/docs_paths.test.js`; `tests/repo/verified_document_root.test.js`; U10 |


### 1.1 Contradiction 7 — Mission Control database access (detail)

**What was wrong.** `CLAUDE.md` said *"No Mission Control direct database access to Milepost"* and then, in
the very next sentence, required its **existing read-only database connection** to remain untouched. Three
documents went further and denied the connection exists at all:

- the identity record (§7): *"Mission Control never connects to Milepost's MySQL. All data crosses via the
  signed read-only API only."* — **factually false**;
- `docs/architecture/PHASE_1_REALTIME_COMPATIBILITY_BOUNDARY.md`: the trust-boundary table recorded
  **"Mission Control → Milepost | None. No path exists in this architecture."**;
- `MILEPOST_STOPPING_POINT_AND_MISSION_CONTROL_HANDOFF.md`, **twice** (§4.2, §9): *"do not give Mission
  Control a Milepost login or DB access."* Read literally, **an instruction to revoke a live, load-bearing
  production grant.**

The *proposed* end-state had been written down as though it were the *current* state — which is exactly how
a live consumer gets broken by someone "cleaning up" an integration they believe does not exist.

**The authoritative rule now stated everywhere** (see `CLAUDE.md` → *Mission Control protection rules*):
Mission Control **retains** its existing read-only connection to Milepost source data; it **must remain
operational and read-only**; **no** write permission; **no** job-creation, command, remote-action or
autonomous-remediation path; **do not modify** its DB user, grants, connection method, integration path, or
consumed field meanings; **future API migration is a separate Mission Control project and is not authorized
here.**

**Scope of the fix:** `CLAUDE.md`; the identity record (§1, §2, §6, §7, §8, and its top banner); the read
contract; the compatibility-boundary doc; the handoff record. Broken cross-references corrected — the signed
API is **§6 item 2 / §9 Stage 3** of the identity record, not "§6 Stage 3" (§6 item 3 is Neutral OIDC, so the
"not authorized" caveat had been attaching to the wrong paragraph).

### 1.2 Contradiction 8 — production-path terminology (detail)

Three terms are now distinct everywhere, and are **never** used as synonyms:

| Term | Value |
|---|---|
| **Approved Milepost production portal path** | `public_html/8westit/webapp/portal` |
| **Approved production installer directory** | `public_html/8westit/webapp/portal/installers` |
| **Repository source-tree public web directory** | `portal/public` |

A fourth thing — the **actual web-server vhost DocumentRoot** — is **RESOLVED (2026-07-17):
`public_html/8westit/webapp/portal/public`**, measured on the live server. It was never guessed. See **U10**.

---

## 2. Unresolved unknowns (deliberately NOT guessed)

| # | Unknown | Why it stayed unknown | Exact sanitized artifact that would resolve it |
|---|---|---|---|
| U1 | Is `milepost-rt` actually running? | Probing production is forbidden; polling masks a dead backend, so silence is not evidence. | `docker ps --filter name=milepost-rt` |
| U2 | RT host identity, IP, checkout path, reverse proxy | **No RT-host IP exists anywhere in the repo** (verified). Docs actively conflict: `/opt/milepost` + nginx-proxy vs `/opt/milepost-rt` + Caddy. | `pwd` in the checkout; `docker compose ls`; Frankie stating what else the box runs |
| U3 | Which portal path is live | **Folded into U10** — same question, same evidence. **RESOLVED with U10 (2026-07-17).** | See **U10** §2.1. |
| U4 | Deployed commit on the RT host | No repo evidence. | `git -C <checkout> rev-parse HEAD` |
| U5 | Which kill-switches are ON in live `config.php` | `config.php` is gitignored and absent (correctly). **Code presence ≠ running feature**, so this materially changes the live attack surface. | A key-only dump of the enabled flags (no values) |
| U6 | Agent versions across the fleet | Requires DB/fleet access. | `SELECT agent_version, COUNT(*) FROM agents GROUP BY 1` |
| U7 | ACLs on `C:\ProgramData\8WestIT\Agent\state.json` (holds the bearer token **and** the RustDesk password in **plaintext**) | No code sets an ACL; OS defaults apply. Real-world permissions unverifiable from source. | `icacls` output from one endpoint |
| U8 | Mission Control's exact read field list | Mission Control may not be inspected, and the artifacts were not supplied. | See §4 |
| U9 | Whether the un-run migrations are MySQL-8-clean | No DB may be created this sprint; MariaDB (the usual local target) does not catch MySQL-8-only errors. | A migration dry-run against a throwaway MySQL 8 |
| **U10** | **What is the actual web-server vhost DocumentRoot for `support.8westit.com`?** | **RESOLVED (2026-07-17): `public_html/8westit/webapp/portal/public`.** Measured from the live LiteSpeed PHP SAPI's `$_SERVER['DOCUMENT_ROOT']`. **Detail: §2.1 below.** |


### 2.1 U10 — the actual web-server vhost DocumentRoot (RESOLVED 2026-07-17)

**Status: RESOLVED. Measured, not guessed.**

```
DOCUMENT_ROOT = /home1/qygiabte/public_html/8westit/webapp/portal/public
sapi          = litespeed        php = 8.3.32        runs as the account user
```

**Evidence.** A temporary, randomly-named, token-authenticated probe was placed under the portal's public
directory, fetched once over HTTPS from `https://support.8westit.com`, and removed immediately; it reported
`$_SERVER['DOCUMENT_ROOT']` and `SCRIPT_FILENAME` from the **running web SAPI**. That is first-party evidence
from the live server — the thing this unknown always required — rather than an inference from the approved
path rows. The probe read no application data: no bootstrap, no `config.php`, no database, no session.

**The answer is the second of the two candidates** this entry originally listed. The vhost serves
`…/webapp/portal/public`, so **`lib/`, `config/` and `db/` are NOT inside the web root.** Their `.htaccess`
denials and the `PHP_SAPI` CLI guards in every cron script are therefore defence in depth, not the only
defence. The recoverable-but-accidental exposure this entry worried about **does not exist**.

**Do not treat this as a synonym for the approved portal path.** DocumentRoot nests inside it; the terms stay
distinct (§1.2). If the vhost is ever reconfigured this becomes wrong, and the only acceptable correction is
a fresh measurement.

**It is now load-bearing.** PHP reads a per-directory `.user.ini` only from the script's directory *up to the
DocumentRoot*. `portal/public/.user.ini` — which routes PHP diagnostics out of the deployable tree and keeps
the protected deploy unblocked — works **because** DocumentRoot is exactly `portal/public`. Move one without
the other and PHP silently resumes writing `error_log` files into the deployed tree, re-blocking deployment.

**U3 (“which portal path is live”), folded into U10, is resolved with it.**

**Why the guard cannot settle it.** `tests/repo/docs_paths.test.js` compares path *strings*, not served
*levels*. It would pass a document that used the approved string to assert a DocumentRoot nobody has
verified.

**Resolving artifact (read-only, from Frankie):** a directory listing of the live vhost root, or the cPanel
vhost config for `support.8westit.com`.

---

## 3. Stale documentation that could NOT be fixed (runtime files — out of scope)

These still contain the **old, wrong** production path in comments. **None of them is executing code** — they
are header comments, sample config, and migration notes — so this is a correctness/documentation defect, not a
runtime bug. But they will mislead the next person to deploy.

| File | What is stale |
|---|---|
| `agent/build-templates.ps1:4,105` | installer upload path |
| `portal/installers/README.txt:3` | installer path |
| `portal/cron/script_dispatch.php:10` | cron path |
| `portal/cron/patch_rollout.php:15` | cron path |
| `portal/cron/metrics_rollup.php:10` | cron path |
| `portal/cron/automation_run.php:11` | cron path |
| `portal/cron/alerts_dispatch.php:18` | cron path |
| `portal/config/config.sample.php:126` | cron path |
| `portal/db/migrations/2026-07-03_phase4_scripts_schedules.sql:8` | cron path |
| `portal/db/migrations/2026-07-03_phase4_scripts_automations.sql:10` | cron path |

**Action for the next sprint:** correct all ten (comment-only edits), then widen the scope of
`tests/repo/docs_paths.test.js` (`ACTIVE_DOC_ROOTS` in `tests/repo/_helpers.js`) to cover the runtime trees so
the guard becomes repo-wide.

> **EC2 supersession (2026-07-17).** After the HostGator → AWS EC2 migration these stale comments are now
> **doubly stale** — they name the retired HostGator layout, not the EC2 layout. Retargeting them to EC2
> (`/etc/cron.d/milepost` → `…/current/cron/…`) is part of the **post-adoption runtime sprint**, not the Phase
> 1E.2 repository-preparation sprint. **Additional EC2 runtime-retargeting items** deferred to that sprint:
> `portal/public/.user.ini`'s `error_log` (currently the migrated-verbatim HostGator `/home1/…` value → the
> EC2 `/srv/8west/logs/applications`), pending the read-only audit's measurement of `.user.ini` support under
> Apache and whether a global `php.ini error_log` is the primary mechanism. These are runtime (deployable)
> changes deliberately **not** made in Phase 1E.2 (they would create a deployable delta and complicate the
> clean re-baseline). See [`PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md).

---

## 4. Mission Control contract dependency — BLOCKED

`docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md` has a **complete structure and an empty field map**, by
design. **No field was invented.**

**Frankie must supply, sanitized:**

1. **`milepost_schema_only_20260707.sql.sql`** — searched for across the entire `Businesses` tree on this
   workstation; **it does not exist here.** Schema only, no data rows.
2. **A field-only list** of the tables/columns Mission Control's read-only connection actually selects.
3. **The read user's grants** — e.g. redacted `SHOW GRANTS` output (privilege list + table scope only).
4. **A decision:** how a device with `site_id IS NULL` / `group_id IS NULL` is attributed to a Mission Control
   Business. Milepost's FKs are nullable, so a naive inner join **silently drops** unassigned devices.

**Live risk while this is open:** a read-only Mission Control DB connection **already exists**. Until Milepost
knows which columns it reads, **Milepost cannot know which schema changes are safe.** Any migration could
break a consumer nobody is looking at. This is the strongest argument for closing this contract before further
schema work.

---

## 5. Test and security gaps

### 5.1 Test gaps

| # | Gap | Severity |
|---|---|---|
| T1 | **No CI exists at all.** No `.github/workflows`. Every guarantee is enforced by discipline. | **High** |
| T2 | **The agent's no-double-execution guarantee has ZERO test coverage** — `AgentState.HasSeenJob`/`MarkJobSeen` (the LRU) and `JobRunner.ExecGate` are never exercised by `agent/EightWestAgent.Tests`. This is the *most safety-critical* behavior in the product (a duplicate SYSTEM-level job on a customer endpoint) and it is asserted only by code comments. | **High** |
| T3 | **The portal has no runnable test coverage without a database.** Both `portal/tests/*` require MariaDB/MySQL **and** a real `portal/config/config.php`. There is no DB-free portal test target. | **High** |
| T4 | ~~The agent harness could not be run here (no .NET SDK on this workstation).~~ **RESOLVED 2026-07-12.** The toolchain is installed (.NET SDK 8.0.422 + 10.0.301). `agent/EightWestAgent` builds clean in Release (net48, 0 warnings / 0 errors) and the harness runs: **95 assertions passed, exit 0.** <br><br>*(An earlier revision of this row claimed the source held 96 `Assert(` call sites against 95 executed, and called the gap "unexplained" and worth investigating in the runtime sprint. **That was a fabricated defect and is withdrawn.** There are exactly **95** call sites — `grep -c` returns 96 only because line 18 is the method *declaration*. 95 call sites, 95 executed, 95 passed. Nothing to investigate.)* | ~~Medium~~ Resolved |
| T5 | No test covers the *portal* side of idempotency (`job_result.php` `already:true`, the `status='queued'` poll claim) — it is PHP + SQL, so it needs a DB. | Medium |
| T6 | No end-to-end test spans agent → RT → portal. Each side is tested against a mock of the other. | Medium |

### 5.2 Missing test seams (documented, deliberately NOT fixed)

Phase 1A forbids touching runtime source, so these were **recorded, not built**:

| Seam | Why it is missing | What it would take |
|---|---|---|
| **RT-vs-poll dedupe (T2)** | The logic lives inside `RealtimeClient.OnCommand` and `Worker.DrainJobs`, both of which need a live `Worker`, real HTTP, and `C:\ProgramData` I/O. `AgentState.MarkJobSeen` calls `SafeSave()`, which **writes to disk** — so even the LRU can't be unit-tested in isolation today. | Extract the decision into a pure, injectable function (e.g. `JobAdmission.ShouldRun(jobId, state)`), and let `AgentState` take an injectable persistence sink so tests can use an in-memory one. **This is a runtime change and needs approval.** |
| **Portal DB-free tests** | `portal/tests/run_page.php` requires `config.php` and a live `db()`. | A test config + a sqlite/in-memory shim, or a repository seam over `db()`. Substantial. |
| **Agent polling-continuity under RT failure** | Provable only by inspection today (`Worker.cs:312-324`, `:178`). | A seam that lets a test drive `MainLoop` with a stubbed RT client. |

### 5.3 Security gaps

| # | Gap | Severity |
|---|---|---|
| S1 | **The agent MSI and service EXE are completely unsigned.** No `signtool`, no certificate, no timestamping anywhere in `agent/**`. Windows shows unknown-publisher warnings; WDAC/AppLocker environments will refuse it; nothing binds the installer to 8 West IT. **This is the hard gate on wider rollout.** | **Blocking** |
| S2 | **The agent bearer token and the RustDesk device password are stored in plaintext** in `C:\ProgramData\8WestIT\Agent\state.json`, with no DPAPI and no explicit ACL hardening. | **High** |
| S3 | The enrollment key is stored plaintext in `HKLM\SOFTWARE\8WestIT\Agent\EnrollKey` with default ACLs. | Medium |
| S4 | No CI ⇒ **no automated secret scanning** on a **public** repository. The new `tests/repo/repo_hygiene.test.js` guard only helps if someone runs it. | **High** |
| S5 | Kill-switch state in production is unknown (U5). Each `enabled` flag is an unreviewed surface. | Medium |

### 5.4 Defects found in this sprint's own guards — 2026-07-12 (test/doc-only, FIXED)

The Phase 1A guards were audited adversarially before the PR was opened. **The secret guard did not work.**
It was matching nothing and passing every run, which is the worst possible failure mode for a security
control: it manufactured confidence. All four defects were in **test and documentation files only**, so
they were fixable inside the Phase 1A contract. No runtime source was touched.

| # | Defect | Why it mattered | Fix |
|---|---|---|---|
| G1 | **The secret guard could not see a real credential.** `config.php` is a PHP array, so its keys are *quoted* — `'service_secret' => '<64 hex>'`. The pattern stepped from the keyword to the separator with `\s*`, which cannot cross the closing `'`. Separately, every secret name here is snake_case, and `\bsecret\b` **cannot** match inside `service_secret` (`_` is a word character, so there is no boundary). And `pass` — the actual DB-password key — was not in the keyword list. | A document containing the **entire live credential set** (DB password, `app_secret`, `service_secret`, RustDesk relay key, AI `api_key`) scanned **clean**. On a public repo. | Quoted-key-tolerant patterns, leading `\b` removed, `pass` added, plus a placeholder allowlist so samples (`CHANGE_ME_64_HEX`) still pass. Locked in by a **guard self-test** asserting the 7 real credential shapes are caught and 9 legitimate placeholder/prose/code lines are not. |
| G2 | **The documented command never ran the guard.** `CLAUDE.md` said `node --test tests/repo/`. On Node 26 that fails `MODULE_NOT_FOUND` and reports `pass 0 / fail 1` — easy to misread as a clean suite. | The guard was, as documented, **never executing.** | `CLAUDE.md` now documents `node --test "tests/repo/*.test.js"` (glob, quoted) and states explicitly why the directory form is wrong. |
| G3 | **`changedFiles()` was blind to unstaged edits.** It unioned committed + staged + untracked, omitting plain `git diff --name-only`. | A secret pasted into a tracked file passed the guard right up until the moment it was committed. | Unstaged tracked modifications added to the change set. |
| G4 | **The doc guards did not scan four active docs.** `activeDocs()` covered `CLAUDE.md`, `README.md`, `DEPLOYMENT.md`, `docs/**` only — so `realtime/PHASE1-SPEC.md`, `realtime/PROTOCOL.md`, `realtime/backend/README.md` and `relay/README.md` were never opened, while the assertion name promised "active documentation". They were clean, so the gap stayed invisible. | The stale-path guarantee silently did not apply to them. | Those four added, plus a **coverage self-test** that fails if any tracked, non-archived `.md` is not scanned. |

G1 in particular means **this branch should not be read as having established secret protection before
2026-07-12** — it had only established the *appearance* of it. It is now genuinely enforced, and the
self-tests fail loudly if it regresses. S4 still stands: **there is no CI, so the guard runs only when a
human runs it.**

---

## 6. Recommended next sprint — **NOT APPROVED, for Mary and Frankie to decide**

The evidence points at **protocol conformance, compatibility, fallback verification, and operational
hardening** — not new features, and explicitly **not** replacing polling. Polling is the correctness floor
(`realtime/PROTOCOL.md`); every real-time feature is designed to degrade to it. **Do not propose replacing it.**

**Confirmed from evidence.** The highest-value work is making the existing guarantees *provable* and the
rollout *safe*, because the two things blocking customer rollout are (a) an unsigned agent and (b) an untested
no-double-execution guarantee — neither of which is a feature gap.

Proposed order:

| # | Work | Why now | Scope |
|---|---|---|---|
| **1** | **Stand up CI** (`.github/workflows`): run `node --test` for the RT suite + the repo guards, and build/run the agent harness. | Cheapest, highest leverage. It makes every other guarantee enforceable instead of aspirational. Unblocks the Authenticode gate's R26. | Test/CI only — **no runtime change** |
| **2** | **Add the missing test seam for RT-vs-poll dedupe (T2/S-critical)**, then test it exhaustively. | The single most dangerous untested behavior in the product. A duplicate destructive job (patch install, reboot, script) on a customer endpoint is a real incident. | **Runtime change — needs approval** |
| **3** | **Fix the 10 stale runtime path comments** (§3) and widen the doc-path guard repo-wide. | Comment-only; removes the last copies of the wrong deploy path. | Runtime files, comment-only |
| **4** | **Resolve the RT deployment unknowns** (U1–U4) from read-only output Frankie supplies, and complete the deployment record. | Nobody can safely redeploy or roll back `milepost-rt` today — the documented checkout path and proxy are contradictory. | Documentation |
| **5** | **Close the Mission Control read contract** (§4). | An existing read-only consumer is coupled to a schema Milepost is free to change blind. | Documentation + a supplied artifact |
| **6** | **Authenticode signing** — decide §4 of the gate doc, then implement. | Hard blocker on every customer endpoint. Long lead time (EV validation takes days-to-weeks) — **start the decision now even if implementation is later.** | Build/release — **needs approval + budget** |
| **7** | **Harden endpoint secret storage** (S2/S3): DPAPI or an ACL-restricted store for `state.json`. | Plaintext bearer token + remote-access password on disk. | **Runtime change — needs approval** |
| **8** | **Portal DB-free test target** (T3). | The portal is the source of truth and has no runnable coverage. | Test infrastructure |

**Do not, in the next sprint:** replace or weaken polling; flip any kill-switch as a side effect; add
technicians or customer logins (blocked by the identity decision's staged plan); or widen agent rollout before
signing.

---

## 7. Decisions Mary and Frankie must make before runtime development resumes

1. **Approve (or reject) the runtime test seam** for the agent's no-double-execution guarantee (§6 #2). Without
   it, the guarantee stays untestable — permanently.
2. **Authenticode: OV vs EV, CA, key custody, budget, timeline** (gate doc §4). This has the longest lead time
   of anything on the list.
3. **Supply the Mission Control contract artifacts** (§4) — or explicitly accept the risk of changing a schema
   an unseen consumer depends on.
4. **Supply the read-only RT host facts** (U1–U4), or accept that `milepost-rt` currently has no reliable,
   verified redeploy/rollback procedure.
5. **Decide what happens to the 7 uncommitted runtime UX files** left dirty in the working tree (see the
   current-state doc §2.1) — they are not part of this PR.
6. **Confirm the two 2026-07-07 decision records** (`MILEPOST_STOPPING_POINT…`, `MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE`)
   should be committed to the repo. This PR commits them, because they are the source of the founder-approved
   paths. Say the word and they come out.
7. **Endpoint secret storage** (S2): accept the current plaintext-on-disk risk, or schedule the hardening.
8. ~~**Supply the actual vhost DocumentRoot** (U10).~~ **DONE — measured 2026-07-17 from the live PHP SAPI:
   `public_html/8westit/webapp/portal/public` (§2.1). No founder artifact is needed.** The *terminology* is fixed — production portal path,
   installer directory, and repository public web directory are now three clearly distinct things in every
   active document. What remains is a **fact only Frankie can supply**: is the live vhost DocumentRoot for
   `support.8westit.com` set to `…/webapp/portal`, or `…/webapp/portal/public`? If the former, `lib/`,
   `config/` and `db/` are inside the web root, protected only by `.htaccess` — recoverable, but it should be
   a decision rather than an accident. **No server was inspected and nothing was guessed.** A read-only
   directory listing or the cPanel vhost config settles it.
9. **Stand up CI** (T1/S4). The secret guard was broken from the day it was written and nobody could have
   known, because nothing ran it (§5.4, G1–G2). It is fixed and self-testing now, but a guard that depends on
   a human remembering to run it will eventually go stale again. This is the single highest-leverage item on
   this list.
