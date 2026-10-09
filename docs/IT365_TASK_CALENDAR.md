# Suite task calendar

The calendar and All Apps assignment are published on the existing
[private shared board](https://eight-west-suite-backlog.sugarydaisy2.chatgpt.site).
Version 5 added All Apps on October 8, 2026; its publication receipt is recorded
under **All Apps assignment** below.

## Original calendar publication (version 4)

Site version 4 deployed successfully on October 8, 2026 at 7:15:48 PM Pacific
(`2026-10-09T02:15:48.690535Z`). Its native Site source was
`da9643f74eb9c49948160f6a732c0331b6f3b8a3`; deployment is
`appgdep_6ac84e4a7e288191942bbe2d619b7e9d`. PR #643 merged as
`c700d25f5adef70e7157e1545c83e7b77c133fbf`, retaining the tested package tree
`1660306d2d0e24cf1085da4d5cab049d48bfccc5`.

At that version 4 publication, the private audience was one owner, no editors or
external visitors, and no scheduled jobs. All 22 revision identities read before
publication remained among 31 afterward; newer owner activity was retained.
These counts are historical version 4 evidence. Native row reads truncate
most plan JSON values, so complete latest task contents and signed-in scheduling
acceptance are not claimed from those reads. The worker issued no live plan or
date write and returned the publication lane after sending the superintendent
the Site link and usage instructions.

## Use the calendar

1. Open the Site and sign in with the same ChatGPT account that owns the board.
2. Choose **Calendar** beside Board and List. App, search, priority, progress and
   responsible-person filters apply to every view. Use the arrows, **This month**
   or **Jump to month** to navigate. The agenda lists that month's tasks; the
   unscheduled list includes matching tasks without a date.
3. Open an original or added task, choose **Edit task**, set **Planned date** and
   save. Change that date to reschedule. **Clear planned date**, then save, returns
   it to Unscheduled. New tasks are unscheduled unless a date is chosen.
4. Refresh the shared plan to see another session's updates. A stale save offers
   a review; competing dates require a choice. Unrelated edits are retained.
   If a save's result is unknown, keep the draft and use **Check this save**.

Dates are all-day planning dates in **America/Los_Angeles (Pacific time)**. There
is no hour, notification, job or execution trigger. Today follows Pacific time,
including daylight-saving changes. A chosen date remains the same calendar day
in every browser timezone. Scheduling does not change task progress, evidence,
acceptance, worker ownership or authorization to execute work.

## Superintendent access

The signed-in browser supports the complete scheduling flow above. The calendar
also provides two narrow tools through the existing Site's private plugin:

| Tool | Use |
| --- | --- |
| `list_tasks` | Read task IDs, names, apps, owners, progress, priorities, dates, timezone and current revision. Optional app, status, date range and unscheduled filters. App filters include related apps just as the UI does. |
| `schedule_task` | Set, reschedule or clear one existing task's date. Requires taskId, scheduledDate, expectedRevision and a UUID operationId. |

Use the native **8 West IT 365 · Suite backlog** plugin provisioned by Sites
(`plugin_asdk_app_sites_a136a781ecc481919d5191d9e5be79a4`). The original request
chat displayed its Install/Connect suggestion once; installed or connected
access has not yet been verified. If needed, open
**Plugins → Personal → Created by you**, select the Site plugin and choose
**Install** or **Connect**. Use the same owner account. No password, token,
user-ID override, custom OAuth setup or additional public access is needed.
An installed plugin is not proof of working access: verify with an authenticated
`list_tasks` call before claiming that the superintendent can use the tools.
If connection needs Frankie, the browser remains the supported scheduling path.

Read `list_tasks` before scheduling and use its exact `revision` as
`expectedRevision`. Pass a fresh UUID `operationId` for each new change and a
literal `YYYY-MM-DD` date; an empty string clears it. If a result is uncertain,
retry **the same arguments and operationId** to obtain the existing receipt.
Do not generate a new operation or assume failure. A retry returns the latest
calendar plus the earlier receipt, so it cannot move the plan backward.
For `conflict`, read again, review what changed and use a new operation only when
the intended change still applies. `operation_reused` means that operation ID
was used with different arguments. There is no force-overwrite tool.

## Compatibility and preservation

The optional `scheduledDate` field extends planning format 1 without changing
the source snapshot, thirteen original requirements or database schema. Existing
plans, imports, pending requests and tasks lacking the field remain valid and
display as unscheduled. Impossible dates and timestamps are rejected; supported
dates run from 1900-01-01 through 9999-12-31.

Older API callers and imported task records omit dates. Their omissions preserve
dates already saved; an explicit empty string clears a date. Import review never
interprets omitted tasks or original-task fields as deletion. Choosing an older
custom task's incoming version retains its shared date if the older record lacks
one. Explicit differing dates follow the existing import conflict choices.
Resetting an original task's edits explicitly clears a scheduled date too.

Both API and MCP use the same owner-scoped, append-only revisions, conditional
insert and operation receipts. MCP accepts only the Sites dispatcher's trusted
authenticated identity, never a caller-selected account. The owner-private
audience remains enforced by Sites. Tool discovery contains no plan data. The
stateless POST `/mcp` supports initialize, ping, tools/list and tools/call; it
does not provide generic database or plan replacement access. Browser API saves
retain same-origin checks; MCP accepts authenticated OAuth calls without a
browser Origin and rejects a foreign Origin when supplied. Missing identity is
401. No service credential manufactures a user identity.

Existing migration files, user rows, imports and revision history remain intact.
No production synthetic task/date is created for testing. Rollback must preserve
the database and use a calendar-compatible reader: the historical version 3
validator predates date fields and cannot read a plan containing them.

## All Apps assignment (published in version 5)

**Add task → App → All Apps** assigns one task
across Milepost, 8 West ID, Safeharbor and Coastmark. Added tasks can switch
between All Apps and an individual app through **Edit task**. Original source
requests retain their recorded app assignments, and the form's existing default
app is unchanged.

An All Apps task appears once in All tasks and on each app's page, including
Board, List, Calendar and Unscheduled. It retains one task ID, progress,
responsible person and planned date; editing it from any view updates that same
task. Other filters still apply. Saving, refreshing, file export/import and
conflict review preserve the assignment.

The planning-format-1 custom-task `app` field accepts the additional value `all`.
No source snapshot, database migration or dependency change is required. The
calendar tool's `list_tasks` response uses `app: "all"` for these tasks. Each
existing individual-app filter includes them; omitting `app` still returns all
matching tasks without duplication. `schedule_task` operates on their single
existing task ID as usual. The filter input enum remains the four individual
apps; `all` is an assignment value, not an additional filter option.

The matching frontend and Worker were published together. A pre-update validator
cannot read a plan containing `app: "all"`, so any rollback must retain support
for that value and preserve all saved revisions.

The existing Site publisher reported version **5** successfully deployed on
October 8, 2026 at **11:44:51 PM Pacific**
(`2026-10-09T06:44:51.325559Z`) at the same
[private shared board URL](https://eight-west-suite-backlog.sugarydaisy2.chatgpt.site).

| Publication identity | Receipt |
| --- | --- |
| Site | `appgprj_6ac80f323ea4819195b28fa5cb27a4f0` |
| Saved version | `appgver_e17f6fba4ba081918e97afdba2b971da` (version 5) |
| Native Site source | `6b6e02d9cc6860d3f63495855fc0937f51c22490` |
| Deployment | `appgdep_6ac88d58cc408191aaa84bc58270b182` — succeeded |
| Repository integration | [PR #652](https://github.com/Seckcey/8westit_webapp/pull/652), squash commit `9d634aa5a100278d2d453715fd05cf4e63335706` |
| Tested board source tree | `7081e0eaac4717273ae735a440d3d6c67309fb5d` |

The merged repository tree matches the tested implementation commit
`e60fff1228d7edf03cdda6d174287553b7201db2`. The publisher verified all 51 source
file hashes and reused the existing Coastline build image
`sha256:c054291f1ae4db779c115bd462e5aa6ddc4ec27c0ee2824936e17f9129449051`,
without rebuilding or rerunning tests. The native Site source commit is a
separate publication identity from the repository squash commit.

The publisher reported owner-private access, schema, seed, runtime secrets,
saved plans and revision history unchanged. Publication used no synthetic live
writes. `has_mcp=true` and environment revision 0 were reported; this confirms
provisioning, not an installed or working plugin connection. Signed-in user and
cross-device acceptance of All Apps remain unverified. The historical version 4
revision counts above are not a new version 5 retention readback.

The implementation PR's final selected CI checks passed before merge. Separately,
[main CI run 37893767578](https://github.com/Seckcey/8westit_webapp/actions/runs/37893767578)
at `9d634aa5a100278d2d453715fd05cf4e63335706` initially exceeded its 20-minute limit
during the Westy browser Chromium apt installation; the job was cancelled and
its CI gate consequently failed. This was an installation timeout, not an
executed contract-test failure. Attempt 2 of that same run completed successfully
on October 9, 2026 at **12:07:14 AM Pacific** (`2026-10-09T07:07:14Z`). The targeted
retry retained the 11 previously successful jobs and reran only the browser job
and CI gate, which both passed (`113710777780` and `113711177078`, respectively).
[Mobile run 37893767564](https://github.com/Seckcey/8westit_webapp/actions/runs/37893767564)
also passed at that same commit. The final main CI and mobile receipts are green;
the first attempt remains part of the run's history.

Focused validation on October 8, 2026 passed **58 checks** (29 model/storage/
merge, 14 Worker/API/MCP and 15 Chromium browser checks), plus the production
build. Coverage includes All Apps create/reload/edit, scheduled and unscheduled
views, all four app filters, reassignment, import round-trip, unrelated concurrent
edits and competing assignment choices. The initial new merge test used the
wrong conflict-choice key; correcting that test yielded the passing full suite
without a change to merge behavior. Tests used synthetic data on verified
`ssh coastline`, `/srv/8west/tests/all-apps-01a11f4a`, with disposable container
`it365-all-apps-qa-01a11f4a`, no host ports and no persistent database or volume.
The container was removed after the run. Live Site data was not modified.

## Original calendar validation (version 4)

Focused coverage includes calendar dates and leap years, Pacific midnight/DST,
old-plan compatibility, import omission preservation, schedule/reschedule/clear,
reset, same-field conflicts, different-field merges, owner isolation, MCP
discovery/validation, exact retry receipts, simultaneous browser/MCP updates,
second-device timezone, filters and mobile layout. Server and browser tests run
with synthetic D1 data in a task-specific Coastline container. No laptop,
provider, installer or production application tests belong to this change.

Validation on October 8, 2026: **54 passed** (27 model/merge/storage, 13
Worker/API/MCP and 14 browser checks), plus the production build.
The exact candidate was tested on verified `ssh coastline` in
`/srv/8west/tests/calendar-01a11e50`; both task QA containers were stopped and
removed after their outputs were retained. No host port, persistent test volume
or desktop container was used. The initial reset regression was fixed and the
entire board suite passed on the final source. Dependencies and lockfile are
unchanged. The original data and applied migrations have no diff.
