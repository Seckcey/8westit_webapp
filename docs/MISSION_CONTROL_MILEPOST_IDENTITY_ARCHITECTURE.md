# Mission Control + Milepost — Identity & Authorization Architecture (Decision Record)

**Status:** APPROVED (Option C) — 2026-07-07
**Approved by:** Frankie + Mary
**Author of basis memo:** Opus (analysis/planning)
**Scope:** Documentation / decision record ONLY. No application behavior, PHP app code, schema, config,
auth, kill-switch, or deployment path was changed by this document.
**Related:** `docs/MILEPOST_STOPPING_POINT_AND_MISSION_CONTROL_HANDOFF.md`

> This is the authoritative decision record for how Mission Control users, Milepost admins, future
> technicians, and customer/business-owner identities relate. It exists so we don't accidentally bake the
> wrong identity model into either product. It is intentionally implementation-free.

---

## 1. Executive summary

Milepost today is a **single-tenant operator tool**: every login is 8 West staff (`admin`/`tech`), sessions
are PHP cookie-based, and "client" is only a **device-grouping folder** (no owner, no login). That is the
correct shape for an internal RMM and must not be reshaped into a customer-facing one.

Mission Control is a **different product for a different audience** — small-business owners/executives. The
single most important rule that follows from this decision: **customer/business-owner identity must never
live in Milepost's `users` table.** Customer identity is born in Mission Control; Milepost stays an internal
system that *exposes read-only summaries*, not a system customers log into.

We have approved **Option C: separate identities now, shared identity/SSO later through a neutral identity
(OIDC) layer** — implemented lazily. Mission Control gets its own clean, multi-tenant auth now; Milepost's
internal auth stays as-is. True SSO is deferred until both products are stable and a neutral OIDC layer is
justified.

**Cross-product data path — current, not aspirational:** Mission Control has an **existing read-only
database connection** to Milepost source data. It is **live, load-bearing, and must remain operational and
read-only.** A signed, versioned, read-only server-to-server API (reusing Milepost's `/api/svc/*` HMAC
pattern) is a **proposal for a separate Mission Control project — it is NOT authorized here**, and nothing
in Milepost may assume it, prepare for it by disturbing the existing connection, or treat that connection as
deprecated.

> **Correction (2026-07-13).** This summary previously said *"the only cross-product bridge is a signed,
> versioned, read-only server-to-server API."* **Withdrawn** — it described the *proposed* end-state as
> though it were the current one, which is precisely how a live consumer gets broken.

This keeps the blast radius smallest today, avoids auth spaghetti, and preserves every future option.

---

## 2. Approved decision: Option C

**Separate identities now; shared identity/SSO later via a neutral OIDC layer.**

Concretely, as approved:
- Mission Control owns customer/business-owner identity.
- Milepost owns devices/endpoints and internal IT operations.
- Milepost remains internal/operator-facing.
- Customer/business-owner users must **not** be added to Milepost's `users` table.
- Separate identities now (each product authenticates its own audience with the right technology).
- **Current data sharing** is Mission Control's **existing read-only database connection** to Milepost
  source data — live, load-bearing, and to be kept operational, read-only, and unmodified.
- A **signed, read-only server-to-server API** is the *proposed* future shape. It is a **separate Mission
  Control project and is NOT authorized here.** Do not treat it as approved or scheduled.
- True SSO is deferred until later, via a **neutral identity / OIDC layer** that both products trust.
- No code changes now.

Options A (Mission Control as IdP for Milepost now) and B (Milepost as IdP for Mission Control) were
rejected: A prematurely couples internal operator tooling to a customer IdP; B is strategically backwards
and forces customer logins into the operator system (the exact anti-pattern this record prevents).

---

## 3. Product boundary

| Question | Decision |
|---|---|
| **What Mission Control owns** | Customer/business-owner **identity & accounts**, billing/subscription, the executive UX, plain-English summaries, and cross-domain business workflows (tasks, ops, support digest) + the owner-facing AI assistant. Mission Control is the **customer's front door.** |
| **What Milepost owns** | Devices/endpoints, agents, RMM telemetry, alerts, patching, scripts/automation, remote actions, technician tooling. Milepost is the **operator's engine room.** |
| **System of record for business/customer identity** | **Mission Control.** |
| **System of record for devices/endpoints** | **Milepost.** Mission Control only ever holds a *reference/summary*, never the authoritative device record. |
| **Milepost audience** | **Internal/operator-facing** (8 West staff, and — later — scoped technicians). Not customer-facing. |

