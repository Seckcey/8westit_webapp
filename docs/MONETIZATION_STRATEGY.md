# Milepost — Monetization Strategy

> **DECISION (founder, 2026-07-20): Milepost is PROPRIETARY, closed-source, commercial software —
> sold under a subscription/commercial license, the same model as Atera, Kaseya, and NinjaOne.**
> The earlier "open-source-first" strategy is **superseded**. No open-source license is applied; the
> source stays proprietary (all rights reserved) and the repository stays private. There is no
> licensing decision to make and no CLA — the source is simply not published. This section §6 records
> the decision; the market research below (§2–§3, §5, §7) is retained as reference and to show why the
> closed-subscription route is the market-proven one.

**Status: the licensing/business-model question is DECIDED (§6). Market figures are point-in-time and
drawn from the sources in §7; treat quote-only vendor pricing as analyst/street estimates, not list
prices.** The v1.0 boundary is unchanged — v1.0 ships as 8 West IT's own single-operator daily driver
(see [`V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](V1_0_RELEASE_BOUNDARY_PROPOSAL.md)); nothing here is a v1.0
requirement.

---

## 1. The core constraint: Milepost is single-tenant by design

Before any "sell to MSPs" question, the load-bearing fact:

- Milepost is **single-tenant**. Every logged-in user is 8 West staff and may view any non-archived
  device; there is intentionally **no per-client scoping**, and `CLAUDE.md` explicitly says *don't add
  it*. There is no tenant boundary to sell seats behind.
- The `Client → Site → Group → Device` hierarchy is **one MSP's customers**, not multi-MSP tenancy.
- Mission Control is the **customer-facing** product for **one** MSP (8 West), not a multi-MSP control
  plane.
- The repository is **PRIVATE** and carries **no `LICENSE` file** — and per the 2026-07-20 decision it
  **stays that way**: the source is proprietary and never open-sourced.

**Consequence:** Milepost cannot be sold to other MSPs as a hosted multi-tenant SaaS today, and that
is by design, not a defect. The strategic roadmap always placed multi-tenant SaaS in "Stage B"
(post-1.0). What *is* reachable near-term is a different, lower-lift model (§4). **Note: going
closed-source does not change any of this** — the single-tenant architecture and the multi-tenancy
requirement for selling to other MSPs are the same regardless of the source-code license.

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

## 3. How open-source RMMs make money (reference — NOT Milepost's path)

*Retained as reference only. Milepost chose the closed-source subscription model (§6); this section
documents the road not taken.* The open-source analogs monetize like this:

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

> **2026-08-05 — Stage B RULED (Frankie): the staged path is adopted.** The decision paper is
> [`STAGE_B_TENANCY_DECISION_BRIEF.md`](STAGE_B_TENANCY_DECISION_BRIEF.md) (rulings T1–T5 in its
> §6): destination = row-level pool; selling vehicle until the trigger = instance-per-tenant;
> the tenancy-readiness rule is in force now (`CLAUDE.md`); the pool build starts at signed
> tenant #6 or when instance-ops crowd product work; no second tenant on a shared model without
> a formal security review. This section stays as the background summary.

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

## 6. Decision (2026-07-20) and plan

**Milepost is proprietary, closed-source, commercial software** — sold under a subscription/commercial
license like Atera, Kaseya, and NinjaOne. The source is not published; the repo stays private. This
supersedes "open-source-first." What that means concretely:

1. **Licensing: settled.** No open-source license, no AGPL, no CLA — the source is proprietary, all
   rights reserved. Customers get a **subscription/commercial license to use the product**, not the
   code. (The only "license" is the customer terms of service, exactly like the incumbents.)
2. **v1.0:** unchanged — ship as 8 West's own single-operator daily driver. Do not sell to other MSPs
   yet. Dogfood and build the reference deployment.
3. **Pricing model when selling begins:** the market is splitting into **per-endpoint** (NinjaOne,
   Kaseya) and **per-technician / unlimited-endpoint** (Atera, Syncro), with momentum toward
   per-technician because it doesn't punish an MSP for growing its device count. A challenger's proven
   wedge is **transparent, published, month-to-month pricing with no multi-year lock-in** — the exact
   thing MSPs most resent about the incumbents. Lead with that.
4. **Delivery model:** closed-source subscription is normally **vendor-hosted SaaS**. Selling to other
   MSPs therefore still requires the **multi-tenancy** work in §5 (Stage B, security-reviewed) — closed
   source does not shortcut it. An interim option is **8 West-hosted, one dedicated instance per MSP**
   (works with today's single-tenant code; ops-heavy but no shared-tenancy build).
5. **The signed agent is still an asset, not a paywall now.** Under open-source it would have been the
   thing you charge for; under closed-source the whole product is paid, and Authenticode signing is
   simply table-stakes security/trust (and required for wider rollout regardless).
6. **A migration path** (agent-push from the incumbent RMM + script import) is worth building before
   any real go-to-market, because switching cost is the #1 reason MSPs stay put (§2).

## 6a. What was NOT chosen, and why it's recorded

The open-source options (AGPLv3 with commercial exceptions; a Tactical-RMM-style source-available
license) are **rejected** as of 2026-07-20 — the founders chose to keep the source proprietary to
protect the work and monetize the whole product directly. The analysis is retained above only as the
reasoning behind the decision, not as a live choice.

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
