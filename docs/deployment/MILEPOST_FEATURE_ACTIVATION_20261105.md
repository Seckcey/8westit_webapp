# Weekly maintenance, SNMP and terminal enrollment activation

The requested repairs and activations are verified in production. Weekly schedule
6 is on and approved, its shared dispatcher has completed a natural tick without
an internal error, and both approved RPM health targets have completed two
consecutive natural five-minute cycles. New Windows enrollments in tenant 1 are
selected for the current terminal delivery path. No manual endpoint cleanup or
client-PC diagnostic test was run.

## Requested outcomes and observed state

| Outcome | Verified state | Evidence limit |
| --- | --- | --- |
| Weekly Windows temporary-file maintenance | Schedule 6 is on; its schedule and script approvals are current; 19 Windows devices match its scope and language; the repaired dispatcher completed its natural 17:51 UTC tick | Weekly cleanup itself is not due until November 10 at 03:00 UTC, or Monday November 9 at 19:00 Pacific. Activation and dispatcher readiness do not prove that future cleanup completed |
| RPM SNMPv3 health monitoring | Collector RPM-DC1 reports Agent 1.26.24; the two exact health profiles are active, with two successful consecutive natural cycles and fresh state | This accepts ongoing health monitoring of those two targets, not discovery, interfaces, LLDP, alerts, router polling or broader-vendor coverage |
| Terminal delivery for new enrollments | Tenant 1 enrollment scope is active; the 19 existing explicit device selections remain | Authenticated HTTP/MySQL fixtures cover a new enrollment-shaped identity; no real endpoint was enrolled for testing |
| Two named device controls | NEXGEN-JOSHK cleanup Stop cleared to revision 2; NEXGEN-TOUCHSCR update hold cleared to revision 2 | Clearing an update hold establishes eligibility, not installation. Historical jobs and results remain |

Frankie explicitly requested these repairs and activations and then clarified
that both named device controls should be cleared. Earlier internal-only test
limits remain relevant to testing: clearing the controls did not create a manual
cleanup, diagnostic, forced update, new pairing or replay of an uncertain job.

## Qualified source and publication

