# Platform Fit for Phases 6–9 — foundations, gaps, and the Phase 8 ticketing decision

**Status: planning reference (2026-07-27).** Answers one question: does the platform as it exists today
accept the remaining phases — 6 (Security & Compliance), 7 (Broader Coverage), 8 (Service Operations), 9
(AI Copilot) — and what must be true before each can start? It builds nothing, approves nothing, and
changes nothing. Classifications follow `docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md`.

## 1. Load-bearing foundations that already exist

| Foundation | Evidence | Consumed by |
|---|---|---|
| Portal-minted job model + RT-first dispatch with polling fallback | `lib/jobs.php`, `lib/job_dispatch.php` (Phase 1.6 slices 2–4) | every phase |
| Version-bound approval gate + append-only decisions | Phase 4A.4; extended to the AI assistant 2026-07-27 (4A.8) | 4, 6, 9 |
| Approval coverage + computed readiness (read-only) | Phase 4A.7/4A.9 (2026-07-27) | 4, 6, 9 |
| Policy engine (Client→Site→Group→Device inheritance) | Phase 1F.1/1F.2 | 2, 4, 6, 7 |
| Unified activity-event shape (one event model) | `lib/activity_events.php` (device Timeline consumes it) | 6, 8, 9 |
| Alert lifecycle (open/ack/resolve) + outbox (email/Slack/Teams/webhook) | Phase 2.2/2.3 slices | 6, 8 |
| Governed quick-action tool registry + kill switches | `tools.enabled`; `audit_log` + 6.3 audit-trail slice | 6, 9 |
| LAN discovery (agent subnet scans, Network page, WoL) | round-20 (agent 1.7.0) | 7.3 |
| macOS presence channel (one-liner enrollment) | Phase 7 slice 7.1b stage 1 | 7.1 |
| Per-client executive report (read-only, operator-side) | `client_report.php` (Phase 8.2 slice 1) | 8.2 |
| Authenticode-signed agent + immutable delivery | Phase 1C/1D | 6, 7 |

## 2. Phase-by-phase fit

**Phase 6 — Security & Compliance (6.1 EDR/AV + isolation, 6.2 vuln/USB/MFA, 6.3 baselines/compliance).**
The governed execution and approval rails exist. What is missing: (a) **4A controlled activation** — the
machinery is live with **zero approvals**, so no security automation may run yet; (b) the **agent
capability story** (1.3 remainder) so security sensors ship as version-visible agent capabilities — the
2.1 ServiceWatch pattern (policy-driven directive → agent samples) is the proven template; (c) compliance
report packs (6.3 remainder) and the host-isolation action design (a governed quick action, never
autonomous at first).

**Phase 7 — Broader coverage (7.1 mac/Linux agents, 7.2 MDM, 7.3 SNMP/topology + server/cloud/cert/SaaS
monitoring).** macOS presence is live; LAN discovery is the direct 7.3 foundation (discovered nodes already
land on the Network page). Linux agents and MDM are greenfield and stay out of the Phase-6 critical path.

**Phase 8 — Service Operations (8.1 ticketing/time/SLA, 8.2 client portal + QBRs).** See §3 — the one
deliberate design decision.

**Phase 9 — AI Copilot (9.1 NL fleet queries, 9.2 agentic chaining, 9.3 predictive, 9.4 auto-docs).** The
safety rails are deliberately built first: the assistant is approval-bound (4A.8), the tool registry is
governed, and the read models (NOC snapshot, work-queue snapshot, readiness snapshot, client report) are
the safe surfaces a copilot may reason over. 9.2's "chain governed tools with approval" = the existing
approval gate + job model; 9.1 needs a safe query planner over those read models — never raw SQL from a
model.

## 3. The Phase 8 ticketing decision (founder decision required)

8.1 (help desk/ticketing, alert-created tickets, time tracking, SLAs) is the one **UNBUILT** capability
with no existing slice. Everything it needs already has a home:

- **Ticket↔alert linkage**: alerts already carry the lifecycle (open/acked/resolved); an alert-created
  ticket references the alert id and inherits its device/client attribution. Ticket status changes never
  mutate the alert — the alert engine stays the single source of truth for alert state.
- **Ticket timeline**: the Phase 1.6 unified event shape (`lib/activity_events.php`) is the display model;
  ticket events become another ranked source in the same merge, not a parallel shape.
- **Notifications**: ticket assignment/SLA warnings reuse the existing outbox (email/Slack/Teams/webhook) —
  no new delivery machinery.
- **Time tracking & SLA fields**: new tables own them (`tickets`, `ticket_notes`/`ticket_time`, SLA policy
  keys resolved through the 1F policy engine so SLAs can differ per client/site/group/device).
- **Boundary (hard rule preserved)**: tickets are **operator-facing** and live in Milepost. The branded
  **customer** portal (8.2's second half) is Mission Control territory — customers never see Milepost
  pages, and Mission Control's access stays read-only. The future integration path is the Phase 1.5
  scoped-token `/api/v1` surface (its own approval-gated sprint), never a Milepost write permission.
  `client_report.php` already produces the 8.2 report data operator-side; scheduled QBR delivery is a
  later bounded slice.

Nothing in 8.1 requires new agent code, new real-time infrastructure, or any Mission Control change.

## 4. The Phase-6-readiness critical path (dependency order)

1. ~~4A approval machinery~~ — **DONE 2026-07-27** (4A.7/4A.8/4A.9; migration applied; 0 approvals).
2. **First supervised approval** (operational, founder): approve one script revision + the assistant
   revision in the UI; prove the gate end-to-end with an enabled, approved schedule on a dogfood device.
3. **Phase 1.6 event-model convergence** (code): converge the two hand-mergers (work-queue, workspace
   summary) onto `lib/activity_events.php` — the shared activity backbone 6/8/9 all consume.
4. **Phase 1.3 capability fleet-visibility** (code): agent-reported capability/feature flags visible on the
   NOC — how Phase 6 sensors prove their fleet coverage before any rollout.
5. **Phase 1.5 scoped-token design** (design + security review; approval-gated): the /api/v1 path Phase 8's
   Mission Control integration will use.

Items 2–5 complete the honest "ready to begin Phase 6" state. Phases 1–5 remaining PARTIAL scope continues
in the roadmap's priority order in parallel.
