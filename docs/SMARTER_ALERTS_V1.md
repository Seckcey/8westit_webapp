# Smarter Alerts v1

Status: **portal and additive migration deployed 2026-08-22 at
`52315793178f487f01314b3f6fe276642acec170`; Windows agent 1.22.0 is not signed or rolled out, and
named-device sensor acceptance remains open.**

## What v1 adds

- Windows Event Log error sensing for the fixed `System` and `Application` logs. It is **enabled by
  default** with a bounded five-minute lookback and may be explicitly disabled in effective policy.
- Windows process watching through the explicit `monitor_processes` policy list. Milepost does not guess
  which customer applications must run; an empty list watches no processes.
- Default alert rules for a stopped watched process and an Event Log error burst.
- Technician assignment on endpoint, network-device, and network-interface alerts.
- Timed notification muting for 15 minutes, 1 hour, 4 hours, or 1 day, plus unmute.

## Safety rules

- Muting does not hide, acknowledge, or resolve an alert. It only skips pending/future notification
  deliveries while the mute is active, and each dispatcher checks the current mute state again under lock.
- Workflow rows are tenant-owned. Alert ownership and technician ownership are checked before every write.
- Assignment and mute actions use the existing audit log.
- The portal tolerates a missing workflow table during a rolling release, but the protected first-release
  gate requires the checksum-pinned migration before the release can finish.
- Event Log read failures emit no made-up sample. Scans are limited to two logs and 2,048 recent entries per
  log. Process policy is limited to 32 sanitized executable names.

## Not included in v1

- SMS or mobile push delivery; those need a provider, credentials, consent, and a separate operating decision.
- Automatic discovery of customer-critical processes.
- Custom metric authoring or richer dependency maps.

## Remaining release boundary

PR #396 merged with green CI. Protected audit `32610595157`, deploy `32610633946`, and zero-delta
post-audit `32610701951` passed; the exact `alert_workflows` schema is live and the portal reports the
accepted SHA above. The remaining boundary is the Windows side: sign agent version `1.22.0` and perform a
separately authorized named-device acceptance check before any client or fleet rollout.
