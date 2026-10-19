# Phase 4A.2 — Automation Execution Containment and Safe Defaults

**Status: implemented in code, not activated.** This slice makes Phase 4 automation *fail safer by
construction*. It turns nothing on. It does not complete Phase 4A, and it is not a production sign-off for
any automation surface.

---

## 1. The production finding that motivated this slice

Phase 4A.1 shipped a read-only readiness panel to production. When Frankie logged in and looked at the
Automatic Fixes page — the **authenticated visual acceptance** that Phase 4A.1's report explicitly left
outstanding — the panel did its job and surfaced something nobody had asked it to look for:

- the event-automation master switch (`automation.enabled`) was **ON** in production;
- there were **no** scheduled tasks;
- **one** event-driven rule, *Low disk → clear temp*, was **ON**;
- the activity history showed that rule **had already executed successfully, several times**.

In other words: an automation surface that Phase 4A had not yet reviewed or approved was live, matching real
alerts, and running a repair script as SYSTEM on a real endpoint. It had been doing so before Phase 4A began.
Nothing malfunctioned — the engine did exactly what it was built to do. The problem is that it was never
reviewed and approved to be doing it.

**Frankie manually turned that individual rule OFF.** The rule was **not deleted and not edited**, so the
evidence is preserved for review. No other production setting was changed.

### What this finding is, and what it is not

This is **founder-supplied authenticated visual evidence** — what an operator saw on one page at one moment.
It is deliberately recorded that way, and it is the *only* basis on which this slice was designed.

**It is NOT a complete database inventory.** No production database was queried, no production host was
inspected, and no production state was re-verified to write this document. There may be other rows, other
history, or other state that a single page view does not show. A complete inventory, if one is wanted, is a
separate approval-gated task.

### The design conclusion

The finding is not really about one rule. It is about a set of defaults that made this outcome easy:

- the schedule and rule editors shipped an **Enabled checkbox, pre-checked**;
- both save paths **defaulted a new row to enabled** when the form omitted the value;
- **editing** a rule rewrote `is_enabled` from whatever the form happened to submit;
- scheduled dispatch had **no master gate at all** — an enabled schedule would simply run;
- the toggles **swallowed every failure** and always reported success.

So the safe path depended on an operator noticing a checkbox. Phase 4A.2 removes that dependency.

---

## 2. Two independent master gates

| Gate | Governs | Default |
|---|---|---|
| `automation.enabled` | Event-driven automatic fixes / self-healing (`cron/automation_run.php`) | **OFF** |
| `automation.scheduled_enabled` | Scheduled-script dispatch only (`cron/script_dispatch.php`) | **OFF** |

`automation.scheduled_enabled` is **new in this slice**. The existing `automation.enabled` key is unchanged —
not renamed, not reinterpreted, not widened.

**Neither gate implies the other.** Turning on event automation does not open scheduled dispatch, and vice
versa. Both are proven independent by test.

**Missing means OFF.** A missing key, a missing `automation` section, or a malformed (non-array) section all
evaluate to OFF. The gate helpers fail closed by construction, so a truncated or hand-edited `config.php`
cannot silently open an execution path.

**Turning either gate on is a release**, requiring Mary + Frankie approval. It ships a previously-unreviewed
execution surface. It is *not* a Phase 4A sign-off, and the readiness panel says so: a gate that is on reports
as `gate_on_unverified` — enabled, but not production-approved — never as ready.

### The scheduled gate runs before the database

`cron/script_dispatch.php` checks `scheduled_scripts_enabled()` immediately after loading its library and
**before it calls `db()`**. While the gate is off the dispatcher opens no database connection, queries no
schedule, claims no row, stamps no `last_run_at`, and enqueues no job — *even for a schedule whose own status
shows On*. It prints one status line and exits 0.

This is proven behaviourally, not by assertion: the test points the fixture at an unreachable database, so a
dispatcher that ever reached `db()` with the gate off would fail loudly. A control run with the gate on shows
exactly that failure — which is what makes the OFF result meaningful.

---

## 3. Saving never activates

- **A new schedule or rule always saves OFF**, whatever the form or a crafted POST body submits.
- **Editing an existing one never changes whether it is on.** `is_enabled` is absent from both UPDATE
  statements, so an edit cannot enable *or* disable a row.
- **Activation is a separate, explicit action** — the Turn on toggle, and nothing else.

The policy lives in one pure helper (`saved_is_enabled_value()`) that **ignores the submitted input
entirely**. A crafted `is_enabled=1` POST therefore has nothing to act on: there is no code path from a save
to an activation. The Enabled checkbox is gone from both editors, and the editor JavaScript no longer treats
enablement as a field — including the Clear button, which used to reset a new row to *enabled*.

---

## 4. Toggles are enforced on the server

`schedule_set_enabled()` and `automation_set_enabled()` now decide **before they mutate**:

