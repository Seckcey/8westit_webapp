# Phase 5.2 — Live Background Terminal (device Console tab)

**Status: code-complete, deployed, founder-accepted, and activated in production on 2026-07-18.** The code
remains DEFAULT-OFF/fail-closed; production `terminal.enabled` is ON by explicit Mary + Frankie approval,
and OFF remains an always-honored one-line containment action. A sequential command console for one device,
for an authenticated **admin**
technician, built entirely on the existing job transport. It is human-directed remote administration — it
enables **no** schedule, automation, AI, self-healing, unattended execution, or Mission Control write-back.

## What a technician gets (with the production switch on)

On a device's Workspace **Console** tab, an admin sees a **Live terminal** card:

- **Start terminal** is an explicit click — nothing polls or loads before it.
- Commands (PowerShell or CMD, Enter to run, ↑/↓ history) are submitted **sequentially**: each becomes a
  standard job through the existing transport, delivered **real-time-first** when the agent holds a live
  connection ("Delivered in real time — running now") or honestly **queued** for the next check-in
  ("runs at the next device check-in (about every Ns)").
- **Honest lifecycle** from real evidence only: `queued`, `running`, `done` (with exit code), `error`,
  `expired` ("the device started it but never reported a result — 15-minute limit"), plus observed states —
  "connection lost — retrying", "disconnected", "device no longer available (removed or archived)", and a
  bounded-watch stall ("still running — this view stopped checking; the result will appear in Recent
  commands"). There is **no `cancelled` state because the transport has no cancel** — the UI never invents one.
- **Output refreshes by bounded polling** (the workspace watcher's cadence, hard-capped attempts) and the
  card says so plainly: *"an honest background terminal, not a streamed shell."* Output arrives once per
  command at completion (ingest-capped at 1 MB); the rendered view keeps a bounded tail per command and a
  bounded number of blocks, with the full stored output always available in **Recent commands**.
- **Navigate away / reload / return**: the session context is server-backed — restarting the terminal
  restores the device's recent PowerShell/CMD commands with their statuses and results. (Command *text* of
  earlier entries is not re-displayed: the JSON layer deliberately never exposes `jobs.payload`; the restored
  blocks show timestamps, statuses, exit codes, and output.)
- **Close** ends the view, stops all polling, and states the truth: *"Closing stops this view only — a
  queued or running command still runs on the device; the transport has no remote cancel."*
- The card names the **target device**, shows its **connectivity** (online now / offline with the check-in
  cadence), and stamps every entry.
- Keyboard-friendly (Enter, ↑/↓, focus management) and responsive (the output region is its own scroll box —
  it wraps and scrolls internally, never the page).

## Architecture — reuse, not a parallel engine

- **One source of truth.** Every terminal command is a row in the existing `jobs` table via a new producer
  (`terminal_action.php` → `mp_terminal_enqueue()`), using the **exact** real-time-first / poll-fallback
  pattern the raw-command form and Quick Actions already use (mint pre-claimed for RT, demote to the polling
  queue on non-delivery with the completed-job guard). The agent's existing job loop executes it; results
  are read via the **unchanged** `agent_jobs.php`. `api/jobs.php`, `api/svc/*`, the agent, and the realtime
  backend are all **byte-untouched**.
- **No schema change.** The existing jobs model represents the feature cleanly (`job_type` stays
  `powershell`/`cmd`; no new columns, tables, or migrations).
- **No streaming pretense.** The realtime protocol carries one result per command at completion; the
  terminal therefore polls `agent_jobs.php` on a bounded backoff and labels itself accordingly.
- **Boundaries.** `enforce_https` → session auth (401) → **admin-only** (403, the raw-command boundary) →
  POST (405) → CSRF → `terminal.enabled` kill-switch (503) → device exists and is **not archived** (404) →
  type allowlist (`powershell`/`cmd` only — never restart/installer types) and a 16,000-character command
  cap (400). Single-tenant visibility is unchanged; no per-client scoping is added or removed.
- **No secrets in logs.** The audit line is `type=… via=… job=…` produced by a helper whose signature cannot
  receive the command text; neither new file contains any `error_log()`/file-write call; command text lives
  only in `jobs.payload` (never echoed back, never in JSON, never in audit detail); output renders via
  `textContent` only.

## Release posture / activation requirements

1. `terminal.enabled` remains **DEFAULT OFF** in code (missing/malformed config = OFF, fail-closed). With the
   switch off, the Console tab renders no terminal surface and `terminal_action.php` refuses with 503.
   Production explicitly overrides that default to ON; turning it OFF remains always honored.
2. **Turning it on was a release.** Mary + Frankie approved the 2026-07-18 activation after authenticated
   live-data acceptance; the founder reported that the terminal worked as advertised.
3. The terminal renders in **Workspace mode** (Phase 5.1, default-on). The classic fallback layout is
   deliberately untouched — with `workspace.enabled=false`, the terminal does not render (the classic
   raw-command form remains).
4. Deploying the code activated nothing. The later founder-executed config change activated the terminal;
   it did not enable any schedule, automation, AI, self-healing, or unattended execution.

## Verification

- Hermetic PHP test (`portal/tests/terminal_test.php`): default-OFF gate semantics (live-config path plus
  injected kill-switch variants), validation honesty (type allowlist, empty, over-cap), and the audit-detail
  no-leak proof (a sentinel command can never appear — the helper cannot receive it).
- Repository guard (`tests/repo/live_terminal.test.js`): endpoint gate order (auth → admin → POST → CSRF →
  kill-switch → 404 archived), enqueue-pattern fidelity (pre-claimed RT mint, guarded demotion, poll
  fallback), **no-log proof** (no `error_log`/file-writes in the new files; audit receives only the safe
  helper), panel safety (no unsafe DOM sinks; fetches only `terminal_action.php`/`agent_jobs.php`; explicit
  Start; no-cancel honesty; bounded output/blocks/polling), DEFAULT-OFF sample config + CLAUDE.md switch
  listing, transport-untouched freeze (`api/jobs.php`, `agent_jobs.php`, `api/svc/*` byte-identical), scope.
- Hosted CI was authoritative for the code release. Founder authenticated visual acceptance and the
  separately approved production activation completed on 2026-07-18.
