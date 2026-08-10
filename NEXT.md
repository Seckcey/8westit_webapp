# NEXT — Milepost work queue

**What this file is:** the short list of what is left to build, in the order it makes sense to do it,
so you can open one file and decide what to tackle. Each item says what it is in plain language, how
big it is, and whether it is already approved.

**What this file is NOT:** a status record. What is deployed, what is live, and what is proven lives
in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md), which is authoritative.
Keeping a second status ledger is how the recorded production SHA fell two deploys behind the
running server on 2026-08-08 — so this file deliberately does not repeat status.

**Maintenance:** updated as part of the same PR whenever a slice lands. Last updated 2026-08-10
(Phase 7 endgame: Slice A deployed; Slice B deployed — seam ledger CLOSED 0/0, cron per-tenant
loop live, plus its require-chain hotfix; Slice C — T-6 lifecycle + the sixth pinned migration;
**T-7 deployed — the seam now FILTERS, proven byte-identical on live production data**;
**T-SR: drill run 1 → NO-GO (2 leaks); remediation round 1; an adversarial sweep found 7 more;
remediation round 2; drill re-run → GO on 70 live probes — see the T-SR row**).

> **Note (2026-08-08):** scheduled automation **is** running in production — 6 approved schedules dispatching ~90 jobs/day across the fleet since 2026-07-30, all properly approved. The roadmap said otherwise until today. See the automation record-correction section in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md).

---

## Approved and ready to start

### T-0 — Multi-tenancy decisions and threat model — **DONE 2026-08-08**
All four questions are answered and founder-approved. Written up in
[`docs/PHASE_7_T0_TENANCY_DECISIONS.md`](docs/PHASE_7_T0_TENANCY_DECISIONS.md): what a tenant is,
who logs in (technicians belong to one MSP; 8 West maintenance is break-glass, never standing), the
classification of all 35 tables, the community script library design, the enforcement design T-1 must
implement, and a ten-item threat model. **T-1 is unblocked.**

### Where multi-tenancy actually stands (2026-08-09)

**Done:** T-0 (all four decisions), T-1 (the scoping seam), 26 session-authed pages migrated onto it,
`tenant_bind()`/`tenant_scope()`, six agent endpoints binding from the authenticated device, and
email as the login identity (migration applied to production 2026-08-09, unique index live).

**Not done — this is the larger half.** The rollout plan has eight slices; two are finished.

