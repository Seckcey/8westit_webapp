# NEXT — Milepost work queue

**What this file is:** the short list of what is left to build, in the order it makes sense to do it,
so you can open one file and decide what to tackle. Each item says what it is in plain language, how
big it is, and whether it is already approved.

**What this file is NOT:** a status record. What is deployed, what is live, and what is proven lives
in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md), which is authoritative.
Keeping a second status ledger is how the recorded production SHA fell two deploys behind the
running server on 2026-08-08 — so this file deliberately does not repeat status.

**Maintenance:** updated as part of the same PR whenever a slice lands. Last updated 2026-08-08.

> **Note (2026-08-08):** scheduled automation **is** running in production — 6 approved schedules dispatching ~90 jobs/day across the fleet since 2026-07-30, all properly approved. The roadmap said otherwise until today. See the automation record-correction section in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md).

---

## Approved and ready to start

### T-0 — Multi-tenancy decisions and threat model — **DONE 2026-08-08**
All four questions are answered and founder-approved. Written up in
[`docs/PHASE_7_T0_TENANCY_DECISIONS.md`](docs/PHASE_7_T0_TENANCY_DECISIONS.md): what a tenant is,
who logs in (technicians belong to one MSP; 8 West maintenance is break-glass, never standing), the
classification of all 35 tables, the community script library design, the enforcement design T-1 must
implement, and a ten-item threat model. **T-1 is unblocked.**

### T-1 — The query scoping seam, with one tenant — **STAGE 1 DONE 2026-08-08**

**Stage 1 shipped:** the seam (`portal/lib/tenancy.php`), tenant resolution for both single and pool
mode, fail-closed refusal, 62 hermetic tests, and a closed-world repository guard with a **migration
ledger**. New violations are blocked from today; the existing debt is frozen and burns down in later
stages.

**The real size, measured rather than estimated:** **30 files, 80 raw SQL references** to
tenant-scoped tables — not the "410 statements across 79 files" the rollout plan estimated (that
figure counted *all* SQL, including tables that inherit tenancy through `agent_id`/`client_id` and
need no change). Twenty of the thirty files hold one or two references each.

**Stage 2 in progress.** Batches 1-3 have landed: **26 session-authed pages** moved onto the seam.
**Ledger: 47 files / 156 calls -> 22 / 80.** Every remaining entry is a cron job, service endpoint,
unauthenticated page, or a library shared by those. The guard fails the build if the ledger and reality
disagree in either direction, so it cannot rot into a permanent allowlist.

**What is left is the harder half, and it is now designed.**
[`docs/PHASE_7_T1_TENANT_BINDING_DESIGN.md`](docs/PHASE_7_T1_TENANT_BINDING_DESIGN.md) covers the 22
remaining files: cron, service endpoints, unauthenticated pages, and login. None has a session, so
the seam correctly refuses them today. The mechanism is `tenant_bind()` — an explicit, local,
never-widening scope the seam accepts.

**Steps 1 and 2 are DONE (2026-08-08):** `tenant_bind()` / `tenant_unbind()` / `tenant_scope()` exist,
and the six bearer-token agent endpoints bind from the authenticated device.

**Step 3 (cron) is STRUCK from T-1 and moved to T-2** — recon proved the loop as designed *creates*
a cross-tenant write rather than preventing one: cron's driving reads are deliberately unscoped, so
binding narrows nothing while stamping every scoped write with the bound tenant. Alert recipients
also come from global config, and four cached statics would serve one tenant's answer to the next.

**Four of the six `api/svc/*` endpoints are deliberately NOT bound** — they take `agent_id` from the
request, and `service_secret` carries no tenant claim, so a bind there would be the appearance of
scoping without the substance.

Remaining: (4) the resolver reads that must find a tenant before one is known, (5) login.

**The login-identity question is RULED (Frankie, 2026-08-08): email is the login identity** — it is
already globally unique, it matches how 8 West ID authenticates, and it is what technicians expect
from other RMMs. That obliges T-2 to make `users.email` required and UNIQUE and to resolve the rows
that lack one. `lib/auth.php` stays on the ledger until then.