- **Turning OFF is always permitted** — regardless of master-gate state. Containment must never be blocked.
  If a rule is running and the switch is off, an operator must still be able to stop it.
- **Turning ON is refused** unless the corresponding master gate is on. The row is not touched, and the
  operator gets a plain message naming the switch that is off.
- **The result is truthful, and it distinguishes a real change from a no-op.** Both functions return a
  structured `ok` / `changed` / `error` result. The mutation is an **atomic conditional update**
  (`UPDATE … SET is_enabled = ? WHERE id = ? AND is_enabled <> ?`), so the affected-row count itself proves
  whether a transition happened: exactly one row changed is a real transition (`changed = true`); zero rows
  changed with the row confirmed already in the requested state is a **confirmed no-op** (`ok = true`,
  `changed = false`). A missing row, an impossible affected-row count, an unconfirmed final state, or a
  database error returns a generic failure — never a false success, and never a driver message.

The browser asks for confirmation before turning something on (it warns that the item can run scripts as
SYSTEM). Turning off is immediate and asks nothing. **The confirmation is an operator speed bump, not the
security boundary** — the server-side gate is what actually refuses an activation, whatever the browser does.

### Audit

Only an **actual confirmed state change** is audited, as exactly `schedule#123 enabled` /
`automation#456 disabled`. A **repeated same-state toggle request is confirmed as a no-op**: the page shows
truthful neutral copy (*"Schedule was already on. No change was made."*) and writes **no** audit entry, so the
trail never records an enable/disable transition that did not occur. A refused or failed toggle is likewise
**not** audited as a transition. No script body, rule, payload, credential, or configuration content is ever
written to the audit trail.

> **The audit-truthfulness correction.** An earlier draft of this slice confirmed only the *final* state and
> reported success for it, so a toggle request against a row that was already in the requested state could be
> audited as an `enabled` / `disabled` transition even though nothing changed. The toggle now separates a real
> transition from a same-state no-op (above): **only actual confirmed changes receive a transition audit
> entry; confirmed no-ops receive none.**

---

## 5. What this slice deliberately does not change

Script bodies, rule matching, scope matching, cooldown and daily-cap calculation, duplicate-run reservation,
job payloads, manual "Run saved script", existing database rows, automation history, alerts, and agent
behaviour are all **unchanged and byte-identical** — pinned by hash in the repository guard. Containment may
gate *whether* the engine runs; it may not change *how* it behaves.

There is **no migration and no schema change** in this slice.

---

## 6. Honest limits

- **No production activation occurred.** No switch was flipped, no rule or schedule was enabled, and no
  script, job, playbook, or AI request was run. Both new and existing gates ship OFF.
- **Production was not accessed to write this.** The finding is founder-supplied visual evidence, recorded as
  such and not re-verified against production.
- **Existing production rows are untouched.** The safe-by-default save rules apply to what happens next; they
  do not retroactively change a row that already exists. The one rule that was found active was contained by
  Frankie by hand, not by this code.
- **The state of production automation beyond that one page view is unknown** to this slice.
- Deploying this code does **not** turn the containment on for existing rows in the sense of disabling them —
  it prevents the *next* one from being created enabled, and refuses to enable any row whose master gate is
  off.

## 7. What comes next

Until Phase 4A completes, **no event rule or scheduled task should be re-enabled.**

The next Phase 4A slice — reviewing what automation should legitimately be approved for production, and under
what controls — **requires separate approval** from Mary and Frankie. It is not authorized by this slice, and
no part of it is started here.

## 8. Release closeout (deployed and visually accepted)

Phase 4A.2 was merged and deployed to production as part of the **combined Sprint 2.2 + Phase 4A.2 release**:

- **Combined release merge / accepted production SHA:** `f89a31e944fc1a3a58f3990fbef3f2d3da68875b`.
- **Production deployment succeeded** through the protected `deploy-production.yml` path of that time, since removed (main-tip +
  green-push-CI gates, restricted forced-command SSH), applying only the authorized deployable files with a
  rollback backup and a verified receipt; `config.php` remained byte-identical (SHA-256 unchanged) and
  `current.sha` advanced atomically to the release SHA.
- **Automation-containment visual acceptance (founder-supplied):**
  - the **scheduled-script master switch displayed Off** — the new `automation.scheduled_enabled` key is
    absent in production and therefore fails closed;
  - the **event-automation master switch state was displayed truthfully**;
  - the previously-discovered event rule **remained Off** (contained by hand in Phase 4A.2, not re-enabled);
  - the schedule and automation **editors contained no Enabled checkbox**, and saves stated the item stays Off;
  - **no activation occurred** — nothing was switched on during acceptance.

This closeout records a *deployment and visual acceptance*; it is **not** a Phase 4A completion. The follow-on
review packet is Phase 4A.3 (`docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md`).
