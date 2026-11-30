# Script Library v1.3 — Built-in Script Catalog (code-defined, copy-on-import)

**Status: implemented in code and merged on GitHub through
`2470415280e8eda2638d62c5a9ad17ca2d7fe36a` via PR #384. Importing adds inert library rows only; it activates nothing.**
The built-in provenance foundation adds an additive database migration
(`portal/db/migrations/2026-08-21_script_catalog_provenance.sql`) for three nullable `scripts` fields:
the stable catalog key, exact catalog revision, and import timestamp. It ships as plain SQL, applied with
`bash deploy/deploy.sh --migrate <file>` after the Self-Healing v2 file.
Database-only run `32554130808` (the old protected path, removed on 2026-10-19) applied the migration in
production after verifying the Self-Healing prerequisite
and a logical backup, then proved exact schema, zero provenanced rows, no backfill, and a successful receipt.
The application portal was dark-deployed at `17b8fadf7eb1f468b7e9760aa32a488c36686b3e` through protected run
`32556446765`; zero-delta post-audit `32556536097` accepted it with every new switch still off. On 2026-08-22
the house tenant first processed 46 entries while preserving one differing local-name conflict. During the
later authorized activation that local script was safely renamed and its schedule restored, allowing the
canonical 47th entry to import. Both active tenants now own all 47 Built-in entries. Catalog import itself
still runs no script and creates no approval or enablement. Following the 2026-08-24 production-signal
correction, four rules per tenant covering three repair scripts remain separately approved and enabled;
the BITS and Windows Update entries remain manual. Community
publish/import/upgrade gates are live, while the Community shelf starts at zero real publications.

## What this is

The catalog defines **69 common operational scripts** in `portal/lib/script_catalog.php`.
Administrators can import them from the catalog page in Scripts and fixes
(`portal/public/script_catalog.php`). Westy can also import the reviewed script for an eligible
repair during case setup. Each import creates or updates a copy owned by the importing tenant and records the built-in
entry's stable key, its exact source revision, and when that revision was imported. This foundation does
**not** let one tenant publish to another, and adds no Community browser, publication workflow, or
cross-tenant script read.