PRs [#793](https://github.com/Seckcey/8westit_webapp/pull/793),
[#794](https://github.com/Seckcey/8westit_webapp/pull/794) and
[#795](https://github.com/Seckcey/8westit_webapp/pull/795) merged normally. The
combined release is `f9718fcd052c33f74c71d1de869207b1652ddc07`. Its six main CI
jobs and 41 steps passed in runs
[42054347982](https://github.com/Seckcey/8westit_webapp/actions/runs/42054347982) and
[42054347868](https://github.com/Seckcey/8westit_webapp/actions/runs/42054347868).

The unchanged publisher ran once on November 5 from 16:16:19 to 16:16:26 UTC.
Independent readback matched all 495 deployed runtime files. Twelve PHP files
changed; no file was added or removed. The publisher made no database migration,
configuration, certificate, agent or installer change.

The source inverse is
`deploy-state/backups/20261105T161623Z-1ec0d75d9e4e-to-f9718fcd052c`.
It retains twelve previous files totaling 395,570 uncompressed bytes; its
`files.tar` SHA-256 is
`caef55a9f677e6597144658416dbe8641dd3c0cc583dc4f31eeff4af503d0dc4`.
The exact approved keep-ten deletion removed only
`20261104T063209Z-0665f75af42f-to-e5447efef6d9`, containing a 358,400-byte source
archive and 528 bytes of metadata. The other nine directories, including the
November 4 database recovery, remained. That exception does not authorize another
publication's different retention set.

## Separate runtime and configuration changes

Only the script-dispatch and SNMP-rollup cron output destinations changed to the
dedicated `/srv/8west/logs/milepost` directory. Their commands, accounts, cadence
and all other cron entries stayed in place. The existing shared log directory
and historical files were preserved. The dedicated directory is root-owned,
group 1601, mode `0750`; its three logs and rollup lock are owned by the Milepost
service account with mode `0640`.

The SNMP controller's fixed root-owned application parent retained its inode and
mode `0755`; only its group changed from 33 to 1601. Exact runtime inverses are
retained under `deploy-state/feature-runtime-20261105`. The natural SNMP rollup
at 16:22:01 UTC completed successfully with all pruning counters zero.

The terminal configuration added only tenant 1's `enrollment_scopes`, preserving
the 19 existing selected Windows devices and all other evaluated settings. The
protected inverse is under `deploy-state/feature-enrollment-20261105`. Only the
Milepost PHP runtime was gracefully reloaded. The resulting config SHA-256 was
`e13b57099a01f32e126c875e71b28af29ff4eb731a39874a79a7a362114f38be`.
The signed Agent 1.26.24 / Companion 0.1.20 catalog stayed unchanged. The previously
approved automatic update configuration remains enabled for those current signed
packages; this record does not claim every device has installed them.

## Follow-up repair and protected publication

The normal script dispatcher at 16:34:02 UTC reported two stale approvals and two
internal errors. Read-only evidence at 16:48:52 UTC confirmed that schedules 2
and 7 had current approvals, but the scheduled system actor treated old unknown
native actions and expired repair receipts as active execution. Agent 4 had no
current same-tenant or foreign-tenant native/repair lease or active diagnostic
session. One such target caused the global schedule's transaction to roll back.
Weekly schedule 6 shares this path but was not due. Schedules 3 and 4's stale
reviews were left untouched. PR [#797](https://github.com/Seckcey/8westit_webapp/pull/797)
separates current execution ownership from historical unknown or expired records
for the scheduled system actor's default Allow. Current same-tenant and foreign
leases, recent running jobs, Stop, staff queue precedence, personal preferences
and transactional rollback remain enforced. All old action history remains.

The SNMP configuration is composed from a root literal and
`array_replace(array_replace_recursive(variable, require ...), literal, literal)`.
Neither outer literal contained the SNMP gates. PR
[#796](https://github.com/Seckcey/8westit_webapp/pull/796) and the separately reviewed
configuration adapter retain dynamic evaluation while supporting an explicit
three-gate overlay. The repair passed 40 PHP and 63 repository checks, nine
renderer cases and ten real Linux adapter cases. The scheduler repair passed
25 real MySQL 8.0.46 assertions, 75 repository, 60 job-mint and 172 approval
checks, including the original reproduced failure.

Both PRs merged normally. Final release
`9378ac46d3889563404b9177fd6ecca0629608e0` passed all six main CI jobs and 41 steps:
[42073630167](https://github.com/Seckcey/8westit_webapp/actions/runs/42073630167) and
[42073630043](https://github.com/Seckcey/8westit_webapp/actions/runs/42073630043).
The unchanged stock publisher ran once from 17:38:40 to 17:38:47 UTC. Five PHP
files changed, none were added or removed, and independent readback matched all
495 runtime hashes. No database migration or installer change was included.

Before publication, Frankie's exact exception authorized preserving all eleven
November 4 recovery files, totaling 37,224,186 bytes, under
`/srv/8west/apps/milepost/deploy-state/protected-recovery-20261104T105909Z/20261104T105909Z-e5447efef6d9-to-7859ffd02070`.
The root-owned `0700` recovery capsule contains single-link `0600` files with
matching content hashes. Its root-owned one-shot transaction remains at
`/srv/8west/apps/milepost/.protected-recovery-20261104T105909Z-v2`.
The stock retention step deleted only the original same-named directory under
`deploy-state/backups`; all nine other old backup directories remained. The
entire protected copy was verified again after retention. No database restore
was performed. An initial helper preflight refused the actual parent ownership
before any copy; its corrected placement passed eight affected real Linux cases
in addition to the original twelve checks.

The new source inverse is
`deploy-state/backups/20261105T173844Z-f9718fcd052c-to-9378ac46d388`.
It retains five files totaling 131,805 uncompressed bytes. Its verified
`files.tar` SHA-256 is
`b671fdad9cbf99f014ab82376c56551f8b4937936150f0386b8ffc4458c03468`.

## Live configuration and natural acceptance

At 17:39 UTC the reviewed adapter inserted only a 92-byte, three-false-gate
literal into the existing composed configuration. Typed and ordered evaluation
of the complete configuration matched before staging, staged output and actual
replacement at service identity 1601. Dynamic includes and all other settings
were retained. The exact inverse is under `deploy-state/snmp-gate-overlay-20261105`.
Only Milepost PHP was gracefully reloaded. All SNMP gates were still off at this
step; the normalized config hash was
`db2893770fc4e9e4186e36ca21baf66e0601dd14b4aa0a03c4e1ca1db261bd31`.

The normal `start-monitoring` controller then ran once at 17:41:41 UTC after its
readiness checks passed. Ongoing admission has no expiry and is bound to tenant
1, client 1, agent 10 and only profiles 2/3, collectors 3/4, devices 1/2. The
existing SNMPv3 credential remains unchanged. The router, discovery, interfaces,
LLDP, SNMPv2c, alerting and rule policies remain off. The resulting config hash is
`29b570c88164c97b9983515e4eb1b026d5e4ee40f236c4129b261a24f7ee4c03`.
Because the controller has since changed those gates, the earlier config inverse
must not be applied directly over active monitoring; use the controller's normal
Stop and review the resulting state before any recovery.

The read-only 17:50:56 UTC snapshot verified the release, all 495 files, unchanged
config, exact active bindings and these natural results:

| Health profile | Completed runs | Latest successful sample | Next due | Result |
| --- | --- | --- | --- | --- |
| 2 | 715, 717 | 17:46:44 UTC | 17:51:44 UTC | Reachable, three samples per run, no failures |
| 3 | 716, 718 | 17:47:44 UTC | 17:52:44 UTC | Reachable, three samples per run, no failures |

Both lease generations advanced, the second cycle followed the first by at least
300 seconds, and latest state matched the second completed run. The normal
dispatcher at 17:51:02 UTC reported `fired=2, stale=2`, with no internal error;
this is dispatch evidence, not endpoint completion. The normal SNMP rollup at
17:52:02 UTC completed successfully, pruning two old poll-run records under its
existing retention policy; its other reported counters were zero. Neither cron
was invoked manually.

Weekly schedule 6 retains approved fingerprint
`7d2bd566db6903999da6c3716f592a24e8d995472655109cd064324e4c46a069`
and script hash
`4f5215dac4bf8b3e04403d4d84a672855d23b8c06665fb6efee03a06c012eda5`.
This digest identifies the version observed on November 5. The weekly maintenance runbook lists the S12 replacement and its approval steps.
The signed-in page and canonical readback agree it is on and approved. The first
draft inventory reader omitted the schedule name needed by the canonical
fingerprint and falsely reported a stale review; the corrected v4 reader uses
the same snapshot's name without returning it. No product approval was changed
to accommodate that reader error. SNMP acceptance uses its supported controller
and source-bound readback, not an unimplemented dedicated monitoring page.

## Later operating notes for SNMP

These notes change how the activation above is operated; they record no new production change.

- **Health blockers and notification warnings are separate.** Historically, turning on another `network_snmp`
  switch blocked ongoing health; that stopped RPM's monitoring for about 40 hours on 2026-11-11.
  Port listing and link mapping still require their opt-ins to keep health polling allowed.
  Literal-true alert/rule switches without opt-ins now report non-blocking `on_without_opt_in`
  warnings; rules lacking interface collection report `interfaces_required`. Health continues in
  both cases, while notification consumers enforce their own opt-ins. Administrators see health
  blockers, and controller audits print blockers and warnings in a `snmp-monitoring-gate:` line.
- **Port listing has its own step.** `interfaces_enabled` may run beside ongoing health only after
  `enable-interfaces` records a per-device opt-in in the admission; `disable-interfaces` is the
  inverse. Both write audit rows. See
  [port listing beside ongoing monitoring](../SNMP_HEALTH_PILOT_CONTROLLER.md#port-listing-beside-ongoing-monitoring).
- **Link mapping has its own step too.** `enable-lldp` and `disable-lldp` do the same for
  `lldp_topology_enabled`, with their own opt-in and audit rows and no dependency on port listing.
  See [link mapping beside ongoing monitoring](../SNMP_HEALTH_PILOT_CONTROLLER.md#link-mapping-beside-ongoing-monitoring).
  Scanning now follows the separately documented per-client consent path.
- **Alerts and rules have their own steps.** The sample ships both switches on. With an existing
  admission, `enable-alerts` and `enable-rules` add exact device opt-ins before opening the switches;
  rules require interfaces for the same devices and history schema. Evaluation and delivery stay
  inside the admission's tenant/client. Fresh evidence windows prevent a burst from the disabled
  gap. Disable rules before interfaces; after Stop, restore interfaces/LLDP and then alerts/rules.
  See the [release and switch-on recipe](SNMP_ALERTS_RULES_RELEASE.md). This note records source
  behavior, not new production activation or acceptance.
- **The rollup job is not scheduled by any release.** The natural rollups above ran on the host of
  that time. `cron/snmp_health_rollup.php --apply` must have its own cron line on the current
  production host; nothing in the repository installs or proves it. See
  [retention and rollups](../SNMP_HEALTH_PILOT_CONTROLLER.md#retention-and-rollups).

## Evidence and related operations

Retained release-owner receipts include:

- `milepost-feature-publication-verified.json`, SHA-256
  `2903cc9c43024babf6a8db7dd68d01d5161540424b052339eb3c166e2ba774e4`.
- `milepost-feature-runtime-activated.json`, SHA-256
  `a60b2794d9ee7bd74ec8d81afff2e50addbd2efabfb06bbbae42bab989a5f01c`.
- `milepost-feature-config-activated.json`, SHA-256
  `f4ab3fa79a5392b3ddb5fd43362414cb1b680e0fafd2992dcf0ff31f16353ff3`.
- `milepost-feature-inventory-v2-weekly-on.json`, SHA-256
  `15b063cb208f4e3392f212a0b215577f4469ce975ddfe5e859e124c5cb9378e5`.
- `milepost-schedule-diagnosis-v2-ownership.json`, SHA-256
  `c039a67007d6501e98377dd1d84079d4ea549868d388288d29ff329c20c92d3a`.
- `milepost-followup-publication-verified.json`, SHA-256
  `95147b0e62070ad9e51320f6046e4e63451dba40aaa1647297e481320f6481a4`.
- `milepost-followup-recovery-copied.json`, SHA-256
  `cabefe7142debb325cffbc97ab5a88f3c9b209517891ddd9578d25657352ec38`.
- `milepost-followup-snmp-start-result.json`, SHA-256
  `37a7298f637db16002d959b52ad53cfa917dae2191c664ee29704783cb04cd00`.
- `milepost-feature-inventory-v4-second-live.json`, SHA-256
  `27c242b79547675cc56f70a686cdd50d3fb08329d3bd31b46d2849953eec2e8e`.
- `milepost-followup-natural-accepted-cron.json`, SHA-256
  `d7cc19d7163761b2d68cc9ce3c485edb4f82cada67f81731bbeb4486cbe9bcb1`.

See the [weekly maintenance runbook](MILEPOST_WEEKLY_MAINTENANCE.md),
[SNMP controller contract](../SNMP_HEALTH_PILOT_CONTROLLER.md),
[terminal delivery contract](../WESTY_TERMINAL_DELIVERY.md) and the
[Automatic Fixes usability follow-up](../UX_SWEEP_BACKLOG.md#16-automatic-fixes--plain-language-controls-and-truthful-status).
