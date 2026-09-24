# Milepost — Stopping-Point Assessment & Mission Control Handoff

> **September 24 IT 365 closeout:** [current stopping point](IT_365_STOPPING_POINT_2026_09_24.md)
> records enabled onboarding, accepted releases and remaining work. Earlier dated
> checkpoints below retain their original evidence; they do not override this activation.

**Date:** 2026-07-07
**Author:** Opus (repo analysis; documentation only)
**Repo state at assessment:** `main` @ `240da5f` ("Add reusable UX clarity components")
**Scope of this document:** Assessment + documentation ONLY. No application behavior, schema, auth,
installers, agents, remote commands, AI scripting, or deployment logic was changed.

> **Status banner (2026-08-02):** This is a **historical point-in-time assessment (2026-07-07)**. The
> freeze it recommended was lifted by subsequent founder decisions and development resumed — Phases
> 5–8 slices shipped and **v1.0 was DECLARED 2026-07-20**. The identity/tenancy question it poses has
> since been answered in production: suite identity lands via **8 West ID SSO** (CLAIMS_CONTRACT_V1
> rev 2 — Milepost keeps its staff-only `users` table; no customer logins in Milepost). For current
> status see [`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md).

> This is a decision/handoff document for Frankie + Mary (product/approval) and a scoped brief for
> Fable's later review pass. It intentionally does **not** propose code changes — it maps where we are,
> what is safe to freeze, and what to think about before technicians and before Mission Control.

> **Update (2026-07-07):** The Mission Control ↔ Milepost identity/tenancy model has been DECIDED
> (Option C — separate identities now, neutral OIDC/SSO later). The authoritative decision record is
> **`docs/MISSION_CONTROL_MILEPOST_IDENTITY_ARCHITECTURE.md`** — read it alongside §3 (Auth/roles) and §4
> (Mission Control integration) below.
>
> **Correction (2026-07-13).** This banner previously described Option C as *"separate identities now,
> **signed read-only API next**, neutral OIDC/SSO later"* — which framed the signed API as the approved,
> scheduled successor stage. **Withdrawn.** The signed read-only API is a **proposal for a separate Mission
> Control project and is NOT authorized here.** The **current** cross-product data path is Mission Control's
> **existing read-only database connection** to Milepost source data: **live, load-bearing, and to be kept
> operational, read-only, and unmodified** (no write permission; no job-creation, command, remote-action or
> autonomous-remediation path; no change to its DB user, grants, connection method, integration path, or
> consumed field meanings). Calling the API "next" invited exactly the misreading that gets a live consumer
> broken — that the DB connection is a stopgap already slated for replacement. It is not.

---

## 1. Executive summary

Milepost is a **live, production, single-tenant RMM** for the MSP 8 West IT. It has grown fast and is
now feature-rich: real-time presence/metrics, telemetry history, smart alerting, patch management
(scan/install/ring-rollout/rollback), third-party (winget) patching, software/license inventory,
scripting + scheduled + event-driven automation, an AI Automation Assistant, and a governed remote-action
layer. Most advanced subsystems ship **behind DEFAULT-OFF config kill-switches**, so the running surface
area is smaller than the code surface area.

The single most important structural fact for the Mission Control direction: **Milepost has no
customer/business-owner identity model.** Every account is 8 West staff (`admin` or `tech`), and there is
**no link between a login and a client (customer business).** "Clients" in Milepost are organizational
folders for devices, not accounts anyone logs into. This is the key thing to reason about *before* we add
technicians or design SSO.

**Recommendation:** This is a **good, natural stopping point.** Freeze feature work now. Do **not** add
technicians, and do **not** start new Phase 5 work, until (a) Fable completes the review pass and (b)
Frankie + Mary make an explicit decision on the Mission Control ↔ Milepost identity/tenancy model. No
urgent blocker was found. A small amount of documentation (this file) is the only change recommended
before the freeze.

---

## 2. Current Milepost status

### 2.1 Completed & live (in production)
- **Phase 1 — Real-time foundation:** WS backend (`realtime/backend/`, no DB — persists via signed
  `/api/svc/*`), agent module, live presence + metrics, policy inheritance (Client→Site→Group→Device).
- **Phase 2 — Monitoring + smart alerting:** telemetry backbone + rollups, threshold engine on the policy
  inheritance model, alert lifecycle (open→ack→resolve), in-app + email + webhook delivery, maintenance
  windows. (Alerting delivery gated by `alerts.enabled`.)
- **Phase 3 — Patch management:** Windows Update scan/report, human-approved install, ring-rollout
  automation, best-effort rollback; winget third-party scan/install; winget-in-rollout; patch-compliance
  report; software inventory + license tracking. (Gated by `patch.enabled` / `winget.enabled`.)
- **Phase 4 — Automation & self-healing:** script library, scheduled scripts, event-driven automations +
  self-healing playbooks, and the **Automation Assistant** (AI-assisted scripting). (Gated by
  `automation.enabled` and `ai.enabled` — both DEFAULT OFF.)
- **Phase 5 — Modern remote tools (Tier A):** Governed Quick Actions + near-real-time command output via
  polling. (Gated by `tools.enabled`.)
- **UX clarity pass (recent, live):** friendlier nav labels ("Updates", "Automatic Fixes", "Automation
  Assistant", "Deploy Agent"), dashboard/device summary panels, and reusable clarity components
  (`.mp-panel`, `.mp-next`, `.mp-empty`, `.mp-adv`, `.alert-warning`).

### 2.2 Built but NOT yet deployed
- **Phase 5 — Technician Workspace (Tier B):** a tabbed device layout (Overview / Actions / Console /
  Software / Scripts / Timeline) rendered over the **same data and same server-side permission gates** as
  the classic `agent.php`. Controlled by `workspace.enabled` (DEFAULT OFF). This is presentation-only —
  no new behavior or permissions — but it is the most recent large addition and has **not** had a review
  pass. It is a prime candidate for Fable review before it is ever flipped on.

### 2.3 Incomplete / partial / deferred (by design)
- **Technicians as real users:** the `tech` role exists in code (login, `require_admin` 403s, tier gating
  in Quick Actions), but **no technician accounts have been created/used yet.** The role's real-world
  behavior is effectively untested in production.
- **No customer/business-owner accounts** at all (see §3).
- **Governed Quick Actions catalog** is intentionally read/standard only — no destructive actions seeded.
- **winget ring automation** exists but winget itself only sees machine-context installs (documented
  limitation).
- **Driver / no-KB updates** can't be selected in the Patch card (KB-targeted install only) — stopgap UI
  in place (greyed rows + footnote), proper fix (install by UpdateID GUID) not built.
- Everything advanced is **OFF by default** in production config — code presence ≠ running feature.

### 2.4 Risky assumptions worth naming
- **"Every logged-in user is trusted 8 West staff and may see every device."** This is a deliberate
  single-tenant design and is fine *today*, but it is the assumption that most directly collides with a
  future customer-facing Mission Control. Do not build anything new that deepens this assumption.
- **No per-user or per-client data scoping exists.** Any future "show this business owner only their
  devices" requirement is currently unsupported and would be a real design effort, not a toggle.
- **Session model is portal-only** (PHP session cookie `EIGHTWEST_RMM`, `SameSite=Lax`). There is no
  token/OIDC/federation seam today.
- **Config-driven kill-switches are the safety model.** Freezing is safe largely *because* risky features
  are off; anyone flipping a switch (`automation.enabled`, `tools.enabled`, `ai.enabled`,
  `workspace.enabled`) is effectively shipping an unreviewed surface. Treat switch-flips as releases.

---

## 3. Auth / users / roles readiness

### 3.1 What exists today
- **Users table** (`users`): `id`, `username`, `password_hash`, `full_name`, `role`, `is_active`,
  `last_login_at`. Passwords via `password_hash()`; login regenerates the session id; failed/success
  logins are audited.
- **Two roles only:** `admin` and `tech`.
  - `admin` — full access incl. Users, keys, destructive/elevated actions, AI save, policy edits.
  - `tech` — dashboard, device views, saved-script run, read/standard Quick Actions, remote-in;
    **blocked (403)** from admin-only pages/mutations via `require_admin()`.
- **Auth surfaces:** session auth for humans (`lib/auth.php`), CSRF tokens for mutations, and a **separate
  agent bearer-token** path (`Authorization: Bearer …`, sha256-hashed, matched against `agents`).
- **Single-tenant:** no organization/tenant/customer column on `users`; **no `users`↔`clients` link.**
  "Clients" are device-grouping folders (customer businesses as *inventory categories*), not login-able
  accounts.

### 3.2 What would make future SSO with Mission Control harder (avoid these)
- **Adding a third, ad-hoc role** (e.g. "client viewer", "owner") *inside the current 2-role string
  column* before the identity model is decided. That bakes in an assumption we may have to unwind.
- **Introducing customer/business-owner logins into Milepost directly.** If Mission Control is the
  owner-facing product, owner identity should almost certainly originate in Mission Control (or a shared
  IdP), not be duplicated as Milepost `users` rows.
- **Hard-coding a second auth path** (e.g. a Milepost-specific API key for Mission Control) that later has
  to coexist with real SSO. Prefer to *decide the identity model first*, then build one seam.
- **Coupling `role` checks to page logic in more places.** Every new `=== 'admin'` / `require_admin()`
  sprinkle increases the cost of a future richer role/permission model.
- **Reusing the session cookie / same-domain assumptions** in a way that a cross-product SSO would have to
  fight (cookie name, `SameSite`, host).

### 3.3 What to avoid doing before the Mission Control identity decision
- Don't add technicians *and* customer-facing roles in the same pass. Technicians are internal staff and
  are low-risk; customer/owner identity is the part that needs the Mission Control decision.
- Don't add per-client data scoping speculatively. Wait until we know whether scoping is enforced in
  Milepost, in Mission Control, or in a shared gateway.
- Don't migrate the `users` schema for tenancy until the model is chosen (single shared IdP vs. federated
  vs. Milepost-as-resource-server).

### 3.4 What should be documented before technician accounts are added
- **Exact tech vs. admin capability matrix** (which pages, which mutations, which Quick-Action tiers,
  remote-in, script run, AI generate/analyze vs. save). Most of this is already enforced in code; it just
  isn't written down in one place.
- **Onboarding/offboarding runbook** for a tech account (create, set role, disable vs. delete, password
  reset, audit trail expectations).
- **What a tech can see:** confirm/record that a tech sees **all** non-archived devices across **all**
  clients (single-tenant), so it's an intentional, communicated decision — not a surprise.
- **Audit expectations:** logins, user changes, and privileged actions are audited; document where to read
  them and what is/ isn't captured.

---

## 4. Mission Control integration readiness

### 4.1 Where Mission Control might eventually read Milepost data
Likely non-technical, owner-facing surfaces:
- **Device / endpoint status per business** (online/offline counts, "everything looks good" health
  summary) — already computed on the Milepost dashboard.
- **Open alerts / issues summary** (count + severity, human-readable) — alert lifecycle already models
  open/ack/resolve.
- **Update / patch health** (up-to-date vs. needs-attention, compliance %) — patch-compliance report
  already aggregates client→site.
- **Support/automation summaries** ("self-healing ran", recent activity) — automation activity log exists.
- **Software / license posture** at a high level — inventory + license tracking exists.

### 4.2 Milepost concepts stable enough to expose later (as *read-only* summaries)
- **Client** (customer business) — the natural join key between products; stable concept.
- **Device / endpoint** online-state + basic identity (hostname/display name, OS, last seen).
- **Alert** severity + status + human summary.
- **Patch/update health** rollups (counts, compliance %), not raw KB lists.
- A **deliberate, versioned, read-only summary API** (mirroring the existing signed `/api/svc/*`
  server-to-server pattern) is the *proposed* long-term shape for exposing these — but it is a **proposal
  for a separate Mission Control project and is not authorized here.** Mission Control must never be given a
  Milepost **login**.
  > **Correction (2026-07-13).** This bullet previously ended *"— not by giving Mission Control a Milepost
  > login or DB access."* **The "or DB access" half is withdrawn: it was factually wrong and operationally
  > dangerous.** Mission Control **already has** a read-only database connection to Milepost source data. It
  > is live and load-bearing. Read as written, this line was an instruction to withhold or revoke a
  > production grant that must stay up. The rule is: that connection **remains operational and read-only**;
  > **no** write permission; **no** job-creation, command, remote-action or autonomous-remediation path; and
  > **do not modify** its database user, grants, connection method, integration path, or the meanings of the
  > fields it consumes. See `CLAUDE.md` → *Mission Control protection rules*.

### 4.3 What should stay internal-only to Milepost
- Raw remote-command / Quick-Action machinery, script bodies, AI prompts/keys, job payloads.
- Agent bearer tokens, enroll keys, RustDesk relay key, service secret, all of `config.php`.
- Threshold/policy internals, patch rollout state machines, and any destructive controls.
- Technician/admin management (Users page, password resets).
- Anything that lets a non-technical owner *act on* an endpoint. Mission Control's first integration should
  be **read-only visibility**, not control.

### 4.4 Naming / role / tenant / customer concepts to clarify NOW
- **"Client" is overloaded.** In Milepost it means "customer business (device folder)". In Mission Control
  it will mean "the owner's business / account". Decide a shared vocabulary early:
  - Suggest reserving **"Account"/"Business"** for the owner-facing tenant concept and keeping
    **"Client"** as Milepost's internal grouping — or explicitly aligning them. Either way, **write it
    down** so the two products don't drift.
- **"User"** in Milepost = internal staff only. Mission Control "user" = business owner/executive. These
  are different populations; don't let the word blur.
- **Tenant boundary:** decide whether the tenant of record is the **Client/Business** (shared by both
  products) and whether Mission Control or Milepost is the source of truth for that mapping.
- **Site / Group / Device** naming is consistent and fine to keep.

> Nothing above requires a code change now. It requires a **decision** (Frankie + Mary) and a written
> glossary before either product hard-codes the other's assumptions.

---

## 5. Fable review scope (tight, usage-conserving)

Give Fable a **bounded** brief so the pass is efficient. Recommended focus, in priority order:

1. **Mobile UI (highest value — Frankie already flagged it).** See §6 for exact files/areas. This is where
   the biggest, most visible wins are for a small-business-owner audience.
2. **Security review of the most recently added, least-reviewed surfaces:**
   - Technician Workspace Tier B (`workspace.enabled`) — presentation over existing gates; confirm no
     permission leakage in the tabbed layout.
   - Governed Quick Actions (`tools.enabled`) — param validation / escaping / tier→role gating.
   - Automation Assistant / AI (`ai.enabled`) — API key never reaches the browser, rate limit, refusal
     handling, generated scripts never auto-run.
   - Confirm the tech (403) boundaries hold on every admin-only mutation before we actually create techs.
3. **Confusing workflows / page purpose:** does each nav page have an obvious, single, non-engineer
   purpose? (Candidates to sanity-check for a non-technical owner: "Automatic Fixes", "Automation
   Assistant", "Updates" vs. "Software", "Deploy Agent".)
4. **Clear language:** labels, empty states, error text, tooltips — plain-English, owner-friendly.
5. **Obvious risk before migration / future SSO:** anything that would make a shared-identity model or a
   read-only Mission Control summary API harder or unsafe.

**Out of scope for Fable this pass (to conserve usage):** new features, refactors, schema changes,
deployment changes, agent/installer changes, and anything gated OFF that we don't intend to turn on soon.
Fable's changes will be reviewed/approved by Frankie + Mary (not Opus).

---

## 6. Mobile / UI areas to review (do NOT fix in this task)

> **Status correction (2026-07-13) — READ THIS BEFORE ACTING ON §6.**
> This section was written on 2026-07-07 and describes the state of the code **at that time**. Two of its
> findings have since been addressed in the branch `ux/mobile-nav-and-responsive-tables`. **Do not rebuild
> them.**
>
> | §6 finding | Current status |
> |---|---|
> | *"there is no hamburger/collapsed menu"* | **NO LONGER TRUE — implemented.** `layout_header()` renders a `.nav-toggle` button (`aria-expanded` / `aria-controls="topnav"`) and `app.js` drives open/close, Escape, link-click-close, and a desktop-resize reset. |
> | *"Wide data tables have no responsive strategy"* | **NO LONGER TRUE — implemented.** At ≤780px each `.grid` table is its own scroll container, so a wide table scrolls **inside its own box** regardless of nesting (card, `<form>`, `<details>`) instead of pushing the page sideways. |
> | *"Only two CSS breakpoints exist today (780px, 680px)"* | Stale. A mobile layout block now exists at ≤780px. |
>
> **Scope of that correction, stated precisely:**
> - This work is implemented by **PR #3** (`ux/mobile-nav-and-responsive-tables`). **GitHub PR #3 is the
>   authoritative source for whether it has reached `main`** — check it there rather than trusting any
>   merge-state claim written into this document. Either way: **do not rebuild the implementation.**
> - **Merge status does not establish deployment status.** Do not claim production received these changes
>   unless a later approved release or deployment record confirms it.
> - The remaining §6 items below (`.page-head` cramping, device-page density, `.folder` summary crowding)
>   are **still open** and are the right place for a follow-up. **`_style-preview.html` navigation parity is
>   NOT among them — PR #3 closes it** by adding the matching toggle and `id="topnav"` to the preview. Do
>   not redo it.
>
> The original 2026-07-07 text is preserved verbatim below as the historical record.

Frankie observed mobile layout looks wrong on many pages. From the CSS/templates, the likely root causes
and the specific places for Fable to inspect:

- **Top navigation is the #1 problem.** `portal/lib/render.php` (`layout_header()` → `.topbar`/`.topnav`)
  renders ~10 inline links (Dashboard, Clients, Alerts, Updates, Software, Automatic Fixes, Automation
  Assistant, Deploy Agent, Users, account name, Sign out). In `app.css` the only mobile handling is a gap
  reduction at `@media(max-width:780px)` — **there is no hamburger/collapsed menu**, so the nav will
  overflow or crowd badly on phones. This alone will make most pages "look wrong" on mobile.
- **Wide data tables have no responsive strategy.** `.grid` (in `portal/public/assets/css/app.css`) has no
  generic horizontal-scroll wrapper or stacked-row mode. Pages with wide tables will overflow on phones:
  - `portal/public/index.php` (8-column dashboard table)
  - `portal/public/clients.php`, `alerts.php`, `patches.php`, `software.php`, `users.php`
- **`.page-head`** uses `display:flex; justify-content:space-between` with stat pills — likely cramped on
  small screens (title + pills on one row).
- **Device page density.** `portal/public/agent.php` (classic layout) stacks many dense cards; the live
  metrics grid uses `auto-fit minmax(150px,1fr)` (probably OK), but the overall density is worth a mobile
  look. The **Technician Workspace Tier B** tabs already have an `@media(max-width:780px)` rule and a
  scrollable tab strip — verify it actually works on device before it's ever enabled.
- **Inline forms** (`.inline-form` on `users.php`, rule editors on `alerts.php`, Quick-Action param rows)
  — confirm they wrap cleanly and inputs are tap-friendly.
- **`.creds` / remote-in** rows and the deploy form (deploy form already has an `@media(max-width:680px)`
  breakpoint — lower risk).

**Files Fable should focus on for mobile:**
`portal/lib/render.php`, `portal/public/assets/css/app.css`, `portal/public/assets/js/app.js`, and the
table-heavy pages listed above. Only two CSS breakpoints exist today (780px, 680px); a small-business
audience on phones needs a real nav pattern + table handling.

---

## 7. Deployment / root safety map (current HostGator reality)

> **Do not change deployment paths or app behavior.** This section is documentation of the *current* live
> reality so future work doesn't put files at the wrong level. The root was changed after a prior bad
> extract, so the layout below is the corrected, authoritative one.

> **Terminology correction (2026-07-13).** The paths below are the founder's decision and are unchanged.
> Only the *wording* is corrected: this record originally called `…/webapp/portal` the **"document root"**,
> which conflated three separate things and could put files at the wrong level — the exact harm this section
> exists to prevent. The corrected vocabulary is:
>
> | Term | Value |
> |---|---|
> | **Approved Milepost production portal path** | `public_html/8westit/webapp/portal` |
> | **Approved production installer directory** | `public_html/8westit/webapp/portal/installers` |
> | **Repository source-tree public web directory** | `portal/public` |
> | **Actual web-server vhost DocumentRoot** (`support.8westit.com`) | **`public_html/8westit/webapp/portal/public`** — **VERIFIED 2026-07-17** |
>
> **The decision recorded here fixes where the Milepost application tree lives on the server. It did NOT
> establish which directory the web server is configured to serve** — that was a separate fact, and it has
> since been **measured** (2026-07-17) from the live LiteSpeed PHP SAPI rather than guessed. `U10` in
> `PHASE_1A_GAPS_AND_NEXT_SPRINT.md` is **RESOLVED**. The terms remain distinct: DocumentRoot nests inside
> the approved portal path; it is not a synonym for it.

- **Approved Milepost production portal path** (where the Milepost application tree lives on the server):
  `public_html/8westit/webapp/portal`
- **Approved production installer directory** (installer / template working path):
  `public_html/8westit/webapp/portal/installers`
- **8westit.com marketing / front site (separate product):**
  `public_html/8westit`
- **Do NOT assume** the Milepost application tree lives at `public_html/8westit/webapp` — it lives at <!-- allow-stale-path -->
  `…/webapp/portal`.
- **Sibling-path implication:** the app resolves shared code via `../lib`, `../config`, etc. relative to
  `APP_ROOT` (defined in `portal/lib/bootstrap.php` as the parent of `portal/lib/`). That means `lib/`,
  `config/`, `cron/`, `db/` and `public/` all sit **together under `…/webapp/portal/`** (i.e.
  `…/webapp/portal/lib`, `…/webapp/portal/config`, `…/webapp/portal/public`, …), *not* under `…/webapp/`.
  When uploading/zipping, preserve this level or the `../lib` includes and the gitignored `config.php`
  (secrets) won't resolve. **This says nothing about which of those directories the vhost serves** — see the
  correction note above.
- **Other live infra (unchanged, for context):** real-time backend `milepost-rt` on the BTCPay VPS
  (`/opt/milepost`, `wss://rt.8westit.com/agent`); agents on Windows endpoints.

> **Correction (2026-07-13) — the `milepost-rt` line immediately above is NOT verified fact.** It is
> preserved as the historical record, but **none of it may be treated as current production truth**:
>
> - The **host identity is UNVERIFIED.**
> - The **host role is UNVERIFIED** — the "BTCPay VPS" claim is one unconfirmed documentation statement;
>   another document instead describes a box running a RustDesk relay.
> - The **repository checkout path is UNVERIFIED.** **`/opt/milepost` and `/opt/milepost-rt` are
>   CONFLICTING DOCUMENTATION CLAIMS** — the repository states both, and neither has been confirmed.
> - The **reverse-proxy relationship is UNVERIFIED** (nginx-proxy vs Caddy — two mutually exclusive
>   committed configurations).
>
> The authoritative, per-field status is
> [`docs/deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md), which
> labels each field VERIFIED, UNKNOWN, or CONFLICTING DOCUMENTATION. **No host, path, role, or proxy above
> may be treated as current production fact until read-only evidence is supplied by Frankie and approved by
> Mary and Frankie.** No server was inspected to resolve this.

**Path-safety rule for future work:** never place Milepost application files under `public_html/8westit`
(that's the marketing site) or bare `public_html/8westit/webapp` (which is *not* the approved Milepost <!-- allow-stale-path -->
production portal path). Milepost lives under `public_html/8westit/webapp/portal`.

---

## 8. Recommended stopping point

**Freeze here.** Concretely:
- **Yes, freeze before technicians.** Adding techs is low-risk *technically*, but the tech experience and
  the "what can a tech see/do" story should be reviewed (Fable) and documented (§3.4) first, and it
  shouldn't be entangled with the still-undecided customer/owner identity model.
- **Finish before freezing:** nothing code-wise. The only recommended pre-freeze action is this document.
  Optionally, capturing the tech/admin capability matrix (§3.4) as a short doc would smooth the eventual
  technician rollout — but that's documentation, not code.
- **Avoid new feature work until Fable's review.** Do not start new Phase 5 work, do not flip any
  DEFAULT-OFF kill-switch as part of "just finishing", and do not enable the Technician Workspace (Tier B)
  until it's been reviewed.

No urgent blocker was found that requires a code change before freezing.

---

## 9. Recommended next step after this document

1. **Frankie + Mary decide the identity/tenancy model** for Mission Control ↔ Milepost (single shared IdP
   vs. federated SSO vs. Milepost as a read-only resource server behind Mission Control). This unblocks
   both technicians-with-clean-roles and the Mission Control integration.
2. **Run the scoped Fable pass** (§5): mobile UI first, then security of the newest surfaces, then
   language/workflow clarity. Frankie + Mary approve Fable's changes (Opus does not gate them).
3. **After Fable:** write the tech/admin capability matrix + onboarding runbook (§3.4), *then* add
   technicians.
4. **Later (post-decision, and NOT authorized here — a separate Mission Control project):** design a
   versioned, read-only Milepost → Mission Control summary API on the existing signed `/api/svc/*` pattern
   (§4.2). Never give Mission Control a Milepost **login**. **Do NOT read this as "remove its DB access"** —
   Mission Control's existing **read-only database connection is live, load-bearing, and must remain
   operational and untouched** (no writes, no job creation, no commands, no remote actions, no autonomous
   remediation; no change to its DB user, grants, connection method, integration path, or consumed field
   meanings). See `CLAUDE.md` → *Mission Control protection rules*.

---

## 10. What should NOT be changed yet

Until the Fable review and the Mission Control identity decision are done, do **not**:
- Add technicians as live accounts, or add any new role to the `users.role` model.
- Add customer/business-owner logins or per-client data scoping to Milepost.
- Change auth, sessions, the session cookie, CSRF, or the agent bearer-token path.
- Modify the database schema or run new migrations.
- Change installers, agents, remote commands, Quick Actions, or AI scripting behavior.
- Flip any DEFAULT-OFF kill-switch in production config (`automation.enabled`, `tools.enabled`,
  `ai.enabled`, `workspace.enabled`, `patch.enabled`, `winget.enabled`, `alerts.enabled`,
  `agent_update.enabled`) as a side effect of other work.
- Enable / ship the Technician Workspace (Tier B) before it is reviewed.
- Change deployment paths, or assume a Milepost production portal path other than
  `public_html/8westit/webapp/portal`. (The vhost DocumentRoot no longer has to be assumed: it was
  **MEASURED on 2026-07-17** as `public_html/8westit/webapp/portal/public` from the live LiteSpeed PHP
  SAPI. Use that value — but never *infer* it from the portal path, and if the vhost is reconfigured,
  re-measure rather than guess.)

Documentation-only changes (like this file) remain fine.
