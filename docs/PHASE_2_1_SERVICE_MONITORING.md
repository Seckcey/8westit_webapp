# Phase 2.1 slice — Windows-service monitoring (policy-driven, existing channels only)

**Scope:** the services-monitoring gap in capability 2.1, built so that **nothing new is
invented**: no schema change, no new endpoint, no new transport, no new gate. An admin authors
which services matter; watched devices report each as running/stopped through the normal metrics
pipeline; a stopped watched service raises a standard alert.

## The chain

1. **Authoring (strict):** the Policies page's allowlist gains `monitor_services` — a list of up
   to 32 Windows service names (letters, digits, space `: . _ -`, ≤64 chars). Invalid entries are
   refused outright so the admin sees the mistake. Inherited like every policy key
   (Client→Site→Group→Device via the 1F resolver); it is agent-visible, so editing it refreshes
   the agent policy etag.
2. **Serving (tolerant):** `api/heartbeat.php` resolves the device's **effective** policy and
   advertises the sanitized list as a `monitor_services` directive — absent/empty ⇒ the key is
   omitted (old agents and un-policied devices see an unchanged heartbeat). The block is
   best-effort: a policy-resolution failure can never fail a heartbeat. The shared pure
   `mp_monitor_services_sanitize()` (lib/policy.php) drops bad entries, caps at 32, and strips
   names to the **metrics-ingest charset** so name → instance survives byte-for-byte.
3. **Agent (fail-closed):** new pure `ServiceWatch.ParseNames()` — a non-list directive parses to
   an empty list (monitor nothing); names sanitize with the same charset; duplicates collapse;
   the list caps at 32 so a hostile policy cannot enumerate-loop the agent. The heartbeat
   overwrites the list every cycle (removing the policy stops sampling within one beat), and the
   collector reads it through a volatile reference swap. Each watched service samples as
   `svc_running` (instance = name, value 1/0) in the existing series channel; a watched service
   that does not exist reports 0 — "watched but missing" is exactly what an operator wants to see.
4. **Ingest + alerting (unchanged machinery):** `metrics_snapshot.php` already accepts any
   `[a-z][a-z0-9_]{0,39}` key — `svc_running` flows into `agent_metric_samples` untouched. The
   alert engine gains one default rule — **critical when a watched service is not running for 3
   consecutive minutes** (`op lt 1, for_min 3`; a `thresholds` policy can override or disable) —
   and the label `Service <name>`. Alerts still require `alerts.enabled`; maintenance windows,
   ack, hysteresis, reminders, and every delivery channel apply as normal.

## Reach honestly stated

The portal half is deployable now. The agent half ships in the repo and is exercised by the CI
assertion harness (count pin 125 → 135), but **reaches endpoints only via a future gated agent
rollout** — the MSI is unsigned and the Authenticode wider-rollout gate remains CLOSED. Until
then, authoring a `monitor_services` policy simply produces a directive current agents ignore.

## Tests

- **Agent harness (+10):** ServiceWatch parsing — fail-closed non-list, trimming/spaces,
  case-insensitive dedupe, charset stripping, 64-char cap, the 32-service cap, sanitize edges.
- **Policy hermetic suite (+12):** strict authoring cases (B2) and tolerant serve-side sanitize
  (B3), including the authoring-strict vs serving-tolerant asymmetry.
- **`tests/repo/phase2_1_service_monitoring.test.js`:** pins the chain end-to-end — fail-closed
  agent parse, volatile swap, per-beat re-apply, best-effort heartbeat block, empty-list key
  omission, **charset parity across ingest/serve/agent**, the strict authoring case + lockstep
  allowlist, the default alert rule, and the moved CI count pin.

## Mission Control

Nothing MC reads was touched: no schema change; new rows appear only in the portal's own
`agent_metric_samples`/`alerts` tables and only when a policy explicitly watches services.
