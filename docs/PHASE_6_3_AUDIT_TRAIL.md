# Phase 6.3 slice 1 — Audit-trail review & export (2026-07-19)

**What shipped:** the first fleet-wide review surface over the existing `audit_log` — who did what,
on which device, from where, when:

- `portal/public/audit_trail.php` — **admin-only** (rows expose operator usernames and source IPs),
  read-only, newest-first; window pills (24 h / 7 / 30 / 90 days), strict filters (action / user id /
  device id), capped at 500 rows with an honest *"showing X of N"* count. Agent labels deliberately
  include **archived** devices — an honest trail still names actors that no longer exist
  (`user #N` / `agent #N` when the row is gone; `system` when there was no user).
- `portal/public/audit_export.php` — the same filters as CSV: fputcsv-only, `no-store`,
  capped at 10 000 rows with the cap stated **inside the file**, and an honest-empty comment row so
  an empty export can never be read as proof that nothing occurred.
- Pure `portal/lib/audit_trail.php` — `mp_audit_filters()` (fail-closed: whitelist window, strict
  action charset, positive-int ids — a malformed filter is dropped, never passed through) and
  `mp_audit_normalize()` (label joins + honesty rules), proven by the 27-check hermetic suite
  `portal/tests/audit_trail_test.php`.

**Safety posture (guard-pinned in `tests/repo/phase6_3_audit_trail.test.js`):** review changes
nothing — no delete, no redaction, no retention control (each would be its own reviewed slice);
all SQL filter values are bound placeholders; row caps are lib constants, never inputs; both
endpoints are inventoried `session-page-admin` in the control-plane contract; the admin nav links
the page.

**What this is NOT:** not CIS baselines, not compliance *reports* (HIPAA/PCI/CMMC/SOC 2 packs), and
not new audit *collection* — every event shown was already being recorded. Those remain open for
6.3 COMPLETE.
