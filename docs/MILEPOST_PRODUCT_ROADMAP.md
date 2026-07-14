# Milepost — Authoritative Product Roadmap

**This is the single authoritative roadmap.** It records founder-approved product decisions and phase
status. Status prose does not live in `CLAUDE.md` (which holds only permanent rules and gates); it lives
here, with evidence. When a phase's status changes, update this document.

Last revised: Sprint 4A.2.

---

## Phase status (authoritative)

| Phase | Title | Status |
|---|---|---|
| Real-Time Foundation & Core Hardening | (see official status wording below) | in progress — verification/consolidation ongoing |
| 1B | CI baseline | implemented (CI green on `main`) |
| 1C | Authenticode readiness | implemented (readiness only; production signing NOT done; gate CLOSED) |
| 1D | Immutable enrollment delivery | implemented, DEFAULT-OFF; production remains legacy |
| **1E** | **Protected GitHub production deployment** | **implemented, configured, and successfully used for the first controlled production bootstrap** (run `29347326080`; accepted SHA `596a2906447de0b465c7e665d7930adce124a591`) |
| 2 | Telemetry / time-series | implemented |
| **3** | **Patch & Software Management** | **implemented** (hardening backlog below) |
| **4** | **Automation & Self-Healing** | **implemented in code; completeness, production deployment, kill-switch state, and controlled activation UNVERIFIED pending Phase 4A** |
| **4A** | **Automation production audit & controlled activation** | **current priority — in progress; NOT complete** |
| **4A.1** | **Automation production-readiness audit surface** | **released and visually accepted — read-only visibility slice (no activation)** |
| **4A.2** | **Automation execution containment & safe defaults** | **this sprint — DEFAULT-OFF scheduled-script gate, saves never activate, toggles gated server-side (no activation)** |
| 5.1 | Technician Workspace | code present; review + activation pending |
| 5.2 | Live background terminal | not started |
| 5 (remaining) | — | not started |
| 6, 7, 8, 9 | — | not started |

> **Official Phase status wording (do not paraphrase):** the earliest phase is
> *"Real-Time Foundation and Core Hardening. Significant functionality has already been implemented in code
> and exercised in production, while verification, documentation, architectural consolidation, security
> hardening, and rollout controls remain in progress."* See `CLAUDE.md` and
> `docs/PHASE_1A_VERIFIED_CURRENT_STATE.md`.

---

## Phase 3 — Patch & Software Management: IMPLEMENTED

Phase 3 (Windows Update patch scan/report and winget third-party app patching) is **implemented**. **Do
not schedule another full Phase 3 build.** Instead, keep a **Phase 3 hardening backlog** (incremental,
not a rebuild):

- **Driver / no-KB targeting** — updates without a KB id (drivers, some cumulative packages) are not
  precisely targetable yet.
- **Machine-context winget limitations** — the agent runs winget as LocalSystem, so user-scoped installs
  may not appear or update.
- **Broader rollout evidence** — more fleet-wide validation data before treating patch actions as
  low-risk at scale.
- **Rollback limitations** — patch/winget actions are fix-forward; there is no automatic uninstall/rollback.

These are tracked as hardening items, addressed opportunistically; none blocks other phases.

---

## Phase 4 — Automation & Self-Healing: IMPLEMENTED IN CODE; ACTIVATION UNVERIFIED

**Phase 4 is implemented in code, but completeness, production deployment, production kill-switch state,
and controlled activation remain unverified pending Phase 4A.** A later **Phase 4A** sprint must **audit
and safely activate** each of the following, one controlled step at a time, behind its existing
DEFAULT-OFF `config.php` kill-switch:

- the **script library**;
- **scheduled scripts**;
- **event-driven automation**;
- **self-healing playbooks**;
- the **AI Automation Assistant**;
- **automation activity history**;
- the relevant production `config.php` **kill switches** (`automation.enabled`, `ai.enabled`, `tools.enabled`, …).

**Do not claim the script library, scheduled scripts, event-driven automation, self-healing playbooks, the
AI Automation Assistant, or activity history are production-ready until Phase 4A audits them.** Until Phase
4A completes its audit + controlled activation, these features remain code-present but not
production-activated. Flipping any of these switches is a release and requires Mary + Frankie approval.

**Phase 4A is in progress and is NOT complete.**

**Phase 4A.1 — released and visually accepted.** It added a read-only production-readiness surface on the
*Automatic Fixes* page (`portal/public/automation.php`, driven by `phase4_readiness_snapshot()` in
`portal/lib/automation.php`). It changes no configuration, enables nothing, enqueues no work, contacts no AI
provider, and reports overall production-readiness as **false**. It was deployed through the protected Phase
1E workflow (production advanced to `d699c26e3a02fd0698bf45975408a6b2046cb1cf`) and Frankie confirmed the
panel by authenticated visual check. That check revealed a **pre-existing** condition: `automation.enabled`
was ON in production and one event rule (*Low disk → clear temp*) was ON and had already run successfully
several times. Frankie **manually turned that rule off**; it was not deleted or edited. This is
founder-supplied visual evidence, **not a complete database inventory**.

**Phase 4A.2 — the current in-progress containment slice.** It is the direct response to that finding: a new
DEFAULT-OFF `automation.scheduled_enabled` master gate for scheduled dispatch (checked before any database
access), new schedules and rules that always save OFF, edits that can never activate, and both master gates
enforced server-side on the toggles (turning OFF always remains available). It **activates nothing** and
completes neither Phase 4 nor Phase 4A. See `docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md` and
`docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md`.

**No automation is approved for unrestricted production use.** Until Phase 4A completes, no event rule or
scheduled task should be re-enabled, and flipping either master gate remains a release requiring Mary +
Frankie approval.

---

## Current priority order (authoritative)

**Phase 1E is implemented, configured, and has been successfully used for the first controlled production
bootstrap** (GitHub Actions run `29347326080`; accepted production SHA
`596a2906447de0b465c7e665d7930adce124a591`; bootstrap baseline
`5432d572232aef300be20e2a9beeb84886e4b08e`). Future production deployments start with
`expected_current_sha=596a2906447de0b465c7e665d7930adce124a591`. See
`docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md`.

1. **Phase 4A** — Phase 4 production audit and controlled activation (**current priority; NOT complete**).
   **Phase 4A.1** added the read-only automation readiness surface (released; visually accepted).
   **Phase 4A.2** (current slice) contains execution: a DEFAULT-OFF scheduled-script master gate, safe-by-
   default saves, and server-side gated toggles. Neither activates anything. Each remaining slice — and any
   controlled activation, which is a switch flip and therefore a release — needs separate Mary + Frankie
   approval. See `docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md` and
   `docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md`.
2. **Phase 5.1** — Technician Workspace review and activation;
3. **Phase 5.2** — live background terminal;
4. **remaining Phase 5**;
5. **Phases 6, 7, 8, and 9.**

---

## Production Authenticode — separate track

Production code-signing (Authenticode) work continues on its own track. It **does not block feature
development**, but it **still blocks wider agent rollout**: the agent MSI and service binary remain
UNSIGNED, and the wider-rollout gate stays **CLOSED** until a real certificate is procured and production
signing is performed. See `docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`,
`docs/PHASE_1C_AUTHENTICODE_READINESS.md`, and `docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`.
