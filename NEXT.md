# NEXT — Milepost work queue

> **September 24 IT 365 closeout:** [current stopping point](docs/IT_365_STOPPING_POINT_2026_09_24.md)
> records enabled onboarding, accepted releases and remaining work. Earlier dated
> checkpoints below retain their original evidence; they do not override this activation.

**What this file is:** the short list of what is left to build, in the order it makes sense to do it,
so you can open one file and decide what to tackle. Each item says what it is in plain language, how
big it is, and whether it is already approved.

**What this file is NOT:** a status record. What is deployed, what is live, and what is proven lives
in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md), which is authoritative.
Keeping a second status ledger is how the recorded production SHA fell two deploys behind the
running server on 2026-08-08 — so this file deliberately does not repeat status.

**Maintenance:** updated as part of the same PR whenever a slice lands. Last updated 2026-09-09.
The Home recent-endpoint release and signed-in acceptance are closed; see the
[release record](docs/deployment/HOME_RECENT_ENDPOINTS_RELEASE_2026_09_09.md).
The Westy troubleshooter slices (EncodedCommand job runner, Phase 6.3 diagnostics, Phase 6.4
real-time terminal) shipped in PRs #439/#440 and deployed to production on 2026-09-04 at
`83d10601`, with the same-day diagnostics picker fix (PR #445) deployed at `fad0212` and the
diagnostics follow-up Q&A slice (PR #447, with the 27th protected migration
`westy_diag_followups`) deployed on 2026-09-05 at `e58af58`; the
activation tails recorded in the roadmap are closed. PR #429's shared SNMP
configuration-write lock is also merged and deployed; the
[authoritative roadmap](docs/MILEPOST_PRODUCT_ROADMAP.md) records its release evidence.
The completed sign-in and Customer Service Tools work
must not be rebuilt or replayed.
The RPM-DC1 RustDesk relay repair and agent 1.16.1 restart acceptance are closed in
[`docs/deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md`](docs/deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md).
Phase 7's code, schema, routing, explicit predicates, T-SR remediation, and atomic lifecycle/reclaim
are deployed; the disposable two-tenant drill is GO, and production runs in `tenancy.mode = 'pool'`.
Historical milestones retained here for the queue's safety context are the atomic lifecycle/reclaim release
first shipped at `55d6575987c6e36871aa7e82bc0709cee709331f` (deploy `31460685148`, post-audit
`31460737023`) and the per-tenant cron and metrics containment release at `2d6a5f7`. Signed automatic
provisioning is live as the only supported customer-creation path, with receipt-bound Westy onboarding.
The former one-slug manual admission doorway is retired and must not return. Because non-house ownership
exists, rollback to `single` is forbidden. The authoritative roadmap records the mutable production identity
and runtime gates so this queue does not become a second, stale status ledger. The
readiness/acceptance/rollback contract is
[`docs/PHASE_7_POOL_ACTIVATION_READINESS.md`](docs/PHASE_7_POOL_ACTIVATION_READINESS.md).

> **Note (2026-08-08):** scheduled automation **is** running in production — 6 approved schedules dispatching ~90 jobs/day across the fleet since 2026-07-30, all properly approved. The roadmap said otherwise until today. See the automation record-correction section in [`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md).

---

## Suite placement (w365) — all seven apps live (recorded 2026-09-13)

Frank's direction: every 8 West IT 365 app keeps its own look; what becomes uniform is where the app
drawer (the squares) and the account menu sit — right end of the page header, squares then avatar —
what the drawer lists (the licensed apps from the verified claim), that the account menu shows the
8 West ID name, email and picture, and that every other "All apps" link goes away. The shared piece
is the **w365** package ([`Seckcey/8_west_suite_ui`](https://github.com/Seckcey/8_west_suite_ui),
v0.2.0, manifest `f70a308b…`), vendored per app. Frank ruled on 2026-09-13 that only the seven
8 West IT 365 apps are in scope; Waypoint (the standalone edition, no 8 West ID integration) is out.

Every app is deployed; each repo carries its own release record:

| App | Release | Live since (UTC) | Record |
|---|---|---|---|
| Milepost | `f328e20` (PR #478 placement, PR #489 identity) | 2026-09-13 | [`docs/SHARED_SUITE_UI.md`](docs/SHARED_SUITE_UI.md) |
| 8 West ID | `06854f8` (PR #121) | 2026-09-13 17:12 | `8_west_id/docs/W365_PLACEMENT_RELEASE_2026_09_13.md` |
| Safeharbor | `67ea9e3` (PR #121) | 2026-09-13 17:22 | `8_west_helpdesk/docs/w365-placement-release-2026-09-13.md` |
| Coastmark | `211abca` (PR #85) | 2026-09-13 17:11 | `coastmark/docs/w365-placement-release-2026-09-13.md` |
| Cloudline | `4ee7fa6` (PRs #222, #223) | 2026-09-13 17:24 | `8_west_cloudline/docs/W365_PLACEMENT_RELEASE_2026_09_13.md` |
| Logbook | `617167a` (PR #99) | 2026-09-13 17:37 (first attempt 17:28 rolled back over file modes) | `8_west_logbook/docs/evidence/w365-placement-release-2026-09-13.md` |
| Control Panel | `4656bc2` (PRs #50, #51) | 2026-09-13 17:42 | `8_west_control_panel/docs/MILEPOST_EC2_PRODUCTION_2026_08_22.md` |

Open items:

1. **Frank's signed-in acceptance** of the drawer and the account menu in each app (name, email and
   picture identical everywhere; the drawer listing only licensed apps). Not done by the assistant.
2. **Package fix queued (w365 0.2.1):** `.w365-cluster button { padding: 0 }` (specificity 0-1-1)
   outranks `.w365-menu-item` (0-1-0), so a `<button class="w365-menu-item">` inside the account
   menu renders with no padding. Cloudline, Coastmark and Control Panel carry a one-line consumer
   rule (`.w365-menu button.w365-menu-item { padding: 8px 12px }`) until the package fixes it and
   every app re-vendors; Milepost, 8 West ID, Safeharbor and Logbook use `<a>` items and are not
   affected.
3. **Control Panel break-glass sessions** render the drawer's `no_suite` state (a local identity whose
   products list is app-written, not an entitlement). Deliberate; worth Frank's confirmation.

## Founder-gated — Westy troubleshooter activation tails (shipped 2026-09-04)

**RESOLVED 2026-09-04 — all three tails are done.** The migration was registered (PR #443)
and applied (protected migrate `33857860687`; tables live, accounts at the fail-closed `'ask'`
default); the RT container was redeployed (terminal route live, M15 networks verified); agent
1.24.0 was signed (`33848504197`) and is canarying on FRANKIE_DESKTOP with the `terminal`
capability. What remains is the founder's per-client rollout call for the wider fleet
(`fleet_wide=false` until then), recorded in
[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md).

---

## Bitdefender GravityZone/MDR — Phase 2A live; next slices (recorded 2026-09-05)

Phase 2A (automatic sync, endpoint detail, licensing/EDR/MDR evidence, one gated Quick Scan) is live
for tenant `8west` as of 2026-09-05; evidence lives in the roadmap's 6.1e entry and in the Security
Gateway repo's `docs/PRODUCTION_ACTIVATION.md`. What is left, in order:

1. **Founder signed-in acceptance** (small, needs Frank): open Security, confirm 8WV-FRANKIE shows
   online / policy applied / EDR on / BEST 8.26.9.664 with the sync-health strip, open the endpoint,
   run one Quick Scan from the browser, and confirm it reaches `succeeded` in the action history with
   no console errors. The canary already succeeded through the same client code from the server.
2. **Licensing discrepancy** (external): GravityZone reports `licensed=0` for the endpoint and
   `usedSlots=0` for the company while MDR service is active. Ask Bitdefender / Rain Networks. Until
   then the endpoint truthfully shows `attention_required`.
3. **Phase 2B — operations UI** (one Phase 6-sized slice, approved in principle by the Phase 2 brief,
   needs a start call): company/endpoint inventory with filters and search, policies and packages
   views, licensing usage, provider deep links, a per-device Security section in `agent.php`,
   stale/unavailable states, customer read-only summary. The rotated key already permits Policies,
   Packages, Reports; the gateway must grow read routes for them first (extend `readRoutes`, never a
   second client). MDR monitoring state stays "console only" with a deep link; there is no MDR API.
4. **Phase 2C — controlled actions**, one at a time, each with allowlist + role + tenant + idempotency
   + receipt + audit + a canary: reconfigure modules / EDR sensor (`createReconfigureClientTask`
   returns a boolean, verify by re-reading detail) → assign policy (needs the Policies read) → isolate
   / restore (Incidents family) → quarantine restore/delete (`quarantine/computers` service) →
   uninstall via `deleteEndpoint` with a typed confirmation and elevated role. Restart and agent
   repair have no API and become Milepost agent jobs (own job types in `capabilities.php`, never the
   generic PowerShell path).
5. **Phase 2D — deployment: RELEASED 2026-09-13, canary SUCCEEDED.** Every gate is live for `8west`:
   Milepost PRs #475–#477 (contract), #479 (reconcile), #480–#483 (the four fixes the first real
   clicks forced), #484–#486 (agent 1.25.1/1.25.2: `/bdparams /silent silent`, and the stub keeps its
   own file name); gateway PRs #9–#12 (live image `f5a60641…`). Migration applied (`34731186096`);
   portal live `1e688acc…`. Canary on FRANKIE_DESKTOP: deployment #5 installed 07:16:58–07:19:58 UTC (agent 1.25.2, exit 0, publisher trusted), matched high at the next gateway sync and walked `awaiting_enrollment → policy_applied → edr_active → succeeded` at 07:26:28 UTC on GravityZone's evidence (Default policy applied, BEST 8.26.9.664 current, antimalware and EDR sensor on; this endpoint reports `license_state=active`).
   Rulings: Milepost guesses and asks when unsure; Milepost owns the ledger, the gateway the
   provider verdict; **managed endpoints only**; administrators only.
   Follow-ups: cron reconcile pass; DB-backed test of `bd_deploy_reconcile`; link table with a
   unique key; admin unlink; gateway mapping flag; agent kills the installer's process tree on
   timeout; place the 1.25.2 templates on the server; then a named client under the Authenticode
   wider-rollout gate.
   Record: [`docs/PHASE_6_1F_BITDEFENDER_PHASE_2D_DEPLOYMENT.md`](docs/PHASE_6_1F_BITDEFENDER_PHASE_2D_DEPLOYMENT.md).
6. **Phase 2E — incidents, push, alerts, reports**: Incidents v1.2 pull; Event Push needs a public
   ingest route (an outward-facing Apache change, its own approval) plus the gateway's raw receiver;
   feed conditions into `alert_insert()` and the automation chain, never a parallel alert system;
   scheduled `reports/createReport` (zip of CSV + PDF).

Endpoint↔Milepost-agent mapping (`GATEWAY_MAPPING_ENABLED`) stays off until a slice gives it a
caller; the gateway route exists, nothing in Milepost uses it yet.

---

## Approved and ready to start

### Guided staff experience — follow-up boundary

The approved presentation release is closed; its acceptance and production
evidence are in the [release record](docs/deployment/MILEPOST_GUIDED_EXPERIENCE_RELEASE_2026_09_05.md).
Future usability work should start with staff using the deployed Home, Clients,
setup, Needs attention and Reports flows. Preserve the
[accepted design and action boundaries](docs/design/MILEPOST_GUIDED_EXPERIENCE.md);
do not rebuild the mockups, replay client creation, or treat a UI follow-up as
authorization for endpoint enrollment, provider actions or switch activation.

### T-0 — Multi-tenancy decisions and threat model — **DONE 2026-08-08**
All four questions are answered and founder-approved. Written up in
[`docs/PHASE_7_T0_TENANCY_DECISIONS.md`](docs/PHASE_7_T0_TENANCY_DECISIONS.md): what a tenant is,
who logs in (technicians belong to one MSP; 8 West maintenance is break-glass, never standing), the
classification of all 35 tables, the community script library design, the enforcement design T-1 must
implement, and a ten-item threat model. **Historical sequencing note:** this unblocked T-1 at the
time; T-1 and the later Phase 7 slices are now implemented.

### Where multi-tenancy actually stands (2026-08-10)

**Engineering and adversarial review are complete for the bounded Phase 7 program:** T-0 through
T-7, Slices A-C and both T-SR remediation rounds are implemented; the final disposable two-tenant
drill is GO. Production runs in `pool` mode with multiple active tenants. The atomic lifecycle/reclaim
release and signed automatic-provisioning channel are live and execution-verified; manual browser
tenant creation is retired.

| Slice | State |
|---|---|
| T-0 decisions | done |
| T-1 scoping seam | done (stage-2 batch 4, 2026-08-09: ledger 26/96 → 16/76) |
| **T-2 schema** | **done — APPLIED TO PRODUCTION 2026-08-09** by the protected mechanism (founder-authorized "apply T-2"; audit `31322244229`, deploy `31322321050`, verified DB backup first, migration receipt `verification: ok`, sixteen-table `schema_ok`, login verified live on the new schema). The `tenants` registry exists with the 8 West house tenant; every scoped table carries `tenant_id`; all rows resolve to tenant 1. |
| T-3 auth + claims | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #285 merged as `a87a838`; audit `31329626163` `AUDIT OK`, deploy `31329849825` `DEPLOY OK`, verified by executing the new login resolver live; the live ewid issuer confirmed `8west:tenant` = `8west` the same day): the `8west:tenant` slug claim resolves against the `tenants` registry with a seven-reason fail-closed deny vocabulary; SSO provisioning stamps the resolved tenant; login/reset/rehydrate run through the pinned resolver registry (`tenant_resolve_by`, guard: `tests/repo/tenancy_resolvers.test.js`, proven non-vacuous); all 18 blocker-1 catches re-throw; ledgers seam 16/76 → 13/60, writes 16/24 → 2/2 (the script_save guard collision was founder-ruled and resolved the same day — doc §5). Record: [`docs/PHASE_7_T3_AUTH_AND_CLAIMS.md`](docs/PHASE_7_T3_AUTH_AND_CLAIMS.md) |
| T-4 enrollment/installer scoping | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #289 merged as `927d329`; audit `31333094533` `AUDIT OK`, deploy `31333124959` `DEPLOY OK`, both new refusal paths executed live): an enrolling device's tenant derives key → client → tenant through two new pinned resolvers; enrollment refuses client-less keys, unresolvable/non-active tenants, and cross-tenant re-enrolls (audited reasons; generic outward response); the agents INSERT is stamped and every enrollment write runs bound; key creation requires a client; both installer pages join the closed world (seam ledger 13/60 → 11/56). Record: [`docs/PHASE_7_T4_ENROLLMENT_SCOPING.md`](docs/PHASE_7_T4_ENROLLMENT_SCOPING.md) |
| T-5 real-time + svc-channel scoping | **done — DEPLOYED TO PRODUCTION 2026-08-09** (PR #291 merged as `463aee1`; audit `31337747385` `AUDIT OK`, deploy `31337804458` `DEPLOY OK`; verified by execution — claim-less telemetry from the old RT container flowed through the new gate within seconds, edited endpoints answered clean refusals, zero tenancy refusals or fatals logged): the service channel carries a cross-checked tenant claim (blocker 3 CLOSED — all six `api/svc/*` endpoints derive from the portal's own agents row via `mp_svc_tenant_gate` and bind/scope before writes; `verify_agent` asserts the tenant the backend echoes); the RT backend routes tenant-aware (dispatch refuses a mismatched connection, presence honours a tenant filter, snapshots/results/requeues carry the claim — all optional-field compatible with the old container, claim-less traffic tolerated while mode is `'single'` and refused in pool); both lineage-blocked outbox INSERTs are stamped from **alert → agents.tenant_id** (write ledger **0/0 — closed**); `tenant_of_agent()`'s pool branch is real (row-owner per R3). Guard: `tests/repo/tenancy_svc_claims.test.js`. Record: [`docs/PHASE_7_T5_REALTIME_AND_SVC_SCOPING.md`](docs/PHASE_7_T5_REALTIME_AND_SVC_SCOPING.md). ✅ **RT container redeployed 2026-08-09 (~22:07Z, founder-executed, portal-first order held)** — verified by execution: both networks re-attached, 4 agents back in 2 s, and the wrong-tenant presence probe reads offline while the right tenant reads online (only the T-5 code does that); record §0.6 of the deployment record, which also corrects the box's update procedure (no git checkout there — updates go by scp + compose rebuild). **The query-signing tail landed 2026-08-09** (PR #294, deployed): `rt_call()` signs the query-aware base again and `serviceSign.js` verifies ONLY that base. The follow-up full-`src/` container rebuild (record §0.6 M18 — the earlier five-file update had left the box verifying path-only) ran and was **verified 2026-08-09 ~23:51Z**: query-aware 200 / path-only 401 / tampered-query 401, tenant asymmetry intact, both networks attached, zero errors. The presence tenant filter and `agent_ids` are HMAC-protected end-to-end. |
| T-6 tenant lifecycle + billing | **atomic reclaim lifecycle DEPLOYED AND EXECUTION-VERIFIED 2026-08-10** at `55d6575987c6e36871aa7e82bc0709cee709331f` (deploy `31460685148`, post-audit `31460737023`) — suspend/close use one transaction to preserve first origin, disable keys, retire pending job/tool/patch and outbound work, move every non-archived endpoint to the exact reserved house client `8 West Reclaimed Devices`, update status, and audit. Reactivation is status-only; restoration is manual. Record: [`docs/PHASE_7_T6_TENANT_LIFECYCLE.md`](docs/PHASE_7_T6_TENANT_LIFECYCLE.md). **Billing deliberately deferred.** |
| **T-7 predicate injection** | **DONE — DEPLOYED TO PRODUCTION 2026-08-10** (PR #305 merged as `dfa18d8`; audit `31360238989` `AUDIT OK`, deploy `31360347768` `DEPLOY OK`). The seam now FILTERS, and it does so **without rewriting SQL**: a central rewriter subtly wrong about OR precedence/aliases/UNION fails OPEN, so instead the predicate is EXPLICIT at every call site and `tenant_prepare()` REFUSES any scoped statement missing one (`TenantPredicateMissing`), before the driver. Enforced three ways: runtime seam, a build-time mirror parsing its vocabulary out of the seam source ([`tests/repo/tenancy_predicates.test.js`](tests/repo/tenancy_predicates.test.js)), and the first EXECUTED two-tenant suite in this repo's history ([`portal/tests/tenancy_db_test.php`](portal/tests/tenancy_db_test.php)) against a digest-pinned MySQL 8.0.46 in CI — including a live demonstration that the naive `AND tenant_id=?` append leaks. Pre-flight findings #2–#8 all closed. **Byte-identical proven, not assumed:** a differential probe compared every changed read against its pre-T-7 form on live production data at the same instant — 11/11 identical, 0 divergent. Record: [`docs/PHASE_7_T7_PREDICATE_INJECTION.md`](docs/PHASE_7_T7_PREDICATE_INJECTION.md) |
| T-SR security review + leak drills | **GO 2026-08-10**, after two remediation rounds and **nine** fixed cross-tenant defects. Drill run 1 → **NO-GO** on two: cross-tenant **alert mutation** (`alert_ack()`/`alert_manual_resolve()` had no lineage predicate — tenant 2 acked *and* resolved tenant 1's alert) and a cross-tenant **read** (the `automation.php` scope-picker emitted every tenant's sites/groups/agents). Round 1 fixed those plus four same-class leads, and the re-run was clean on 54 probes. **An adversarial five-lens sweep then found SEVEN MORE** reachable defects that the §5 checklist never covered — worst was the **global policy etag fan-out**: `policy_agents_for_scope('global')` + `refresh_agent_policy_etag()` were both unpredicated, so any tenant assigning an ordinary "Everyone (global)" policy **rewrote `agents.policy_etag` across every other tenant's whole fleet**. Also: `ld_cred_add()` planting a credential under a foreign client; `network.php`'s posted `client_id` feeding three unscoped reads; `agent.php` reassigning a device into a foreign client (splitting `tenant_id` from `client_id`); `alert_rule_save()`'s scope oracle (the twin of the mw_save one round 1 fixed); `policies.php` group_delete; and the orphan enrollment key exposing `key_value` to every tenant. All seven fixed. **Final evidence:** **70 live probes** (54 + 16) with feature-intact controls, **49/49** public pages clean against 32 sentinels, **8/8** deep links 404-foreign/200-own, guards **66/66**, executed DB suite **60/60** including **five red-green proofs** that the pre-fix shapes really did leak. Byte-identical on single-tenant production by schema invariant. Full record: [`docs/PHASE_7_TSR_DRILL_PLAN.md`](docs/PHASE_7_TSR_DRILL_PLAN.md) §11 — **§11.7 is the part to read**: both drill rounds passed their own checklist while real defects sat outside it, and every one of the nine was on an **inheriting table**, which is the case for the PR-2 re-baseline. The founder **acknowledged and accepted** the four §8 architectural risks (not fixed) and ruled that `enroll-keys.php` keeps `require_login()`; neither remains an open decision. |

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
- **NULL-tenant built-in import semantics — FIXED IN CODE 2026-08-21 (Script Library v1.3).**
  `script_catalog.php` now excludes NULL/shared rows from its update targets and indexes only the
  importing tenant's owned rows. Canonical bytes still come from the reviewed code catalog; import
  creates a tenant-owned copy, uses version-CAS updates, and commits the selected batch atomically, so
  it cannot report a zero-row shared/stale update as success or overwrite a concurrent tenant edit.
  The follow-on built-in provenance foundation is now implemented in source: an explicit import records
  the tenant copy's stable catalog key, exact revision, and import time; only an exact, unlinked legacy
  copy may be explicitly adopted. Local edits retain that historical origin, and re-import is the
  explicit overwrite/update action. Its additive migration, checksum contract, exact verifier,
  advisory-locking protected applier, and migration-first release plumbing are now production-proven:
  the catalog-provenance migration ran database-only as `32554130808` after a verified backup and exact
  Self-Healing prerequisite check. The community foundation and separate `(publisher_tenant_id, id)` Mine
  publisher-history index followed as `32554169787` and `32554210713`. Both finished exact and empty with
  live receipts. The application was initially dark-deployed at
  `17b8fadf7eb1f468b7e9760aa32a488c36686b3e` through protected run `32556446765`, with zero-delta
  post-audit `32556536097`: its GET-only review hub, import controller,
  version-bound human risk declarations, exact-source publish review, always-available owner withdrawal, and
  confirmed upgrade were present behind separate literal-true switches. Those publish/import/upgrade switches
  were activated on 2026-08-22; see the
  [`production activation record`](docs/deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md).
  The earlier exact restart record remains
  [`docs/SCRIPT_COMMUNITY_RESUME_HANDOFF_2026_08_21.md`](docs/SCRIPT_COMMUNITY_RESUME_HANDOFF_2026_08_21.md).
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

### Self-Healing v2 — live for both active tenants

The database foundation, portal, passive verifier, and event runner are live. After the bounded
`8WV-FRANKIE` success canary, Frankie authorized direct pre-launch production activation on 2026-08-22.
Both active tenants now have the complete 47-script Built-in catalog, a global production-signal policy,
and six exact approved/enabled v2 rules covering five guarded repairs. The house tenant uses automations
3–8 and the Lifestyle tenant uses 9–14; the latter is inert until it enrolls an eligible Windows endpoint.
Exact activation and rollback evidence is in
[`docs/deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md`](docs/deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md).
The first-release
guard now makes the migration mandatory before any portal bytes containing the v2 runtime can stream, while
the migration itself creates no policies, outcomes, jobs, approvals, or activation. The built-in catalog
provenance migration, community foundation, and Mine publisher-history index were then applied in their exact
required order through runs `32554130808`, `32554169787`, and `32554210713`. All four live receipts exist.
V2 accepts only a current built-in catalog revision copied into a script owned by the
automation's tenant—legacy, NULL/shared, and community scripts do not become eligible by matching a name or body.
Next: use the product naturally, inspect real outcome evidence, and adjust the library or safety profiles from
observed behavior. No manufactured failure drill is required for this pre-launch activation.

### Community script library — live; first real publication pending
Atera-style sharing is now an active product track: a tenant's script stays private unless explicitly
published, and an approved immutable publication will be visible to other tenants to import. It is designed in
[`docs/PHASE_7_T0_TENANCY_DECISIONS.md`](docs/PHASE_7_T0_TENANCY_DECISIONS.md) §4. Moderate size —
roughly one Phase 6 slice — because the hard safety work already exists: import itself does not execute a
script, and scheduled or automatic use requires approval of that exact revision. Administrators retain the
existing confirmed per-device manual run.
Import **copies**, never links, so a publisher can never edit a script already running in someone
else's fleet. The 4A.5 risk classifier is recomputed from each frozen publication body for future review;
it is evidence, not a hidden import approval. NULL/shared rows are copy-on-import and cannot overwrite a
tenant's row. The dark-deployed runtime
now includes immutable publication snapshots, source-tenant attribution, append-only withdrawal, exact
community-copy provenance, approval-fingerprint binding, a closed transaction/audit adapter, forward-only
confirmed upgrades, tenant-bound Mine publisher-history reads that include owned withdrawn publications,
and a separate database-free single-use review-token contract that binds tenant, authenticated user, action,
canonical reviewed ID/fingerprint/revision evidence, and expiry before returning that evidence once. The
raw value is returned once while the session retains only its SHA-256 digest and bound record. The token
library reads no request globals, opens no session, accepts no PDO, writes no audit, and reaches no
approval, scheduling, dispatch, or execution surface. These seams have pure plus disposable-MySQL proofs and
are documented in
[`docs/SCRIPT_COMMUNITY_FOUNDATION.md`](docs/SCRIPT_COMMUNITY_FOUNDATION.md). An admin-only,
GET-only Mine / Community / Built-in hub exposes only the four tenant-bound read APIs plus the pure Built-in
catalog. Summaries are body-free; frozen detail is escaped and served no-store. On a complete visible
other-tenant detail, the literal-true `script_community.import_enabled` gate may issue one server-bound review
intent. Its dedicated POST action accepts exactly CSRF + `action=import` + opaque token, durably burns that
intent before import storage, and may call only the private-copy import. PR #380 adds:

- a required Low/Medium/High declaration for human scripts, stored on the version bump so old approval becomes
  stale; medium/high require review, and human edits cannot lower mandatory review on AI-created scripts;
- a separate admin-only, GET-only share review that displays the exact tenant-owned body, declared/derived risk
  evidence, and current approval, then issues a publish intent only when
  `script_community.publish_enabled === true`;
- a POST-only publish action that accepts only CSRF + literal action + opaque token and calls only
  `mp_community_publish()` with server-bound source/fingerprint authority; and
- an active Mine-detail withdrawal intent and POST action that remain reachable with publish/import off,
  accept one finite server-mapped reason code, preserve full unsigned publication identity, and call only
  `mp_community_withdraw()`.

Real two-process native-session races prove one same-session publish or withdrawal token produces exactly one
matching store call while the replay sees the durable burn. No tenant, actor, script/publication identity,
fingerprint, or revision is re-accepted as browser authority. The earlier review/import chain is merged through
PR #376 at `f23ddb01aa60cf651915f733a223a970bc5c707d`; the publish/withdraw source slice is merged as
[PR #380](https://github.com/Seckcey/8westit_webapp/pull/380) at
`963a3d27253223f02a2c5a8c815e0a681970399a`. Confirmed upgrade is merged through
[PR #384](https://github.com/Seckcey/8westit_webapp/pull/384) at
`2470415280e8eda2638d62c5a9ad17ca2d7fe36a`; it compares the unchanged local copy with a newer same-lineage
frozen publication, shows both bodies and risk/provenance differences, requires explicit replacement
confirmation, and increments the local version so prior approval becomes stale. The canonical restart
instructions and merge evidence are in
[`docs/SCRIPT_COMMUNITY_RESUME_HANDOFF_2026_08_21.md`](docs/SCRIPT_COMMUNITY_RESUME_HANDOFF_2026_08_21.md).
The foundation and Mine-index migrations have protected live production receipts. On 2026-08-22 Frankie
authorized activation and the publish/import/upgrade gates were changed to literal `true`; owner withdrawal
remains available. Both active tenants received all 47 Built-in catalog entries from the common code-defined
source. The Community shelf currently has zero publications and zero imported Community copies because no
synthetic publication was created merely as deployment evidence. The platform is ready for the first real
approved tenant publication and another tenant's reviewed private-copy import. The foundation's fixed checksum-pinned path, exact S1/S2 empty-prefix recovery,
confirmation, and tool-synchronization gates are production-proven. The Mine index is the twenty-first
(21st) fixed protected selection, `script_community_mine_index`; it permits only the exact populated foundation
with the index absent (I0) to reach the one exact indexed state (I1). Its separate authorization pins
`APPLY MILEPOST SCRIPT COMMUNITY MINE INDEX MIGRATION` and
`SYNCED MILEPOST SCRIPT COMMUNITY MINE INDEX TOOLS FOR <target-sha>`. The four ordered database-only
`migrate` runs are complete. The protected `17b8fad…` application release selected the Mine-index tail and
idempotently re-verified all receipts and live schema before streaming code. The historical divergent
installer/RustDesk line at
`641dd6b04da9f1f2d143ea844b1c0cdb9512d439` is reconciled by evidence without merging it: all eight changes have
reviewed mainline counterparts, 13 runtime paths are byte-identical, ten remaining differences are tests, and
the one deployed overlap adds the v2 job safety contract. Protected audit `32555370118` proved the original
34-file/zero-deletion payload. After the bounded installer-ticket fix in PR #387 joined `main`, push CI
`32556047632` passed and refreshed protected audit `32556337500` pinned target
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e`: 39 changed deployable files, zero deletions, a 220-file live
baseline, the Mine-index migration planned with no database connection, and `config.php` untouched. A second
pre-deploy audit `32556411324`, protected deploy `32556446765`, and zero-delta post-audit `32556536097` then
advanced and accepted production at that exact SHA with the application source live. The later server-side
activation is recorded in
[`docs/deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md`](docs/deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md).
Owner withdrawal
  must remain available after any tenant-facing deployment. Every import creates a private
tenant-owned copy without running it or approving scheduled/automatic use; the existing confirmed manual
per-device admin run remains available. The index payload pins `SET SESSION lock_wait_timeout = 5`,
online `ALGORITHM=INPLACE`, and
`LOCK=NONE`; metadata-lock acquisition therefore refuses within the short session bound instead of waiting
indefinitely. A future operator must still inspect metadata-lock blockers, temporary-space and disk headroom,
and I/O before its separately authorized apply.

## Larger phases still open

The authoritative priority order is in
[`docs/MILEPOST_PRODUCT_ROADMAP.md`](docs/MILEPOST_PRODUCT_ROADMAP.md). The founder-approved Phase 7
reordering has now run through T-SR and house-only pool activation. The remaining multi-tenant path is
the atomic lifecycle release, one controlled named-MSP pilot, and then the durable provisioning and
onboarding pipeline.

| Phase | What is still missing |
|---|---|
| **2 — Monitoring & alerting** | Remaining work: sign and accept Smarter Alerts agent 1.22.0 on a named device; release and accept the source-ready custom-metrics slice; then SMS and push channels, richer dependency modelling, and later sensor breadth. |
| **3 — Patch & software** | Ring rollout, health-gated promotion, automatic rollback, full compliance reporting, licence management |
| **4 / 4A — Automation** | Complete capability coverage, hardening and production acceptance. Approved scheduled and event automation already runs; this is not activation from zero. Current measured posture lives only in the roadmap. |
| **5 — Remote tools & technician UX** | Remaining background tools, remote-session hardening/recording/audit, mobile app, command palette |
| **7.3 — SNMP network monitoring** | Health/history, availability alerts with provider-traced email, current interfaces plus per-interface traffic/error/discard history, and default-off LLDP are deployed at `c6716ea5c4b8907b105325adb30681dfcaa0a7f1`; signed agent 1.21.0 is published only for RPM-DC1. The bounded health/interface-history/LLDP and alert open/ack/recovery/delivery evidence is closed, and every runtime gate is back off. Later slices: richer rules/inventory, traps, and broader-vendor acceptance. |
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
- **Safeharbor remains one shared endpoint/secret across tenants.** Ticket creation itself was proven;
  the open issue is tenant-explicit routing and blast radius, recorded as a T-SR accepted risk.

---

## Founder/operator gates

These are real release or product decisions; no document or green test silently grants them.

- **Pool mode and signed automatic provisioning are live.** The historical house-only activation
  sequence and its evidence remain in
  [`docs/PHASE_7_POOL_ACTIVATION_READINESS.md`](docs/PHASE_7_POOL_ACTIVATION_READINESS.md).
- **Agent rollout remains client-by-client.** The Authenticode gate is OPEN client-by-client, but
  approval for one named MSP grants nothing for another; this is separate from tenant provisioning.
- **Every SNMP activation is separate.** A merged migration or signed agent does not authorize discovery,
  recurring polling, SNMPv2c, profile/collector enablement, a named-client canary, or a broader rollout.
  Each must keep its own explicit operator decision; SNMPv1 remains unsupported.
- **Reverting to `single` is forbidden.** Single mode's device
  compatibility branch treats every agent as tenant 1 and tolerates claim-less service traffic.
  Once any non-house tenant data exists, rollback to `single` is also categorically forbidden.
  Recovery must keep `pool` and fail closed or restore known pool-safe application code; it must not
  collapse ownership by reverting the mode.
- **Keep signed provisioning fail-closed.** Its dedicated secret, timestamp/nonce validation,
  idempotency receipt, active-tenant checks, and receipt-bound onboarding are the only supported
  customer-tenant creation path. Do not restore a browser or config-based manual admission path.
- **Governed isolation remains a deferred product decision, not an activation blocker.** T-0 §10.4
  still asks whether to build per-tenant action enablement and the future break-glass refusal. The
  founder's acceptance of shared `tool_actions` as known debt did not implement or supersede it.

## Engineering-ready follow-ups

These need no new product ruling, but their production effects still follow the normal release gate.

- **Finish Smarter Alerts v1 device acceptance.** The portal and exact `alert_workflows` schema are live.
  Sign Windows agent 1.22.0, then prove default-on Event Log sensing, one explicitly watched process,
  tenant-safe assignment, and mute/unmute delivery behavior on a separately approved named device. Do not
  roll the agent out to a client or fleet from portal-release evidence alone. Scope and safety contract:
  [`docs/SMARTER_ALERTS_V1.md`](docs/SMARTER_ALERTS_V1.md).

- **Release and accept Smarter Alerts custom metrics.** Merge through green CI, use the protected
  migration-free deploy path, then prove one successful attributed scheduled script stores a bounded
  `custom_*` number and drives a tenant-scoped alert rule open and resolved. Prove failed/unattributed runs
  are inert and another tenant cannot discover the key. Contract:
  [`docs/SMARTER_ALERTS_CUSTOM_METRICS.md`](docs/SMARTER_ALERTS_CUSTOM_METRICS.md).

- **Release and accept the source-ready typed SNMP interface-rule slice.** Health, availability alerts,
  current interfaces, LLDP, and per-interface traffic/error/discard history remain released default-off at
  `c6716ea5c4b8907b105325adb30681dfcaa0a7f1`; signed agent 1.21.0 remains installed only on RPM-DC1. Typed
  link-down/utilization/error/discard rules are now being prepared as a separate four-table, exact-interface,
  default-off portal slice with no agent or OID change. It still requires green CI, protected migration,
  default-off deploy, signed-in acceptance, and a separately authorized named-interface canary. Richer
  inventory, authenticated traps, and broader-vendor acceptance remain after it.

- **Rename the signing manifest's `gateStatus` field** (small, engineering-led). It still reads
  `CLOSED`, which now looks stale — but it was left untouched **on purpose**: the guard around it is
  named *"no code claims the wider-rollout gate is open"* and is a safety interlock stopping the
  signing pipeline from ever being read as rollout authorization. The fix is a **rename** to
  something unambiguous (e.g. `signingIsNotRolloutAuthorization: true`), never a weakening of the
  negative assertion. Touches `agent/signing/signing-manifest.json`,
  `.github/workflows/sign-release.yml` and two guards.
- **Keep all nine T-SR defects in the permanent drill.** The named regression set and feature-intact
  controls live in the drill plan §5.3.1; future runs must execute them rather than relying on the
  original checklist that missed them.
- **Release and prove the implemented automatic-provisioning receiver and fact-derived first-login
  checklist.** Public signup must not expose Milepost until provisioning has an idempotent success
  receipt; failed/retried handoffs remain pending rather than creating half a tenant. The checklist
  resumes from current setup facts and deliberately has no parallel mutable wizard-state record.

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
