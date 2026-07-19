# Phase 2.3 slice 1 — dynamic baselines + anomaly review

**Scope:** the first slice of capability 2.3 ("dynamic baselines, anomaly detection, and
dependency-aware suppression") — previously the only UNBUILT Phase-2 row. It builds the baseline
*engine* and a read-only *review surface*, and deliberately stops before alerting. No schema
change, no write path, no gate touched, no alert raised, nothing Mission Control reads changed.

## What shipped

- **`portal/lib/baseline.php`** (pure):
  - `baseline_stats(rows)` — folds 14 days of hourly telemetry rollups into per-device,
    per-metric statistics: mean/σ overall **and per hour-of-day**, so a device that runs backups
    at 02:00 learns that 02:00 is busy — the spike is *normal at 02:00* and anomalous at noon.
  - `baseline_assess(stats, recent, hod)` — classifies the last few hours against the device's own
    band: `anomalous` (≥3σ **and** ≥15 percentage points off), `elevated` (≥2σ **and** ≥10 pts),
    `normal`, `insufficient` (<3 days of history — refuses to classify), `no_data` (no recent
    samples — honestly ambiguous, never "healthy"). Guards: the σ floor (3 pts) stops a flat-lined
    series turning jitter into a 10σ scream; the absolute floors stop statistically-significant-but-
    practically-trivial deviations from paging anyone; sparse hour-of-day buckets fall back to
    overall statistics.
- **`portal/public/baselines.php`** (session page, in the nav under *Monitor*) — the review board:
  per-device status with current vs expected (band and σ shown), worst-first. Two aggregate
  queries (14-day hourly profile + 3-hour recent averages), all classification in the pure lib.
  **Detects and reports only** — no POST, no form, no alert, no suppression, no action.

## Why alerting is deliberately NOT wired

Baseline-driven alerting changes what operators get paged for — that is a release decision, not a
refactor. The guard enforces the boundary: `lib/alerts.php` and `cron/alerts_dispatch.php` must
not consume the baseline lib until a founder-approved activation slice does it deliberately
(default-off, with its own review). Dependency-aware suppression and broader metric coverage
(disk, network, services) are also future slices.

## Tests

- `portal/tests/baseline_test.php` — hermetic, DB-free: the statistics fold (sample σ, per-hod,
  invalid-row hygiene), every classification tier including both floors, hour-of-day awareness
  (88% at 02:00 normal / same value at 12:00 anomalous), the sparse-hod fallback, the
  insufficient-history refusal, and the honest no-data posture (worst-wins device status).
- `tests/repo/phase2_3_baselines.test.js` — runs the hermetic suite in CI and pins: lib purity +
  detection-only posture (no write/alert/dispatch verbs), the honesty-floor constants, the page's
  read-only posture and stated promises, the contract/nav wiring, and the **alerting-stays-unwired**
  boundary.

## Mission Control

Nothing MC reads was touched. One new session-authed read page and one pure lib; the telemetry
tables are only read.
