# Milepost — Monetization Strategy (research + options)

**Status: REFERENCE / ADVISORY. This document decides nothing.** It captures market research and
Milepost-specific analysis to inform founder decisions on licensing and monetization. The founders
own every choice below. The v1.0 boundary itself is unchanged by this document — v1.0 ships as
8 West IT's own single-operator daily driver (see
[`V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](V1_0_RELEASE_BOUNDARY_PROPOSAL.md)); nothing here is a v1.0
requirement.

Prepared 2026-07-20. Market figures are point-in-time and drawn from the sources in §7; treat
quote-only vendor pricing as analyst/street estimates, not list prices.

---

## 1. The core constraint: Milepost is single-tenant by design

Before any "sell to MSPs" question, the load-bearing fact:

- Milepost is **single-tenant**. Every logged-in user is 8 West staff and may view any non-archived
  device; there is intentionally **no per-client scoping**, and `CLAUDE.md` explicitly says *don't add
  it*. There is no tenant boundary to sell seats behind.
- The `Client → Site → Group → Device` hierarchy is **one MSP's customers**, not multi-MSP tenancy.
- Mission Control is the **customer-facing** product for **one** MSP (8 West), not a multi-MSP control
  plane.
- The repository is currently **PRIVATE** and carries **no `LICENSE` file** — Milepost has not actually
  been open-sourced yet, despite the "open-source-first" strategy.

**Consequence:** Milepost cannot be sold to other MSPs as a hosted multi-tenant SaaS today, and that
is by design, not a defect. The strategic roadmap always placed multi-tenant SaaS in "Stage B"
(post-1.0). What *is* reachable near-term is a different, lower-lift model (§4).

## 2. How the market monetizes (2025–2026)

Two pricing camps, with momentum toward the second:

| Model | Vendors | Rough price | Notes |
|---|---|---|---|
| **Per-endpoint** | NinjaOne, ConnectWise, Datto, Kaseya | ~$1.50–$6 / device / mo | **Quote-only** (unpublished); "scales with your book" — can outrun revenue |
| **Per-technician, unlimited endpoints** | Atera, Syncro | ~$129–$219 / tech / mo | **Published**; predictable, favored by device-dense MSPs |
| **Freemium** | Action1 | Free ≤200 endpoints, then ~$4/device | Patch-focused |

**Market signals relevant to a challenger:**

- The incumbents' most-hated behaviors are **quote-only pricing, auto-renewal, and multi-year
  lock-in** — the Kaseya→Datto acquisition (2022) drew near-universal MSP backlash on exactly these,
  and the alternative-vendor ecosystem built entire "Kaseya/Datto alternative" funnels around renewal
  frustration. **Transparent, month-to-month, no-lock-in pricing is a genuine wedge** (Syncro,
  SuperOps, Level lead with it).
- **Switching is expensive** — 5 weeks (small) to 3–4 months (large), 1–2 months of double-paying, and
  rebuilding every script/automation by hand. This is why incumbents keep customers, and it means any
  serious go-to-market needs a **migration story** (agent-push from the old RMM, script import).
- **Peer word-of-mouth is the dominant buying signal** — r/msp (~240k members), MSPGeek, and
  vendor-neutral peer groups (ASCII). Trust is earned by being helpful, not by promotion; the
  community aggressively calls out astroturfing via post-history forensics. A new vendor's path in is
  candid participation and peer stack-ratings, not ads.

## 3. How open-source RMMs actually make money (the relevant playbook)

The incumbents matter less to Milepost than the open-source analogs:

- **Tactical RMM** — the near-exact analog. *Source-available* license (a bespoke license that
  **forbids offering it as a competing SaaS** without written permission). Self-host free for your own
  and clients' networks. Revenue comes from **sponsorship tiers ($55–$850/mo) that gate code-signed
  agents, SSO, and reporting** — plus a first-party hosted option. Their code-signing cost (~$62K/mo at
  their signing volume) was the *trigger* for the paywall, and "sponsors came in like crazy."
- **MeshCentral** — Apache 2.0, donation-funded, **no paid tier** and effectively no revenue. The
  cautionary tale: permissive license + no paid line = no business.
- **Fleet** — MIT core + a paid `/ee` directory (open-core); Premium $7/host/mo, cloud or self-hosted.
- **RustDesk** (which Milepost already bundles) — AGPL/GPL core + a paid **Server Pro** tier.
- **Grafana** — relicensed Apache → AGPLv3 to block cloud free-riders, then sells commercial exceptions.

**The through-line:** the durable open-source-RMM revenue lines are (a) **code-signed agents**,
(b) **support SLA tiers**, (c) a **hosted/managed option**, and (d) **commercial licenses/exceptions** —
not per-seat SaaS.

## 4. What Milepost can realistically monetize, and when

### Near-term (does NOT require multi-tenancy) — the Tactical RMM playbook
Each MSP runs its **own** Milepost instance (self-hosted, or 8 West hosts a **dedicated instance per
MSP**). This works with today's single-tenant code **as-is**. Monetize by gating paid value:

- **Code-signed agents** — the single most-proven paywall in this space, **and Milepost already built
  the Authenticode signing pipeline** (v1.0 prerequisite P1, done). This is the strongest card.
- **Support SLA tiers**, **SSO**, **reporting**, and **setup/configuration services**.
- A **migration path** (agent-push + script import) to lower switching cost for adopters.

### Longer-term (Stage B) — true multi-tenant SaaS
Selling subscriptions to many MSPs from one shared platform requires real multi-tenancy (§5). That is a
deliberate, security-reviewed build — design the tenant boundary now, build it when monetization is the
priority.

## 5. How to keep MSPs separate (multi-tenancy options)

Three canonical isolation models (Azure/AWS terms), by effort:

1. **Instance-per-tenant ("silo")** — separate deployment + database per MSP. **Works with today's
   single-tenant code.** Strongest isolation (physical), simplest to reason about; ops-heavy per
   customer, doesn't scale cheaply to hundreds. → **the near-term answer.**
2. **Database-per-tenant** — shared app, separate DB per MSP, with a tenant router in `bootstrap`.
   Middle ground; moderate build.
3. **Row-level ("pool")** — one shared schema with `tenant_id` on every table and every query. Cheapest
   to run, scales best, but **one missed `WHERE tenant_id=…` leaks one MSP's fleet into another's.**
   Biggest security surface; needs a formal security review. → **the Stage B "true SaaS" build.**

**Two hard truths to weigh:**

- AWS explicitly calls the tenancy model a **"one-way door"** — very hard to reverse. Decide
  deliberately, not by drift.
- MSPs increasingly demand isolation **at the data layer, not just the UI**, and are wary of platforms
  "adapted from a single-organization product." Milepost's single-tenant origin means the honest
  near-term story is **physical isolation (instance-per-tenant)**; a future shared model must be
  purpose-built with query-layer enforcement + review, never retrofitted loosely.
- The **2021 Kaseya VSA breach** is the standing lesson: an RMM runs as SYSTEM on every endpoint, so its
  privileged fan-out *is* the blast radius. Multi-MSP tenancy raises those stakes — Milepost's
  kill-switch / no-autonomous-remediation / signed-agent posture is the right defense, and is exactly
  why real multi-tenancy shouldn't ship without a security review.

## 6. Recommendations (for founder decision — nothing here is decided)

1. **v1.0:** do **not** sell to other MSPs. Ship as 8 West's daily driver, dogfood, build the reference
   deployment and credibility. (This is already the plan.)
2. **Licensing (a one-way door — decide before open-sourcing):**
   - **AGPLv3** fits "open-source-first" best — genuinely open (drives adoption), its §13 network
     copyleft blocks a competitor from taking it closed-SaaS, **and** because 8 West owns 100% of the
     copyright it can sell commercial exceptions later (Grafana/MongoDB model). *Require a CLA from any
     outside contributor, or the dual-license option is lost.*
   - **Alternative:** a Tactical-RMM-style **source-available** license that forbids competing SaaS —
     if reserving hosting rights entirely to 8 West matters more than "pure" OSS goodwill.
   - Tracked as its own decision issue.
3. **Near-term revenue (v1.x, no multi-tenancy):** the Tactical RMM playbook — open-source the core,
   gate **code-signed agents** + support SLA behind paid tiers, offer instance-per-MSP hosting. 8 West
   already holds the strongest card (the signing pipeline).
4. **True multi-tenant SaaS:** Stage B — a deliberate, security-reviewed build. Design the tenant
   boundary now; build it when monetization is the priority.

## 7. Sources

Pricing: [Atera](https://www.atera.com/msp-pricing/), [Syncro](https://syncrosecure.com/pricing/),
[NinjaOne](https://www.ninjaone.com/pricing/), [Action1](https://www.action1.com/pricing/).
Open-source models: [Tactical RMM license](https://docs.tacticalrmm.com/license/) +
[sponsor tiers](https://docs.tacticalrmm.com/sponsor/) +
[code signing](https://docs.tacticalrmm.com/code_signing/),
[Fleet](https://fleetdm.com/pricing), [RustDesk](https://rustdesk.com/pricing/),
[MeshCentral](https://github.com/Ylianst/MeshCentral),
[Grafana AGPL relicense](https://grafana.com/blog/2021/04/20/grafana-loki-tempo-relicensing-to-agplv3/).
Licensing mechanics: [AGPL §13](https://www.gnu.org/licenses/agpl-3.0.en.html),
[Apache 2.0](https://choosealicense.com/licenses/apache-2.0/).
Multi-tenancy: [Azure tenancy models](https://learn.microsoft.com/en-us/azure/architecture/guide/multitenant/considerations/tenancy-models),
[AWS silo/pool/bridge](https://docs.aws.amazon.com/wellarchitected/latest/saas-lens/silo-pool-and-bridge-models.html).
Security/market: [Kaseya VSA 2021 (CISA)](https://www.cisa.gov/news-events/alerts/2021/07/04/cisa-fbi-guidance-msps-and-their-customers-affected-kaseya-vsa-supply-chain-ransomware-attack),
[Kaseya–Datto backlash](https://www.thestack.technology/kaseya-datto-buyout-dumpster-fire/),
[SurveyMonkey/Reddit B2B trust](https://www.surveymonkey.com/newsroom/surveymonkey-and-reddit-the-hidden-b2b-journey-2026/).

*Quote-only vendors (NinjaOne/ConnectWise/Datto/Kaseya) publish no list prices; those numbers are
analyst/street estimates. RMM market-size figures were excluded — the available sources disagree by
~10× and are not reliable.*
