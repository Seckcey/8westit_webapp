# Phase 6.1c — Governed host isolation — DESIGN (action design only, never autonomous)

Status: **DESIGN — awaiting founder review.** No code, no schema, no registry rows in this slice.
This is the action-design record the implementation slice will be measured against. Kickoff row:
`docs/PHASE_6_KICKOFF.md` §3 6.1c — "A governed quick action (`tools.enabled` + version-bound
approval + audit) that tells the agent to lock down a host (firewall: portal/RT/RustDesk only)
and its reversal. Design first: exact rules, failure modes (agent offline mid-isolation, portal
unreachable), operator UX, evidence capture. The first production use requires R1's exercised
approval gate and runs on a dogfood device."

The prerequisite named in that row is satisfied: R1's approval gate was exercised and closed
2026-07-29 (`docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`). The template for structure
and tone is the slice that just walked: `docs/PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md`.

## 1. Intent

Give an operator a **governed, reversible, single-device network quarantine** for the moment a
sensor (6.1b canary/velocity, AV posture, a Westy draft, or a human's own judgment) says "this
box should not talk to anything but us." Not prevention, not remediation — containment that a
human explicitly invokes, that the platform audits end to end, and that can always be undone.

Two governed quick actions, nothing more:

1. **`host_isolate`** — lock the host's network down to the management plane only.
2. **`host_isolate_lift`** — restore the exact prior network state.

**Never autonomous, not at first and not by default ever.** Nothing in Milepost fires these
actions on its own — not the 6.1b canary trip, not write velocity, not any future sensor. The
kickoff's hard boundary stands verbatim: sensing may be always-on; every action goes through the
governed quick-action gate a human clicks. The one deliberate exception is agent-side
**self-reversal** when the control channel is lost (§6) — and self-reversal only ever *reduces*
the platform's control over a device, never adds to it.

## 2. Threat model

### 2.1 What this action is for

- A ransomware trip (6.1b) where minutes matter: cut the host off from lateral movement, C2, and
  cloud-sync exfiltration while a human decides what happens next.
- A confirmed-compromised host that must stay reachable **to us** (portal, RT, RustDesk) but to
  nothing else — evidence preserved, hands-on-keyboard contained.
- Any founder/operator judgment call where "stop it talking" is the right first move and "undo it
  cleanly" must be guaranteed.

### 2.2 What this deliberately is NOT

- Not an EDR. No process killing, no memory scanning, no persistence hunting, no rollback.
- Not a network-tenant quarantine (no switch/VLAN/NAC integration — out of scope, §Non-goals).
- Not an auto-response. See §1: no sensor may ever fire it in v1.
- Not a customer-visible surface. The Safe Harbor boundary holds; isolation state is internal.

### 2.3 Adversary and failure considerations (recorded honestly)

- **Cutting the control channel with the rope we're holding.** The cardinal sin of host
  isolation is blocking your own management plane — then reversal is impossible and the box is
  bricked for remote work. Counter: the allowlist *is* the management plane (§4), and the agent
  refuses to apply any ruleset that would sever it (§6.1, self-check before apply).
- **Adversary races the operator.** A live intruder who notices isolation may try to remove the
  rules. Counter: rules live in a dedicated, named Windows Firewall rule group applied by the
  agent service (SYSTEM); defeating them requires local admin — at which point the adversary has
  already won the box and isolation was only ever a network statement, not a host-integrity one.
  We say so plainly.
- **False comfort.** An isolated host is *not* a clean host. The badge (§7) says "isolated,"
  never "safe." Evidence capture (§8) exists so the next step is informed, not assumed.
- **Alert-to-action fatigue.** If isolating is one click with no record, operators will click it
  casually and forget. Counter: destructive tier (admin-only), mandatory confirm, full audit,
  and the lift is always one governed click away — but never automatic while the control channel
  is healthy.

## 3. The two governed actions

Both ship as ordinary rows in the existing governed quick-action registry (`tool_actions`), run
through the existing endpoint (`portal/public/tools_action.php`) and the existing invocation
machinery (`tool_invoke()`, `portal/lib/tools.php`). **No new tables, no new endpoints, no new
channels** — the same discipline 6.1a/6.1b kept on the sensing side.

| Field | `host_isolate` | `host_isolate_lift` |
|---|---|---|
| Tier | `destructive` | `destructive` (see §5.2 for the offline-queue nuance) |
| Role gate | admin only (`tool_role_allowed`) | admin only |
| Confirm | required (`tool_requires_confirm`) | required |
| Params | `reason` (optional, ≤200 chars, §D2) | `reason` (optional, ≤200 chars) |
| Blast radius | 1 (single device, hard-coded by the registry) | 1 |
| DEFAULT state | **disabled** (`is_enabled=0`) until the founder toggles it on via the existing admin `toggle` path | same |

Why `destructive` and not `elevated`: isolation deliberately breaks a machine's normal function,
and the destructive tier is what buys us the platform's strongest existing guard — the
offline-destructive queue-block (§5.2) — plus admin-only gating. The tier labels already mean
exactly this.

### 3.1 Version-bound approval, as shipped

The governed chain is the one R1 already exercised, unchanged: `tools.enabled` kill switch →
session + CSRF + role checks → tier/role gate → confirm flag → `tool_invocations` ledger row
(approved at request time, single-approver Tier A) → job mint → audit line. Every denial path
(`tool_audit_denied`) already records the safe metadata. This design moves none of it; it adds
two registry rows and one agent job type.

## 4. The isolation ruleset (exact rules)

The agent owns a single named Windows Firewall rule group — **`Milepost Isolation`** — and while
isolation is active the effective policy is: **block all inbound and outbound traffic on all
profiles, except the management plane.**

The management plane allowlist (the only permitted flows):

| Flow | Why |
|---|---|
| `support.8westit.com` (443, outbound) | portal heartbeat / job poll — the reversal channel |
| `rt.8westit.com` (RT port, outbound) | real-time dispatch — the fast path |
| `relay.8westit.com` (RustDesk ports, outbound) | hands-on remote access for incident work |
| DNS (53, outbound, to the resolvers the system is already configured with) | so the three names above keep resolving while isolated |

Mechanics:

- The three hostnames are **resolved at apply time and pinned to their resolved IPs**; the agent
  re-resolves on a short timer while isolated and rewrites the allow entries if an answer moves
  (D4). Windows Firewall rules are IP-based; we do not pretend otherwise.
- Block rules land **before** the allowlist is relaxed: apply order is *add allows → add blocks
  → verify → report*, so there is no window where the box is wide open, and no window where the
  management plane is cut by a block that arrived before its allow.
- Inbound is blocked wholesale except established/related to allowed outbound flows (D3). An
  isolated host accepts no new inbound connections, full stop.
- Everything the agent adds lives inside the `Milepost Isolation` group. It touches no other
  rule, no other group, no profile default. **Lift = delete the group, nothing else** — which is
  what makes "byte-identical prior state" provable (§11) without snapshot/restore machinery.

## 5. Delivery path (existing seams only)

```
operator click (device page, §7)
  → tools_action.php  action=run  (session, CSRF, tools.enabled, role)
  → tool_invoke()     tier=destructive → admin-only gate → confirm required
                      → offline-destructive guard → tool_invocations row (approved)
  → mp_job_dispatch_rt()   RT-first, poll fallback, timeout 300s, offline_explicit_poll
  → agent job type host_isolate / host_isolate_lift  (new job type, capability-pinned §9)
  → agent applies/removes the Milepost Isolation group (§4)
  → job result closes the invocation (existing svc/job_result.php + tool_invocation_close_for_job)
  → audit + activity event (§8)
```

### 5.1 Dispatch semantics inherited for free

RT-first with a guaranteed polling floor (`mp_job_dispatch_rt`, the 1.6.3 orchestration helper);
the device must be RT/poll-reachable for a `destructive` action or the run is refused with a
409 and audited (`offline_destructive`). Nothing about dispatch is invented here.

### 5.2 The lift-vs-offline nuance (deliberate)

The offline-destructive guard exists so destructive work is never *silently queued for later*.
For `host_isolate` that is exactly right — queueing an isolation to a dark machine would be a
surprise bomb. For `host_isolate_lift` the logic inverts: a queued lift that fires on next
contact only ever *restores* connectivity, and a device isolated-with-a-sick-agent is precisely
where you'd want it waiting. **Design: `host_isolate_lift` is exempt from the
offline-destructive queue-block** — the one and only carve-out, recorded here, with its own
audit reason string. An isolated host with a healthy agent is online through the management
plane anyway (§4), so the normal lift path is unchanged; the exemption only matters when the
agent itself is impaired — and the dead-man switch (§6.2) usually beats the queue to it.

## 6. Failure modes (the section the kickoff asked for)

### 6.1 Portal/RT unreachable at apply time

Before applying blocks, the agent self-checks: can it currently reach the portal or RT through
the candidate allowlist? **If the management plane is already unreachable, the agent refuses to
isolate** and reports the refusal as the job result. Isolating a host we cannot talk to is the
one outcome this design exists to prevent. The refusal is itself evidence (§8). Founder ruling
(2026-07-31): this refusal is absolute — while our system is down, **no** computer gets
quarantined until it is back online.

### 6.2 Portal/RT lost *after* isolation — the dead-man switch

If, while isolated, the agent cannot reach portal **or** RT for a bounded continuous window
(**15 minutes, founder-ruled 2026-07-31, D1**), the agent **lifts isolation itself** and reports
the self-lift on next contact (or immediately, if the lift restored the channel). The founder
cut the original 60-minute proposal on client-experience grounds: a client whose PC can't reach
anything will not sit in quarantine for an hour — and per §6.1, no *new* isolation lands while
our system is down anyway, so a short self-lift window never strands a fleet. 15 minutes also
deliberately coincides with the portal-side probe (§7): at the same moment the agent releases
itself, the portal is already asking "why is this isolated device silent?", so the operator
alert and the self-lift report corroborate each other instead of arriving an hour apart.
Rationale, stated once and pinned: a host we cannot reach *and* cannot manage is worse than a
host that is merely un-isolated — isolation's entire value is that the management plane
survives it. Self-reversal reduces control; it never adds any. This is the only agent-initiated
firewall change permitted, ever, and it is pinned as an implementation-guard boundary (§9).

### 6.3 Agent dies mid-isolation

The firewall group persists (rules are machine state, not process state), so the host stays
isolated and stays off everything except the management plane — which is the safe failure
direction. Recovery ladder: agent self-heal (existing service recovery) → queued lift (§5.2
exemption, fires on revival) → **break-glass**: any local admin can delete the
`Milepost Isolation` group in `wf.msc` or `netsh advfirewall`. Break-glass is documented in the
operator runbook line of the badge tooltip (§7); it requires physical/console access and local
admin — a deliberate, acceptable floor.

### 6.4 Partial apply / rule write failure

Any failure mid-apply rolls back to *no isolation* (delete whatever of the group was written),
and the job fails loudly. Isolation is all-or-nothing: a half-isolated host is a lying badge.

### 6.5 RustDesk/relay outage during isolation

Remote hands degrade gracefully: the portal/RT channel is unaffected, so lift and further
governed actions still work; the operator simply loses the GUI session until the relay returns.
Recorded so nobody mistakes a relay outage for an isolation defect.

## 7. Operator UX

- **Where**: device detail page, quick-action rail (existing surface). `host_isolate` /
  `host_isolate_lift` render as the two destructive entries they are; the catalog already hides
  them from non-admins (`tools_catalog_for_role`).
- **Confirm**: the platform's standard destructive confirm — an explicit popup confirmation
  naming the device and the consequence ("blocks everything except 8 West management access").
  Optional `reason` text box (D2). No typing rituals.
- **State display**: while a device is isolated, an honest **`ISOLATED`** badge on the device
  page and the NOC device list (internal roles only). The badge tooltip carries the operator,
  the timestamp, the reason (if given), and the break-glass one-liner (§6.3). The badge never
  says "safe," "clean," or "contained-threat" (§2.3). Source of truth: the agent reports
  isolation state on the existing heartbeat (a boolean beside the capabilities the R3 slice
  already lands), so the badge is *measured*, not assumed from job history (D5).
- **Silent-isolated-device probe** (founder-ruled 2026-07-31, part of D5): if an isolated device
  misses **three consecutive 5-minute reporting windows** (~15 minutes of silence — heartbeats
  run ~60 s, so this is ~15 missed beats, far beyond the ordinary 2.5×-interval "offline"
  judgment), the portal **actively reaches out to the computer** — an RT presence probe plus a
  status query on the management plane that isolation always leaves open — and raises an
  operator-visible "isolated device not reporting" alert with the probe result. A silent
  quarantined box is never allowed to be a mystery: either the probe answers (state shown), or
  the alert and the §6.2 self-lift report converge on the same timeline.
- **Lift UX**: same rail, same confirm. The isolated device page leads with the lift action.
- **No suggested-action automation in v1.** A 6.1b critical alert does not carry an "Isolate
  now" deep link yet; the operator navigates. If we later add the link, it is still a human
  click through the same governed gate — recorded here so nobody sneaks it in as a trigger.

## 8. Evidence capture

Every isolation and lift, successful or refused, leaves:

- the `tool_invocations` ledger row (action, params incl. reason, tier, requester, timestamps,
  linked job id) — existing;
- the audit line (`tool_action`, who/what/when/device — never the rendered payload) — existing;
- a unified activity event (the `lib/activity_events.php` dialect — **no new dialect**), so the
  device timeline and the Safe Harbor provenance chain see the containment as a first-class fact;
- the agent-side **apply receipt** in the job result: rules written (count + group), resolved
  allowlist IPs, self-check result, and for lifts the confirmation the group is fully gone;
- for self-lifts (§6.2), a distinct activity event with the dead-man window and the last
  successful portal/RT contact timestamp — self-reversal must be *more* visible than operator
  action, not less.

## 9. What the agent may do (hard boundaries — future guard pins)

May: create and delete **only** the `Milepost Isolation` rule group; resolve and re-resolve the
three management-plane names; report isolation state on the heartbeat; self-lift exactly once
per dead-man expiry. May NOT: touch any other firewall rule, group, or profile default; block or
rate-limit the management plane under any circumstance; apply isolation without a portal-minted
job (no local triggers, no sensor hooks, no scheduled isolation); kill processes; touch files;
log traffic content. Capability registry rows `action_host_isolate` / `action_host_isolate_lift`
(windows; min version recorded at ship, R3 doctrine) so the NOC capability matrix tells the
truth pre-rollout and the job type refuses to dispatch to an agent that doesn't advertise it.
These boundaries are implementation-guard pins, not intentions — pinned statically exactly as
6.1a's were.

## 10. Design decisions — RULED by the founder 2026-07-31

All five review asks were ruled on 2026-07-31; the doc now reads as decided. Recorded here so
the implementation slice never re-litigates them:

- **D1 — Dead-man window: 15 minutes.** The founder cut the proposed 60 on client-experience
  grounds: a client whose PC can't reach anything will not wait an hour in quarantine. Paired
  ruling (now §6.1): while our system is down, no new computer gets quarantined at all — so a
  short self-lift window never strands a fleet during an outage.
- **D2 — Reason text: optional, as recommended.** Prompted-for free text ≤200 chars on both
  actions; never required (required fields train operators to type "asdf").
- **D3 — Direction: both, as recommended.** Full inbound + new-outbound block except the
  management-plane allowlist. "No point in blocking one way."
- **D4 — Management-plane resolution: resolve-and-pin, as recommended.** Resolve the three
  names at apply time, pin the IPs, re-check every 5 minutes while isolated.
- **D5 — State source: heartbeat-reported boolean (Option B), plus the founder's probe.** The
  badge follows the agent's own report, never job history — and if an isolated device misses
  three consecutive 5-minute reporting windows in a row, the portal actively contacts the
  computer to establish its status and alerts the operator (§7).

## 11. Acceptance (what the implementation slice must prove)

- Hermetic PHP suite + static repo guard green; agent harness at its moved count; CI pins moved
  deliberately (the 6.1a/6.1b shape).
- With the actions disabled (DEFAULT): byte-identical agent behavior, zero firewall changes, the
  catalog rows invisible to techs and inert to direct POST.
- **Dogfood first, founder-witnessed, on 8WV-FRANKIE** (founder laptop): isolate → verify
  (portal/RT/RustDesk reachable, everything else — browser, sync clients, ping — dead) → lift →
  verify the firewall is byte-identical to the pre-isolation export (`netsh advfirewall export`
  before/after diffed clean).
- Failure drills on the same dogfood box: portal-blocked apply → refusal, no rules written;
  dead-man expiry at the ruled 15-minute value → self-lift with the distinct activity event;
  agent kill mid-isolation → queued lift fires on revival; break-glass deletion documented and
  demonstrated once.
- The `ISOLATED` badge follows the heartbeat boolean exactly, including across a portal restart.
- The silent-isolated-device probe fires after three missed 5-minute windows: drill a silenced
  isolated dogfood agent and verify the portal probe runs, the operator alert opens, and the
  probe result (or the §6.2 self-lift report) lands on the same incident timeline.
- Audit, ledger, and activity events present and correct for every path above — including every
  refusal.

## Non-goals (explicit)

No autonomous triggering — by 6.1b alerts, by policy, by schedule, ever, in this design. No Mac
slice. No process killing, quarantine of files, or remediation of any kind. No switch/VLAN/NAC
or network-tenant quarantine. No customer-visible surface (Safe Harbor remains the boundary).
No traffic logging or content inspection. No snapshot/restore firewall machinery (the
dedicated-group design makes it unnecessary). No "suggested action" deep links in v1. No change
to the governed quick-action gate itself — this design is two registry rows and one agent job
type, standing entirely on seams that already exist.
