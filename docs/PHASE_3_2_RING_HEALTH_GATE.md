# Phase 3.2 slice — health-gated ring promotion (DEFAULT OFF)

**Scope:** the "health gates" gap in capability 3.2. A patch rollout must not promote from one
ring to the next while the current ring's devices are actively alerting — a canary on fire has
already answered the promotion question. Shipped **DEFAULT OFF** with no schema change and
unchanged promotion decisions while unconfigured.

## How it works

- **Config (`config.php` → `patch.rollout_health_gate`), ABSENT = OFF:**
  `['enabled' => true, 'block_on' => 'critical']` — hold promotion while the ring's devices carry
  active **critical** alerts; `'block_on' => 'any'` widens to any severity. Parsing fails closed:
  absent/malformed/not-enabled is OFF.
- **Pure decisions** in `portal/lib/patch_health_gate.php` (`mp_ring_gate_config`,
  `mp_ring_gate_verdict`) — proven hermetically.
- **Applied at the single ring-advance point** in `cron/patch_rollout.php`: when a ring is
  complete and baked and the gate is on, the cron reads the ring devices' active (open **or
  acked**) alert severities and asks the verdict. Blocked → one honest log line
  (`promotion HELD by health gate: …`), an audit observation and return; re-checked next tick. The gate **only ever
  holds** — it never halts, rolls back, or changes rollout/target/job state. The `max_failure_pct` auto-halt and
  the manual rollback recourse are unchanged, and rollout **completion** (the last ring) is never
  gated — there is nothing left to protect.

## Hold visibility and retained history

The Updates page labels a running plan **Held for health** when its latest recorded decision
belongs to the current stage. It shows the recorded alert reason, **first observed** UTC time,
elapsed minutes and a link to review alerts. An acknowledged alert remains active for the existing
gate; resolve the underlying alert and let the normal rollout tick evaluate it again. There is no
new unhold/override action. The health hold takes precedence over a maintenance-window explanation.

Observations use the existing tenant-stamped `audit_log`, action `patch_rollout_health_gate`,
with a `rollout#ID ` prefix and bounded JSON detail (at most the existing 512-character limit).
The already serialized rollout tick records the first blocked observation, a changed reason and
release at the existing advance point. Identical repeated holds do not append a row or reset the
first-observed time. Each changed reason carries that same start. A new hold after a recorded release
starts a new episode. Ring and ring-start values identify the episode; **ring start is never hold start**.

The page includes the latest 20 matching observations per plan, newest first, including release and
older hold reasons. Older rows remain in the existing audit trail under its existing retention rules.
Pausing, stopping or advancing a plan suppresses a current hold assertion/age but retains observations.
After deletion the ordinary audit trail still contains its events. This change neither deletes audit
rows nor changes retention. Release means the existing advance path was reached; it does not certify
device health, and can also occur when the configured gate no longer applies.

These are **recorded decisions**, not a new live alert query. First observed is the first instrumented
blocked evaluation, not the onset of an older hold. Pre-instrumentation starts are unknown and are
never backfilled from plan/ring timestamps. A missing record has `not_recorded` state with null start
and age; unreadable/malformed latest evidence is `unavailable`, and the page states that current hold
state is unknown. Observation storage errors log a bounded diagnostic and add no promotion guard.
An audit outage can leave the last recorded reason stale or miss a transition; it is not proof that a
hold cleared. Source deployment requires no schema migration or config/default change. Existing tenant
audit storage is required for visibility, and live cron/UI acceptance remains a release check.

## Tests

- `portal/tests/patch_health_gate_test.php` — hermetic: config/verdicts, first-observed age,
  reason changes, deduplication, release/re-hold, inactive/history and malformed timestamps;
  actual audit adapters and locked tick against synthetic SQLite rows prove held/acked/cleared
  promotion, default-off, failure halting, tenant isolation and audit-outage behavior.
- `tests/repo/phase3_2_ring_health_gate.test.js` — runs the hermetic suite in CI and pins: lib
  purity + decisions-only; the cron gate is config-gated at the advance point and its block
  contains no rollout/target/job write/halt; audit reads/writes are tenant-bound; safe text rendering
  and no override; the auto-halt survives; active means open+acked; the sample config is commented out.

Source validation for the visibility change (2026-10-10):
`node --test tests/repo/phase3_2_ring_health_gate.test.js tests/repo/patch_lifecycle_serialization.test.js tests/repo/phase3_patching_safety.test.js`
passed all 17 tests with no skips. PHP syntax checks passed for the five changed product PHP files;
`git diff --check` passed. The two bounded observation-unavailable diagnostics are intentional
synthetic read/write failures. SQLite fixtures and renderer execution do not establish MySQL
production, real alert/cron timing, signed-in browser or customer acceptance.

## Activation

Turning the gate on = adding `patch.rollout_health_gate` to production `config.php` — an operator
config decision on the already-gated patch subsystem (`patch.enabled`). Recommended: enable with
`block_on 'critical'` once a rollout is in use.

## Mission Control

Nothing MC reads was touched. Portal rollout JSON adds `health_gate` observation/history fields;
existing status/current-ring/progress and promotion eligibility remain unchanged. No schema change.
