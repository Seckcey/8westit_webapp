# Phase 5.1 — Technician Work Queue

**Status: delivered (read-only, product feature).** A cross-fleet "what needs attention now" page for daily
MSP work. It aggregates existing Milepost data into one prioritized, filterable list with one-click
navigation to the right place. It **changes nothing, runs nothing, and activates nothing** — it only reads
and links.

This is the first genuinely-useful slice of Phase 5.1. The pre-existing per-device **Workspace timeline**
(`agent_timeline.php` behind the DEFAULT-OFF `workspace.enabled` switch) is complementary and its
review/activation remains pending — this slice does not enable it.

## What a technician gets

A new page `portal/public/work_queue.php` (nav: **Work Queue**), listing, most-urgent first:

- **Open alerts** (critical / warning / info; open or acked) → jump to the device.
- **Offline / not-recently-seen computers** (via the existing `agent_is_online()` heuristic — seen within
  2.5× heartbeat, plus real-time presence) → jump to the device.
- **Pending / critical updates** per device (from the existing patch fleet snapshot) → jump to the device's
  updates tab.
- **Recently failed jobs** (`error` / `expired`) → jump to the device.

Each row shows a severity pill, the type, what happened, the computer + client, the age, and a **Go to**
action — reusing the existing `render_agent_operator_action()` so **Remote In** appears exactly when the
device is online and has a RustDesk id (otherwise **View details**). Priority ordering: critical alert >
failed job > critical update > warning alert > offline > pending update.

**Filtering / grouping:** segmented type filters (All / Alerts / Offline / Updates / Failed jobs) with live
counts, plus a text filter over computer / client / description. Filtering is entirely **client-side** over
the already-rendered rows — the inline script issues **no network request** and uses **no unsafe DOM sink**
(it only toggles row visibility).

## Honest empty / error states

The read helpers return an empty result for both "nothing to do" and "the read failed," so an **empty queue
is reported as ambiguous**: the page says the fleet may be healthy *or* a data source may be temporarily
**unavailable**, and points to the Alerts / Updates / Dashboard pages to confirm — it never claims "all
healthy." When the queue is very long it shows the **top N of M** honestly (bounded, most-urgent first).
When the update feature is off (`patch.enabled`), it says so rather than showing zero pending.

## Boundaries

- **Read-only.** No POST, no form, no CSRF, no write SQL, no mutation/execution/activation control. It never
  enables a schedule, automation, script, AI feature, or playbook.
- **No duplicate engine or parallel source of truth.** It reshapes rows the existing helpers already return
  (`alerts_list()`, `patch_fleet()`, the fleet agents query) plus one bounded, fail-closed read-only reader
  for recently-failed jobs (`work_queue_recent_failed_jobs()`). The pure `work_queue_snapshot()` does no I/O.
- **No new schema, migration, cron, or config.** It reuses existing tables, indexes, routes, helpers, and
  CSS; `MP_ASSET_VER` is unchanged (no CSS/JS file changed).
- **Auth + single-tenant isolation preserved.** `enforce_https()` + `require_login()` (no broader role); it
  reads the whole **non-archived** fleet exactly like the Dashboard, adds **no per-client scoping**, and
  never exposes an archived device.
- **No Mission Control access and no write-back.** Nothing here reads, writes, or connects to any Mission
  Control resource, and no secret (RustDesk id, auth token, job output/payload, IP, raw config) ever leaves
  the snapshot — proven by the hermetic test's no-leak assertion.

## Files

`portal/lib/work_queue.php`, `portal/public/work_queue.php` (new); `portal/lib/render.php` (one nav link);
`portal/tests/work_queue_test.php`, `tests/repo/technician_work_queue.test.js`,
`docs/PHASE_5_1_TECHNICIAN_WORK_QUEUE.md` (new); `docs/MILEPOST_PRODUCT_ROADMAP.md` (status).