The **business/company** is the conceptual join key between the two products (see §4 and **§9 Stage 2** —
the staged plan; §6 is the numbered SSO approach, which has no "Stages").

---

## 4. Vocabulary decisions (resolve the "client" overload)

To prevent the two products from drifting, these terms are now fixed:

- **Business / Account / Company** = the real-world **customer organization** in **Mission Control**. This is
  what an owner logs in "as." System of record = Mission Control.
- **Client folder** = a **Milepost device grouping** (its current meaning). System of record = Milepost.
  It has no owner and no login.
- **Do NOT overload Milepost "clients" as customer-owned login accounts.** When the products are linked, a
  Mission Control **Business** will map 1:many to Milepost **client folders/sites** via a *separate stable
  reference key* — never by repurposing the existing `clients` row into an account with logins.
- **"User":** in Milepost = internal staff only; in Mission Control = customer owner/staff. Different
  populations — do not blur the word.
- **Site / Group / Device** naming in Milepost is consistent and stays as-is.

---

## 5. Role matrix (target end-state)

| Role | Run actions on devices | View device status | Billing / account settings | See AI summaries | See raw technical logs | Create users | Manage technicians |
|---|---|---|---|---|---|---|---|
| **8 West super admin / owner** | ✅ all | ✅ all | ✅ (both products) | ✅ | ✅ | ✅ | ✅ |
| **Internal admin** | ✅ all | ✅ all | ✅ (internal) | ✅ | ✅ | ✅ (internal) | ✅ |
| **Internal technician** | ✅ governed / tiered (destructive = admin-only) | ✅ all assigned | ❌ | ✅ (operator view) | ✅ | ❌ | ❌ |
| **Customer owner** | ❌ (never direct device control) | ✅ **their business only**, plain-English | ✅ **their account only** | ✅ (owner-friendly) | ❌ | ✅ (their staff, in Mission Control) | ❌ |
| **Customer staff / viewer** | ❌ | ✅ **their business only**, view-only | ❌ | ✅ (if granted) | ❌ | ❌ | ❌ |
| **Device / agent identity** | n/a (it *is* the executor) | n/a | ❌ | ❌ | writes its own | ❌ | ❌ |
| **AI / service account** | ❌ (no autonomous cross-boundary device control) | ✅ scoped read via signed API | ❌ | generates them | ⚠️ scoped, server-side only | ❌ | ❌ |

**Enforced separations:**
- **Acting on devices** is Milepost-internal only. Customers never get device-action capability.
- **Raw logs / KB lists / script bodies / job payloads** stay internal; customers see summaries only.
- **Billing/account** is a Mission Control concern; Milepost has no billing.
- **Creating internal users / managing technicians** is internal-admin only.
- **AI service account** is a *server-side, scoped-read* consumer — never a privileged cross-boundary actor.

---

## 6. Future SSO approach (staged, deferred)

1. **Separate auth now.** Mission Control builds its own clean, multi-tenant auth; Milepost keeps its
   current internal session auth unchanged.
2. **Signed read-only API — PROPOSAL, NOT AUTHORIZED HERE.** *(A separate Mission Control project. Not
   approved, not scheduled, not in scope for Milepost work.)* The **current** cross-product data path is
   Mission Control's **existing read-only database connection**, which stays operational and untouched until
   any such API is separately approved and delivered. The proposal: a versioned, HMAC-signed, **read-only**
   server-to-server API (Milepost → Mission Control), reusing the existing `/api/svc/*` pattern. Mission
   Control's *server* would call it; the customer's browser never touches Milepost.
3. **Neutral OIDC / shared identity later.** When both products are stable and it's justified, introduce a
   **neutral OIDC identity layer** that both trust. Do not retrofit either product as the other's IdP, and
   do not build the IdP prematurely.

---

## 7. Hard rules

These are invariant regardless of implementation details:

- **No customer logins in Milepost.** Customer/business-owner identity never lands in Milepost's `users`
  table (or any Milepost auth store).
