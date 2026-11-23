# Westy client lessons

Milepost learns a fix for one client when a resolved case has a sealed work log, the Supervisor passes it, and monitoring records recovery for a reviewed repair. The hourly worker pairs the action and its outcome by automation run ID. Each case can change a lesson once.

The lesson records the case log's cause code, the recipe rule or tenant catalog key, the approved script's SHA-256, and the verification outcome. A second success for the same client, cause and fix increments the same row. Its first and latest success times come from case seals. The newest successful case supplies up to six short summaries in log order. A separate list retains up to six distinct reviewed fixes that failed in those cases.

Only summary text enters the lesson. The worker scrubs it again, redacts tenant computer, client and staff names, and limits each string to 300 UTF-8 bytes. For a synchronized probe it keeps only a hypothesis that matches the start of the sealed summary. Device progress and probes without a verifiable hypothesis receive fixed descriptions. The lesson stores no probe output, device text, names, script bodies or job payloads. If a device has moved to another client since the case was sealed, the worker marks the case `not_eligible`.

## Case results

| Case mark | Meaning |
| --- | --- |
| `lesson` | The client has a new or updated verified fix. |
| `no_fix` | The passed case has a known cause, but its healing action has no verifiable reviewed fix identity. |
| `needs_person` | The Supervisor sample flagged this passed case for a person to review. |
| `failed_note` | A later case for the same client, cause and fix ended with a negative verification or a Supervisor verdict of `void` or `fault_zero`. |
| `not_eligible` | The cause or client binding is unknown, or a finished negative review has no applicable earlier lesson. |

An unmatched negative case waits while its review is absent or enqueued. Each recorded failure increments the lesson's failure count and keeps the latest failure time. A lesson qualifies for recall while its success count exceeds its failure count. The worker deletes up to 500 lessons per tenant per run after 365 days without a success. Case marks survive lesson expiration and client deletion so old cases cannot recreate them.

## Diagnostic recall

For an alert, the planner looks up the three most recent eligible lessons for the same MSP, client and exact alert rule. Each lesson shows the reviewed fix, success count and date, any later failures, the stored summaries and the fixes tried first without success. Standalone sessions use prior case history only.

Lessons follow the prior cases in the planner’s untrusted history field. Prior cases have first use of the 32 KiB recall budget. A lesson appears only when its complete entry fits. The planner’s existing field limit can shorten the history further before it reaches the model.

## Runbook records

The migration also creates the MSP's runbook, source and recipe-request tables. The L1 worker populates lessons and case marks. Runbook states reserved by the schema are `draft`, `refused_scrub` (privacy check), `needs_reviewer`, `reviewing`, `approved`, `refused`, `withdrawn` and `stale` (fix changed or unavailable). A source link binds both the runbook and its lesson to the same MSP.

## Hourly job

Apply `portal/db/migrations/2026-11-27_westy_lessons.sql` before installing the job. Pre-create `/srv/8west/logs/milepost/westy_lessons.log` with owner and group `eightwest-milepost` and mode `0640`. Preserve the contents of any existing log.

Install this entry in the system crontab for Milepost.

```cron
17 * * * * eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/westy_lessons.php >> /srv/8west/logs/milepost/westy_lessons.log 2>&1
```

Run `php /srv/8west/apps/milepost/current/cron/westy_lessons.php --dry-run` as the runtime user to see counts of passed candidates, possible failure cases and expired lessons for each active tenant. The preview writes no rows or heartbeat. A candidate can appear in both lists when a successful repair followed an earlier failed attempt. The scheduled run writes its heartbeat under `westy_lessons` with a 3,600-second interval.
