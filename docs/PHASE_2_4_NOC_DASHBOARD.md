# Phase 2.4 slice 1 — NOC dashboard

**Scope:** a bounded, read-only slice of capability 2.4 ("NOC dashboard, per-client health views,
and telemetry performance graphs"). One new page + one new JSON read endpoint + one pure lib. No
schema change, no write path, no gate touched, no activation, nothing Mission Control reads
changed.

## What shipped

- **`portal/lib/noc.php`** — the pure `noc_snapshot(agents, alerts, patchFleet, patchOn)`:
  fleet KPIs (devices/online/offline, active alerts by severity, devices-needing-updates,
  reboot-pending) and a per-client rollup with **worst-wins health classification**
  (critical → any critical alert or critical updates; warning → any offline device, warning alert,
  pending updates, or pending reboot; ok otherwise), sorted worst-first. Pure (no DB/config), so
  the hermetic suite proves every count.
- **`portal/public/noc.php`** (session page; in the nav under *Monitor*) — KPI strip, the fleet
  performance graph, the client-health board (links to the client dashboard), and *Busiest right
  now* (latest CPU/Memory sample per device in the last 15 minutes, top 8). Read-only: no POST
  handler, no form, no execution/activation control.
- **`portal/public/noc_data.php`** (session JSON read) — fleet-level time-series in the **same
  response shape as `metrics_history.php`**: fleet-average CPU, fleet-average Memory, and
  busiest-device CPU per bucket (inner per-device average first, so one chatty agent can't skew
  the mean; MAX of those per-device averages is the honest "busiest" line). Short ranges aggregate
  raw samples; 30d/90d read the hourly/daily rollup tables through the shared
  `telemetry_source_for_range()` resolver — the first *fleet-level* consumer of the rollups.
- **Chart reuse, not a fork:** `app.js`'s dependency-free SVG chart gained a
  `data-metric-history-src` override; the NOC card points it at `noc_data.php` and every other
  behaviour (ranges, legend, empty state, 60 s refresh) is the identical shared code.
  `MP_ASSET_VER` bumped.
- **Honesty:** every reader returns `[]` for both "nothing" and "unavailable", so empty
  sections/zero counts are presented as ambiguous ("no data OR source unavailable"), never as
  proof of health — same posture as the Work Queue.

## Tests

- `portal/tests/noc_test.php` — hermetic, DB-free: KPI counts, per-client aggregation and
  attribution (unknown-agent alerts hit KPIs but no client row; `info` never attributed),
  severity clamping, worst-wins classification, worst-first ordering, the patch-off guard (a
  stale patch map must not leak into counts or health when `patch.enabled` is off), and the
  honest-empty flag.
- `tests/repo/phase2_4_noc.test.js` — runs the hermetic suite in CI and pins: lib purity; page
  consumes the snapshot; **read-only posture** (no POST/CSRF/form/write/dispatch/audit anywhere in
  the slice); documented auth classes (and the control-plane contract inventories both endpoints);
  shared-chart reuse (src override present, no inline SVG fork); nav link; ambiguity language.

## Deliberately out of scope

- NOC *workflow* (acknowledge/assign/mute from the board) — the board links to the existing
  action pages instead; adding actions would change this from a read slice to a write slice.
- Per-site drill-down and non-% gauge graphing (network/temperature fleet views).
- Any alerting/baseline logic — that is capability 2.3's slice.

## Mission Control

Nothing MC reads was touched: no `jobs`/`agents`/`alerts` schema or write change; two new
session-authed read surfaces and one pure lib. The accepted `client.php` route is linked, not
modified.
