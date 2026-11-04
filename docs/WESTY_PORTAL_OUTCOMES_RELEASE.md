# Westy portal outcome release

This record covers the November 4, 2026 portal publication of PRs
[#779](https://github.com/Seckcey/8westit_webapp/pull/779) and
[#780](https://github.com/Seckcey/8westit_webapp/pull/780). It does not declare the
overall automatic-repair release accepted.

## Behavior and qualification

PR #779 separates a probe's authorization decision from its actual job result.
Missing, unfinished, expired or unsuccessful checks cannot establish a successful
diagnosis. Exact script text, the saved report and execution history remain
intact. An independently resolved workflow still retains its own outcome.

PR #780 keeps an accepted hardware finding scheduled while its notice can still
advance, and repairs older due status rows through the normal cron. Status reads
do not resubmit the finding or replace its immutable original receipt. A terminal
notice clears its pending status schedule.

Both PRs passed their focused suites and required PR checks. The combined main
commit `c4472b2538c8744aef5aa5d992b3dec6d79ff46b` passed all six selected main jobs
and all 41 steps. The unchanged stock publisher ran once at 20:52:05–20:52:13 UTC.
Postflight verified all 492 live files, zero added/changed/removed source drift,
HTTPS health, actual application-account PHP workers and restored job controls.
No migration, configuration, certificate, installer or endpoint change occurred.

## Recovery material and retention

The new protected rollback directory is
`/srv/8west/apps/milepost/deploy-state/backups/20261104T205205Z-1adccfbf1bd2-to-c4472b2538c8`.
Its seven prior source files total 241,739 raw bytes. Archive readback verified
each hash and its original owner, group and mode against the replaced live file.
Source rollback preserves the database and ticket/execution history.

Stock keep-ten retention removed only the inspected
`20261101T205700Z-caa432e3fc2f-to-e7a9c915f6ad` directory: a 204,800-byte source
archive and 494 bytes of ordinary metadata. It contained no database backup or
installer binary. The other nine backup directory identities, 456 other entries
and protected November 4 database backup checksum remained unchanged. No database
restore was performed. Original release mutex identities, seven cron files, two
timers, configuration and package catalog were preserved.

## Observed acceptance and limits

Signed-in session 35 for 8WV-FRANKIE shows **diagnosis inconclusive**,
**authorized automatically** and **expired — no confirmed completion**. Its exact
1,578-byte probe still hashes to
`81c228a76893cc3f3b8dbdb3b9ea997b1d59c4f78203adc042c7c1e1816eafbb`.
The existing report and original Safeharbor ticket 3103 remain; normal grace
handed that ticket to a technician. No native execution or recovery is inferred.

Original ticket 3096 retains its accepted hardware finding, single delivery and
original receipt. Normal cron refreshed Milepost's cached notice to
`no_device_contact`; `status_pending` is zero and `next_status_at` is null. No
device email was linked, no email was sent, and no outcome was resubmitted.
NEXGEN-JOSHK's cleanup Stop revision 1 and saved evidence remained unchanged.

Automatic intake, event fixes, weekly maintenance and fleet update remain off.
Monitoring schedules and the existing Assistant review remain unchanged. All
further device tests are limited to 8WV-FRANKIE. The signed Agent 1.26.23 and
Companion 0.1.19 installation is separate evidence; a genuine repair, fresh
symptom recovery and a later explicit client-rollout decision are still needed.

The lead's protected evidence packet is
`westy-pr779780-publication-verified.json`, SHA-256
`7f348eba3c4862b707fabc3f54367265222d92017d4969e88bf8296596adfc4c`.
It indexes exact CI, runtime, inverse, control and signed-in UI receipts. Failed
local-access, process-snapshot and UI-comparison checks are retained alongside
their corrected evidence; publication and service actions were not replayed.
