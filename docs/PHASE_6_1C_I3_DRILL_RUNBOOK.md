# Phase 6.1c i3 — governed host isolation: DOGFOOD DRILL RUNBOOK (founder-witnessed)

Status: **STAGED — drills not yet performed.** This is the runbook for the acceptance gate the
design named (`docs/PHASE_6_1C_GOVERNED_HOST_ISOLATION.md` §11, mapped by
`docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md` §4). Every drill runs on **8WV-FRANKIE** with the
founder witnessing, and every drill's evidence lands in the acceptance record (spec §6) in the
r1/r2/r3 pattern: SHAs, run IDs, timestamps, job ids, audit/ledger references.

**What is already true before drill 1 (the shipped state):**

- i1 portal chain: PR #200 → main `65d1ecf3…`, deployed (run 30666121724); protected migration
  applied (run 30676366079); `isolation_watch.php` cron live on a `*/5` schedule.
- i2 agent: PR **#204** → main **`fa60b27a97e1633a9cf77113a6c0cadb80a0a1ba`**, main CI green,
  portal deployed (run **30681353551**), signed release **1.11.0** (sign-release run
  **30681563697**, receipts verified: full MSI sha256 `6de685bd…0642`, lite `623c02e9…26ec`).
- Rollout: `agent_update` targets 1.11.0 with `fleet_wide=false` (dogfood-only, spec §3.5 —
  wider fleet rollout is a separate founder decision, to be recorded when made). Config backed
  up (`config-backups/config-20260801T032245Z.php`); prior templates preserved
  (`agent-template-*.msi.bak-1.10.0`).
- Both actions remain **DISABLED** (`tool_actions.is_enabled=0`) until the founder's audited
  toggle in drill 1. Nothing anywhere can fire them before that click.

## 0. Prerequisites (once, before the drills)

1. Confirm both dogfood devices report agent **1.11.0** and advertise `action_host_isolate`
   (NOC capability matrix, or `agents.capabilities_json`). Rollback if not: clear
   `agents.target_version` for ids 2/4 and restore config from the backup above.
2. On 8WV-FRANKIE, export the pre-drill firewall baseline:
   `netsh advfirewall export "%USERPROFILE%\Desktop\fw-before.wfw"` (local admin). Keep this
   file — drill 3 diffs against it byte-for-byte.
3. Have a second device (or phone) watching the portal device page for 8WV-FRANKIE. Once
   isolated, the box itself can reach ONLY the management plane — the portal UI on the
   isolated box still works (portal is allowlisted) but everything else is dead.

## 1. DEFAULT-off proof

- With both actions still disabled: the quick-action rail on the device page shows no
  isolation entries to a **tech** login (catalog hides them); an **admin** sees them greyed.
- Direct POST to `tools_action.php?action=run` for `host_isolate` as admin → denial,
  audited (`tool_audit_denied`). Evidence: audit id + screenshot.
- On 8WV-FRANKIE: `netsh advfirewall show allprofiles` and the firewall rule list contain
  **no** `Milepost Isolation` group; agent behavior is byte-identical (no new traffic).
- Only then: founder toggles **both** actions on via the existing admin path
  (`tools_action.php` toggle → audited `tool_action_toggle`). Evidence: both audit ids.

## 2. Isolate → verify management-only

- Admin clicks **Isolate host** on 8WV-FRANKIE, reason e.g. "i3 acceptance drill 2",
  confirms the destructive prompt. Evidence: `tool_invocations` row id + job id.
- Expected within ~1 minute: job result carries the apply receipt (rules_written=8,
  self_check=ok, the resolved allowlist IPs); device page + NOC list show **ISOLATED**
  (from the heartbeat boolean, not the job — note the badge appears only after the next
  heartbeat reports `isolated=1`).
- On 8WV-FRANKIE verify: portal loads; RT connected (agent log); RustDesk remote-in works
  (open a session); **browser (any non-portal site), OneDrive/sync clients, and
  `ping 8.8.8.8` all fail**; `wf.msc` shows exactly the `Milepost Isolation` group —
  6 allows (portal/RT/relay TCP+UDP, DNS UDP+TCP) + 2 blocks (all-in, all-out).

## 3. Lift → byte-identical firewall

- Admin clicks **Lift isolation**, confirms. Job result: `removed=8 residual=0`.
- On 8WV-FRANKIE: `netsh advfirewall export "%USERPROFILE%\Desktop\fw-after.wfw"`, then
  `fc /b fw-before.wfw fw-after.wfw` → **identical**. Badge clears on the next heartbeat.
