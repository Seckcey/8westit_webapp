# Phase 1.4 — Telemetry retention resolver + rollup consumption

**Scope:** a bounded, portal-side, locally-verifiable slice of capability 1.4 ("time-series
telemetry store"). It closes two of the three named gaps — **retention/scale proof** and
**later-phase consumption** — with no schema change, no migration, no kill-switch, and without
touching the single Mission-Control-relied-upon presence writer.

## What the scout corrected

Retention/pruning is **not missing** — the Phase-2 telemetry backbone already ships tiered
storage (`agent_metric_samples` raw → `agent_metric_rollup` hourly/daily) and a rollup cron that
prunes each tier to `raw_days`/`hour_days`/`day_days` (14/90/730 default). The real 1.4 gaps were:
(a) **zero tests** pinned any of it (the "retention/scale proof not established"), (b) the rollup
tables were **write-only — no reader existed** ("full later-phase consumption not established"),
and (c) the retention/prune math was inlined in the cron, not reusable/testable.

## What changed

- **New `portal/lib/telemetry.php`** — pure, DB-free resolvers (gmdate only):
  - `telemetry_retention(cfg)` — the three windows with defaults + per-tier floors.
  - `telemetry_retention_is_sane(r)` — the strictly-widening invariant (raw < hour < day) that
    makes pruning safe; the cron refuses to run when it fails.
  - `telemetry_prune_cutoffs(nowTs, cfg)` — the three UTC cutoff strings.
  - `telemetry_source_for_range(range)` — where each chart range reads from: 6h/24h/7d → raw
    (downsampled), **30d → hourly rollup, 90d → daily rollup**.
- **`portal/cron/metrics_rollup.php`** now routes retention + cutoffs through the resolver
  (behaviour-identical — the inversion negation and the cutoff math are the same), and gains a
  non-destructive **`--dry-run`** (`MP_TELEMETRY_DRYRUN=1`) that `COUNT`s what pruning *would*
  delete instead of deleting — so an operator can prove the store stays bounded before trusting
  the destructive cron. (Rollup upserts are idempotent, so the dry run still refreshes aggregates;
  only the `DELETE`s are held.)
- **`portal/public/metrics_history.php`** — the 30d/90d ranges are the **first readers** of
  `agent_metric_rollup` (hourly `avg_v` for 30d, daily for 90d, keyed by `bucket`+`bucket_at`);
  the short ranges keep their on-the-fly raw downsampling. Each long range reads the tier whose
  retention covers it (30d ⊂ 90-day hourly retention; 90d ⊂ 730-day daily retention).
- **`portal/public/agent.php`** — two new range buttons (30d/90d). `app.js` already handles any
  `data-range` generically, so no `app.js`/`app.css` change and **no `MP_ASSET_VER` bump**.
- **Tests:** `portal/tests/telemetry_test.php` (26 hermetic, DB-free resolver checks — windows,
  floors, inversion guard, exact cutoffs, range→source incl. rollup routing, range⇄resolver
  lockstep) exercised in CI by `tests/repo/phase1_4_telemetry.test.js`, which also pins the cron +
  history wiring and the untouched presence-write path.

## Deliberately out of scope (why 1.4 stays PARTIAL)

- **Real fleet-scale/retention proof at volume** — the dry-run + tests prove the *logic* bounds
  the store; a load/scale demonstration on a real fleet is separate.
- **Anomaly/baseline consumers** — later Phase-2 capabilities (2.x) will read the rollups for
  thresholds/baselines; only the chart consumes them today.
- **No new index/migration** — the existing rollup PK covers the per-key range read; an additive
  `idx_amr_read` for a future cross-key NOC query shape is deferred (unneeded here).

## Mission Control

MC reads **no** metric/telemetry table (confirmed against the read contract — its surface is
`agents/clients/sites/device_groups/inventory/jobs`). This slice touches only the `agent_metric_*`
tables and does **not** alter the single presence/`last_seen_at` writer in
`api/svc/metrics_snapshot.php` — pinned by the guard. No schema change, nothing MC depends on moved.

## Verification

- Hermetic resolver suite: **26/26**.
- Full repository guard suite + PHP lint + hosted CI.
