# Westy internal pilot: September 14 production record

The first operating pilot is active on one internal computer, 8WV-FRANKIE.
This release supplies automatic diagnostics, bounded customer case recall and
covered-service accounting after verified recovery. The fully unattended repair
and customer-delivery team remains in development.

## Exact releases and acceptance

| App | Deployed source | Source review |
|---|---|---|
| Milepost | `f17c5b0dd23dcde6c28d6f3b2b12081fdfdb5c04` | [505](https://github.com/Seckcey/8westit_webapp/pull/505) |
| Safeharbor | `d011ae0c67cf6c5fb3f418d2e70ad489c4b8c7ca` | [123](https://github.com/Seckcey/8_west_helpdesk/pull/123) |
| Coastmark | `edaca5e655c1376b48a49c7410577c5649fe7574` | [87](https://github.com/Seckcey/coastmark/pull/87) |

Production identity was verified as `milepost-ec2`, hostname
`ip-172-31-31-195`, instance `i-0aca036629e5f6ea5`. Milepost exact-main
[CI 34822947967](https://github.com/Seckcey/8westit_webapp/actions/runs/34822947967),
[pre-audit 34830011796](https://github.com/Seckcey/8westit_webapp/actions/runs/34830011796),
[deployment 34830200158](https://github.com/Seckcey/8westit_webapp/actions/runs/34830200158)
and [final audit 34831690179](https://github.com/Seckcey/8westit_webapp/actions/runs/34831690179)
passed. No Milepost migration was needed. `deploy-state/current.sha` matches
the source above. These are runtime revisions, independent of later documentation commits.

The first post-audit exposed config-file ownership that prevented the restricted
deployment user from reading its hash. Ownership was restored to
`mpdeploy:www-data`, mode 0640; both the deploy user and runtime can read it.
The subsequent protected audit passed without weakening its checks.

Protected pre-release backup:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260914T095237Z-f17c5b0dd23dcde6c28d6f3b2b12081fdfdb5c04.rSgP3a`.
Use the existing protected release workflow for rollback; retain current
workflow/job/audit records and disable the pilot before reverting code.

## Activated authority

- Exactly one internal tenant/customer/computer binding; `agent_ids=[4]`.
- Automatic starts only for `cpu`, `mem`, `disk_pct:C:` and `disk_free_gb:C:`.
- Frankie is the active sponsor and sole escalation assignee.
- Reviewed checks run at the existing `auto` permission level. Generated
  commands retain exact-command approval; this does not widen repair authority.
- A dedicated paired Safeharbor service identity and separate billing secret
  are installed in protected configuration. No credential values enter source.
- The original default Anthropic connection failed a no-device-data provider
  check with an invalid-key response. Milepost's existing OpenAI/gpt-5/medium
  connection passed the same structured diagnostic API. The default now uses
  that working connection, with a fresh owner approval of the exact material.

`/etc/cron.d/milepost-westy-workflow` runs the existing worker each minute as
www-data under a nonblocking lock. Scheduled ticks at 10:14, 10:15 and 10:16 UTC
reported zero failed tenants, starts or held sessions. Safeharbor's billing
worker also ticked each minute, and its existing report schedule is active.

## Live evidence and limits

One separately audited commissioning read used the real dispatch gateway and
the exact reviewed performance script on computer 4. Job **4371** went by
realtime and finished at **10:14:57 UTC**, status done, exit 0. Its JSON sample
followed the agent's CLIXML preamble: 2.053 seconds, total CPU 19%, available
memory 4,185 MB, committed memory 71%, four disk rows and fifteen process rows.
This proves actual agent execution and current counters, not a repaired incident.

At 10:17 UTC there were zero eligible pilot alerts, zero pilot workflows,
zero Safeharbor workflow/outbox rows and zero Coastmark service receipts.
No synthetic production fault or ticket was created. The existing three
unrelated alerts were excluded. Correctly signed empty requests reached each
paired receiver's validation (422); bad signatures were rejected (401).
Successful authentication is not proof of real service completion.

Signed-in Milepost computer, Safeharbor Queue and Coastmark agreement pages
rendered without captured console errors. Only the three task-created browser
tabs were closed. Coastline synthetic containers are stopped; desktop Docker
remains disabled. The Coastmark restore rehearsal database was removed after
comparison, while backups remain protected.

To stop further pilot work, disable the exact workflow gate or remove computer
4 from its configured allowlist and stop its dedicated cron entry. In-flight
jobs must be reconciled by their existing IDs; never erase their records or
resubmit an uncertain command. Safeharbor human takeover and current authority
checks remain effective at each continuation. Do not stop unrelated reports.

Next: shared repair ownership across existing automation and Westy, exact
approved recipes, independent recovery, reliable owner/customer delivery and
reviewed reusable lessons. Identify the database server before database repairs.