| Slice | State |
|---|---|
| T-0 decisions | done |
| T-1 scoping seam | done (stage-2 batch 4, 2026-08-09: ledger 26/96 → 16/76) |
| **T-2 schema** | **done — APPLIED TO PRODUCTION 2026-08-09** by the protected mechanism (founder-authorized "apply T-2"; audit `31322244229`, deploy `31322321050`, verified DB backup first, migration receipt `verification: ok`, sixteen-table `schema_ok`, login verified live on the new schema). The `tenants` registry exists with the 8 West house tenant; every scoped table carries `tenant_id`; all rows resolve to tenant 1. |
| T-3 auth + claims | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #285 merged as `a87a838`; audit `31329626163` `AUDIT OK`, deploy `31329849825` `DEPLOY OK`, verified by executing the new login resolver live; the live ewid issuer confirmed `8west:tenant` = `8west` the same day): the `8west:tenant` slug claim resolves against the `tenants` registry with a seven-reason fail-closed deny vocabulary; SSO provisioning stamps the resolved tenant; login/reset/rehydrate run through the pinned resolver registry (`tenant_resolve_by`, guard: `tests/repo/tenancy_resolvers.test.js`, proven non-vacuous); all 18 blocker-1 catches re-throw; ledgers seam 16/76 → 13/60, writes 16/24 → 2/2 (the script_save guard collision was founder-ruled and resolved the same day — doc §5). Record: [`docs/PHASE_7_T3_AUTH_AND_CLAIMS.md`](docs/PHASE_7_T3_AUTH_AND_CLAIMS.md) |
| T-4 enrollment/installer scoping | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #289 merged as `927d329`; audit `31333094533` `AUDIT OK`, deploy `31333124959` `DEPLOY OK`, both new refusal paths executed live): an enrolling device's tenant derives key → client → tenant through two new pinned resolvers; enrollment refuses client-less keys, unresolvable/non-active tenants, and cross-tenant re-enrolls (audited reasons; generic outward response); the agents INSERT is stamped and every enrollment write runs bound; key creation requires a client; both installer pages join the closed world (seam ledger 13/60 → 11/56). Record: [`docs/PHASE_7_T4_ENROLLMENT_SCOPING.md`](docs/PHASE_7_T4_ENROLLMENT_SCOPING.md) |
| T-5 real-time + svc-channel scoping | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #291 merged as `463aee1`; audit `31337747385` `AUDIT OK`, deploy `31337804458` `DEPLOY OK`; verified by execution — claim-less telemetry from the old RT container flowed through the new gate within seconds, edited endpoints answered clean refusals, zero tenancy refusals or fatals logged): the service channel carries a cross-checked tenant claim (blocker 3 CLOSED — all six `api/svc/*` endpoints derive from the portal's own agents row via `mp_svc_tenant_gate` and bind/scope before writes; `verify_agent` asserts the tenant the backend echoes); the RT backend routes tenant-aware (dispatch refuses a mismatched connection, presence honours a tenant filter, snapshots/results/requeues carry the claim — all optional-field compatible with the old container, claim-less traffic tolerated while mode is `'single'` and refused in pool); both lineage-blocked outbox INSERTs are stamped from **alert → agents.tenant_id** (write ledger **0/0 — closed**); `tenant_of_agent()`'s pool branch is real (row-owner per R3). Guard: `tests/repo/tenancy_svc_claims.test.js`. Record: [`docs/PHASE_7_T5_REALTIME_AND_SVC_SCOPING.md`](docs/PHASE_7_T5_REALTIME_AND_SVC_SCOPING.md). ✅ **RT container redeployed 2026-08-09 (~22:07Z, founder-executed, portal-first order held)** — verified by execution: both networks re-attached, 4 agents back in 2 s, and the wrong-tenant presence probe reads offline while the right tenant reads online (only the T-5 code does that); record §0.6 of the deployment record, which also corrects the box's update procedure (no git checkout there — updates go by scp + compose rebuild). **The query-signing tail landed 2026-08-09** (PR #294, deployed): `rt_call()` signs the query-aware base again and `serviceSign.js` verifies ONLY that base. The follow-up full-`src/` container rebuild (record §0.6 M18 — the earlier five-file update had left the box verifying path-only) ran and was **verified 2026-08-09 ~23:51Z**: query-aware 200 / path-only 401 / tampered-query 401, tenant asymmetry intact, both networks attached, zero errors. The presence tenant filter and `agent_ids` are HMAC-protected end-to-end. |
| T-6 tenant lifecycle + billing | **lifecycle DONE (endgame Slice C, 2026-08-10)** — `tenants.php` (create/rename/suspend/reactivate/close-with-RESTRICT, house-tenant protections, per-tenant alert recipients), the pinned suspension closed-list (`tests/repo/tenancy_suspension.test.js`; svc + heartbeat refuse in pool / tolerate in single — the plan's flagged decision, decided lean and recorded for Frank in the doc §2), and the `tenant_settings` migration as the SIXTH protected-catalog entry. Record: [`docs/PHASE_7_T6_TENANT_LIFECYCLE.md`](docs/PHASE_7_T6_TENANT_LIFECYCLE.md). **Billing deliberately deferred** (meaningless before a second real MSP). |
| **T-7 predicate injection** | **DONE — DEPLOYED TO PRODUCTION 2026-08-10** (PR #305 merged as `dfa18d8`; audit `31360238989` `AUDIT OK`, deploy `31360347768` `DEPLOY OK`). The seam now FILTERS, and it does so **without rewriting SQL**: a central rewriter subtly wrong about OR precedence/aliases/UNION fails OPEN, so instead the predicate is EXPLICIT at every call site and `tenant_prepare()` REFUSES any scoped statement missing one (`TenantPredicateMissing`), before the driver. Enforced three ways: runtime seam, a build-time mirror parsing its vocabulary out of the seam source ([`tests/repo/tenancy_predicates.test.js`](tests/repo/tenancy_predicates.test.js)), and the first EXECUTED two-tenant suite in this repo's history ([`portal/tests/tenancy_db_test.php`](portal/tests/tenancy_db_test.php)) against a digest-pinned MySQL 8.0.46 in CI — including a live demonstration that the naive `AND tenant_id=?` append leaks. Pre-flight findings #2–#8 all closed. **Byte-identical proven, not assumed:** a differential probe compared every changed read against its pre-T-7 form on live production data at the same instant — 11/11 identical, 0 divergent. Record: [`docs/PHASE_7_T7_PREDICATE_INJECTION.md`](docs/PHASE_7_T7_PREDICATE_INJECTION.md) |
| T-SR security review + leak drills | **GO 2026-08-10**, after two remediation rounds and **nine** fixed cross-tenant defects. Drill run 1 → **NO-GO** on two: cross-tenant **alert mutation** (`alert_ack()`/`alert_manual_resolve()` had no lineage predicate — tenant 2 acked *and* resolved tenant 1's alert) and a cross-tenant **read** (the `automation.php` scope-picker emitted every tenant's sites/groups/agents). Round 1 fixed those plus four same-class leads, and the re-run was clean on 54 probes. **An adversarial five-lens sweep then found SEVEN MORE** reachable defects that the §5 checklist never covered — worst was the **global policy etag fan-out**: `policy_agents_for_scope('global')` + `refresh_agent_policy_etag()` were both unpredicated, so any tenant assigning an ordinary "Everyone (global)" policy **rewrote `agents.policy_etag` across every other tenant's whole fleet**. Also: `ld_cred_add()` planting a credential under a foreign client; `network.php`'s posted `client_id` feeding three unscoped reads; `agent.php` reassigning a device into a foreign client (splitting `tenant_id` from `client_id`); `alert_rule_save()`'s scope oracle (the twin of the mw_save one round 1 fixed); `policies.php` group_delete; and the orphan enrollment key exposing `key_value` to every tenant. All seven fixed. **Final evidence:** **70 live probes** (54 + 16) with feature-intact controls, **49/49** public pages clean against 32 sentinels, **8/8** deep links 404-foreign/200-own, guards **66/66**, executed DB suite **60/60** including **five red-green proofs** that the pre-fix shapes really did leak. Byte-identical on single-tenant production by schema invariant. Full record: [`docs/PHASE_7_TSR_DRILL_PLAN.md`](docs/PHASE_7_TSR_DRILL_PLAN.md) §11 — **§11.7 is the part to read**: both drill rounds passed their own checklist while real defects sat outside it, and every one of the nine was on an **inheriting table**, which is the case for the PR-2 re-baseline. **Open for the founder before a second real MSP:** (a) acknowledge the §8 residual architectural risks; (b) decide the `enroll-keys.php` `require_login()` vs `require_admin()` access question (within-tenant, deliberately not bundled). |

### Follow-ups T-7 deliberately did NOT bundle (recorded 2026-08-10)

An adversarial five-lens audit of the T-7 slice adjudicated 21 candidate findings — **7 confirmed,
14 refuted**. **No cross-tenant leak was found**: every surviving defect is fail-closed or
diagnostic-only. One was a genuine blocker and was fixed before merge (below). The rest are here
rather than in the slice, on purpose.

- **The blocker, fixed in the slice (do not re-report).** T-5 made the RT tenant filter
  optional-and-additive; T-7 hardened it to strict agreement, which **inverted the cost of omitting
  the argument** — an unfiltered presence read now reads OFFLINE rather than unfiltered.
  `portal/cron/isolation_watch.php` probed `rt_agent_online($aid)` with no tenant, so the Phase 6.1c
  isolation probe could never have reported ANSWERED: every latched critical
  `isolated_device_silent` alert would have carried "no answer (agent dark)" for a live device. No
  alert lost — the *diagnosis* lost, on a containment alert. Fixed with the device's lineage tenant
  and pinned by a new guard in `tests/repo/tenancy_svc_claims.test.js` that fails the build if any
  `rt_agent_online`/`rt_presence` caller omits its tenant.
- **Seam-refusal carve-out sweep, round 2** (~12 sites: `script_catalog.php`, `scripts.php:182`,
  `automation_approval.php:613/:780`, `tools.php:294`, `policies.php:227`, `users.php:11`,
  `policy_preview.php:115`, `westy.php:639`, `agent_timeline.php`). Three CONFIRMED ones were fixed
  in the slice (`alerts_data`, `patches_data`, `palette_data`); the rest are unverified leads. Each
  is a one-line `catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }` before the tolerant
  catch. All fail-closed and invisible at one tenant. Own slice, so each is read before it is edited.
- **Per-tenant cron error isolation** (`script_dispatch.php`, `automation_run.php`, and pre-existing
  in `svc_dispatch.php`, `alerts_dispatch.php`). The per-tenant loop sits in one outer `try`, so at
  tenant ≥2 a persistent tenant-local fault starves every later tenant. Byte-identical at one
  tenant. Deliberately not bundled: two of the four are pre-existing on `main`, so fixing two buys
  no coherence — do all four together.
- **NULL-tenant built-in import semantics** (`script_catalog.php`) → **PR-2 re-baseline.** The
  import name-matches NULL-tenant product rows but its `tenant_id=?` UPDATE can never touch them, so
  a match would report "updated" and audit it while changing nothing. The right fix is copy-on-import
  (a CREATE of a tenant-owned copy), which is a design decision, not a predicate. Zero NULL-tenant
  script rows exist in production, so it is inert.
- **Shared-catalogue writes** (`tool_set_enabled`). Both production `tool_actions` rows are
  NULL-tenant built-ins, so the catalogue predicate is *required* — a strict one would make Governed
  Quick Actions permanently un-toggleable. The cost is real and now documented in the code: at tenant
  2 either admin toggling a built-in changes it for both. Needs per-tenant enablement (schema), not a
  predicate.
- **The inheriting-table re-baseline (PR 2)** still stands: `agents`, `jobs`, `alerts`, `audit_log`,
  `inventory` and the metric tables remain outside the closed world, scoped by explicit joins at
  their read sites. It also retires the last two variable-SQL ledger entries (`lib/jobs.php`,
  `lib/lan.php`).

**BOTH tenancy ledgers are CLOSED.** The seam ledger (`tests/repo/tenancy_seam.test.js`) reached
**0 files / 0 raw calls** with the endgame Slice B (2026-08-09): the cron per-tenant loop landed —
six drivers iterate `mp_active_tenants()` inside `tenant_scope()`, driving reads are
tenant-bounded, the five per-request caches are keyed by (tenant, agent), and recipients resolve
per tenant (house tenant = config, byte-identical; others = `tenant_settings`, in-app-only until
T-6 stores addresses). Suspension semantics pinned: a non-active tenant gets NO cron work. Record:
[`docs/PHASE_7_SLICE_B_CRON_TENANT_LOOP.md`](docs/PHASE_7_SLICE_B_CRON_TENANT_LOOP.md). The
write-guard ledger (`tests/repo/tenancy_write_scoping.test.js`) has been **CLOSED at 0 files /
0 INSERTs** since T-5. A new raw scoped call or unstamped scoped INSERT anywhere fails the build.

> **Device-ownership hardening landed 2026-08-09 (founder-approved).** Ten operator-facing pages
> decided entitlement on *"does this device exist"* rather than *"is this device mine"*, taking the
> machine id straight from the request: the isolate/lift action, remote access, the live terminal,
> job output, the timeline, live status, metric history, policy preview, LAN scan dispatch and group
> membership. Under one tenant that was harmless; under two, an admin at one MSP could have isolated
> — or lifted containment on, mid-incident — another MSP's machine, which is more cross-tenant power
> than the deliberate break-glass grant allows anyone. All ten now resolve the device through the
> seam via `clients`, so T-2's tenant predicate lands with no further edit. **Zero behaviour change
> today** — production has no machine without a customer (measured). The two `api/svc/*` endpoints
> with the same shape are deliberately untouched: they are blocker 3 below.
>
> ⚠️ **One operational follow-up this creates.** The join is an INNER join, so a machine with **no
> customer** now answers 404 on those pages instead of being visible to everyone. That is the correct
> fail-closed direction and the state the founder ruling says must not exist. **The durable fix
> LANDED with T-4 (2026-08-09): enrollment now refuses a customer-less key outright, and new keys
> cannot be created without a client.** What remains is the operator step: production still holds
> **one client-less enrollment key** (of 42, zero machines ever minted from it) — after the T-4
> deploy it is refused at enrollment until Frank assigns it a client (or retires it) on the
> Enrollment Keys page, where it now shows "no client — enrollment refused".
>
> **Batch 4 landed 2026-08-09, and it corrected a wrong premise.** The ledger claimed all 26 files
> were blocked because "none has a session". That was false for **ten of them** — `ai.php`,
> `automation_rollup.php`, `client_dashboard.php`, `compliance.php`, `policy_admin.php`,
> `script_catalog.php`, `software.php`, `tools.php`, `westy.php`, `work_queue.php` are reached only
> from logged-in pages. Their 20 calls needed no schema and no binding. Ledger: **26/96 → 16/76**.
> **T-2 removes none of the remaining 16** — nothing left on it is blocked by a missing column.

**All three blockers are cleared** (blocker 1 — the re-throws — by T-3; blocker 3 — the
service-channel tenant claim — by T-5; blocker 2 — the cron per-tenant loop — by the endgame
Slice B on 2026-08-09, which closed the `global`-scope hazard structurally: matching runs inside
the per-tenant scope over tenant-bounded reads, so one tenant's automation can never see another
tenant's alert or device. The T-SR drill still proves it adversarially before any second MSP).

(Resolved 2026-08-09: the T-5 §8 founder question on `job_create.php` / `agent_policy.php` was
decided — **retire both** — and executed the same day: both caller-less endpoints are deleted,
`tests/repo/tenancy_svc_claims.test.js` pins their absence, and the four live endpoints kept their
gates byte-identical.)

### ~~Remove `svc_auth.php`'s path-only signature tolerance~~ — **DONE, Phase 7 endgame Slice A (2026-08-09)**
Shipped: the portal verifier is now as strict as the backend's (`if (!$ok && $query !== '')`
fallback removed). Deploy record lives in the roadmap.

> **Stale-premise correction (2026-08-09, endgame session):** this queue and the endgame plan both
> listed "the two deferred LAN fixes" (MAC-based node matching + the honest wake verdict) as still
> queued alongside this slice. They were not — both landed 2026-08-08 in `57f94dd` (hardened
> fail-closed in `d9b6377`) and were deployed the same day. Slice A therefore reduced to the
> svc_auth strictness change alone. Verify with `git log -- portal/lib/lan.php` before believing
> any "deferred LAN fix" claim.

### Community script library — after T-2
Atera-style sharing: a tenant's script stays private unless published, and published scripts are
visible to every tenant to import. Designed in
[`docs/PHASE_7_T0_TENANCY_DECISIONS.md`](docs/PHASE_7_T0_TENANCY_DECISIONS.md) §4. Moderate size —
roughly one Phase 6 slice — because the hard safety work already exists: an imported script is inert
until an operator approves that exact revision, and the 4A.5 risk classification runs on import.
Import **copies**, never links, so a publisher can never edit a script already running in someone
else's fleet. Meaningless before there are two tenants, so it waits for the schema program.

## Larger phases still open

The authoritative priority order is in
[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md). Multi-tenancy (T-0/T-1) pulls
Phase 7 ahead of these, which the founder approved on 2026-08-08.

| Phase | What is still missing |
|---|---|
| **2 — Monitoring & alerting** | Broader sensors (process, event-log, custom metrics), SMS and push channels, richer dependency modelling, NOC assign/mute workflow |
| **3 — Patch & software** | Ring rollout, health-gated promotion, automatic rollback, full compliance reporting, licence management |
| **4 / 4A — Automation** | Controlled activation, complete capability coverage, production evidence. Both master switches are armed with zero approvals, so nothing runs by itself |
| **5 — Remote tools & technician UX** | Remaining background tools, remote-session hardening/recording/audit, mobile app, command palette |
| **8 — Service operations** | Largely unbuilt |
| **9 — AI copilot** | Largely unbuilt; the governed-action scaffolding is groundwork, not the capability |

---

## Gaps carried forward from Phase 6

Named and accepted when Phase 6 closed on 2026-08-06 — open, not forgotten.

- **No disk-encryption signal anywhere.** No BitLocker or FileVault field exists, so nothing can
  evidence encryption for any compliance framework.
- **Three more missing sensors** that Windows already knows: host firewall, local admins, password
  policy. Each is small, and each closes control areas that currently report "not evidenced".
- **No power-state signal.** Milepost cannot tell whether a machine is on battery or mains, so it
  could not confirm its own precondition during the battery-update drill.
- **Macs have no Phase 6 posture coverage at all.**
- **`rw_watch_overflow` has never produced a sample** — the ransomware watcher's overflow path is
  written but has never been exercised.
- **Staged update MSIs are never cleaned up** (finding F7 — roughly 350 MB accumulating per machine).
- **Safe Harbor ticket creation is still unverified from Milepost's side.**

---

## Waiting on a founder decision

Nothing below is blocked on engineering.

- **Name the first client for agent rollout.** The gate is now OPEN (below), but expansion is
  client-by-client: pick the client, and that expansion is approved for that client only.
- **Rename the signing manifest's `gateStatus` field** (small, engineering-led). It still reads
  `CLOSED`, which now looks stale — but it was left untouched **on purpose**: the guard around it is
  named *"no code claims the wider-rollout gate is open"* and is a safety interlock stopping the
  signing pipeline from ever being read as rollout authorization. The fix is a **rename** to
  something unambiguous (e.g. `signingIsNotRolloutAuthorization: true`), never a weakening of the
  negative assertion. Touches `agent/signing/signing-manifest.json`,
  `.github/workflows/sign-release.yml` and two guards.
- **Extend the T-SR §5 drill checklist** before the next run. Both drill rounds passed the existing
  checklist while seven real defects sat outside it; the F1–F7 shapes should become permanent probes.
  Engineering can do this unprompted — it is listed here only because it is a judgement about how
  much drill machinery is worth maintaining. Rationale: drill plan §11.7.

**Decided 2026-08-10 (Frankie) and cleared from this list:**
- **Wider agent rollout — THE GATE IS OPEN**, on the strength of the T-SR GO. **Expansion is
  client-by-client, each client separately approved — this is NOT a blanket unlock.** Authenticode
  signing stays mandatory for every release, and D8 (script signing) stays deferred. The ruling and
  an explicit list of what it does *not* authorize:
  [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md) §4.
- **The T-SR §8 residual architectural risks — ACKNOWLEDGED**, accepted as known risks (not fixed):
  shared built-in `tool_actions`, NULL-tenant script-import semantics, the untenanted RT SQLite
  cache, and the single Safeharbor endpoint/secret. Drill plan §8.
- **`enroll-keys.php` keeps `require_login()`** — no change. A tech retaining access to the page is
  intended behaviour, recorded so a future sweep does not "fix" it. The cross-tenant half (orphan
  keys exposing `key_value` to every tenant) was fixed and is deployed. Drill plan §11.4.


Decided 2026-08-09 (Frankie) and cleared from this list:
- The `ENGINE_FROZEN` freeze-of-the-freeze collision — resolved (T-3 record doc §5).
- The stale `phase4_readiness_audit` guard — found ALREADY retired 2026-08-08 (PR #274); the
  bullet here was outdated, not the guard.
- `users.suite_subject`'s missing migration receipt — reconstructed record placed in the roadmap's
  Phase 1E row beside the 2026-08-02 suite-SSO release it shipped with.
- The two Phase 6 agent kill-switches (`vuln`, `compliance`) — confirmed staying ON; everything
  else remains default-off until separately decided.

---

## Wake-on-LAN — a note so nobody re-investigates it

Wake-on-LAN packets now reach the wire correctly: the sending agent reports
`WoL packet sent … (2 broadcasts)`, and machines that previously could not even be targeted now
resolve a sender. The machines at RPM still do not wake, because **Wake-on-LAN was never enabled in
their BIOS** — a per-machine, one-time setup (firmware wake-on-LAN, the NIC's magic-packet setting,
Windows Fast Startup off, wired connection). That is outside Milepost. Fix #2 above exists so the
portal says so instead of implying success.
