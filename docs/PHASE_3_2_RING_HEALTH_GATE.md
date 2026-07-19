# Phase 3.2 slice — health-gated ring promotion (DEFAULT OFF)

**Scope:** the "health gates" gap in capability 3.2. A patch rollout must not promote from one
ring to the next while the current ring's devices are actively alerting — a canary on fire has
already answered the promotion question. Shipped **DEFAULT OFF** with no schema change and
byte-identical behaviour while unconfigured.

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
  (`promotion HELD by health gate: …`) and return; re-checked next tick. The gate **only ever
  holds** — it never halts, rolls back, or writes anything. The `max_failure_pct` auto-halt and
  the manual rollback recourse are unchanged, and rollout **completion** (the last ring) is never
  gated — there is nothing left to protect.

## Tests

- `portal/tests/patch_health_gate_test.php` — hermetic: fail-closed config parsing, both
  `block_on` modes, verdict counts and honest reasons.
- `tests/repo/phase3_2_ring_health_gate.test.js` — runs the hermetic suite in CI and pins: lib
  purity + decisions-only; the cron gate is config-gated at the advance point and its block
  contains no write/halt; the auto-halt survives; active means open+acked; the sample config
  example is commented out.

## Activation

Turning the gate on = adding `patch.rollout_health_gate` to production `config.php` — an operator
config decision on the already-gated patch subsystem (`patch.enabled`). Recommended: enable with
`block_on 'critical'` once a rollout is in use.

## Mission Control

Nothing MC reads was touched: no schema change; the cron gains one read query and an early return.
