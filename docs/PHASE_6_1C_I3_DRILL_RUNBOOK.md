# Phase 6.1c i3 — governed host isolation: DOGFOOD DRILL RUNBOOK (founder-witnessed)

Status: **PERFORMED 2026-08-02 (UTC) — all drills PASS.** The acceptance record (evidence,
SHAs, run IDs, timestamps, job ids, audit/alert references) lives in
`docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md` §6a–§6c. This runbook remains the operator playbook;
the corrections below are the lessons the live drills taught (marked **CORRECTION**).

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
- Expected within ~1 minute: job result carries the apply receipt; device page + NOC list show
  **ISOLATED** (from the heartbeat boolean, not the job — note the badge appears only after the
  next heartbeat reports `isolated=1`).
- **CORRECTION (1.11.5, verified live):** the receipt is `rules_written=5 self_check=ok` with
  the resolved allowlist IPs and a `sanitized=N` count. The rule set is **5**: 4 allows
  (portal TCP 443, RT TCP 443, DNS UDP 53, DNS TCP 53) + 1 inbound block. **Outbound
  default-deny is the per-profile `DefaultOutboundAction` flip, not a block rule** — an
  explicit outbound block rule nullifies the allowlist (WFAS precedence: block beats allow;
  the take-five stranding root cause, spec §6a). `wf.msc` therefore shows the
  `Milepost Isolation` group as 5 rules, plus all three profiles at outbound `Block` while
  isolated.
- On 8WV-FRANKIE verify: portal loads; RT connected (agent log); **browser (any non-portal
  site), OneDrive/sync clients, and `ping 8.8.8.8` all fail**. Note (verified live):
  **pre-existing flows survive** — an already-open RustDesk session or Tailscale tunnel keeps
  working because WFP does not sever established connections (spec §6c finding F3).

## 3. Lift → prior firewall state restored

- Admin clicks **Lift isolation**, confirms. Job result: `removed=5 residual=0
  profiles_restored=3` (the captured per-profile outbound actions restored FIRST, then the
  group deleted).
- **CORRECTION (verified live):** `netsh advfirewall export` before/after is **not** expected
  byte-identical — the `.wfw` store embeds a policy-version counter that bumps on every write
  (including our write-then-delete cycles), and Windows itself adds/removes dynamic rules
  (UWP apps) between any two exports hours apart. The operative check is **semantic**: the
  exported store contains zero `Milepost`/`MP-ISO` strings, `Get-NetFirewallRule` shows no
  Milepost rule or group, all profiles are back to their captured outbound action, and
  `state.json`'s isolation fields are cleared. Badge clears on the next heartbeat.
- Evidence: job id, the residue/profiles/state check, badge-clear timestamp.

## 4. Refusal drill (management plane cannot survive the candidate rules)

- **CORRECTION (verified live):** the §6.1 pre-apply refusal is unreachable by construction on
  a device the portal considers online — if the agent can reach the portal to RECEIVE the job,
  the management plane is definitionally alive pre-apply. The operative seam is the **§6.5
  post-write commit check**: the agent writes the candidate rules, re-probes the management
  plane THROUGH them (TCP re-probe + raw DNS wire probe that bypasses the Windows DNS cache),
  and rolls back in seconds if it does not survive.
- Also: a hosts-file blackhole does NOT silence the agent (keep-alive connection pooling +
  the system resolver cache; finding F5). Honest staging: a **process-scoped firewall block**
  (`New-NetFirewallRule … -Program <agent.exe> -Protocol UDP -RemotePort 53 -Action Block`,
  plus the TCP twin) — system DNS, polling, and heartbeats are untouched, so the portal never
  declares the device offline (its offline-destructive guard would otherwise refuse the click
  with a 409 — verified live: audit `tool_action_denied offline_destructive`).
- Click **Isolate host**. Expected: job result REFUSED at the commit check
  (`… portal=ok, rt=ok, dns=unreachable … rolled back to NO isolation — the host was isolated
  for seconds, never stranded`), leaving **zero** rules and restored profiles; the refusal is
  audited and closes the invocation honestly. Remove the staging rules; confirm normal
  heartbeat resumes.
- Evidence: job id + refusal output + audit id.

## 5. Dead-man drill (D1, 15 minutes)

- Isolate 8WV-FRANKIE (drill 2 repeat). Then silence the management plane on the box (the
  drill-safe, self-cleaning way — **CORRECTION**, verified live): a process-scoped firewall
  block of the agent's outbound 443 to the portal/RT IPs (`-Program <agent.exe>` — block beats
  the MP-ISO allows, so the agent goes silent while containment holds), then restart the
  service so the established RT socket and pooled connections die. Arm a detached sleeper that
  removes the block after ~20 minutes — the agent cannot receive a cleanup job while silent.
- Start a timer. Expected at **15:00 ± one heartbeat**: the agent self-lifts
  (`Milepost Isolation` group gone), reports `isolation_event=self_lift_deadman`; the portal
  raises the latched critical alert + audit `host_isolation_self_lift` with the dead-man
  window and last-contact timestamp; the distinct activity event lands on the timeline.
- Restore connectivity; resolve the alert. Evidence: agent log line, alert id, audit id,
  self-lift timestamp vs. last-contact timestamp (**CORRECTION**: the dead-man measures
  continuous SILENCE — self-lift at last-contact + 15:00, not isolation + 15:00; verified live
  at exactly 15:00). Note (verified live): a repeat self-lift while the alert latch is still
  held produces no NEW audit row (finding F1) — resolve the take-5 alert before this drill.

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

- Isolate 8WV-FRANKIE. As local admin: `Remove-NetFirewallRule -Group "Milepost Isolation"`
  (elevated PowerShell; or delete the group in `wf.msc`). This is the documented operator floor
  (design §6.3). **CORRECTION (verified live):** the previously quoted
  `netsh advfirewall firewall delete rule group="Milepost Isolation"` is **not valid netsh
  syntax** on Windows 11 — `group` filtering is a PowerShell capability, not netsh's.
- **1.11.5+ (i5):** the default-deny is the profile default-outbound action, so a break-glass
  lift must ALSO restore it: `netsh advfirewall set allprofiles firewallpolicy blockinbound,allowoutbound`
  (the agent's external-removal watch restores it from its capture either way — the command is
  the no-agent path). Each rule's Description in `wf.msc` describes this break-glass in prose
  and points here.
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
- Confirm no `Milepost Isolation` group remains on 8WV-FRANKIE; the firewall store shows zero
  `Milepost`/`MP-ISO` residue (semantic check, §3); the agent is at 1.11.5 and healthy; alerts
  resolved.
- The drill evidence lands in `docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md` §6 as the i3
  acceptance record (its own docs PR).
