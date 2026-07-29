# Phase 6 Build 6.0b — Catalog signal sources: disk space + event log

**Status: implemented; production application pending (2026-07-29).** Build 6.0a shipped the
MP-ALERT: marker loop with one signal source (`diag_pending_reboot`). This build extends the SAME
convention — no new mechanism — to the two ready-made diagnostics the founder asked for by name:
**disk space** and **event log errors**. The loop is unchanged: a scheduled run that prints the
marker opens an alert (`rule_key=script_signal`) → Phase 8.1 carries it to a Safeharbor ticket → a
later clean run resolves the alert and the ticket closes with its provenance line.

## 1. The two new signal sources

Both thresholds are FIXED and documented in the catalog descriptions (visible in the UI) — v1 has
no per-schedule threshold grammar (kickoff: later slice). The thresholds are deliberately quiet:
they exist to catch real trouble, not background noise.

| Entry | Fires when | Never fires on |
| --- | --- | --- |
| `diag_disk_space` — Disk space usage report | any **fixed** volume **over 10 GB total** with **under 10% free** | removable/USB volumes; tiny recovery/EFI partitions; any non-scheduled run |
| `diag_eventlog_errors` — Event log error summary (24h) | **any Critical** event, or **25+ Error/Critical** events in 24h | ordinary background Error chatter under 25/24h with no Criticals |

Both print their human-readable finding line (`LOW DISK SPACE: …` / `SIGNAL THRESHOLD REACHED: …`)
immediately before the marker, and their full original report content is preserved — the marker is
additive, exactly like the pending-reboot precedent.

## 2. What did NOT change

- No new alert writer, no new endpoint, no UI surface, no migration. The completion hook, marker
  evaluator, dedupe/refresh/resolve choreography, and svc emission are all 6.0a's, untouched.
- Imported copies are NOT auto-updated. The catalog import machinery treats an edited template as
  `differs`; re-importing overwrites the library row, bumps its version, and — by the standing
  version-bound approval rule — stales its approval until a one-click re-approval. Schedules keep
  running the previously approved body until then (fail-closed, unchanged).
- Severity grammar stays out of scope: findings open as `warning`.

## 3. Tests and guards

- Repo guard `tests/repo/phase6b_catalog_signal_sources.test.js` pins: exactly one marker per
  template, the exact threshold expressions, the preserved report sections, the honest descriptions,
  the pending-reboot template unchanged, and exactly three marker-carrying entries total (no silent
  sprawl).
- The catalog hermetic suite (`portal/tests/script_catalog_test.php`) re-validates the full catalog
  (40 entries, description length caps, fingerprints) — description edits are fingerprint-neutral by
  design; body edits change fingerprints as intended.
- The 6.0a hermetic suite and guard are untouched and must stay green.

## 4. Production application record

- Pending: deploy, then founder imports/schedules the two diagnostics on a dogfood device
  (8WV-FRANKIE) the same way he set up the reboot check — his own clicks, no code path. Evidence
  (first open + first auto-resolve per source) lands here when captured.
