# Phase 6 readiness R3 — Agent capability fleet-visibility

Status: **Windows R3 shipped; Mac 0.3.0 M1 is merged, default-off, and unfielded.** No Mac release,
customer rollout, or readiness claim is authorized until signed/notarized artifacts and real-Mac gates pass.
Sprint: R3 of the Phase 6 readiness gate (`docs/PHASE_6_KICKOFF.md` §2). Completes the 1.3 remainder's
"capability/feature-flag fleet visibility" half (the "hot-loaded module system" half stays open).

## Intent

Phase 6 sensors (6.1/6.2) will ship as agent capabilities. Before any sensor exists, the fleet must be
able to *prove coverage*: which agents report which capabilities, at which agent version. The original
R3 slice was **visibility only**. The 2026-08-14 macOS/Linux foundation now also reuses the same closed
registry in a pure platform/job authorization contract; that later enforcement does not add a new job
surface to either platform.

## Design (every seam copies an already-reviewed pattern)

1. **Advertise (agent → portal).** The agent adds a `capabilities` array to the **existing** heartbeat
   body (`api/heartbeat.php`). The advertised set is a **compile-time constant of that agent build** —
   version-pinned by construction; an agent can never claim a capability a different version has.
   Old portals ignore the unknown key; old agents simply don't send it (the established
   "unknown keys are ignored" doctrine, heartbeat.php docblock).

2. **Sanitize (portal, on receipt).** `mp_capabilities_sanitize()` whitelists against the **known
   registry** (not just character classes), caps at 32 entries, dedupes case-insensitively, and
   re-encodes canonically — the Phase 2.1 `mp_monitor_services_sanitize()` discipline applied to a
   closed set. Anything not in the registry is dropped silently: the stored set can never carry an
   invented capability.

3. **Store.** New column `agents.capabilities_json TEXT NULL` (migration
   `portal/db/migrations/2026-07-30_agent_capabilities.sql`). `NULL`/`''` = *never reported* (older
   agent, or agent too old to know the key); valid JSON `[]` = the current build explicitly reports no
   capabilities. The CASE-guard keeps the prior stored set only when the key is absent, exactly like
   `rustdesk_status_json`. Re-attachment clears the prior build's set until its first heartbeat. The
   heartbeat carries the **42S22 pre-migration
   fallback** both ways: new code on a pre-migration schema stores the legacy field set and never
   500s the fleet's heartbeats (deploy-order-slip tolerance).

4. **Render (read-only NOC card).** `noc_capability_snapshot()` is a PURE fold (the
   `noc_version_snapshot()` pattern) over fleet rows into a capability × fleet matrix on the NOC page,
   next to the existing *Agent versions* card. For every registry capability it shows:
   - **advertised** — devices whose stored set includes it;
   - **not reported** — devices with NO stored set at all (old agent / pre-rollout; the card cannot
     and does not claim to know why);
   - **below min version** — devices on the capability's platforms whose `agent_version` is below the
     registry's recorded minimum under `version_compare` semantics. Unknown versions are counted
     separately and **never** counted "below" (unknown is unknown, not old). Capabilities with no
     recorded minimum display "no minimum recorded" rather than an invented number.
   A capability that **zero** agents advertise is rendered as `0` — never hidden. The registry ships
   one such row on purpose (`sensor_script_signals`, the planned Phase 6.1 sensor) so the honesty
   path is exercised from day one.
   The card has no POST handler, no controls, and links nowhere. The card remains visibility; the
   separately tested job contract consumes the registry as authorization.

## Capability registry (v1)