#### Original T-1 scope, for reference
**Code. The largest piece of this phase, and the one worth doing first.** Authorised alongside T-0.

There are roughly **410 SQL statements across 79 files**. One missing `WHERE tenant_id = ?` is a
cross-tenant data leak: one MSP sees another's endpoints, the page renders normally, the numbers are
just wrong, and nothing warns you. That is not recoverable by a rollback — once data has been shown
to the wrong tenant, it has been shown.

So the queries do not get hand-scoped. Instead:

- **One seam.** Every read and write against a tenant-scoped table goes through a single helper that
  injects the scope. No page writes raw SQL against those tables.
- **A guard that fails the build** when a tenant-scoped table name appears in SQL outside the seam —
  the same closed-world technique already protecting the ransomware sensor and host isolation, which
  has caught real violations twice.
- **Fail closed.** No resolved tenant means *no rows*, never "all rows". A forgotten scope produces
  an empty screen (loud and obvious) instead of everyone's data (silent and catastrophic).

**Why now, while there is still exactly one tenant:** a mistake today has zero blast radius, because
there is no second tenant's data to leak. That condition will never be true again, and the cost of
building the seam only grows as more queries are written against unscoped tables.

**No schema change in T-1.** The `tenants` table and the `tenant_id` columns are T-2, which is
deliberately NOT approved yet — Phases 2–5 still have unfinished scope that will add tables, and
tables that do not exist yet cannot be ruled on. Stop after T-1 and re-decide.

---

## Small fixes — DONE 2026-08-08

All six shipped together. Kept here briefly as a record of what changed and, in one case, what turned
out not to be broken at all.

| # | Fix | Outcome |
|---|---|---|
| 1 | **Node-to-agent matching by inventory MAC** | Done. A discovered node now links to a managed agent by the agent's own inventory MAC when `agents.local_ip` is blank — which it is on most of the fleet. A MAC claimed by two agents matches neither. |
| 2 | **Wake verification with an honest verdict** | Done. The device page now says *woke* (with how long it took), *waiting*, or *no response* — and the no-response text names the three real suspects: BIOS wake-on-LAN, the NIC magic-packet setting, and Windows Fast Startup. |
| 3 | **Pre-flight installer drift check** | Done. `portal/cron/installer_drift_check.php` compares installers against both their evidence record and the `agent_update` release pin. Read-only by construction. **The cron line is a server-side change and still has to be added.** |
| 4 | **Global schedules queueing PowerShell at Macs** | Done. The scope resolver excludes devices with no execution surface. The 32 jobs already queued at the Mac are untouched — clearing them is a data decision. |
| 5 | **The dead `Low disk → clear temp` automation** | Made visible rather than silently toggled: it targets device 1, which is **archived**, so the page now says "On but reaches no computer". Turning it off is one click and is recommended — that way it gets a proper audit trail. |
| 6 | **"Broken path in the reboot-check script"** | **Not a defect.** Traced job 361: it was an ad-hoc command a human ran on 2026-08-01, not a script and not a schedule. Its backslashes were already missing when it was submitted. 857 of 1,050 job payloads contain backslashes, so nothing in the portal eats them. Nothing to fix. |

### Pre-flight installer drift check — what it is

A check that runs on a schedule and asks one question: **do the installer files on the server still
match the evidence file that describes them?**

That question is the entire RPM incident. The installer MSIs were replaced on 6 August and the
evidence file that vouches for them was not regenerated, so the server refused **every** agent
installation for about 37 hours. Nobody found out until an install failed in front of a client, and
the error said only `unauthorized`, which reads like a broken PC.

Nothing was watching, because the installers directory sits outside the deployment workflow — the
deploy ships application code only, so those files are placed by hand and can drift apart silently.

The fix is small: compare the two on a timer, and raise an ordinary Milepost alert when they
disagree. It changes nothing about how installs work. It only makes the breakage loud instead of
silent, and turns 37 hours into minutes.

---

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
