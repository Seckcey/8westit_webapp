# Phase 4A.1 — Automation Production-Readiness Audit Surface

**Status: IMPLEMENTED (read-only visibility slice). No automation was activated, no cron/config/DB was
changed, no AI request was made, no script or job ran, and no endpoint was touched. This does NOT complete
Phase 4A.**

Phase 4A is the sprint series that audits and — one controlled step at a time — safely activates the Phase 4
automation subsystem, which is **implemented in code but not verified for production**. This document
describes **Phase 4A.1**, the first slice: an honest, **read-only** readiness surface on the existing
*Automatic Fixes* page (`portal/public/automation.php`).

---

## 1. Why this is the first Phase 4A slice

Before anything is activated, the operator UI should tell the truth about the current state. The *Automatic
Fixes* page previously presented the automation subsystem as an ordinary, ready-to-use feature: a green
"Automatic fixes are ON" banner, and copy that said scheduled tasks "still run". A reader could reasonably
conclude the whole subsystem had been reviewed and blessed for production. It has not.

Phase 4A.1 makes the state **legible without changing it**. It is deliberately the smallest possible
Phase 4A step: it adds a read-only panel and corrects misleading copy, and it doubles as a low-risk portal
runtime change that can later exercise the (now proven) protected production deployment workflow. It touches
no execution path, no switch, no schedule, no cron, no migration, and no AI provider.

---

## 2. Code presence vs. a config switch vs. production approval

These are three different things, and conflating them is exactly the confusion this slice removes:

- **Code presence** — the feature exists in the repository and may run in some environments. It says nothing
  about whether it has been reviewed for production safety.
- **A config switch** (`automation.enabled`, `ai.enabled`) — an operational kill-switch. When on, the
  runtime *can* do the thing. A switch being on is **not** evidence that the thing passed a Phase 4A audit;
  flipping a switch is itself a release (see `CLAUDE.md`).
- **Production approval** — a surface has completed its Phase 4A audit **and** its controlled activation step,
  with Mary + Frankie sign-off. **No Phase 4 surface has this yet.**

The readiness snapshot encodes this distinction directly: even when a master switch is on, the surface is
reported as *enabled but unverified* (`gate_on_unverified`), never as ready. The overall
`production_ready` result is hard-coded **false** for this sprint.

---

## 3. What is code-present, and what remains unverified

Everything below is **implemented in code** and **remains unverified for production** pending its Phase 4A
audit and controlled activation:

| Surface | Code-present | Governing gate | Status this sprint |
|---|---|---|---|
| Script library | yes | none (admin-managed) | audit pending |
| Scheduled scripts | yes | **open question** (see §6) | audit pending |
| Event-driven automatic fixes | yes | `automation.enabled` (master, DEFAULT-OFF) | gated — off, or on-but-unverified |
| Self-healing playbooks | yes | via automations (`automation.enabled`) | audit pending |
| AI Automation Assistant | yes | `ai.enabled` (separate, DEFAULT-OFF) | gated — off, or on-but-unverified; activation-pending |
| Automation activity history | yes | none (display) | audit pending |

The AI Automation Assistant is controlled **separately** by `ai.enabled` and remains **activation-pending**
regardless of the automation switch.

---

## 4. The readiness snapshot (`phase4_readiness_snapshot()`)

The helper lives in `portal/lib/automation.php` and is **pure, deterministic, and presentation-safe**:

- It performs **no** database query or mutation and calls **no** external service.
- It inspects only two **non-secret boolean** gates: `automation.enabled` and `ai.enabled`. A **missing,
  non-array (malformed), or falsey** section is interpreted as **disabled** (`phase4_gate_is_on()`).
- It **never** returns or displays an API key, secret, credential, URL with credentials, provider request
  data, script body, command payload, enrollment key, database information, or a raw configuration array —
  only booleans, known keys, and safe English.
- `production_ready` is **hard-coded false** this sprint. A switch being on yields `gate_on_unverified`,
  never a ready state.

### Returned fields and their meanings

Top level:

- `phase` — the string `"4A"`.
- `production_ready` — always `false` this sprint. Phase 4A is not complete.
- `summary` — a plain-English framing line.
- `gates` — `{ "automation.enabled": bool, "ai.enabled": bool }`. Booleans only; never the source arrays.
- `items[]` — one entry per Phase 4 surface.

Per item:

- `key` — stable identifier (`script_library`, `scheduled_scripts`, `event_automations`,
  `self_healing_playbooks`, `ai_assistant`, `activity_history`).
- `label` — operator-facing name.
- `status` — one of:
  - `audit_pending` — code-present; still needs a Phase 4A review. Not governed by a switch.
  - `gate_off` — the governing master switch is off (or missing/malformed).
  - `gate_on_unverified` — the master switch is on, but the surface is **not** production-approved.
- `gate` — the config switch that governs the surface (`automation.enabled` / `ai.enabled`), or `null`.
- `switch_on` — whether that switch is currently on. `false` for un-gated surfaces.
- `detail` — a short plain-English explanation.

