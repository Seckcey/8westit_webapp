# NEXT — Milepost work queue

**What this file is:** the short list of what is left to build, in the order it makes sense to do it,
so you can open one file and decide what to tackle. Each item says what it is in plain language, how
big it is, and whether it is already approved.

**What this file is NOT:** a status record. What is deployed, what is live, and what is proven lives
in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md), which is authoritative.
Keeping a second status ledger is how the recorded production SHA fell two deploys behind the
running server on 2026-08-08 — so this file deliberately does not repeat status.

**Maintenance:** updated as part of the same PR whenever a slice lands. Last updated 2026-08-09
(T-3 auth + claims).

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
| T-3 auth + claims | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #285 merged as `a87a838`; audit `31329626163` `AUDIT OK`, deploy `31329849825` `DEPLOY OK`, verified by executing the new login resolver live; the live ewid issuer confirmed `8west:tenant` = `8west` the same day): the `8west:tenant` slug claim resolves against the `tenants` registry with a seven-reason fail-closed deny vocabulary; SSO provisioning stamps the resolved tenant; login/reset/rehydrate run through the pinned resolver registry (`tenant_resolve_by`, guard: `tests/repo/tenancy_resolvers.test.js`, proven non-vacuous); all 18 blocker-1 catches re-throw; ledgers seam 16/76 → 13/60, writes 16/24 → 3/3 (the third survivor is the script_save guard collision below). Record: [`docs/PHASE_7_T3_AUTH_AND_CLAIMS.md`](docs/PHASE_7_T3_AUTH_AND_CLAIMS.md) |
| T-4 enrollment/installer scoping | not started |
| T-5 real-time routing | not started |
| T-6 tenant lifecycle + billing | not started |
| T-SR security review + leak drills | not started, blocks any second real MSP |

**13 files are still on the migration ledger** (`tests/repo/tenancy_seam.test.js`, 60 raw calls
after T-3 cleared auth.php, password_reset.php and setup.php): cron, service endpoints, the two
installer pages (T-4), and the libraries cron shares. The write-guard ledger
(`tests/repo/tenancy_write_scoping.test.js`) is down to **2 files / 2 INSERTs**, both blocked on
lineage-derived tenants (below).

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
> fail-closed direction and the state the founder ruling says must not exist — but `api/enroll.php`
> copies the enrollment key's `client_id` straight onto the new agent, so **a key with no customer
> mints a machine that is invisible.** Production has **one such enrollment key** (of 42) and zero
> such machines. **Assign that key a customer** and the risk is gone. The durable fix — enrollment
> refusing a customer-less key outright — belongs with T-4 (enrollment scoping) and is deliberately
> not smuggled in here.
>
> **Batch 4 landed 2026-08-09, and it corrected a wrong premise.** The ledger claimed all 26 files
> were blocked because "none has a session". That was false for **ten of them** — `ai.php`,
> `automation_rollup.php`, `client_dashboard.php`, `compliance.php`, `policy_admin.php`,
> `script_catalog.php`, `software.php`, `tools.php`, `westy.php`, `work_queue.php` are reached only
> from logged-in pages. Their 20 calls needed no schema and no binding. Ledger: **26/96 → 16/76**.
> **T-2 removes none of the remaining 16** — nothing left on it is blocked by a missing column.

**Two specific things must happen before the REMAINING libraries migrate** (the third — the
blocker-1 re-throws in `policy.php`, `patch.php`, `alerts.php`, `svc_notify.php` and
`script_signal.php` — was **cleared by T-3 on 2026-08-09**: all 18 tolerant catches now re-throw
`TenantScopeMissing|TenantNotScoped` first, including the two files with documented never-throw
contracts, which now name the tenancy refusal as their one deliberate exception):
1. The cron per-tenant loop cannot land as designed: cron's driving reads are unscoped, so binding
   narrows nothing while stamping every scoped write with the bound tenant. Alert recipients also
   come from global config, and four cached statics would serve one tenant's answer to the next.
   **Worse than recorded:** a `global`-scope automation matches ANY agent, so under the loop one
   tenant's automation would create a real SYSTEM-privilege job on another tenant's device.
2. **Five** of six `api/svc/*` endpoints take `agent_id` from the request (not four — `job_requeue.php`
   does too) and cannot be bound until the service channel carries a tenant claim. `verify_agent.php`
   was recorded as bound on 2026-08-08; it was not. `job_create.php` and `agent_policy.php` have no
   caller anywhere in this repository.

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

- **Wider agent rollout** is gated CLOSED. Signing and immutable delivery are both in place, but the
  open decisions in [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md)
  §4 have not been made. Until then, only dogfood and canary endpoints may run the agent — which
  independently limits multi-tenancy: a second MSP's machines cannot be enrolled regardless. Both
  doors have to open before Milepost can be sold as MSP-ready.
- **A stale repository guard.** `tests/repo/phase4_readiness_audit.test.js` forbids editing four
  client-dashboard files on the premise that they exist only on a branch. They were merged long ago,
  so the guard now permanently blocks editing live production code — the exact failure it was written
  to prevent. Retire it or re-scope it; deliberately left rather than decided unilaterally.
- **A second guard collision, found by T-3 (2026-08-09).** `script_save()`'s INSERT must carry
  `tenant_id` under ruling R2, but the function sits inside Phase 4A.2's `ENGINE_FROZEN` hash pin,
  and the Phase 4A.4 meta-guard pins `ENGINE_FROZEN` itself byte-identical to origin/main — so ANY
  re-pin structurally fails PR CI, making the R2 stamp impossible to land through the normal path.
  T-3 stamped it, hit the meta-guard, and deliberately reverted rather than edit a safety guard
  unilaterally; the site stays honestly on the write ledger (3/3). Needs a ruling on how
  `ENGINE_FROZEN` may ever be amended (the same shape as the stale-guard item above).
- **`users.suite_subject` has no migration receipt.** The column exists in production and no record
  of how or when it was applied was found. Needs confirming and backfilling into the record.
- **Two agent kill-switches** were turned on during Phase 6 (`vuln`, `compliance`) and remain the only
  recent switch changes; everything else stays default-off until separately decided.

---

## Wake-on-LAN — a note so nobody re-investigates it

Wake-on-LAN packets now reach the wire correctly: the sending agent reports
`WoL packet sent … (2 broadcasts)`, and machines that previously could not even be targeted now
resolve a sender. The machines at RPM still do not wake, because **Wake-on-LAN was never enabled in
their BIOS** — a per-machine, one-time setup (firmware wake-on-LAN, the NIC's magic-packet setting,
Windows Fast Startup off, wired connection). That is outside Milepost. Fix #2 above exists so the
portal says so instead of implying success.
