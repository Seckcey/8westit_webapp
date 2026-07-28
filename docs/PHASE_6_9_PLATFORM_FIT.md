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
| **Safe Harbor help desk** (tickets, SLAs, time, email intake) | `safeharbor.8westit.com` — live, same host + conventions (§3) | 8.1 |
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

**Phase 8 — Service Operations (8.1 ticketing/time/SLA, 8.2 client portal + QBRs).** See §3 — **the 8.1
help desk already exists as Safe Harbor** (`https://safeharbor.8westit.com`, same host, same conventions);
the open question is the Milepost↔Safe Harbor integration contract, not a greenfield build.

**Phase 9 — AI Copilot (9.1 NL fleet queries, 9.2 agentic chaining, 9.3 predictive, 9.4 auto-docs).** The
safety rails are deliberately built first: the assistant is approval-bound (4A.8), the tool registry is
governed, and the read models (NOC snapshot, work-queue snapshot, readiness snapshot, client report) are
the safe surfaces a copilot may reason over. 9.2's "chain governed tools with approval" = the existing
approval gate + job model; 9.1 needs a safe query planner over those read models — never raw SQL from a
model.

## 3. Phase 8 ticketing: it already exists — Safe Harbor (verified 2026-07-27)

**The 8.1 help desk is NOT unbuilt — it is Safe Harbor** (`https://safeharbor.8westit.com`, "Part of the
8 West IT Total Business Suite"), a separate plain-PHP + MySQL app on the same EC2 host
(`/srv/8west/apps/safeharbor/current`) built **with the exact conventions of Milepost** (same layout, vhost
shape, bootstrap style, "Milepost parity" mailer). Verified live surface: ticket queue (⌘K palette, same
keyboard model), ticket detail/threads, **SLA auto-set from client tier** (`sla_info`), **time tracking**
(timer + suggested entries), clients + contacts, team management, **email-to-ticket intake** (1-min
Microsoft Graph poll + IMAP fallback, with threading + confirmations), outbound mail queue, 8 West ID SSO
seam, and tenant-scoped schema. The capability baseline's "8.1 UNBUILT" was scoped to Milepost ("no
Milepost service-operations implementation") and predates this inventory; reclassifying 8.1 with
Safe Harbor as its evidence is a founder docs decision.

**The real 8.1 gap is one integration: alert-created tickets** (the Phase 8 KPI — "percentage of tickets
auto-created from telemetry"). Two bounded paths:

- **Path A — mailbox intake (zero new code, provable now).** Safe Harbor already turns inbound mail into
  threaded tickets; Milepost's alert outbox already sends email/webhooks. Pointing a Milepost alert
  channel at the Safe Harbor intake mailbox makes alerts become tickets with **no code change on either
  side**. Trade-offs: attribution is whatever the email carries; no structured device/deep-link fields; no
  idempotency key (a retried alert could open a duplicate).
- **Path B — signed structured intake (a bounded sprint, approval-gated).** A Safe Harbor `api/svc/*`
  endpoint (HMAC service-signed, Milepost parity) that Milepost's alert engine calls on alert open/resolve
  with structured fields (client/device attribution, rule key, severity, deep links, portal-minted
  idempotency key). Proper attribution, dedupe, and auto-close on resolve; requires new code + security
  review on both sides and its own release.

Path A can validate the workflow and the KPI today; Path B is the durable contract. They do not conflict —
A is a config posture, B replaces it when shipped.

**Boundary (hard rules preserved).** Tickets stay operator-facing: Milepost never gains customer logins,
Safe Harbor remains a separate product (not Mission Control — the do-not-access rules for Mission Control
are untouched and unreferenced here), and Mission Control's read-only Milepost contract is unchanged. The
branded **customer** portal half of 8.2 remains a suite-level founder decision (Safe Harbor tenancy vs
Mission Control), and any cross-product API is its own approval-gated sprint — never a Milepost write
permission into another product's database. `client_report.php` already produces the 8.2 report data
operator-side; scheduled QBR delivery is a later bounded slice.

**Founder decisions (2026-07-28) — the 8.2 customer-facing half is DECIDED: Mission Control.** The branded
customer portal and QBR delivery live in Mission Control per the already-approved Option C identity
architecture (2026-07-07): Mission Control is the customer/business-owner product, its own approved roadmap
carries the exact features (Sprint 2.8 Client Portal v1; Sprint 2.9 Executive Trends and QBR-Lite), and the
suite's neutral identity layer (8 West ID) now exists for SSO. The Mission Control do-not-access ban was
lifted the same day (PR #150) and the read contract's field map is completed (PR #151). Billing scope is
split: Mission Control 3.2 = 8 West IT's own SaaS subscription billing; the MSP's books = Coastmark. The
Safe Harbor 8.1 Path B integration is unchanged by all of this; "Milepost never gains customer logins"
remains a hard rule.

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
in the roadmap's priority order in parallel. **In parallel, Phase 8.1 begins as the Safe Harbor
integration (§3), not a build**: Path A needs only an outbox-channel decision (zero code); Path B (signed
structured intake) is its own approval-gated sprint.
