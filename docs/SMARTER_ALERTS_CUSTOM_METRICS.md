# Smarter Alerts — custom metrics

Status: **implemented and tested in source on `codex/smarter-alerts-custom-metrics`; not merged or deployed.**

## What this slice adds

A successful scheduled script can report a number by printing a complete line like:

```text
MP-METRIC: custom_backup_age_hours=2
```

Milepost stores that number in its existing computer-metric history. After the first successful report,
the key appears in **Alerts → Rules**, where a technician can set warning, critical, and sustained-time
thresholds. Operator-defined keys need a threshold before they alert. **Print jobs stuck** is the one
built-in custom metric with a threshold. Its rule is available in the editor before a device reports it.

The existing alert engine still owns the full lifecycle: sustained duration, one active alert per rule,
hysteresis on recovery, maintenance-window suppression, notification delivery, and acknowledge/resolve.
There is no second custom-alert engine.

## Marker contract

- The whole trimmed output line must be `MP-METRIC: key=value`.
- The key must be lowercase, start with `custom_`, contain only letters, numbers, and underscores, and be
  no longer than 40 characters. Example: `custom_backup_age_hours`.
- The value must be a finite number between `-1,000,000,000,000` and `1,000,000,000,000` inclusive.
- One run may report at most 16 unique keys. When the same valid key appears more than once, the last value
  wins.
- The marker accepts a key and a value. Only the server assigns an instance. It assigns `Spooler` to
  `custom_print_jobs_stuck` and the empty instance to every other custom key.
- For the reserved print key, the server accepts whole counts from 0 through 9999 from a completed,
  attributed job whose saved script is exactly the current **Check — Stuck print jobs** body. To save or turn on
  its schedule, choose **Interval** and set it to 1 through 15 minutes. While Westy waits to verify a queue
  clear, the case computer gets only this scheduled check. Other computers keep running their usual schedules.
  Recovery requires a full hour of zero stuck jobs, even with a higher alert threshold. Other scheduled scripts
  can still report their own custom measurements. See the [print check and its alert](SELF_HEALING_V2_SLICE1.md#print-queue-clear).

Bad marker lines are ignored. Their contents are not copied into logs.

## Trust and tenant boundaries

- Only a job linked to a Milepost scheduled-script dispatch is eligible.
- The job must finish with status `done`; failed or incomplete jobs report no custom measurement.
- The authenticated computer must exactly match the dispatch attribution row.
- The Alerts rule editor discovers keys through the computer's tenant-owned parent row, so one tenant cannot
  see another tenant's custom metric names.
- Storage and alert evaluation happen after the job result is durable and are best-effort. A custom-metric
  failure never changes a real script result into a failed result.

## Not included

- Text, secrets, command output, tags, units, or user-supplied instance labels.
- A new agent build, database table, provider, SMS channel, or push channel.
- An alert on missing data. Milepost's existing rule remains: no measurement means no threshold claim.
- Automatic Westy rule drafting for newly invented custom keys.

## Release and acceptance boundary

This is a portal-only, migration-free slice. Release requires green CI, a separately approved merge and
protected deployment, then a signed-in acceptance check using one explicitly chosen scheduled script and
computer. Acceptance should prove: a successful run stores and lists the key; a tenant-scoped rule opens on
a breaching number; a later healthy number resolves it; a failed run and an unattributed job remain inert;
and another tenant cannot discover the key.
