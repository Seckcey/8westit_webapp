# Westy client lessons and MSP runbooks

Milepost learns a fix for one client when a resolved case has a sealed work log, the Supervisor passes it, and monitoring records recovery for a reviewed repair. The hourly worker pairs the action and its outcome by automation run ID. Each case can change a lesson once.

The lesson records the case log's cause code, the recipe rule or tenant catalog key, the approved script's SHA-256, and the verification outcome. A second success for the same client, cause and fix increments the same row. Its first and latest success times come from case seals. The newest successful case supplies up to six short summaries in log order. A separate list retains up to six distinct reviewed fixes that failed in those cases.

Only summary text enters the lesson. The worker scrubs it again, redacts tenant computer, client and staff names, and limits each string to 300 UTF-8 bytes. For a synchronized probe it keeps only a hypothesis that matches the start of the sealed summary. Device progress and probes without a verifiable hypothesis receive fixed descriptions. The lesson stores no probe output, device text, names, script bodies or job payloads. If a device has moved to another client since the case was sealed, the worker marks the case `not_eligible`.

## Case results

| Case mark | Meaning |
| --- | --- |
| `lesson` | The client has a new or updated verified fix. |
| `no_fix` | A passed case has a known cause and lacks a verifiable reviewed fix, or Safeharbor reports a resolved diagnose-only handoff with no repair attempt. |
| `needs_person` | The Supervisor sample flagged this passed case for a person to review. |
| `failed_note` | A later case for the same client, cause and fix ended with a negative verification or a Supervisor verdict of `void` or `fault_zero`. |
| `not_eligible` | The cause or client binding is unknown, or a finished negative review has no applicable earlier lesson. |

An unmatched negative case waits while its review is absent or enqueued. Each recorded failure increments the lesson's failure count and keeps the latest failure time. A lesson qualifies for recall while its success count exceeds its failure count. The worker deletes up to 500 lessons per tenant per run after 365 days without a success. Case marks survive lesson expiration and client deletion so old cases cannot recreate them.

## Diagnostic recall

For an alert, the planner looks up the three most recent eligible lessons for the same MSP, client and exact alert rule. Each lesson shows the reviewed fix, success count and date, any later failures, the stored summaries and the fixes tried first without success. Standalone sessions use prior case history only.

The planner displays prior cases, any “didn't work here” notes, lessons and runbooks in that order, each as a JSON array under a fixed heading. A heading or newline inside a stored summary stays inside its JSON string. The planner passes the space left in its untrusted history field, at most 4,000 bytes. After reserving the fixed wording, Milepost budgets for the notes first, then up to two runbooks, three lessons and three prior cases. Each entry must fit whole.

## Didn't work here

For the same computer and exact alert rule, Milepost reads the five most recent attempts from the past 30 days. A failed attempt qualifies only when the reviewed fix recorded a valid prestate with a matching SHA-256 and its job finished with exit code 1. Westy can show up to two distinct findings, with the date and a fixed description.

| Finding | What the fix observed | Automatic hold |
| --- | --- | --- |
| `below_threshold` | A helper was below its threshold, or a workstation data drive had less than 1 GB of eligible Recycle Bin items. | 7 days |
| `not_main_cause` | The CPU helper was not the main cause of the load. | 7 days |
| `nonautomatic` | A watched service was configured with a start type other than Automatic. | 30 days |

Only the newest attempt determines the hold. While it applies, Westy withholds the same reviewed fix on that computer and continues diagnosing. A newer attempt that acted or verified, a change to the reviewed script bytes, or expiry releases it. An operator can disable withholding with `westy_repairs.no_action_hold` set to the boolean `false`. Technicians can run the fix manually from **Scripts and fixes** throughout.

## Runbook records

A runbook qualifies when one MSP has at least three successes at two or more distinct clients for the same cause and reviewed fix. Only recallable lessons contribute. A recipe must remain enabled for that MSP and map to its recorded catalog key. A catalog script must belong to this MSP, have current approval under the normal approval policy, and match the recorded body SHA-256. A changed version needs qualifying evidence of its own.

Milepost writes the title and body from a fixed template. It uses the alert's display title, up to five checks ranked by the number of source lessons that mention them, the reviewed fix name and key, monitoring verification, prior failed fixes, and the success and client counts. If the failed-fix list fills the reviewer’s field budget, the text gives the count of additional fixes. Each source link identifies a lesson in the same MSP.

The worker scrubs the assembled text again and checks it against the MSP’s client names, computer hostnames and display names, staff names, usernames and emails, and address, URL and path patterns. A privacy hit withholds the entire title and body before a reviewer can see them.

