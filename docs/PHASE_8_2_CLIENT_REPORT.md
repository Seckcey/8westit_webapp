# Phase 8.2 slice 1 — Per-client executive report (2026-07-19)

**What shipped:** a read-only, print-friendly period report for one client —
`portal/public/client_report.php?id=<client>&range=7|30|90` — folding rows the page reads from
existing tables through the pure `mp_client_report()` (`portal/lib/client_report.php`):

- **Fleet** — devices, online/offline now, sites, agent-version histogram (+ not-reported count).
- **Telemetry coverage** — % of expected hourly rollup buckets present per device (full ≥95% /
  partial / none). Explicitly labelled **presence, not uptime**; a fleet with zero coverage rows
  reports *unavailable* (ambiguous), never 0%.
- **Alerts opened in the period** — severity buckets (exact-match only; unknown severities count in
  the total but inflate no bucket), resolved / still-open by status, **MTTR** (mean minutes over
  resolved alerts with both timestamps; `null` when none — never 0), top-5 rules (count desc, ties
  alphabetical).
- **Patch compliance** — reporting / fully-patched / pending / critical / awaiting-reboot device
  counts + average compliance over non-null values only. `patch.enabled=false` → *unavailable*
  ("unavailable is not the same as compliant").
- **Device appendix** — name, site, online tag, agent version, pending updates.

**Safety posture (guard-pinned in `tests/repo/phase8_2_client_report.test.js`):**

- The lib is **pure** (no `db()`/`cfg()`/requires) and hermetically proven
  (`portal/tests/client_report_test.php`, 41 checks) — including **fail-closed cross-client
  isolation**: any alert/patch/coverage row whose `agent_id` is not in the client's agent set is
  dropped, so an over-broad caller cannot leak another client's numbers.
- The page is **read-only** (no POST/forms/writes/dispatch/audit), session-authed
  (`require_login()`), neutral-404 via the hardened `client_dashboard_requested_id()` /
  `client_dashboard_find_client()` route helpers, range strictly whitelisted.
- The rollup reader binds the **canonical** `bucket='hour'` + `metric_key='cpu'` literals
  (regression class: the baselines page shipped an invalid plural bucket value that matched zero
  rows — found and fixed 2026-07-19).
- Reached from the NOC client board (`report` link per client row) and printable via a
  print-stylesheet + Print/PDF button (`.no-print` chrome hidden).

**What this is NOT:** not the 8.2 customer-facing branded portal (customers never see Milepost
pages; Mission Control remains separate and read-only), not scheduled/automated report delivery,
and not a new data pipeline — every number comes from tables that already existed.

**Still open for 8.2 COMPLETE:** the branded customer portal, automated scheduled generation and
delivery (QBR packs), and richer trend content (per-metric graphs embedded in the report).