| key                     | label                                  | platforms     | min_version |
|-------------------------|----------------------------------------|---------------|-------------|
| `heartbeat_presence`    | Heartbeat + presence                   | windows, macos, linux | — (base) |
| `inventory`             | Hardware/software inventory            | windows, macos, linux | —        |
| `linux_host_health`     | Linux host health inventory            | linux         | 0.1.0       |
| `powershell_jobs`       | Job polling + PowerShell execution     | windows       | —           |
| `metrics_stream`        | Metric series streaming                | windows       | —           |
| `rustdesk_remote_in`    | Remote-in (RustDesk)                   | windows       | 1.6.0       |
| `macos_rustdesk_remote_in` | Mac remote-readiness (RustDesk)     | macos         | 0.3.0       |
| `service_monitoring`    | Windows service watch (Phase 2.1)      | windows       | —           |
| `patch_scan`            | Windows Update scanning (Phase 3)      | windows       | —           |
| `winget_scan`           | Third-party app patching scan          | windows       | —           |
| `lan_scan`              | LAN discovery (Phase 5)                | windows       | 1.7.0       |
| `self_update_signed`    | Signed self-update (Phase 1.3)         | windows       | —           |
| `realtime_ws`           | Real-time channel                      | windows       | —           |
| `sensor_script_signals` | Script-signal sensor (Phase 6.1, planned) | windows, macos | —      |

`min_version` is recorded **only where the codebase documents it**. For example,
`rustdesk_remote_in` follows `rustdesk_agent_min_version()` = 1.6.0, `lan_scan` follows the heartbeat
1.7.0 contract, and `linux_host_health` starts with the first L1 binary at 0.1.0. A row with no documented
floor honestly records no minimum rather than inventing one.

Advertised sets:

- **Windows agent 1.21.0**: all shipped Windows-scoped rows; the planned `sensor_script_signals` row
  remains deliberately unadvertised.
- **Mac agent 0.3.0**: `heartbeat_presence`, `inventory`, `macos_rustdesk_remote_in`. The first two
  remain the original 0.2.6 R3 surface. M1 adds the separate Mac-only readiness capability after
  documenting its 0.3.0 minimum and portal verification contract; it still never polls jobs.
- **Linux agent 0.1.0 implementation candidate:** `heartbeat_presence`, `inventory`, and
  `linux_host_health`. It has no job or Remote In capability. Its package delivery remains default off
  until the independent artifact and real-host gates in `LINUX_AGENT_L1.md` pass.

## Files

- `portal/lib/capabilities.php` — registry + sanitization/snapshot + closed platform/job decisions (pure).
- `portal/public/api/heartbeat.php` — accept/sanitize/store `capabilities`; 42S22 fallback.
- `portal/db/migrations/2026-07-30_agent_capabilities.sql` — additive column.
- `portal/public/noc.php` — the read-only card.
- `portal/tests/capabilities_test.php` — hermetic pure suite (sanitize, snapshot, zero-support honesty,
  unknown-version-never-below, platform scoping, not-reported counting).
- `tests/repo/phase6_r3_capabilities.test.js` — static guard (signatures, heartbeat pattern, card
  honesty + read-only, migration presence, both agents advertise, registry/planned-row pins).
- `agent/EightWestAgent/Worker.cs` + `agent/EightWestAgent.Tests/Program.cs` — advertise + assertions.
- `agent-mac/portal.go` + `agent-mac/agent_test.go` — advertise + tests.
- `agent-linux/portal.go` + tests — the default-off Linux 0.1.0 candidate's exact advertised set.

## Remaining (founder-gated) rollout step

The card shows "not reported" for the whole fleet until fielded agents carry this code:

1. Build + sign **Windows agent 1.9.0** through the existing pipeline (`sign-release.yml`), upload the
   template, set `agent_update.target_version` (canary-first per the 1.3 doctrine, then fleet-wide).
2. **Mac agent 0.3.0** has no self-update path. After its signed/notarized artifact is approved for a
   no-customer-data lab, reinstall exactly one controlled Mac by hand. This is not a current deployment
   instruction.
3. Within one heartbeat interval the card's *advertised* counts light up. Acceptance per the kickoff:
   every online dogfood agent reports its set, the NOC card renders it, and the zero-support row
   (`sensor_script_signals`) displays honestly.

## Non-goals (explicit)

- No rollout/enablement/enforcement logic — this slice cannot turn anything on.
- No new endpoints (heartbeat only), no new POST surfaces, no schema changes beyond the one column.
- No claims about devices that never reported: "not reported" is displayed, never interpreted.
- The M1 Mac capability is visibility/readiness only: it creates no job runner or execution mapping.
  Remote launch remains separately receipt-gated and is not a Phase 6 action capability.
