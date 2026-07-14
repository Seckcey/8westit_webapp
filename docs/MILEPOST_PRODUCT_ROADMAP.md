# Milepost — Authoritative Product Roadmap

**This is the single authoritative roadmap.** It records founder-approved product decisions and phase
status. Status prose does not live in `CLAUDE.md` (which holds only permanent rules and gates); it lives
here, with evidence. When a phase's status changes, update this document.

Last revised: Sprint 1E.

---

## Phase status (authoritative)

| Phase | Title | Status |
|---|---|---|
| Real-Time Foundation & Core Hardening | (see official status wording below) | in progress — verification/consolidation ongoing |
| 1B | CI baseline | implemented (CI green on `main`) |
| 1C | Authenticode readiness | implemented (readiness only; production signing NOT done; gate CLOSED) |
| 1D | Immutable enrollment delivery | implemented, DEFAULT-OFF; production remains legacy |
| **1E** | **Protected GitHub production deployment** | **this sprint (implementation + tests + docs)** |
| 2 | Telemetry / time-series | implemented |
| **3** | **Patch & Software Management** | **implemented** (hardening backlog below) |
| **4** | **Automation & Self-Healing** | **implemented in code; completeness, production deployment, kill-switch state, and controlled activation UNVERIFIED pending Phase 4A** |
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

---

## Current priority order (authoritative)

1. **Phase 1E** — protected deployment automation (this sprint);
2. **Phase 4A** — Phase 4 production audit and controlled activation;
3. **Phase 5.1** — Technician Workspace review and activation;
4. **Phase 5.2** — live background terminal;
5. **remaining Phase 5**;
6. **Phases 6, 7, 8, and 9.**

---

## Production Authenticode — separate track

Production code-signing (Authenticode) work continues on its own track. It **does not block feature
development**, but it **still blocks wider agent rollout**: the agent MSI and service binary remain
UNSIGNED, and the wider-rollout gate stays **CLOSED** until a real certificate is procured and production
signing is performed. See `docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`,
`docs/PHASE_1C_AUTHENTICODE_READINESS.md`, and `docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`.
