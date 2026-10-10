# Employee computer access: activation preparation

Status: source preparation. No production probe, migration, grant, invitation,
account change, deployment, signing or device command was performed by this
assignment. Frankie retains signed-in and physical-device acceptance.

## Existing behavior and dependency order

Milepost PR #647 (`a1a28d59156c6269e9236235d06b3e2f999c3b68`) already implements
employee/viewer list filtering, assigned immutable principal checks on direct
actions, results, agent delivery and native authority. It preserves owner/admin
authority, Stop and unknown execution history. No-assignment employees/viewers
see no computers; viewers remain read only. There is no automatic broad grant.

Safeharbor PR #193 (`ac3706a13c571e04258860dc41dc82e271b670f5`) supplies the
Computer access page and compatible consumer. ID PR #154
(`2fc2cd8adbcaf423aca22a30d4175b2e70e11bb3`) supplies employee invitations.
The invitation and computer link are separate private, one-use, 48-hour links;
neither sends email. Actual invitations/redemptions are owner actions after
release, not preparation commands.

Release order is Milepost schema, runtime privileges and assignment enforcement
first; compatible Safeharbor consumer second; ID invitation exposure last.
The app owners supply exact candidates and current receipts for their own
repositories. This document does not transfer their ownership or private
signing/controller authority.

