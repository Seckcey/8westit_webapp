# Portal-only Milepost producer release — October 3, 2026

The portal-only producer migration and four identity libraries are released on
`milepost-ec2` (`ip-172-31-31-195`). Customer creation and signup processing resumed
after the independently reviewed release. The six existing-customer activations
are a separate phase: at this record's cutoff, only read-only signed plans exist;
none has been applied, delivered, projected, admitted for lifecycle processing,
or bound to a Safeharbor portal. No owner or report contact was invented.

## Released identity and validation

- Repository/PR: `Seckcey/8westit_webapp`, [PR 565](https://github.com/Seckcey/8westit_webapp/pull/565).
- Previous source: `9e868e80a8f1ea5e35633589e0960404a27fb67d`.
- Released source: `c54ca67f840accebdbf271b68cf8c13f57ca58e7`.
- Exact main CI: [37100875047](https://github.com/Seckcey/8westit_webapp/actions/runs/37100875047), success. Combined isolated candidate validation passed 437 checks.
- Normal receiver deployment: four changed identity libraries, zero deletions,
  395 baseline files; no configuration replacement or unrelated migration.
- Applied migration: `portal/db/migrations/2026-10-03_portal_only_customer_identity.sql`,
  SHA-256 `753e424989f7833acac4874497696c6f44c26912fea38efe704a95481142d2f7`.
- Actual workflow deployment archive SHA-256:
  `c2d1106b6b552d4ed8bda3821e1a4bda8c38508592ceb95910d02e05acbfe357`.
  The prepared archive had different packaging timestamps; exact source member
  hashes and the official receiver's full-tree audits established source identity.
- Retained application configuration SHA-256:
  `64e87c2392db9e3127721730f1275ebfb4484beb4a6b10c8d44067a7b9ee8beb`.
- Standard receiver backup and receipt directory:
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261003T074107Z-c54ca67f840accebdbf271b68cf8c13f57ca58e7.EYBjrN`.

| Official workflow | Run | Result |
| --- | --- | --- |
| Fresh pre-freeze full-tree audit | [37106928558](https://github.com/Seckcey/8westit_webapp/actions/runs/37106928558) | Success, old base to exact candidate |
| Frozen source audit | [37107055814](https://github.com/Seckcey/8westit_webapp/actions/runs/37107055814) | Success |
| Source deployment, migration `none` | [37107127322](https://github.com/Seckcey/8westit_webapp/actions/runs/37107127322) | Success; separately reviewed SQL already complete |
| Full-tree post-audit | [37107190277](https://github.com/Seckcey/8westit_webapp/actions/runs/37107190277) | Success, zero changed/deleted files |

The matching ID receiver/projector was already verified at
`212cb76e1b67818b6c867d8024d9b80e159f645d`. ID deployment, producer deployment,
customer activation, and human sign-in acceptance are distinct evidence boundaries.

## First attempt and exact restoration

The original v2 release-control attempt began at `07:06:45.880207Z` and refused
at `07:06:51.985766Z`: it had gated an inactive `sites-available` TLS copy while
Apache loaded a separate regular `sites-enabled` file. The HTTP boundary still
returned 302, so no closed snapshot, SQL migration or source installation began.

A separately reviewed one-shot operator restored the partial cron, service,
account and inactive-file gates by `07:14:22.732610Z`. The active Apache file was
unchanged throughout. The coordinator independently verified original source,
schema, controls, open accounts, active timers, health and lock/marker absence.
Restoration proof SHA-256:
`5834d2ad905a27558e1399a7ecb3d9f024338761dc7aa69ea5555e59b9a3a701`.
The original packet and incident journal remain preserved at
`/srv/8west/apps/milepost/release-controls/20261003-portal-only-01a0fea0`.

## Corrected release and reopening

The separate immutable v3 packet at
`/srv/8west/apps/milepost/release-controls/20261003-portal-only-v3-01a0fea0`
pins the effective `apache2ctl -S` mapping, the active TLS regular file, and the
HTTP redirect symlink. Its FilesMatch gate preserves existing gateway proxy
routes and all unrelated active routing. An isolated synthetic Apache fixture
passed 44 baseline, inactive-copy, frozen and restored route assertions; eleven
fault/safety tests passed. The fixture container and its network were removed.

The successful window ran from `07:38:30.466554Z` to `07:45:51.848875Z`
(441.382 seconds). The SQL ran once after a durable closed snapshot was verified.
Thirty post-migration schema checks, exact candidate source/configuration,
all snapshot artifacts, and unchanged customer/ID facts passed before the
coordinator independently reviewed the closed boundary and authorized reopening.

The operator durably marked the window forward-only before restoring writers.
Post-reopen verification confirmed all ten original control hashes, active
signup/onboarding timers, absent loaded service conditions/drop-ins, open
dedicated and primary database accounts, archived scope marker and absent
canonical release lock. Public and origin client/PATH_INFO routes returned 302;
Milepost sign-in, ID sign-in and Safeharbor portal health returned 200. Agent4
remained client12 and reported at `07:46:07Z`; job4446 remained unchanged. These
health checks do not substitute for human authenticated customer acceptance.

Protected `release-restoration-proof.json` SHA-256:
`a4b4d1f53e7333edc5e14e2313711231cdb76f174a5f843769c46738c90c1c72`.
The coordinator independently accepted restoration and the shared release slot.

## Recovery and remaining customer work

The preparation backup was scratch-restored: 107 tables, 12 triggers, no routines
or events, with all 2,779,724 ordered row bytes matched. Seventeen migration
boundaries, replay and metadata-only inverse were rehearsed without replacing
tables or data. That inverse was permitted only while exact old source, complete
closed snapshots and unchanged target/ID facts were proven. It is now forbidden:
writers have reopened. Preserve any subsequent receipts and customer data and
repair forward; never restore the earlier full database over newer telemetry.

The release preserved all ten target identity/signup rows and six ID binding/
receipt rows. The three already-bound customers and retired Trueskil's excluded
pending events were unchanged. Clients1,3,4,6,7,11 have only read-only reviewed-mode
plans, each proposing one portal-only binding and one schema3 history event with
null report/invitation addresses. Applying those exact plans, delivery, ID
projection, separate lifecycle admission, Safeharbor bindings and customer
acceptance remain independently sequenced work.
