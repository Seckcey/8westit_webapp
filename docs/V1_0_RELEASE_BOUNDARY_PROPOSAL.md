# Milepost v1.0 — Release-Boundary PROPOSAL (awaiting founder decision)

**Status: PROPOSAL ONLY. This document approves nothing and declares nothing.** Product v1.0
remains **NOT DECLARED** and stays undeclared until Mary and Frankie approve a release boundary
and acceptance criteria against the original June 29 strategic roadmap (per the product-version
rule in `CLAUDE.md`). This document exists so that decision has something concrete to approve,
amend, or reject. The capability evidence base is
[`ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md`](ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md).

Prepared 2026-07-19 by the sprint owner; the founders own every decision below.

---

## 1. Proposed release philosophy

**v1.0 = the single-operator MSP daily driver.** One 8 West technician can run the whole MSP day
on Milepost — see fleet health, get alerted, patch, run scripts and quick actions, use the
terminal and remote access — with signed agents, hardened auth, honest telemetry, and every
advanced/autonomous surface either founder-accepted or explicitly OFF behind its kill-switch.

v1.0 is deliberately **not** the nine-phase vision. Phases 6–9 (security suite, broader OS
coverage, service operations, AI copilot) are post-1.0 by design, and several Phase 1–5
capabilities ship at a founder-accepted PARTIAL scope, recorded as such.

## 2. Hard prerequisites (blocking, regardless of everything else)