Safeharbor's final source handoff is docs-only PR #209, merged as
`1294c84edb7252b8f38cb91f9c843e3bfa55cabd`. Its `app/` tree
`2125b3df141ec36c169186c12f60f53fed3167ea` matches the previously tested
`e6308be3cae19a7b3db1e6a85be3aa63772e4a61` source. Its
[employee readiness manifest](https://github.com/Seckcey/8_west_helpdesk/blob/1294c84edb7252b8f38cb91f9c843e3bfa55cabd/docs/SAFEHARBOR_1_26_19_EMPLOYEE_READINESS.md)
accounts for the full 25-path historical gap: five employee runtime paths,
three tests and other CI/instruction/tool/documentation changes; no Safeharbor
schema/deploy-tool delta. All five consumer files must travel together.
The recorded executed Validate run `38084680465` passed all four jobs at
e6308be3; the later docs-only validation does not repeat application testing.
Neither result establishes live employee activation.

## Historical source-gap manifest

The reviewed source base is main `81abc03a7394c5b0e70d1d31497cab80f336087b`.
The prior Milepost execution log for Actions run `38033455685` records successful
deployment of `4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537` on October 10, 2026,
07:10:30 UTC. The backup receipt is
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20261010T071029Z-4f0cab0f7f6a20ddc3470bb9924e4c2d7527d537.2TZlCz/deploy-receipt.json`.
This is historical source evidence, not a fresh runtime identity or release
admission. Historical peer identities are Safeharbor `4b1ff4f` and ID `daf40d6`.
An unbound prepared schema packet with `finalSchemaProofBound=false` is not
readiness evidence, and the old 1.26.17 review/window cannot admit 1.26.19.

The historical Milepost-to-source portal delta has **12 paths, zero deletions**:
two schema/descriptor files and ten runtime PHP files. The SQL is applied
separately, never by the portal copy. The following Git payload hashes and byte
counts bind the existing behavior at the reviewed base; they are not a new
protected deployment package. A release owner must remeasure the actual live
baseline and final integrated candidate, including any packaging changes,
before constructing the exact forward and compatible rollback cuts.

| Path (mode `100644`) | Bytes | SHA-256 |
| --- | ---: | --- |
| `portal/db/migrations/2026-10-09_customer_device_access.sql` | 2366 | `a3718a1f95f71de4d4af79c1030c0a90ed876df12dc21340a8ff4d2675fe7d8d` |
| `portal/db/modules/customer_device_access.json` | 594 | `10cf37aedf4e63058b4b78e5d2b8901776e8ac1c32aebb64acf1593fd84fe14b` |
| `portal/lib/customer_device_access.php` | 11599 | `fb02fcb73d72db83ef3d0dbd311e2ee26c8c17f689dad0f241a897ae52a8116c` |
| `portal/lib/customer_device_operations.php` | 39223 | `6744eca268de8b243ea9fa100acd1af8a2618b1742e0a88552ab463737938359` |
| `portal/lib/customer_portal.php` | 27130 | `f51cf75b9363c57a3551a4b88f9cb0f4cb06147d87b9a66b13b101f45f9c380e` |
| `portal/lib/desktop_service.php` | 20214 | `a39b957ab383c90854436b7badec3a2c38a3bea351a21bdd91199309b69cf130` |
| `portal/lib/desktop_sessions.php` | 15868 | `d70d31afc8b30b320c147968f5c6d9909e5075df2550aa28d1790e69bec2637a` |
| `portal/lib/endpoint_shell.php` | 29043 | `8b91a094fb2ea791623a1c88cba3379dafde0579418a964b87dcaeb5551560ec` |
| `portal/lib/endpoint_terminal.php` | 31776 | `e180347c88fec6345a2db432f44be4e94bc2ea8df355b9eea61c101412ef625d` |
| `portal/lib/endpoint_terminal_service.php` | 23257 | `61c4e7b97a59b91f6f0380fe18d08c079f1067f26f43eca56100492feebb1ac3` |
| `portal/lib/tenancy.php` | 100045 | `a68efa6ad853dcbcfebc51a8cda5df9ef4c081e8ae5527451b46e04c8a0ccc85` |
| `portal/public/api/svc/customer_portal.php` | 3459 | `c7d1a33f90823e3d458ada92ed947f7f48c19d134a42fc0f18c2f47430e105e3` |

## Protected operator procedure

Use an immutable reviewed checkout after this PR's normal integration and
required CI. Keep its original SQL, new contract/catalog/operator and transitive
CSA/CSO/Westy diagnostics helper dependencies together. Pin every file to the
final candidate's Git blob, SHA-256, size and mode in the operator handoff. The
existing remote receiver and deploy-production migration selection have not
been extended for this migration; choosing the old `customer_device_operations`
selection does not apply or certify this successor. Run this separate CLI only
through the approved protected operator procedure under the agreed release
owner, exact window, existing suite/app locks and writer coordination.

The migration account's `config/config.php` must point at the intended database;
the runtime account's portal root supplies its existing runtime connection.
Keep those configurations and credentials outside the source package and logs.
Retain the established verified backup and original recovery receipts; this
preparation does not create a new backup or alter any service/timer/mutex.

1. Reverify running source/config identity, active work, paired app ownership,
   preserved unknown job 4446/click 638322, existing backup and rollback. Compare
   every intervening source/schema change. Hold only demonstrated conflicts.
2. Under the established write freeze, run the read-only plan from the protected
   checkout. Review server UUID/hostname/port/version, database, schema digest,
   both payload digests, exact completed prefix, collation and historical counts.
   The prerequisite is the exact workspace + subject-access CDO successor and
   its immutable receipt trigger. The operator does not apply prerequisites.
3. An authorized executor applies only that reviewed plan with a new absolute
   receipt path in an existing private directory. Replace the placeholders
   below with that executor's exact reviewed paths/hash; these are instructions,
   not an instruction to execute in this source worker.

```sh
php tools/deploy/apply_customer_device_access_migration.php \
  --portal-root=/protected/migration-portal --mode=plan

php tools/deploy/apply_customer_device_access_migration.php \
  --portal-root=/protected/migration-portal --mode=apply \
  --plan=REVIEWED_PLAN_SHA256 --receipt=/private/receipts/NEW_RECEIPT.jsonl

php tools/deploy/apply_customer_device_access_migration.php \
  --portal-root=/protected/migration-portal --mode=verify \
  --runtime-portal-root=/srv/8west/apps/milepost/current
```

The operator hashes the unchanged normalized Git SQL (2,366 bytes,
`a3718a1f95f71de4d4af79c1030c0a90ed876df12dc21340a8ff4d2675fe7d8d`)
and its new catalog. It takes only its MySQL advisory lock, checks each exact
DDL prefix before/after execution and persists/fsyncs private receipt events.
The first statement creates `customer_device_access`; the second atomically
replaces only `ck_cdo_role` to include `client_staff`. No DML, grants, identity
change or assignment creation occurs. Existing columns, checks, indexes,
foreign keys and the CDO immutable trigger must match the pinned successor.

The unchanged CREATE specifies `DEFAULT CHARSET=utf8mb4`. On tested MySQL
8.0.46 it selects `@@default_collation_for_utf8mb4`, independently of the database
default. Both tested database defaults produce the same exact
`utf8mb4_0900_ai_ci` table and recipient-label collation; identifiers remain
`ascii_bin`. The operator requires that measured charset default before CREATE
and verifies the exact resulting shape. Unsupported defaults or object drift
stop before further DDL. A crash after CREATE
can resume only its exact empty prefix using a freshly reviewed plan and new
receipt. Preserve the earlier receipt even if a DDL completed before its event
was persisted. Inspect current state after an uncertain outcome; never blindly
replay. A populated partial table is held for operator investigation. A complete
schema can be verified again without executing DDL or modifying assignments.

Schema verification alone leaves `runtime_readiness` null. Passing the runtime
root separately verifies the same server/database and effective SELECT, INSERT
and UPDATE privileges using EXPLAIN only. Runtime TRIGGER or DDL privileges are
not required. The existing schema proof comes from the migration connection;
the runtime account's inability to see trigger metadata is not proof of trigger
absence. Missing grants are a separate exact protected-account handoff; this
CLI does not grant them. Complete schema and `runtime_readiness.ready=true`
are prerequisites to releasing the enforcing Milepost runtime.

## Compatible rollback and acceptance

Before first exposure, the owner must prepare and validate a rollback candidate
that retains all ten enforcing runtime paths above (and their existing native
delivery checks) plus the schema/privileges. A minimum source ancestry label
alone is insufficient; measure the final rollback files and test the employee
boundaries against its actual source. Keep ID invitation and Safeharbor consumer
contracts compatible. Until that candidate is verified, activation is held.

After activation, roll back only later disjoint changes onto that enforcing
baseline. Retain accepted assignments, hashed links, immutable principals,
operation/results and audit rows, `client_staff` role support, and the runtime
table privileges. Do not DROP the table, narrow the check while employee rows
exist, restore the old database, automatically revoke accounts/grants, or use
the historical pre-647 backup as an employee-visible application rollback.
That old runtime restores business-wide employee visibility and cannot meet
this release's rollback boundary. A defect in the enforcement floor requires a
reviewed enforcing replacement/containment decision by the release owner;
ordinary source reversion does not certify safety.

Owner testing after actual release must check an unassigned employee and viewer
see no computers; an accepted employee sees only its assigned computer; a viewer
cannot write; owner/admin behavior remains; cross-client/provider direct requests
fail; revoked access cannot reach new actions/results/agent delivery/native
authority. Also verify both private-link flows, expiration/one-use/replay and
Stop/unknown history. Revocation does not undo already delivered work.
Keep any device test narrow and owner initiated. Local/CI synthetic tests,
merged source and protected migration receipts remain distinct from signed-in,
provider and physical-device acceptance.

## Validation

The existing employee MySQL test now also runs the real protected CLI and
contract against separate synthetic schemas under both supported defaults. It
checks wrong/stale plans, the technical migration lock, interrupted CREATE
resume, schema drift, populated partial refusal, immutable-trigger preservation,
history/accepted-grant preservation, final verification without DDL, private
receipts, effective restricted runtime grants and wrong-target refusal. The
existing CI invocation selects these scenarios; no workflow/receiver/pin changes
are needed. The focused repository test rejects payload/catalog tampering and
invalid CLI options. Production application is still pending.
