# Phase 5.1 — Technician Work Queue

**Status: delivered (read-only, product feature).** A cross-fleet "what needs attention now" page for daily
MSP work. It aggregates existing Milepost data into one prioritized, filterable list with one-click
navigation to the right place. It **changes nothing, runs nothing, and activates nothing** — it only reads
and links.

This was the first genuinely-useful slice of Phase 5.1. The **completion sprint** below then enabled the
per-device Workspace UI by default and integrated the two surfaces — see §"Phase 5.1 completion".

## What a technician gets

A new page `portal/public/work_queue.php` (nav: **Work Queue**), listing, most-urgent first:

- **Open alerts** (critical / warning / info; open or acked) → jump to the device.
- **Offline / not-recently-seen computers** (via the existing `agent_is_online()` heuristic — seen within
  2.5× heartbeat, plus real-time presence) → jump to the device.
- **Pending / critical updates** per device (from the existing patch fleet snapshot) → jump to the device's
  updates tab.
- **Recently failed jobs** (`error` / `expired`) → jump to the device.

Each row shows a severity pill, the type, what happened, the computer + client, the age, and a **Go to**
action — reusing the existing `render_agent_operator_action()` so **Remote In** appears only when the
central platform/readiness verdict permits it (otherwise **View details**). Priority ordering: critical alert >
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

---

# Phase 5.1 completion — Workspace enabled + Queue↔Workspace integration

**Status: code-complete and founder-accepted on live data (2026-07-18).** This founder-directed sprint
delivered the accepted Phase 5.1 Workspace/Work Queue slice as a coherent daily technician surface. It activates **no**
automation, schedule, AI feature, self-healing, or unattended execution — the Workspace is a presentation
shell over the same data and the same server-side permission gates.

## 1. The Workspace UI is now DEFAULT-ON (kill-switch retained)

`workspace_enabled()` (in `portal/lib/render.php`) now defaults **ON**: the device page renders the tabbed
Technician Workspace (Overview / Actions / Console / Software / Scripts / Timeline) unless config explicitly
sets `'workspace' => ['enabled' => false]`, which forces the classic stacked layout — **turning it OFF is
always honored**, and the classic layout remains fully intact as the fallback. The helper is injectable for
tests; the sample config documents the new semantics. `CLAUDE.md`'s kill-switch list records the exception
(a founder-directed UI enablement, not an automation activation).

## 2. Device work-summary strip (Workspace header)

A server-rendered chip strip above the tabs — built by the pure `mp_workspace_summary()` in
`portal/lib/agent_workspace.php` — shows what needs attention on THIS device, each chip deep-linking to the
tab that handles it: online/offline status; open alerts (worst severity → Timeline tab); updates
(critical / pending / restart-needed / up-to-date / no-scan-yet → Software tab); recently-failed jobs
(→ Console tab). Its quiet state says "No open alerts or failed jobs **found**" — found within what was
read, never a health verdict, because a failed upstream read yields empty inputs indistinguishable from a
genuinely quiet device. The builder emits labels/severities/tab keys only — no alert message bodies, job
payload/output, RustDesk fields, tokens, or IPs. Data comes from reads the page already performs plus one
bounded, fail-closed per-device alerts read (severity + status columns only).

## 3. Queue ↔ Workspace navigation

Work Queue items now land on the right Workspace tab: **alert → Timeline**, **failed job → Console**,
**updates → Software** (already), offline → Overview. The queue also gained a **"Most urgent"** next-step
banner (the established `mp-next` dashboard pattern), an **"as of HH:MM UTC"** stamp, and a **Refresh now**
button. When the Workspace is switched off, `agent.php` safely ignores `?tab=` (strict allowlist) and the
classic layout renders — links never break.

## 4. Lightweight refresh (no new endpoint, no parallel API)

The queue re-renders itself every 60 s **only while the tab is visible** and the technician is not typing in
the filter box — a full server re-render via `location.reload()`, mirroring the dashboard's
periodic-refresh habit without adding any data endpoint. Filter state (type + text) persists in the URL
hash, so the reload — and a bookmarked link — restores it. The inline script still issues **no network
request** and uses **no unsafe DOM sink**.

## 5. Unchanged boundaries

Everything in the original boundaries section above still holds: read-only queue, no write-back, no new
schema/migration/cron, no Mission Control access, auth + single-tenant isolation preserved (`enforce_https`
+ `require_login`; non-archived fleet; no per-client scoping), and no secret in any snapshot, page, or test
output. The timeline endpoint's auth (session + internal roles, 404 for missing/archived) is unchanged.

## 6. Acceptance

Code-complete with hermetic PHP tests + repo guards. **Founder authenticated visual acceptance completed
2026-07-18** on live data: queue rendering, Workspace chips, tab deep-links, refresh behavior, and mobile
navigation were accepted. This completes the bounded Phase 5.1 slice; it does not complete the broader
original Phase 5 capability.