| # | Prerequisite | Why it blocks | Current state |
|---|---|---|---|
| P1 | **Production Authenticode signing** of the agent MSI + service binary | The wider-rollout gate is CLOSED until signed; v1.0 without signed agents ships a tampering-prone endpoint | **SATISFIED 2026-07-19:** Azure Trusted Signing under 8 West Ventures, LLC; first signed release (run `29684322892`) — and endpoints now actually receive it (see P2) |
| P2 | **Enrollment-delivery migration ON** (`installer_delivery.mode = 'immutable'`) | A signed MSI is immutable; the legacy byte-patch path breaks signatures | **SATISFIED 2026-07-19 (Mary + Frankie approved):** production flipped to `immutable` with `require_authenticode=true` + pinned publisher/thumbprint; verified by a fresh dogfood enrollment (signed binary `Valid / CN=8 West Ventures, LLC`, real key, device online). `legacy` remains the rollback path |
| P3 | **`service_secret` rotation** completed | Known-compromised secret (2026-07 incident); blocked on identifying/authorizing the RT host | **SATISFIED 2026-07-20 (founder-authorized, Frankie):** blocker cleared (RT host identified as Linode `173.255.206.232`, separate from Mission Control's `45.33.125.99`), then a real portal-first hard-cutover rotation executed and **verified by evidence** — portal + RT container fingerprint identically to each other and differently from the retired/exposed value, no `401`s post-cutover, live telemetry resumed. See the incident doc §6 |
| P4 | **Production DB credential replacement** confirmed at EC2 (never copied), coordinated with Mission Control | Same incident scope | **SATISFIED 2026-07-20:** live EC2 `mysql.user` inspection shows the portal account's password set fresh at cutover (`password_last_changed 2026-07-17`, post-containment — exposed password dead) and Mission Control's read-only account distinct + scoped to `mc.8westit.com`. Nuance recorded: the username retains the historical `qygiabte_` prefix (password new, username reused). See the incident doc §6/§7 |
| P5 | **Fleet-proven agent self-update** (dogfood fleet updates to a signed build via the built-in path, with evidence) | v1.0 must be updatable in place or every later fix needs hands-on endpoints | **SATISFIED 2026-07-20 (founder-attested, Frankie):** the dogfood fleet self-updated to the **signed 1.6.1** build (sign-release run `29715740616`, commit `4e0de2e0…`; signed templates + evidence hand-placed, hashes verified) via the built-in path — 3 of 4 online devices updated autonomously, 1 via the device-page "Update to latest" click; all report 1.6.1 in the portal. **Deviation recorded honestly:** the rollout was fleet-wide, not the planned one-device canary — `agent_update.fleet_wide=true` was found already set in the live config (a pre-existing state, discovered mid-rollout; mirrors the 4A.1 precedent of recording found-enabled config). The fleet is entirely internal 8 West dogfood machines, so no non-8-West endpoint was touched and the wider-rollout gate's scope is unaffected |
| P6 | **Founder acceptance pass** of the v1.0 surface (checklist in §5) | v1.0 is a founder declaration, not a repo state | — |

## 3. Proposed capability boundary

Definitions: **IN-FULL** = must meet the stated acceptance criteria. **IN-PARTIAL** = ships at
current bounded scope, recorded honestly as partial; the listed deferrals move to the post-1.0
roadmap. **OUT** = post-1.0, no v1.0 claim of any kind.

### Phase 1 — foundation

| Cap | Proposal | Acceptance criteria / deferrals |
|---|---|---|
| 1.1 real-time channel + polling fallback | IN-FULL | Already COMPLETE; polling fallback must remain. |
| 1.2 Client→Site→Group→Device + policy inheritance | IN-PARTIAL | Founders accept the 1F.1/1F.2 authoring flow visually. Defer: nested groups (`parent_id`). |
| 1.3 self-updating agent | IN-PARTIAL | P1 + P5 required. Defer: hot-loaded module system. |
| 1.4 time-series telemetry | IN-PARTIAL | Rollups + retention resolver accepted as-is. Defer: fleet-scale retention proof at volume. |
| 1.5 API-first control plane | IN-PARTIAL | The guarded control-plane contract is the v1.0 API surface (internal). Defer: scoped tokens, external `/api/v1`. |
| 1.6 unified event/job model | IN-PARTIAL | Shared event lib + canonical job mint accepted. Defer: remaining hand-merger convergence. |
| 1.7 AI service layer | OUT (code stays, gated OFF) | `ai.enabled` remains a founder switch; no v1.0 AI claim. |
| 1.8 signed MSI + hardened auth | IN-FULL | P1 + P2. Auth/secret hardening already done, P3/P4 close the rest. |

### Phase 2 — monitoring & alerting

| Cap | Proposal | Acceptance criteria / deferrals |
|---|---|---|
| 2.1 broad endpoint metrics | IN-PARTIAL | CPU/mem/disk/network/SMART/temp + policy-driven service monitoring accepted. Defer: process/event-log + custom metrics (needs agent work). |
| 2.2 thresholds, windows, escalation, delivery | IN-PARTIAL | Policy-inherited thresholds, maintenance windows, email+webhook delivery (incl. Teams), reminder chain + multi-tier targets *(all shipped 2026-07-19; founders may enable `alerts.escalation`)*. Defer: SMS/push. |
| 2.3 baselines & anomaly detection | IN-PARTIAL | Detection-only review surface, plus baseline-driven alerting and dependency-aware notification suppression *(both shipped 2026-07-19, DEFAULT-OFF — each activation stays its own founder release)*. Defer: broader metric coverage, richer dependency modelling. |
| 2.4 NOC + performance graphs | IN-PARTIAL | Device + fleet graphs, NOC board, per-site drill-down, acknowledge-from-the-board *(shipped 2026-07-19)*. Defer: assign/mute workflow, non-% gauges. |

### Phase 3 — patching

| Cap | Proposal | Acceptance criteria / deferrals |
|---|---|---|
| 3.1 WU + third-party patching | IN-PARTIAL | WU scan/install/rollback + winget accepted (fix-forward posture documented). Defer: full third-party catalog. |
| 3.2 rings, health gates, auto-rollback | IN-PARTIAL | Ring rollout as built (manual halt/rollback recourse). Defer: health-gated promotion, automatic rollback. |
| 3.3 reboot control + compliance reporting | IN-PARTIAL | Reboot policy + compliance report as built. Defer: full compliance workflow. |
| 3.4 software inventory + licenses | IN-PARTIAL | Inventory accepted. Defer: license/entitlement tracking entirely. |

### Phase 4 — automation (ships OFF)

v1.0 ships the **governed-automation preview**: the script library, schedules, event rules,
playbooks, approvals, and audit surfaces exist in code with every activation gate OFF and the
version-bound approval layer enforced. **No v1.0 claim of production automation.** Controlled
activation (Phase 4A completion) is post-1.0 (or a founder-chosen later v1.x milestone). Caps
4.1–4.4: IN-PARTIAL as "present, contained, unactivated"; the AI assistant (4.3) follows 1.7.

### Phase 5 — technician UX

| Cap | Proposal | Acceptance criteria / deferrals |
|---|---|---|
| 5.1 background tools | IN-PARTIAL | Workspace, Live Terminal, Governed Quick Actions (already founder-accepted). Defer: file manager, registry, event viewer, service/task managers. |
| 5.2 remote-session hardening | IN-PARTIAL | RustDesk credential repair/update as built. Defer: session recording/audit. |
| 5.3 mobile app | OUT | Post-1.0. |
| 5.4 command palette | IN-PARTIAL *(revised: slice 1 shipped 2026-07-19 after the original OUT call)* | Keyboard-first navigation palette (pages + devices, admin-gated server-side) as built. Defer: in-palette actions, fuzzy ranking, broader keyboard workflow. Founders may strike this row back to OUT. |

### Phases 6–9

**OUT** in full (security suite; macOS/Linux/mobile/network coverage; service operations/PSA; AI
copilot & autonomous IT). The governed-action scaffolding stays as groundwork, claimed only as
groundwork.

## 4. What declaring v1.0 would NOT change

- No kill-switch flips ship with the declaration itself; every activation stays its own release.
- The Mission Control boundary, the migration-authorization rule, and the deployment gates are
  untouched. Green CI still never authorizes a deploy.
- The capability baseline stays the honest scoreboard; v1.0 marks a founder-accepted boundary on
  it, not its completion.

## 5. Proposed acceptance process

1. Founders review this boundary; amend/strike/add rows; approve a final version (a PR editing
   this file to **APPROVED** status with both names and date).
2. Close P1–P5 with evidence links recorded per item.
3. Founder UAT pass over the v1.0 surface (dashboard, NOC, baselines, alerts incl. one live
   email/webhook + reminder, patch scan/install on a dogfood device, script run, quick action,
   terminal, remote, policies, work queue) — recorded in a dated acceptance doc.
4. Declare v1.0 in `MILEPOST_PRODUCT_ROADMAP.md` (the only place status lives), citing the
   acceptance evidence. Tag the repo `v1.0.0`.

## 6. Open founder decisions (beyond approving the boundary)

- ~~Certificate procurement path for P1 (Artifact Signing was recommended) and its budget.~~
  **RESOLVED 2026-07-19** — Azure Trusted Signing procured under 8 West Ventures, LLC; first
  signed release exists (see P1). No longer an open decision.
- Whether the reminder chain (§3, 2.2) is enabled for production at v1.0, and with what cadence.
- Whether baseline-anomaly alerting and/or dependency suppression (§3, 2.3 — both code-present,
  DEFAULT-OFF) are configured for production at v1.0, or stay off until after it.
- Whether Phase 4A controlled activation is pre-v1.0, v1.x, or post-1.0 (this proposal says
  post-1.0).
- The v1.0 marketing/naming moment relative to the Mission Control launch.