- Evidence: job id, `fc` output, badge-clear timestamp.

## 4. Refusal drill (management plane blocked pre-apply)

- On 8WV-FRANKIE, break the management plane WITHOUT the agent: add a temporary hosts-file
 黑洞 for `support.8westit.com` + `rt.8westit.com` (`0.0.0.0`), `ipconfig /flushdns`.
- Click **Isolate host**. Expected: the agent's §6.1 self-check fails → job result REFUSED,
  **zero rules written**, host fully online; the refusal is audited and closes the
  invocation honestly. Remove the hosts entries, flushdns, confirm normal heartbeat resumes.
- Evidence: job id + refusal output + audit id.

## 5. Dead-man drill (D1, 15 minutes)

- Isolate 8WV-FRANKIE (drill 2 repeat). Then silence the management plane on the PORTAL side:
  stop the RT service and block the box's portal access (the drill-safe way: on 8WV-FRANKIE,
  hosts-file 黑洞 for portal+RT as in drill 4 — the allowlist is IP-pinned, so a hosts
  override does NOT reopen the box; it only breaks the agent's own reachability).
- Start a timer. Expected at **15:00 ± one heartbeat**: the agent self-lifts
  (`Milepost Isolation` group gone), reports `isolation_event=self_lift_deadman`; the portal
  raises the latched critical alert + audit `host_isolation_self_lift` with the dead-man
  window and last-contact timestamp; the distinct activity event lands on the timeline.
- Restore connectivity; resolve the alert. Evidence: agent log line, alert id, audit id,
  self-lift timestamp vs. isolation timestamp (must be ≥ 15:00, < ~16:30).

## 6. Agent-kill drill (the lift carve-out)

- Isolate 8WV-FRANKIE. `Stop-Service EightWestAgent` (and disable recovery for the drill).
  The firewall group persists — the box stays isolated (safe failure direction).
- With the agent DOWN, click **Lift isolation** on the portal. Expected: the
  offline-destructive guard's ONE carve-out queues it (`queued_offline_lift` audit note)
  instead of refusing 409.
- Start the agent. Expected: the queued lift fires on revival; group deleted; badge clears.
- Evidence: queued-lift audit id, job id, timing.

## 7. Silent-isolated-device probe (D5's founder half)

- Isolate 8WV-FRANKIE, then silence the agent WITHOUT stopping it (block its loopback to
  nothing — simplest honest silence: stop the service as in drill 6).
- Wait for **three missed 5-minute windows** (~15 min). Expected: `isolation_watch.php`
  (every 5 min) selects the device, RT-probes it (offline), raises the latched critical
  alert `isolated_device_silent` with the probe result. Restart the agent → the device
  heartbeats → the alert auto-resolves. The timeline corroborates drill 5's self-lift.
- Evidence: cron log lines (`isolated=1 probed=1 opened=1`), alert id, auto-resolve.

## 8. Break-glass drill

- Isolate 8WV-FRANKIE. As local admin: `netsh advfirewall firewall delete rule group="Milepost Isolation"`
  (or delete the group in `wf.msc`). This is the documented operator floor (design §6.3).
- **1.11.5+ (i5):** the default-deny is the profile default-outbound action, so a break-glass
  lift must ALSO restore it: `netsh advfirewall set allprofiles firewallpolicy blockinbound,allowoutbound`
  (the agent's external-removal watch restores it from its capture either way — the command is
  the no-agent path). Both commands are quoted inside each rule's Description in `wf.msc`.
- Expected within ~5 minutes (the reconcile cadence): the agent's external-removal watch
  finds the group gone with no lift job → restores the captured profile defaults →
  `isolation_event=lift_external` → latched critical
  alert + audit `host_isolation_lift_external`, text honestly covering break-glass/tamper.
- Evidence: alert id, audit id, timeline.

## 9. Ledger, audit, and activity verification

- For every path above (2–8, including every refusal): confirm the `tool_invocations` row
  (action, params incl. reason, tier, requester, job link), the audit line, and the unified
  activity event all exist and agree. Evidence: the id list per drill, recorded into spec §6.

## Cleanup

- Both actions toggled back **off** (founder's call — record either way).
- Confirm no `Milepost Isolation` group remains on 8WV-FRANKIE; firewall export matches the
  pre-drill baseline; the agent is at 1.11.0 and healthy; alerts resolved.
- The drill evidence lands in `docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md` §6 as the i3
  acceptance record (its own docs PR).
