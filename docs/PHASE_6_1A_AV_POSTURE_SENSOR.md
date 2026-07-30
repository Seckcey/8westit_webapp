# Phase 6.1a — AV/EDR posture telemetry (sensing only) — slice spec

Status: **SPEC — awaiting founder review.** Per the kickoff (§3), implementation of this row is one
bounded PR (doc + code + hermetic suite + repo guard), **ships OFF**, and is founder-enabled. The
readiness gate completed 2026-07-30, so this is the first schedulable Phase 6 security-sensor slice.
Kickoff row: `docs/PHASE_6_KICKOFF.md` §3 6.1a.

## 1. Intent

Give the NOC its first security signal: **is every endpoint's antivirus actually protecting it?**
Real-time protection on/off, tamper state, signature age, and AV product identity — as ordinary
telemetry riding channels that already exist. **Sensing only: no remediation, no isolation, no scan
triggering, no Defender/EDR configuration changes, ever.** This slice also exercises R3's capability
advertising with a real sensor for the first time.

## 2. The template (every seam copies Phase 2.1 ServiceWatch)

The 2.1 chain is the proven pattern for exactly this kind of watch:

```
admin-authored policy key (strict validation, Policies page)
  → effective-policy resolution (1F engine; client/site/group/device inheritance)
  → heartbeat directive (best-effort, omitted when empty/absent)
  → agent fail-closed parse + samples (pure seam, unit-tested)
  → existing metrics ingest (instance-labeled samples, like svc_running)
  → standard alert engine + default rule (policy-overridable)
  → Safe Harbor tickets via the existing 8.1 pipeline (auto-open/auto-close)
```

6.1a walks that exact path. **No new tables, no new endpoints, no new channels.**

## 3. Policy key and directive

- New policy key `sensor_av_posture`: `['enabled' => true, 'interval_minutes' => 15]`
  (the `lan_scan`/`winget` directive grammar, not the `monitor_services` list grammar).
- Authoring side STRICT (`policy_validate_doc`): only `enabled` (bool) and `interval_minutes`
  (int, clamped 5–1440) survive; anything else refused.
- Serve side TOLERANT (a `mp_sensor_av_posture_sanitize()` beside `mp_monitor_services_sanitize()`):
  malformed/absent → the directive is omitted entirely. **Absent policy = byte-identical agent
  behavior** (DEFAULT-OFF by omission, exactly like 2.1).
- The heartbeat emits the directive only when the effective policy enables it — best-effort,
  overwritten every cycle, so removing the policy stops sampling within one heartbeat.

## 4. What the agent senses (Windows; read-only queries only)

Source: **`Get-MpComputerStatus`** (Defender's own read-only CIM surface) and, for product identity
only, `root\SecurityCenter2\AntiVirusProduct.displayName`. No WMI method invocation, no Defender
cmdlet that mutates, no registry writes. Each sample **fails closed**: an unreadable value produces
NO sample — never a fabricated "healthy", never a fabricated "broken".

| Metric key | Type | Source | Meaning |
|---|---|---|---|
| `av_rtp_enabled` | 1/0 | `RealTimeProtectionEnabled` | Real-time protection is on |
| `av_tamper_protected` | 1/0 | `IsTamperProtected` | Tamper Protection is on |
| `av_signature_age_days` | gauge (int) | `AntivirusSignatureAge` | Days since the signature updated |

**Product identity rides the metric `instance` label** (the ServiceWatch trick: `svc_running`
carries the service name; `av_*` carries the product name — "Microsoft Defender Antivirus", or the
SecurityCenter2 display name of a third-party product). Instance charset/length rules are the
service-name rules verbatim (≤64 chars, the 2.1 alphabet), keeping authoring/serve/ingest parity.

**Third-party AV honesty rule:** v1 trusts `Get-MpComputerStatus` for Defender's posture. When
Defender is not the active product, the agent reports the third-party product's *identity* (the
instance label) and **omits the posture samples it cannot verify** — `productState` byte-decoding is
famously unreliable, and an invented "protected" is worse than an honest blank.

**Deferred to a follow-up slice:** the kickoff's "recent detections count". `Get-MpThreatDetection`
history is noisy and retention-dependent; v1 proves the quiet three signals first. Recorded here as
a deliberate scope decision for founder review, not dropped silently.

