# Phase 1A — Gaps, Unknowns, and the Recommended Next Sprint

**Produced:** 2026-07-12, Phase 1A documentation-and-test-only sprint. Baseline commit `5a468f5`.
**Status of the recommendation in §6: NOT APPROVED. It is a proposal for Mary and Frankie.**

---

## 1. Contradictions resolved by this sprint

| # | Contradiction | Resolution | Enforced by |
|---|---|---|---|
| 1 | **Portal docroot / installer directory.** 13 repository files stated the old layout (`public_html/8westit/webapp`, `public_html/8westit/installers/`), contradicting the founder-approved paths. <!-- allow-stale-path --> | Founder decision applied. Active docs corrected. | `tests/repo/docs_paths.test.js` |
| 2 | **Phase 1 status.** `CLAUDE.md` asserted Phase 1 was "DONE and LIVE" — which invites unrestricted rollout of an unsigned agent. | Replaced with the official wording everywhere. | `tests/repo/docs_status.test.js` <!-- allow-status-phrase --> |
| 3 | **Status narrative mixed into active instructions.** ~200 lines of "BUILT / DEPLOYED / LIVE" claims sat in `CLAUDE.md` and were being read as current truth. | Split: `CLAUDE.md` = permanent rules only; history moved to `docs/archive/`, loudly marked stale. | `tests/repo/docs_status.test.js` (archive must self-label) |
| 4 | **Agent version.** Claimed 1.6.0. | **Confirmed** in all three source locations (csproj, Product.wxs, Worker fallback). | — |
| 5 | **Commit `5a468f5`.** Claimed to contain the RustDesk credential repair. | **Confirmed.** Not recreated. | — |
| 6 | **Assertion count.** History claimed "95 agent assertions". | Actual count is **96**. Corrected in the archive. | — |

---

## 2. Unresolved unknowns (deliberately NOT guessed)

| # | Unknown | Why it stayed unknown | Exact sanitized artifact that would resolve it |
|---|---|---|---|
| U1 | Is `milepost-rt` actually running? | Probing production is forbidden; polling masks a dead backend, so silence is not evidence. | `docker ps --filter name=milepost-rt` |
| U2 | RT host identity, IP, checkout path, reverse proxy | **No RT-host IP exists anywhere in the repo** (verified). Docs actively conflict: `/opt/milepost` + nginx-proxy vs `/opt/milepost-rt` + Caddy. | `pwd` in the checkout; `docker compose ls`; Frankie stating what else the box runs |
| U3 | Which portal path is live | The founder decision is authoritative as a *decision*; the server was not inspected. | A directory listing of the live docroot |
| U4 | Deployed commit on the RT host | No repo evidence. | `git -C <checkout> rev-parse HEAD` |
| U5 | Which kill-switches are ON in live `config.php` | `config.php` is gitignored and absent (correctly). **Code presence ≠ running feature**, so this materially changes the live attack surface. | A key-only dump of the enabled flags (no values) |
| U6 | Agent versions across the fleet | Requires DB/fleet access. | `SELECT agent_version, COUNT(*) FROM agents GROUP BY 1` |
| U7 | ACLs on `C:\ProgramData\8WestIT\Agent\state.json` (holds the bearer token **and** the RustDesk password in **plaintext**) | No code sets an ACL; OS defaults apply. Real-world permissions unverifiable from source. | `icacls` output from one endpoint |
| U8 | Mission Control's exact read field list | Mission Control may not be inspected, and the artifacts were not supplied. | See §4 |
| U9 | Whether the un-run migrations are MySQL-8-clean | No DB may be created this sprint; MariaDB (the usual local target) does not catch MySQL-8-only errors. | A migration dry-run against a throwaway MySQL 8 |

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
| T4 | The agent harness could not be run here (no .NET SDK on this workstation). Its 96 assertions are unverified in this sprint. | Medium |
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