| Status | Meaning |
| --- | --- |
| `draft` | The template is ready for review. A provider error, an invalid reply, or a failure to record spend after the call counts as one failed attempt. The next hourly pass can retry while fewer than three attempts have failed. |
| `refused_scrub` | The privacy check withheld the text. A larger source set is needed to try again. |
| `needs_reviewer` | If the reviewer is unavailable, planner evidence is incomplete, or spending is refused before a call, Milepost checks again when the source set grows or 24 hours have passed since the last check. A spending refusal retains its code. After three failed attempts, `review_failed` holds the draft until it gains a new source or an administrator withdraws it and chooses **Allow again**. |
| `reviewing` | A worker committed a claim before contacting the provider. After two hours an abandoned claim counts as a failed attempt. A late reply can only update its own claim. |
| `approved` | The review succeeded. The row records the provider, model and reason code. Its wording and reviewed sources stay fixed while its live counts update. |
| `refused` | The reviewer declined, or its decision contradicted its reason (`inconsistent_answer`). Another review requires a larger source set. |
| `withdrawn` | The worker leaves the row alone. An administrator’s Allow again decision permits a fresh draft when the evidence qualifies. |
| `stale` | The fix stopped resolving, a draft lost its qualifying evidence, or every surviving reviewed source has at least as many failures as successes (`fix_failed`). An approved snapshot can survive expiration of all its sources while the fix still resolves. |

The reviewer sees the complete scrubbed title and body in untrusted fields. It returns a decision and a fixed reason code. Every successful case marked for each source lesson must have a planner ledger record. A missing record, unknown provider family, or family shared with the reviewer defers review before any provider call.

Only review can incur a model charge, with up to three calls per MSP per hourly pass. It requires an active **Runbook Reviewer** staff member and an explicit reviewer model. An administrator can add a missing member through **Set up AI staff** in Westy settings. The ledger reserves against the per-case limit using `runbook:<id>` and against the MSP’s daily limit. The review has no customer, device or diagnostic session. Known provider usage settles the reservation. An unknown charge retains the reserved amount. Withdrawing the runbook prevents publication of an in-flight reply.

Three `no_fix` cases at two or more clients with the same cause create one recipe request for that MSP. Later cases update its counts and first and last mark times. A request records a need for a reviewed fix and takes no action on a computer.

The hourly worker also checks up to ten diagnose-only handoffs per MSP through Safeharbor's existing read-only v2 status action. It rotates through eligible cases sealed in the last 60 days. Before requesting status, it checks that the computer's current client in this MSP matches the customer on the case. It rechecks that binding before counting a resolved, unmerged ticket. Each case counts once and must have no repair attempt or mark and no void or fault-zero verdict. Status confirms ticket resolution without identifying the person who closed it. Open tickets remain eligible for a later check. Event log requests use Application, System or other. The list ranks requests by cases, clients, latest mark and then cause code.

## Lessons and runbooks in Westy

Open **Westy** and choose **Lessons and runbooks**. Technicians and administrators see their MSP’s lesson totals by cause, the number of clients and the newest success. Expand a runbook’s title to read the reviewed or draft wording. The status, success count, client count, reviewer and UTC approval time are shown beside it. Recipe requests identify causes that still need a reviewed fix.

An administrator can choose **Withdraw** on an approved runbook or one awaiting or undergoing review. A withdrawal also stops an in-flight reviewer from publishing its answer. **Allow again** resets the failed-attempt count to zero. The next hourly pass checks whether the current evidence qualifies the withdrawn runbook for a new draft.

For an alert, the diagnostic planner can recall approved runbooks with that exact cause code from across the same MSP. Milepost records each runbook that fits in the planner field once per bound case in `westy_runbook_recalls`. The receipt identifies which reference the planner received.

Technician chat matches a question against runbook titles and cause codes using the same word-prefix rule as Help. At most three guides and runbooks appear together under **Related guides**. A **Runbook:** link opens this section. Both planner and chat check the reviewed fix when reading it. A missing or disabled recipe, a changed recipe catalog key, or a missing, unapproved or changed catalog script makes the runbook **Out of date**.

## Hourly job

Apply `portal/db/migrations/2026-11-27_westy_lessons.sql` before installing the job. Pre-create `/srv/8west/logs/milepost/westy_lessons.log` with owner and group `eightwest-milepost` and mode `0640`. Preserve the contents of any existing log.

Install this entry in the system crontab for Milepost.

```cron
17 * * * * eightwest-milepost /usr/bin/php /srv/8west/apps/milepost/current/cron/westy_lessons.php >> /srv/8west/logs/milepost/westy_lessons.log 2>&1
```

Run `php /srv/8west/apps/milepost/current/cron/westy_lessons.php --dry-run` as the runtime user to see current counts of passed candidates, possible failure cases, expired lessons, runbook groups to check, drafts waiting for review and qualifying recipe-request groups. The `diagnose_only_closed_candidates` count covers local handoffs eligible for a status check. The preview reads stored evidence without calling Safeharbor or a model, writing rows or recording a heartbeat. A case can appear in both the success and failure candidate lists when a successful repair followed an earlier failed attempt.

The scheduled run holds the existing per-MSP lock while it builds lessons, records failures, expires old lessons, drafts and reviews runbooks, checks diagnose-only handoffs and updates recipe requests. The `diagnose_only_closed` counts report counted, open, unavailable and ineligible cases. It writes its heartbeat under `westy_lessons` with a 3,600-second interval.