## 5. Alerts (standard engine, default rules, policy-overridable)

Two default rule rows beside the `svc_running` default, same shape:

- `'av_rtp_enabled' => ['op' => 'lt', 'critical' => 1, 'for_min' => 5]` — critical while real-time
  protection reads off for 5+ minutes (a sample *reporting* 0; missing data never alerts, matching
  the platform's missing-data doctrine).
- `'av_signature_age_days' => ['op' => 'gt', 'warning' => 7, 'critical' => 14, 'for_min' => 360]` —
  warn past a week, critical past two, sustained so a stuck-updates Tuesday doesn't page at midnight.

Both tunable per client/site/group/device through Alerts → Rules like any other metric rule. Alerts
flow to Safe Harbor through the existing 8.1 ticket pipeline (auto-open/auto-close) — **no new
ticket code**.

## 6. Capability advertisement (the R3 exercise)

- New registry key **`sensor_av_posture`** in `mp_capabilities_registry()` (platforms: `windows`;
  `min_version` recorded at ship time from the version that first carries the sampler — by the R3
  doctrine of recording minimums only where code documents them).
- Windows agent `AdvertisedCapabilities` grows 11 → **12 keys**; agent version **1.9.0 → 1.10.0**;
  the NOC *Agent capabilities* card gains its first real sensor row and shows fleet coverage for it
  (advertised / not-reported / below-min).
- The Mac agent does **not** advertise `sensor_av_posture` (6.1a is Windows-only; Mac AV posture is
  a later slice). The planned `sensor_script_signals` row stays planned.

## 7. Display

- Device page: the `av_*` series chart through the existing metric-history renderer (no new chart
  code), plus the current posture values beside the service-watch list.
- NOC *Agent capabilities* card: the new sensor row (§6). No other page changes.

## 8. Schema

**None.** Metric samples (existing ingest), one policy key (existing `policies.doc_json` allowlist),
two default alert rules (existing engine). No migration ships with this slice.

## 9. Files and test plan (the usual one-bounded-PR shape)

- `agent/EightWestAgent/Worker.cs` (+ a pure `AvPosture` parse/query seam, all decision logic
  unit-testable without WMI) — sample on the directive's interval, post via the existing metrics
  path; `AdvertisedCapabilities` + `sensor_av_posture`; csproj **1.10.0**.
- `agent/EightWestAgent.Tests/Program.cs` — assertions for the parse seam (Defender present/absent,
  third-party identity-only, fail-closed on unreadable values, instance sanitization); the CI
  assertion-count pin moves deliberately again.
- `portal/lib/policy.php` + `portal/public/api/heartbeat.php` — the `sensor_av_posture` key,
  sanitize, and directive (2.1 shape).
- `portal/lib/alerts.php` — the two default rules.
- `portal/lib/capabilities.php` — the registry row.
- `portal/tests/…` hermetic suite (validate STRICT / sanitize TOLERANT / directive omission /
  default-rule shape / registry row) + `tests/repo/phase6_1a_av_posture.test.js` static guard
  (allowlist lockstep, charset parity, honesty pins, no-write pins on the agent query surface,
  DEFAULT-OFF-by-omission pin).
- `agent-mac`: untouched (pinned in the guard).

## 10. Rollout dependency

The sensor reaches endpoints only with a signed **1.10.0** agent build (the same manual
`sign-release.yml` run as 1.9.0, canary-first per the 1.3 doctrine). Until that rollout, the NOC
card's `sensor_av_posture` row shows "not reported" honestly — the same honest-zero path R3 built.

## 11. Acceptance

- Hermetic suites + static guard green; C# harness green at the moved count.
- With no `sensor_av_posture` policy anywhere: byte-identical behavior, zero `av_*` samples.
- With the policy enabled on a canary device (post-1.10.0): samples land on the device chart,
  flipping RTP off on a sacrificial test box opens a critical alert → Safe Harbor ticket, turning it
  back on auto-resolves/auto-closes.
- The NOC capability row reflects reality at every step.

## Non-goals (explicit)

No remediation, isolation, scan triggering, exclusion or Defender configuration changes. No
third-party EDR vendor APIs. No `productState` decoding. No macOS sensing. No recent-detections
count (deferred, §4). No customer-visible surface (Safe Harbor remains the boundary).
