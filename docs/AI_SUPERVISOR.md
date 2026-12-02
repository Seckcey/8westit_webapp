# AI staff Supervisor

Every 15 minutes Milepost checks Safeharbor receipts and reviews up to 20 resolved cases per active MSP for billing QA and possible changes to client automation. A case needs a ticket and a sealed work log. Cases awaiting their first check go first, oldest eligible case first. The waiting period starts at the recorded resolution event. When that event is missing, Milepost uses the seal time to schedule an integrity check.

| Check, in order | Result | Recorded reason |
| --- | --- | --- |
| The hash chain or seal fails verification, or the last entry differs from the sealed sequence | Hold for staff | `log_mismatch` |
| The chain and seal verify, but the log has no resolution event with an evidence hash | Record `not_applicable` and count it in the daily report. No verdict goes to Safeharbor | `no_ai_resolution` |
| The same rule, metric and instance opened again on the same device after the alert resolved and within the recurrence period | Queue a void verdict | `recurrence` |
| The original alert is open or acknowledged | Queue a void verdict | `alert_open` |
| A qualifying job was created, picked up or finished on that device before the alert opened | Queue a zero-charge verdict | `own_patch`, `own_reboot`, `own_job` |
| The device agent was updated, or an earlier AI action above read-only was delivered | Queue a zero-charge verdict | `agent_update`, `ai_action` |
| Someone changed a monitoring rule covering this device, or its scope cannot be established | Queue a zero-charge verdict | `rule_change` |
| The same rule opened on enough other devices in this MSP between the start of the lookback and the case resolution | Queue a zero-charge verdict | `tenant_spike` |
| All checks pass | Queue a passing verdict | `checks_passed` |

Qualifying jobs include software installations and updates, rollbacks, restarts, native operations, LAN deployments and changes to device isolation. PowerShell and command-prompt jobs qualify when linked to a saved script, automation run or repair. Scans, messages and bare diagnostic probes are excluded. Rule changes cover global, client, site, group and device scopes.

If a review raises an error, other cases continue. The worker retries at most once an hour, after cases awaiting their first check. It reserves a final attempt for the 24-hour mark measured from the first error. If that attempt also fails, the case becomes a staff hold with `check_error`. The cron summary counts attempts that raised an error.

Milepost keeps a local record when it cannot queue a verdict (`enqueue_refused`, `not_resolved`, `no_ticket` or `unsealed`). It tracks the exact QA event until Safeharbor accepts or refuses it. A refusal retains Safeharbor's reason, including `qa_charge_already_dispatched` or `expired`. The daily report counts a case as **cleared for billing** only after Safeharbor accepts a passing verdict. Billing and invoice status live in Safeharbor.

## Second AI check

An MSP can select a separate Supervisor model in 8 West ID. After Milepost records a passing verdict, it selects roughly 10% of those cases using a hash of the tenant and case IDs. The same case always lands in the same group. The sampled check requires a recorded planner and uses a different provider family from the current base model and every planner that worked on the case. With an inherited model or an internal legacy connection, the Supervisor continues its deterministic review alone.

The second model reads a capped copy of the sealed log as evidence. It checks whether the work stayed within the authorized task and whether the log verifies the fix. A `needs_person` finding adds the case and ticket to **Second AI check asks a person to look** in the next staff digest. The audit names the provider, model and finding. `consistent` stays in the sample record. A provider failure, spending limit or invalid response leaves a fixed reason code in that record.

Each sample has one durable claim. An interrupted call keeps the unknown outcome and its spending reservation until there is a usable receipt. The Supervisor shares the case, client and MSP spending caps with the planner and reviewer. Milepost stores the sample finding in its own table. Safeharbor receives the verdict from the earlier deterministic review. A preview writes nothing and makes no model call.

## Changes to a client's settings

- A recurrence qualifies when the case's recorded resolution falls within the past seven days. Two distinct repairs recorded as `not_healed` in that window can also qualify. Both rules ignore read-only (`C0`) actions. For a recurrence, the job in the sealed proof identifies the class when it has one delivered class above read-only. Otherwise, the case must have exactly one distinct delivered execution class above read-only. A not-healed run must likewise have exactly one such class on its job. An ambiguous or missing class leaves the client's settings as they are.
- A qualifying trigger lowers that class by one step. **Automatic unless the reviewer refuses** becomes **Automatic when the reviewer clears it**, and that level becomes **Ask first**. Ask first and Off stay as selected.
- Three distinct cases escalated to people in 24 hours stop that client's Westy work when the repair result is unknown or there is no fresh evidence. A case contributes once. An administrator's later changes stand until new evidence meets the threshold.
- The signed-in client **Autonomy** page has **Save levels** and **Resume Westy for this client**. An MSP administrator enters the reason for a level change. The existing sponsor requirements apply.

