# v1.0 Founder Acceptance Checklist — EXECUTED 2026-07-20 (this is the template copy that was walked)

**Status: EXECUTED 2026-07-20 — both founders accepted.** The completed, dated acceptance record is
[`releases/V1_0_ACCEPTANCE_2026-07-20.md`](releases/V1_0_ACCEPTANCE_2026-07-20.md) (dispositions for
every row below, the shipped v1.0 configuration, and both sign-offs); the raw trail is issue #88.
v1.0 was DECLARED the same day in [`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md) and the
repo tagged `v1.0.0`. This file is preserved as the checklist that was executed.

**Original template preamble (historical):** Walking this checklist approves nothing by itself. It
implements §5 step 3 of [`V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](V1_0_RELEASE_BOUNDARY_PROPOSAL.md):
the founder UAT pass over the proposed v1.0 surface. When Mary + Frankie execute it, each row gets
a date, initials, and pass/fail; the completed copy becomes acceptance evidence cited by the
eventual v1.0 declaration in the roadmap. Rows marked **(config)** exercise a dormant feature only
if you choose to configure it first — skipping them records the feature as accepted-dormant.

Execute against production (`support.8westit.com`) with a normal admin login, on a normal day.

| # | Surface | Do this | Expect | Pass | Notes |
|---|---|---|---|---|---|
| 1 | Login + dashboard | Sign in; view Dashboard | Fleet tiles populated; no errors | ☐ | |
| 2 | Command palette | Press Ctrl-K anywhere; type a device name; Enter | Palette opens, filters pages+devices, navigates | ☐ | |
| 3 | NOC | Open NOC; check KPI pills, client rows, site sub-rows, Agent versions card, Busiest now | Numbers plausible vs. known fleet; site rows under multi-site clients; versions listed | ☐ | |
| 4 | Fleet graphs | On NOC, switch ranges 6h→90d | Chart redraws each range; 30d/90d populated (rollups) | ☐ | |
| 5 | Baselines | Open Baselines | Devices listed with Normal/Learning etc.; "detects and reports only" language present | ☐ | |
| 6 | Work Queue | Open Work Queue | Ranked items with working links; honest empty state if quiet | ☐ | |
| 7 | Device page | Open a dogfood device: live tiles, Performance ranges, timeline | Live metrics tick; history draws; timeline entries sane | ☐ | |
| 8 | Alerts + status line | Open Alerts; read the escalation status line | Line truthfully reflects config (off unless you configured it) | ☐ | |
| 9 | Alert end-to-end | Trigger a harmless threshold breach on a dogfood box (or temporarily lower a threshold via an alert rule); wait; then acknowledge | Alert opens, notifies (email/webhook/Teams if configured), ack works, auto-resolves after clearing | ☐ | |
| 10 | Reminder chain **(config)** | With `alerts.escalation` configured, leave a test alert unacked past `after_min` | Reminder email arrives; ack stops further reminders | ☐ | |
| 11 | Patching | Updates page: Scan now on a dogfood device; review compliance; **Export CSV** | Scan results within minutes; CSV downloads and opens | ☐ | |
| 12 | Patch install | Install one benign pending update on a dogfood device | Job completes; post-scan reflects it | ☐ | |
| 13 | Ring rollout + gate **(config)** | Review a rollout's ring status; if `patch.rollout_health_gate` configured, observe HELD log when a ring alerts | Promotion holds while alerting; advances when clear | ☐ | |
| 14 | Scripts | Run a saved harmless library script on a dogfood device | Job runs; output visible; run_count increments | ☐ | |
| 15 | Quick Actions | Run a read-tier governed action | Governed, audited, output returns | ☐ | |
| 16 | Live Terminal | Console tab → run `Get-Date` | Result returns; honest non-streaming behavior | ☐ | |
| 17 | Remote access | RustDesk connect to a dogfood device | Session establishes; credentials never displayed | ☐ | |
| 18 | Policies | Admin: create a device group + assign a harmless policy (e.g. `monitor_services` on a dogfood box); check policy preview | Validates, saves, preview shows effective inheritance | ☐ | |
| 19 | Service monitoring **(agent-gated)** | After a future signed-agent rollout: watched service reports; stop it briefly | `svc_running` samples appear; critical alert after 3 min stopped | ☐ | Blocked on P1/P5 today — record as deferred |
| 20 | Client dashboard route | Open the accepted `client.php` route for a real client | Renders as accepted; unchanged | ☐ | |
| 21 | Users/admin | Review Users page, roles, and that non-admin cannot reach admin surfaces | Server-side gating holds | ☐ | |
| 22 | Automation posture | Automatic Fixes + review surfaces: confirm every gate shows Off and `production_ready` false | Truthful Off posture everywhere | ☐ | |
| 23 | Kill-switch drill | Turn one dormant feature's config off/absent again after testing | Behavior returns to baseline immediately | ☐ | |
| 24 | Shared Westy layout | On an authenticated page, open Westy, drag the bubble, resize the desktop panel, navigate, then repeat on a phone-size viewport | Position survives navigation; panel remains on-screen; mobile uses the safe sheet; chat behavior is unchanged | ☐ | |

**Sign-off (both required):**

- Mary — date / initials: ____________  Outcome: ☐ accepted ☐ accepted-with-notes ☐ rejected
- Frankie — date / initials: ____________  Outcome: ☐ accepted ☐ accepted-with-notes ☐ rejected

Completed evidence should be committed as a dated copy (e.g.
`docs/releases/V1_0_ACCEPTANCE_<date>.md`) and cited by the roadmap's v1.0 declaration. Until then,
this template asserts nothing about production readiness.