Categories (the `scripts` table has no category column, so the category lives in the entry and in the
imported name's prefix, which groups the library list naturally):

| Category | Prefix | Count | Character |
|---|---|---|---|
| Maintenance & cleanup | `Maintenance — ` | 18 | temp, caches, queues, per-drive Recycle Bin cleanup and Windows helper memory and CPU recovery |
| Diagnostics & info | `Diagnostics — `, `Check — ` | 22 | **read-only** health/space/network/event/SMART/inventory reports and scheduled checks |
| Remediation & repair | `Repair — `, `Undo — ` | 21 | Windows Update and BITS startup repair and undo, Spooler repair and undo, Windows Audio, Windows Search, network stack, SFC/DISM, WMI, BITS, search index, … |
| Security & compliance | `Security — ` | 8 | Defender, firewall, BitLocker, local-admin/stale-account audits |

Every body is written for the agent's real execution context: **SYSTEM account, non-interactive**
(PowerShell 5.1 via stdin, `-NoProfile -NonInteractive`), **hard 5-minute job window** (JobRunner).
Operations that exceed that window (SFC, DISM, Defender scans, component cleanup) are launched
**detached** and report "started" with where results land. No PS7-only syntax, no prompts, no
external downloads. Risk levels are declared honestly per entry (`low`/`medium`/`high`); the Phase
4A.5 safety audit independently re-derives signals from each body and deliberately over-flags.

The read-only diagnostic `diag_eventlog_system_services` counts Critical and Error entries in the workstation System log for the previous hour. It returns aggregate counts and fixed service states for Print Spooler, Windows Audio and Windows Search. Staff can run it manually. Westy selects it only for a System event-count case and accepts only the first probe issued and audited by that case as closure evidence.

## Slice 1 additions and self-heal eligibility

The seven net-new entries are deliberately bounded:

- Two idempotent low-risk manual service repairs start only a stopped `BITS` or `wuauserv` service, wait
  synchronously for `Running`, and never restart a running service, change its startup type, clear a
  transfer/cache queue, or detach work. An idle stopped state is normal for these Manual/Trigger Start
  services, so these scripts require a diagnosed problem and are not eligible for alert-driven automation.
- One medium-risk maintenance entry removes only direct-child
  `.staging-<32 lowercase hex>` directories older than seven days under
  `%ProgramData%\8WestIT\InstallerCache`. It caps candidates at 20 and contents at 1,000, rejects the
  cache root/candidate/any descendant reparse point before descent, and deletes from an exact list
  without recursive traversal. Retained `milepost-agent-<sha256>-<nonce>.msi` Windows Installer repair
  sources and all `Agent` cache/state directories remain protected and outside its target set.
- Four low-risk diagnostics add synchronous DISM `/CheckHealth`, Windows Time status, capped print
  subsystem health without document/owner names, and at most 20 targeted Windows Update failure events
  from the last seven days. None performs a repair or detaches work.

**Check — Stuck print jobs** (`diag_print_jobs_stuck`) is a low-risk PowerShell diagnostic. Schedule it
every 15 minutes to report the number of old jobs currently in Error or Deleting. It ignores paused,
offline, out-of-paper and user-intervention jobs. Its single output is a count from 0 to 9999.

Seventeen canonical entries carry the strict `self_heal` profile. They cover Recycle Bin cleanup on drives D: through H:, system temp cleanup
(`disk_pct:C:` and `disk_free_gb:C:`), Print Spooler recovery, Defender signatures, stuck print jobs
(`custom_print_jobs_stuck:Spooler`), Windows Audio, Windows Search, component cleanup, overdue computer
restart, disabled Windows Update and BITS services, and Windows helper memory and CPU recovery.

**Maintenance — Windows helper memory recovery** (`maint_memory_helper_restart`) is a medium-risk fix for
a whole-computer memory alert on a Windows workstation. The script compares the working set of each
listed helper against installed physical memory. If the largest helper uses at least 500 MB and at
least 15%, it ends that one WMI or compatibility helper, or restarts the running Windows Search service.
The image name and full Windows path must both match. Windows Search must own the selected process.
The script waits up to 120 seconds for the restart and confirmation that Windows Search is running.
If `Restart-Service` hangs, the Windows agent's five-minute PowerShell job timeout is the outer limit.
The report contains memory totals, fixed categories and the selected action. Search and management
queries may pause briefly during recovery.

**Maintenance — Windows helper CPU recovery** (`maint_cpu_helper_restart`) is a medium-risk fix for
a workstation's whole-computer `cpu` alert. It measures each process's CPU time over 10 seconds
across all logical processors. The measured processes together must use at least 75% of total CPU.
A listed helper, identified by its image name and exact Windows path, must use at least 25%
and beat every other measured process after each share is rounded down to a whole percentage.
If it still uses at least 25% on a five-second check of that helper alone, the script can end
that WMI or compatibility helper process or restart the running Windows Search service that
owns the selected SearchIndexer process.
Search or management queries may pause briefly. The parent waits up to 120 seconds. The worker
also has its own 150-second limit for confirming that Windows Search is running.
The recorded prestate contains the processor count, total measured CPU use, busiest process category,
listed helper, its CPU share, planned action and reason. [Case setup and verification](SELF_HEALING_V2_SLICE1.md#windows-helper-cpu-recovery)

**Repair — Start Windows Audio** (`fix_restart_audiosrv`) and **Repair — Start Windows Search**
(`fix_restart_wsearch`) each name one service. Both are medium-risk PowerShell scripts. They act only
on an Automatic service, try a restart only after a start fails to bring it up, and leave its startup
type and dependent services alone. Both use the Spooler profile's limits.

**Maintenance — Clear old Recycle Bin items on drive X:** has one medium-risk script per letter from
D through H. It checks a fixed NTFS data drive on a workstation. Both the recorded deletion time
and the metadata file must be older than 30 days. Cleanup starts at 1 GB of eligible items, takes
each item from its original Recycle Bin folder and leaves link targets alone. Removal is permanent.
Windows PowerShell versions before 5.1 are unsupported, and Constrained Language Mode stops the script before it changes any files.

The high-risk **Maintenance — Clear print queue**
(`maint_clear_print_queue`) permanently discards everyone's pending jobs on that computer. People must print
again. See the [print queue clear setup and verification limits](SELF_HEALING_V2_SLICE1.md#print-queue-clear).
The original manual `fix_ensure_bits_running` and `fix_ensure_wuauserv_running` retain their manual-only status. The case recipes use six separate catalog entries.

| Service | Read-only check | Case fix | Guarded undo |
|---|---|---|---|
| Windows Update | `diag_update_service_wuauserv` | `fix_update_service_wuauserv` | `undo_update_service_wuauserv` |
| Background Intelligent Transfer | `diag_update_service_bits` | `fix_update_service_bits` | `undo_update_service_bits` |

Each fix has one exact service trigger, a 60-minute cooldown and a limit of three per day. Its service check and undo have no automation profile. The fix uses the workstation, management-policy and recovery requirements documented in [Windows Update and Background Intelligent Transfer services](SELF_HEALING_V2_SLICE1.md#windows-update-and-background-intelligent-transfer-services).

Each profile supplies exact
`rule_key`/`metric_key`/`instance` identity plus cooldown,
daily cap, verification timeout, circuit-breaker, tenant hourly cap, and evidence-freshness limits.
Defender uses a 390-minute verification window, the print queue clear uses 60 minutes, and the
three service starts and disk repairs use 15 minutes. The lookup
fails closed unless the script is owned by the same tenant as the automation and carries a complete
catalog key/revision/import-time record for the exact current built-in entry. A legacy row, a shared
`tenant_id = NULL` row, an old catalog revision, or a row whose name, description, language/platform,
body, risk, review state, or self-heal profile drifted from that entry is not eligible for v2.

The parameterless **Undo — Start Print Spooler** entry can run once after a failed Spooler repair when
the tenant has imported and approved it and the session still has automatic authority. It has no
self-heal profile. See the [repair and undo lifecycle](SELF_HEALING_V2_SLICE1.md#undo-after-a-failed-spooler-repair).
Catalog entries without a repair profile include the staging cleanup and the diagnostic scripts. Importing
any entry still creates or updates an inert script row and does not create, approve, or enable an
automation.

## What import does — and does not do

Import (CSRF-protected POST, admin-only, PRG) creates or updates rows in the **`scripts` table only**:

- **Create**: a plain human-authored, tenant-owned library row — `generated_by_ai=0`,
  `ai_review_status='none'`, `review_required=1` for medium/high risk (the standing review policy),
  `created_by` = the importing admin, plus the stable catalog key, exact source revision, and import
  timestamp.
- **Exclude shared DB rows from adoption targets**: a product-shipped row with `tenant_id = NULL` is
  never updated or copied by id. Canonical bytes come from the reviewed code catalog, and import
  creates a separate row stamped with the importing tenant. If a shared row and a tenant-owned copy
  have the same name, only the tenant-owned copy can be updated.
- **Explicit legacy adoption**: an older tenant-owned row with no catalog provenance can be linked to
  a key only when every copied field already equals that exact current built-in entry. The admin must
  select the import; the migration performs no backfill, and there is no name-only claim or
  body-similarity inference.
- **Keep historical origin after local edits**: editing an imported copy does not erase or rewrite its
  recorded source key, imported revision, or import time. It becomes a locally changed copy. It cannot
  satisfy the exact-current v2 contract, but remains an ordinary tenant script.
- **Update / re-import**: explicitly re-importing a linked older or locally changed copy overwrites its
  name, body, description, language/platform, risk, and review fields with the current catalog entry,
  records the current source revision and a new import time, and bumps `version`. The page labels this
  **"differs (import overwrites)"** before the admin clicks.
- **Refuse conflicts**: an AI-generated same-name script, a differing unlinked same-name script, partial
  provenance, or a row already linked to a different catalog key is skipped rather than overwritten or
  silently rebound.
- **Idempotent**: re-importing an up-to-date entry writes nothing.
- **Atomic and truthful**: a selected batch commits as one transaction. Every create/update must
  affect exactly one tenant-owned row at the version the operator reviewed; a stale, concurrently
  edited, or wrong-tenant target rolls the entire batch back and is reported as a failure instead of
  a false "updated" count.

**Import activates nothing.** The import path writes to no other table — never `script_schedules`,
`automations`, or `jobs` — touches no `is_enabled` anywhere, and calls no dispatch/toggle/enable
function (all machine-checked by `tests/repo/script_catalog.test.js` + the hermetic PHP test).
An imported script is inert library content:

- **Running one** stays the existing per-device manual action (admin/tech, per-device, audited).
- **Scheduling or automating one** stays behind the DEFAULT-OFF master gates
  (`automation.scheduled_enabled` / `automation.enabled`) **and** Phase 4A.4 version-bound approval —
  explicit provenance adoption and every catalog re-import change the approval fingerprint, so an
  earlier approval cannot authorize the newly linked or updated revision.
- Nothing in this slice is production-ready, and Phase 4A remains **not complete**.

## Tests

- `portal/tests/script_catalog_test.php` covers the 69-entry catalog and its category counts, the seven original Slice 1
  keys, seventeen strict profiles, exact trigger identities, canonical-row fail-closed lookup,
  staging/reparse/InstallerCache protections, prefixes, PS5.1/non-interactive bounds,
  fingerprint/status/plan semantics, and the full import path against a throwaway in-memory SQLite
  (create/update/idempotence, NULL-shared copy-on-import, atomic rollback, provenance, AI-conflict
  refusal, full-catalog end-to-end). Skips the DB section only when
  `pdo_sqlite` is missing locally; **CI enforces it runs**.
- `tests/repo/script_catalog.test.js` — repo guard: runs the PHP test in CI, pins the import-only SQL
  surface, the lib's purity (one parameterized-PDO function, no `db()`), the page's admin-first /
  CSRF / single-action / PRG shape, the unchanged hub POST action set, and this document's honesty.
- `portal/tests/script_catalog_provenance_mysql_test.php` — real throwaway MySQL 8.0.46 proof that
  the migration preserves every existing script value, performs no provenance backfill, and that the
  new CHECKs and column sizes reject partial, malformed or global-row provenance.

## Community sharing track

These fields still identify imports from the **built-in, code-reviewed catalog**. The separate dark-deployed
community foundation defines immutable publication snapshots, source-tenant attribution, withdrawal, and
the provenance required on a community copy; see
[`SCRIPT_COMMUNITY_FOUNDATION.md`](SCRIPT_COMMUNITY_FOUNDATION.md). The catalog-provenance, community-foundation,
and Mine-index migrations are now applied with exact production receipts; they inserted or backfilled no
feature data. The feature portal is dark-deployed: its admin-only GET review page and separate import-only
POST action are present in production with the wider Community application chain, while import remains behind the literal-true, default-off
`script_community.import_enabled` gate. PR #380 added required version-bound risk declarations
for human scripts, an exact-source share review, publish behind its own literal-true/default-off gate, and
publisher-owned withdrawal that stays available even when sharing gates are off. Publish freezes an approved
human-authored tenant script; import copies one reviewed frozen revision into a private tenant row; withdrawal
stops discovery and future imports without editing existing copies. The current confirmed-upgrade slice adds a
separate complete old/new review and explicit replacement for only an unchanged private copy from a newer frozen
publication in the same publisher/source lineage; it increments the local version so old approvals become stale.
None runs a script or approves scheduled/automatic use, and ordinary execution never links to another tenant's
mutable source. PR #384 completed confirmed upgrade and its independent default-off gate. Category columns, moderation, and
script parameters remain future work. Ordinary
script/execution queries are not widened to read publication rows. The AI Scripting Assistant continues to
save through its existing reviewed path; the built-in catalog remains separate human-authored content.
