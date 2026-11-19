# AI staff Supervisor

Every 15 minutes Milepost checks Safeharbor receipts, reviews up to 20 resolved cases per active MSP, and checks whether a client's automation needs to be tightened. The oldest eligible cases go first. A case needs a ticket and a sealed work log. Its waiting period starts at the recorded resolution event, including for cases a person fixed.

| Check, in order | Result | Recorded reason |
| --- | --- | --- |
| The log has a broken hash, a different last entry or no resolution proof | Hold for staff | `log_mismatch` |
| The same rule, metric and instance opened again on the same device after the alert resolved and within the recurrence period | Void the charge | `recurrence` |
| The original alert is open or acknowledged | Void the charge | `alert_open` |
| A qualifying job was created, picked up or finished on that device before the alert opened | Zero charge | `own_patch`, `own_reboot`, `own_job` |
| The device agent was updated, or an earlier AI action above read-only was delivered | Zero charge | `agent_update`, `ai_action` |
| Someone changed a monitoring rule covering this device, or its scope cannot be established | Zero charge | `rule_change` |
| The same rule opened on enough other devices in this MSP between the start of the lookback and the case resolution | Zero charge | `tenant_spike` |
| All checks pass | Queue a passing verdict | `checks_passed` |

Qualifying jobs include software installations and updates, rollbacks, restarts, native operations, LAN deployments and changes to device isolation. PowerShell and command-prompt jobs qualify when linked to a saved script, automation run or repair. Scans, messages and bare diagnostic probes are excluded. Rule changes cover global, client, site, group and device scopes. If a review raises an error, the Supervisor records the first failure time and continues with the next case. The cron summary counts these errors. After 24 hours of failed attempts, the Supervisor holds the case with `check_error`.

Milepost keeps a local record when it cannot queue a verdict (`enqueue_refused`, `not_resolved`, `no_ticket` or `unsealed`). It tracks the exact QA event until Safeharbor accepts or refuses it. A refusal retains Safeharbor's reason, including `qa_charge_already_dispatched` or `expired`. The daily report counts a case as **cleared for billing** only after Safeharbor accepts a passing verdict. Billing and invoice status live in Safeharbor.

## Changes to a client's settings

- One recurrence or two distinct repairs recorded as `not_healed` within seven days lower the delivered AI action's class by one step. From **Automatic unless the reviewer refuses**, the class goes to **Automatic when the reviewer clears it**, then **Ask first**. Ask first and Off stay as selected. A case with several execution classes uses the job named in the sealed proof. If the class is ambiguous, the verdict still goes to Safeharbor and the settings stay as they are.
- Three distinct cases escalated to people in 24 hours stop that client's Westy work when the repair result is unknown or there is no fresh evidence. A case contributes once. An administrator's later changes stand until new evidence meets the threshold.
- The signed-in client **Autonomy** page has **Save levels** and **Resume Westy for this client**. An MSP administrator enters the reason for a level change. The existing sponsor requirements apply.

Each settings change is recorded independently. If the client has been deleted, the Supervisor records the trigger as skipped. Other failed changes can be retried on the next run.

## Daily report and settings

The first run at or after the configured UTC hour sends a plain-text staff report, including on empty days and when the Supervisor is off. It gives full counts and up to 20 examples per section. The report includes unresolved holds from earlier days, policy changes, delivered actions, staff status and AI spend. Unsettled usage counts at its reserved cost. The Supervisor skips its own cases.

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

Use the ticket and case IDs in the report to inspect the Milepost work log and Safeharbor ticket. For a dispatched-charge refusal, verify the actual charge with billing staff. For a damaged seal or missing proof, preserve the original evidence and keep the charge held while staff investigate. Record the resolution in the ticket. The release owner can acknowledge a finished review using the following parameterized maintenance statement with the responsible administrator's verified identity. Acknowledgment removes the item from the daily list and preserves its verdict, reason, evidence and receipt. Any billing correction is a separate human action in Safeharbor.

```sql
UPDATE ai_supervisor_reviews AS r
JOIN users AS u ON u.tenant_id=r.tenant_id AND u.id=:administrator_id
SET r.handled_at=UTC_TIMESTAMP(), r.handled_by=u.id
WHERE r.tenant_id=:tenant_id AND r.case_id=:case_id AND r.ticket_id=:ticket_id
  AND u.is_active=1 AND u.role='admin'
  AND r.state IN ('held','refused') AND r.handled_at IS NULL;
```

## Installing and rehearsing

Apply `portal/db/migrations/2026-11-22_ai_supervisor.sql` after the AI staff, client autonomy and work-log migrations. Inspect the installed tables and column before continuing a partial migration. The release owner pre-creates the log at `/srv/8west/logs/milepost/ai_supervisor.log` with write access for `eightwest-milepost` and mode `0640`. Preserve any existing log.

Run the preview as the service account. It prints each proposed verdict and policy change, along with receipt transitions and the report if due. It writes no heartbeat, review, setting, outbox entry or mail claim. A previewed report uses the currently stored records.

```sh
sudo -u eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/ai_supervisor.php --dry-run
```

Install this line in the system crontab after checking the preview. The source manifest supplies the 900-second heartbeat interval.

```cron
*/15 * * * * eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/ai_supervisor.php >> /srv/8west/logs/milepost/ai_supervisor.log 2>&1
```