Each settings change is recorded independently. If the client has been deleted, the Supervisor records the trigger as skipped. Other failed changes can be retried on the next run.

## Daily report and settings

An MSP with a Supervisor on its roster gets a plain-text staff report on the first run at or after the configured UTC hour, including on empty days. A paused or stopped member appears as **Supervisor: off**. An MSP without this role receives the `no_supervisor` run result and has no daily mail claim. The report counts cases with intact logs that lacked resolution proof during the past 24 hours. Its staff lists include unresolved holds from earlier days, policy changes, delivered actions and role status, with up to 20 examples per section. AI spend includes unsettled usage at its reserved cost. The Supervisor reviews only cases worked by people or this MSP's L1 Technician and lists all other stamped cases, including its own, under **Held for staff** while they await QA.

| `westy_supervisor` setting | Default | Accepted values |
| --- | --- | --- |
| `enabled` | `true` | Set to `false` to pause reviews and policy changes. The AI Staff switch and Supervisor's roster status also apply. |
| `digest_recipients` | `[]` | Each MSP uses its own alert email recipients by default. Tenant 1 can supply a non-empty list here to override its alert recipients for this report. |
| `digest_hour_utc` | `15` | Integer from 0 to 23 |
| `recurrence_hours` | `24` | Integer from 24 to 168 |
| `fault_lookback_hours` | `24` | Integer from 1 to 168 |
| `spike_agents` | `3` | Integer from 2 to 50, counting other devices |

Invalid numbers use their defaults. With no recipients, the daily record says `no_recipients`. A definite mail failure can be tried up to three times that day. A `sending` record means delivery is uncertain. The Supervisor leaves it for staff to check. A `sent` record means the mail transport accepted the message.

## Reviewing and clearing a hold

Use the ticket and case IDs under **Held for staff** or **Refused by Safeharbor** to inspect the Milepost work log and Safeharbor ticket. For a damaged seal, preserve the original evidence and investigate the mismatch. For a dispatched-charge refusal, verify the charge with billing staff. Record the resolution in the ticket. A case counted under **Cases without AI resolution proof** requires no hold acknowledgment. The release owner can acknowledge a finished hold or refusal using the following parameterized maintenance statement with the responsible administrator's verified identity. Acknowledgment removes the item from the daily list and preserves its verdict, reason, evidence and receipt. Any billing correction is a separate human action in Safeharbor.

```sql
UPDATE ai_supervisor_reviews AS r
JOIN users AS u ON u.tenant_id=r.tenant_id AND u.id=:administrator_id
SET r.handled_at=UTC_TIMESTAMP(), r.handled_by=u.id
WHERE r.tenant_id=:tenant_id AND r.case_id=:case_id AND r.ticket_id=:ticket_id
  AND u.is_active=1 AND u.role='admin'
  AND r.state IN ('held','refused') AND r.handled_at IS NULL;
```

## Installing and rehearsing

Apply `portal/db/migrations/2026-11-22_ai_supervisor.sql` after the AI staff, client autonomy and work-log migrations. Inspect the installed tables and both workflow retry timestamps before continuing a partial migration. The release owner pre-creates the log at `/srv/8west/logs/milepost/ai_supervisor.log` with write access for `eightwest-milepost` and mode `0640`. Preserve any existing log.

Apply `portal/db/migrations/2026-11-23_ai_supervisor_samples.sql` next. It adds the Supervisor ledger purpose and one sample record per tenant and review. Deploy role-capable ID before enabling role routing in Milepost.

Run the preview as the service account. It prints each proposed verdict and policy change, along with receipt transitions and the report if due. It writes no heartbeat, review, setting, outbox entry or mail claim. A previewed report uses the currently stored records.

```sh
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/ai_supervisor.php --dry-run
```

Install this line in the system crontab after checking the preview. The source manifest supplies the 900-second heartbeat interval.

```cron
*/15 * * * * eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/ai_supervisor.php >> /srv/8west/logs/milepost/ai_supervisor.log 2>&1
```

## Update Planner

Apply `portal/db/migrations/2026-11-24_patch_planner.sql` after the AI staff and client autonomy migrations. For standard weekly updates, apply `portal/db/migrations/2026-12-01_patch_schedule_is_default.sql` before deploying the updated code.

Install the following daily line in the UTC system crontab. Create the log with mode `0640` and write access for `eightwest-milepost`, preserving an existing log.

```cron
17 3 * * * eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/patch_planner.php >> /srv/8west/logs/milepost/patch_planner.log 2>&1
```

The daily log reports how many standard schedules were created and how many monthly plans were drafted for each MSP. On days 1 through 7 UTC, the Update Planner drafts one monthly plan per eligible client. An administrator reviews it under **Updates > Update plans** and presses **Start**. A failed installation with updates still pending opens a case for diagnosis and handoff when the alert and case intake rules allow it.