- **Mission Control's database access to Milepost is read-only, preserved, and frozen.**
  > **Correction (2026-07-13).** This bullet previously read *"No Mission Control direct database access to
  > Milepost. Mission Control never connects to Milepost's MySQL. All data crosses via the signed read-only
  > API only."* **That was factually wrong and is withdrawn.** Mission Control *does* connect to Milepost's
  > database today, read-only, and that connection is load-bearing. Writing the target end-state as if it
  > were the current state is exactly the failure mode this documentation sprint exists to stop.

  The authoritative rule:
  - Mission Control **currently retains its existing read-only connection to Milepost source data.**
  - That connection **must remain operational and read-only.**
  - Mission Control must receive **no Milepost write permission.**
  - Mission Control must receive **no job-creation, command, remote-action, or autonomous-remediation
    path.**
  - **Do not modify** its database user, grants, connection method, integration path, or the meanings of
    the fields it consumes, during Milepost development.
  - **Future API migration is a separate Mission Control project and is not authorized here.** The signed
    read-only API described in **§6 item 2** (and **§9 Stage 3**) remains a *proposal*, not an approved or
    scheduled change.
- **No customer device actions.** Customers can never trigger a device action (command, script, patch,
  reboot, remote-in) through Mission Control. Control stays internal to Milepost.
- **No raw technical internals to customer users.** No raw logs, KB/update lists, script bodies, job
  payloads, agent tokens, or secrets are ever shown to customer owners/staff — summaries only.

---

## 8. Milepost freeze / do-not-build list

Until the identity model is implemented in the approved staged order, do **not**:

- ❌ Add **production technician accounts** yet.
- ❌ **Link `users` to `clients`** (no user↔client relationship column/table).
- ❌ Add **customer logins** to Milepost.
- ❌ Enable **`workspace.enabled`** (Technician Workspace Tier B stays OFF).
- ❌ Enable **`tools.enabled`** (Governed Quick Actions stays OFF).
- ❌ Enable **`ai.enabled`** (Automation Assistant / AI stays OFF).
- ❌ Change **auth/session behavior** (no new roles in `users.role`; no cookie / SameSite / session changes;
  no second ad-hoc auth path).
- ❌ Change **deployment paths** (the approved Milepost production portal path stays
  `public_html/8westit/webapp/portal`; the approved production installer directory stays
  `public_html/8westit/webapp/portal/installers`; the marketing site stays separate under
  `public_html/8westit`). The actual web-server vhost DocumentRoot was **MEASURED on 2026-07-17** as
  `public_html/8westit/webapp/portal/public` (live LiteSpeed PHP SAPI); do not "align" anything to a guess —
  if it is ever reconfigured, re-measure rather than infer it from the portal path.
- ❌ Change **Mission Control's existing read-only database connection** to Milepost — its database user,
  grants, connection method, integration path, or the meanings of the fields it consumes. It must remain
  operational and read-only. Equally: ❌ grant Mission Control any **write permission**, or any
  **job-creation, command, remote-action, or autonomous-remediation** path.
- ❌ Change the **meaning of the `clients` table** (it stays a device-grouping folder).
- ❌ Add **per-client data scoping** speculatively.

---

## 9. Minimal staged plan (no code)

- **Stage 0 — Documentation / decision.** *(This record.)* Option C ratified; product boundary, vocabulary,
  role matrix, hard rules, and freeze list recorded. Documentation only.
- **Stage 1 — Mission Control auth / account model.** Design Mission Control's multi-tenant model
  (Business → owner + staff seats), modern auth, and an IdP-ready seam (build the seam, not the IdP).
  Milepost untouched.
- **Stage 2 — Milepost identity alignment.** On paper only: define the stable *reference key* that maps a
  Mission Control **Business** to Milepost **client folders** — as a separate reference, never a repurposed
  `clients` row. No customer logins in Milepost.
- **Stage 3 — Signed read-only API boundary.** *(PROPOSAL ONLY — **not authorized here.** This would be a
  separate Mission Control project. Until it is separately approved and delivered, Mission Control's
  existing **read-only database connection IS the integration** and must keep working untouched; nothing in
  Milepost may treat it as deprecated or migrate away from it.)* Design a versioned, HMAC-signed, read-only
  Milepost → Mission Control summary API (device counts, health, alert summaries, patch compliance) on the
  existing `/api/svc/*` pattern. Mission Control server consumes it; customer browser never hits Milepost.
- **Stage 4 — Neutral SSO / OIDC.** When justified, introduce a neutral OIDC identity layer both products
  trust; migrate logins deliberately.
- **Stage 5 — Technician / customer rollout.** Add production technicians (with a documented capability
  matrix + onboarding runbook), then Mission Control customer owner/staff seats, then optionally enable
  Milepost's gated features after their own individual reviews.

---

## Change log

- **2026-07-07** — Created. Records the APPROVED Option C identity decision for Mission Control + Milepost.
  Documentation only; no application, schema, config, auth, or deployment changes.