### The read-only panel

`portal/public/automation.php` renders the snapshot as a compact panel **near the top of the page, before**
the script/schedule/automation management sections. It:

- reuses existing Milepost panel/tag/table classes; adds **no** CSS or JavaScript and does **not** bump
  `MP_ASSET_VER`;
- renders **only escaped, server-generated text** (no `innerHTML`, no inline JS, no client-side config
  fetch);
- adds **no** form, button, toggle, POST action, endpoint, query parameter, or configuration editor, and
  exposes **no** path to `config.php`;
- states plainly that it is **informational only and changes nothing**, and distinguishes *switch enabled*
  from *reviewed and production-approved*.

The pre-existing operational ON/OFF banner and all script-, schedule-, and automation-management controls,
authentication, authorization, CSRF, and PRG behavior are **unchanged**. The only copy corrections are to
stop the page implying that the subsystem is production-approved, that an enabled switch means Phase 4A was
passed, or that scheduled scripts have already completed a production-safety audit.

---

## 5. What did NOT happen (boundaries honored)

- No `automation.enabled`, `ai.enabled`, `tools.enabled`, or any other switch was flipped, added, or removed.
- No feature was activated. No script, job, automation, schedule, playbook, AI request, or remote action ran.
- No change to the execution behavior of `script_dispatch.php`, `automation_run.php`, or
  `script_run_on_agent()`; no runtime dispatch path was added or altered.
- No database, migration, or schema change. No cron configuration change.
- No production, cPanel, HostGator, deployment workflow, receiver, SSH key, environment, secret, or Mission
  Control access.
- No agent, installer, MSI, or Authenticode change. The wider-rollout gate remains **CLOSED**.

---

## 6. Explicit Phase 4A follow-ups (for Mary + Frankie)

- **Scheduled-script master gate (open question).** Event-driven automation has a clear master switch
  (`automation.enabled`); scheduled-script dispatch does **not** obviously sit behind an equivalent master
  gate. Whether Phase 4A should introduce one — so scheduled dispatch can be held off until audited the same
  way event automation is — is an open decision recorded here for the next slice. This sprint made **no**
  behavior change to scheduling.
- **The next Phase 4A slice must be separately approved.** Phase 4A.1 is visibility only. Each subsequent
  slice — auditing a surface, and any controlled activation (which is a release, i.e. a switch flip) —
  requires its own Mary + Frankie approval. Nothing here authorizes activation.

---

## 7. Tests

- `portal/tests/phase4_readiness_test.php` — DB-free PHP unit test of `phase4_gate_is_on()` and
  `phase4_readiness_snapshot()`: production-readiness is never true; missing/non-array/false config reads as
  disabled for both gates; a true switch reads as enabled-but-unverified; no injected secret/API-key value
  enters the snapshot; every required surface is represented. It injects config directly and never opens a
  database connection.
- `tests/repo/phase4_readiness_audit.test.js` — repo guard that runs automatically in CI: it drives the PHP
  unit test, statically verifies the page renders the read-only message and adds no new POST action or
  configuration-changing control while preserving the existing forms and CSRF fields, and verifies this
  documentation and the roadmap make no completed-or-production-ready claim about Phase 4 or Phase 4A.

---

## 8. Post-release closeout (added in Phase 4A.2)

**Released and visually accepted.** Phase 4A.1 was merged and deployed to production through the protected
Phase 1E workflow. Production advanced to `d699c26e3a02fd0698bf45975408a6b2046cb1cf`, the deployment applied
exactly the two approved portal files, `config.php` stayed byte-identical, and the login route returned HTTP
200. Frankie then performed the **authenticated visual check** that this document's original report listed as
an outstanding limitation — the readiness panel renders correctly on the live Automatic Fixes page.

**What the panel surfaced.** The visual check found a pre-existing condition that the panel was not built to
hunt for but did reveal: `automation.enabled` was **ON** in production, there were no scheduled tasks, and one
event rule (*Low disk → clear temp*) was **ON** and had **already executed successfully several times**. An
automation surface that Phase 4A had not yet reviewed or approved was live and running a repair script as
SYSTEM on a real endpoint, and had been before Phase 4A began.

**Containment.** Frankie **manually turned that individual rule OFF**. It was **not deleted and not edited**,
so the evidence remains reviewable. No other production setting was changed. This is founder-supplied
authenticated visual evidence — **not a complete database inventory**; no production database was queried to
produce it.

**Resulting follow-up.** The finding is the direct cause of **Phase 4A.2 — Automation Execution Containment
and Safe Defaults**, which closes the open **scheduled-script master gate** question recorded in §6 above (a
new DEFAULT-OFF `automation.scheduled_enabled` gate), forces new schedules and rules to save OFF, prevents an
edit from activating anything, and enforces both master gates server-side on the toggles. See
`docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md`.

Phase 4A.1 remains what it always was — a read-only visibility slice. It **does not complete Phase 4A**, and
the next slice remains **separately approved** work.
