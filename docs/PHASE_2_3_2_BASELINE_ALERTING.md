# Phase 2.3 slice 2 — Baseline-Anomaly Alerting (DEFAULT-OFF)

**Status: implemented in code, 2026-07-19. DEFAULT-OFF — `alerts.baseline` absent from `config.php`
= byte-identical behaviour. Turning it on in production is a config release requiring Mary + Frankie
approval (it changes what operators get paged for). Nothing is activated by this slice.**

This is the activation slice the Phase 2.3 baseline work explicitly reserved
([`PHASE_2_3_DYNAMIC_BASELINES.md`](PHASE_2_3_DYNAMIC_BASELINES.md) shipped detection-only and its
guard pinned "baseline-driven ALERTING stays unwired — a separate approval-gated slice"). That guard
was renegotiated in this slice, and now pins the gated shape below instead.

## What it does (when configured)

Every 15 minutes (throttled inside the every-minute `cron/alerts_dispatch.php`, section 1c), the
cron compares each device's recent behaviour (last 3 h of samples) with that device's **own**
learned baseline (14 days of hourly rollups, hour-of-day aware — the same pure
`baseline_stats()`/`baseline_assess()` the read-only Baselines page uses) and:

- **opens** a standard alert (`rule_key` `baseline:cpu` / `baseline:mem`) while a metric is
  **anomalous** — ≥3σ **and** ≥15 percentage points off the learned band (both floors from
  `lib/baseline.php`, unchanged);
- **auto-resolves** it once behaviour is back to **normal**;
- **holds** it open while merely **elevated** (free hysteresis — no flapping);
- decides **nothing** on `insufficient`/`no_data` — **a missing signal is never presented as
  recovery** (a lingering baseline alert with no data is resolved by an operator, honestly).

Everything flows through the **existing engine primitives and outbox**: `alert_insert` →
`alert_enqueue` → the same deliveries, reminder chain (Phase 2.2), maintenance windows (full
suppression, symmetric with threshold evaluation), and dependency suppression (Phase 2.3 slice 3).
**No new schema, table, channel, endpoint, or sender.**

## Configuration (`config.php`, inside the `alerts` block)

```php
// ABSENT = OFF (the shipped default; config.sample.php documents it commented out)
'baseline' => ['severity' => 'warning', 'metrics' => ['cpu', 'mem']],
```

- `severity`: `info` | `warning` (default) | `critical` — the severity baseline alerts open at.
- `metrics`: subset of `['cpu','mem']` (default both) — the only metrics the baseline lib profiles.
- **Fail-closed parse** (`mp_baseline_alert_config()`, pure): any invalid value turns the whole
  feature OFF. A half-understood alerting config never half-runs.
- The master `alerts.enabled` gate governs the entire cron; baseline alerting can never run
  without it.

## Safety posture

| Property | Enforcement |
|---|---|
| Absent config = byte-identical | the entire sweep sits inside `if ($bcfg !== null …)`; no rollup row is read when off (guard-pinned) |
| Decisions are pure + hermetically proven | `lib/baseline_alerts.php` (no db/cfg/require); 28-check `portal/tests/baseline_alerts_test.php` |
| No parallel alert writer | sweep routes only through `alert_insert`/`alert_enqueue`/`alert_resolve` (guard-pinned: no direct `INSERT INTO alerts`) |
| One active alert per (agent, `baseline:<metric>`) | decision dedup against the active map; re-anomalous re-opens nothing |
| Engine lib stays baseline-free | `lib/alerts.php` must not reference the baseline libs (guard-pinned) |
| The Baselines page states the truth | `baselines.php` renders on/off from the same fail-closed parse (guard-pinned), mirroring the Alerts page's escalation-status line |
| Honest messages | "CPU 88% is anomalous vs this device's learned baseline (expected ~30%, band 15–45%, 3.5σ)" — evidence included, never invented |

## What this slice does NOT do

- It does **not** turn anything on. Production `config.php` is untouched by deploys, and no
  `alerts.baseline` key exists there. The flip is its own approval-gated release.
- It does **not** change the baseline statistics, floors, or the read-only Baselines page's
  detection behaviour.
- It does **not** feed automation: baseline alerts are ordinary alerts; every automation gate
  stays OFF/fail-closed and version-bound approval semantics are unchanged.
- It does **not** alert on metrics beyond CPU/Memory (broader coverage remains open scope for
  capability 2.3, tracked in the capability baseline).

## Evidence

- Pure lib: `portal/lib/baseline_alerts.php`; hermetic suite `portal/tests/baseline_alerts_test.php`
  (28 checks, run by the repo guard in CI).
- Cron wiring: `portal/cron/alerts_dispatch.php` section 1c.
- Guards: `tests/repo/phase2_3_baselines.test.js` (renegotiated gating pins + page truthfulness),
  `tests/repo/phase2_3_dependency_suppression.test.js` (the enqueue seam it shares).
- Sample config: `portal/config/config.sample.php` (`alerts.baseline`, commented out).
