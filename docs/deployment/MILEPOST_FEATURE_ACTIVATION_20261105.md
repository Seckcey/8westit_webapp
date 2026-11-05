# Weekly maintenance, SNMP and terminal enrollment activation

Operational acceptance is in progress. Weekly schedule 6 is on and approved, and
new Windows enrollments in tenant 1 are selected for the current terminal delivery
path. SNMP health monitoring remains off pending its configuration compatibility
repair. The weekly dispatcher also needs a follow-up repair before its readiness
can be accepted. No manual endpoint cleanup or client-PC diagnostic test was run.

## Requested outcomes and observed state

| Outcome | Verified state | Evidence limit |
| --- | --- | --- |
| Weekly Windows temporary-file maintenance | Schedule 6 is on; its schedule and script approvals are current; 19 Windows devices match its scope and language | The first natural dispatcher tick exposed an old-history admission defect. Weekly cleanup itself is not due until November 10 at 03:00 UTC, or November 9 at 19:00 Pacific |
| RPM SNMPv3 health monitoring | Collector RPM-DC1 reports Agent 1.26.24 and current capability; exact target, credential and storage checks pass | The controller cannot yet transition the live composed configuration; no monitoring start was attempted |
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
The signed Agent 1.26.24 / Companion 0.1.20 catalog stayed unchanged.

## Follow-up findings

The normal script dispatcher at 16:34:02 UTC reported two stale approvals and two
internal errors. Read-only evidence at 16:48:52 UTC confirmed that schedules 2
and 7 had current approvals, but the scheduled system actor treated old unknown
native actions and expired repair receipts as active execution. Agent 4 had no
current same-tenant or foreign-tenant native/repair lease or active diagnostic
session. One such target caused the global schedule's transaction to roll back.
Weekly schedule 6 shares this path but was not due. Schedules 3 and 4's stale
reviews were left untouched.

The SNMP configuration is composed from a root literal and
`array_replace(array_replace_recursive(variable, require ...), literal, literal)`.
Neither outer literal contains the SNMP gates. A parser-only change for an outer
literal cannot solve the actual transition. The follow-up must retain dynamic
configuration evaluation, prove complete evaluated equivalence before adding a
controller-readable three-gate overlay, and retain its exact inverse. All SNMP
gates remain off during preparation.

The same two workers continue these bounded fixes. Their source qualification,
next publication, controller activation and natural operational results must be
recorded before calling both features operationally accepted.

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

See the [weekly maintenance runbook](MILEPOST_WEEKLY_MAINTENANCE.md),
[SNMP controller contract](../SNMP_HEALTH_PILOT_CONTROLLER.md),
[terminal delivery contract](../WESTY_TERMINAL_DELIVERY.md) and the
[Automatic Fixes usability follow-up](../UX_SWEEP_BACKLOG.md#16-automatic-fixes--plain-language-controls-and-truthful-status).
