# Script Library v1.3 — Built-in Script Catalog (code-defined, copy-on-import)

**Status: implemented in code. Importing adds inert library rows only; it activates nothing.**
The catalog/import portion adds **no migration** (the existing `scripts` table is reused as-is), flips
no switch, and leaves the Phase 4A posture untouched: **no automation is production-ready**
(`production_ready` remains false), both automation master gates stay wherever the operator set them
(DEFAULT-OFF in code), and `automation_approval_decisions` gains no rows from a catalog import. The
separate Self-Healing v2 storage migration does not change this import boundary.

## What this is

A curated catalog of **47 common operational scripts** for the fleet, defined **in code**
(`portal/lib/script_catalog.php`) and imported into the database script library only by an explicit
admin action on the new **`portal/public/script_catalog.php`** page (linked from the Automatic Fixes
hub, admin-only). The repository is the catalog's source of truth — versioned, reviewable in PRs, and
the natural seed for the future multitenant shared library (catalog = global content; a tenant's
imports = its own `scripts` rows).

Categories (the `scripts` table has no category column, so the category lives in the entry and in the
imported name's prefix, which groups the library list naturally):

| Category | Prefix | Count | Character |
|---|---|---|---|
| Maintenance & cleanup | `Maintenance — ` | 11 | temp/caches/queues/update-cache hygiene |
| Diagnostics & info | `Diagnostics — ` | 16 | **read-only** health/space/network/event/SMART/inventory reports |
| Remediation & repair | `Repair — ` | 12 | spooler, network stack, SFC/DISM, WMI, BITS, search index, … |
| Security & compliance | `Security — ` | 8 | Defender, firewall, BitLocker, local-admin/stale-account audits |

Every body is written for the agent's real execution context: **SYSTEM account, non-interactive**
(PowerShell 5.1 via stdin, `-NoProfile -NonInteractive`), **hard 5-minute job window** (JobRunner).
Operations that exceed that window (SFC, DISM, Defender scans, component cleanup) are launched
**detached** and report "started" with where results land. No PS7-only syntax, no prompts, no
external downloads. Risk levels are declared honestly per entry (`low`/`medium`/`high`); the Phase
4A.5 safety audit independently re-derives signals from each body and deliberately over-flags.

## Slice 1 additions and self-heal eligibility

The seven net-new entries are deliberately bounded:

- Two idempotent low-risk service repairs start only a stopped `BITS` or `wuauserv` service, wait
  synchronously for `Running`, and never restart a running service, change its startup type, clear a
  transfer/cache queue, or detach work.
- One medium-risk maintenance entry removes only direct-child
  `.staging-<32 lowercase hex>` directories older than seven days under
  `%ProgramData%\8WestIT\InstallerCache`. It caps candidates at 20 and contents at 1,000, rejects the
  cache root/candidate/any descendant reparse point before descent, and deletes from an exact list
  without recursive traversal. Retained `milepost-agent-<sha256>-<nonce>.msi` Windows Installer repair
  sources and all `Agent` cache/state directories remain protected and outside its target set.
- Four low-risk diagnostics add synchronous DISM `/CheckHealth`, Windows Time status, capped print
  subsystem health without document/owner names, and at most 20 targeted Windows Update failure events
  from the last seven days. None performs a repair or detaches work.

Only five canonical entries carry the optional strict `self_heal` profile and are eligible to be
recommended for alert-driven automation: clear temp files (only exact `disk_pct:C:` and
`disk_free_gb:C:` triggers), restart Spooler, ensure BITS, ensure Windows Update, and update Defender
signatures. Each profile supplies exact `rule_key`/`metric_key`/`instance` identity plus cooldown,
daily cap, verification timeout, circuit-breaker, tenant hourly cap, and evidence-freshness limits.
Defender uses a 390-minute verification window; service and disk repairs use 15 minutes. The lookup
fails closed if metadata is malformed or if an imported row's name, language/platform, body, risk, or
human-review provenance no longer matches the canonical catalog entry.

Profile metadata is code-defined policy, not an activation mechanism. The other 42 entries, including
the staging cleanup and all new diagnostics, remain manual/scheduled-library content only. Importing
any entry still creates or updates an inert script row and does not create, approve, or enable an
automation.

## What import does — and does not do

Import (CSRF-protected POST, admin-only, PRG) creates or updates rows in the **`scripts` table only**:

- **Create**: a plain human-authored library row — `generated_by_ai=0`, `ai_review_status='none'`,
  `review_required=1` for medium/high risk (the standing review policy), `created_by` = the importing
  admin.
- **Exclude shared DB rows from adoption targets**: a product-shipped row with `tenant_id = NULL` is
  never updated or copied by id. Canonical bytes come from the reviewed code catalog, and import
  creates a separate row stamped with the importing tenant. If a shared row and a tenant-owned copy
  have the same name, only the tenant-owned copy can be updated.
- **Update** (an entry previously imported whose catalog version has since changed, or whose library
  copy was hand-edited): overwrites body/description/language/risk with the catalog version, bumps
  `version`, and re-asserts human provenance. The page labels these **"differs (import overwrites)"**
  before you click.
- **Refuse**: an entry whose name collides with an **AI-generated** library script is skipped — a
  catalog import must never silently replace an AI script or mask its review status. Rename one first.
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
  and a catalog **update to an approved script's body changes its fingerprint, which automatically
  invalidates that approval** (the 4A.4 design working as intended).
- Nothing in this slice is production-ready, and Phase 4A remains **not complete**.

## Tests

- `portal/tests/script_catalog_test.php` — hermetic: the 47-entry/category counts and exact seven new
  keys; strict five-profile schema, exact trigger identities, canonical-row fail-closed lookup, and
  staging/reparse/InstallerCache protections; plus prefixes, PS5.1/non-interactive bounds,
  fingerprint/status/plan semantics, and the full import path against a throwaway in-memory SQLite
  (create/update/idempotence, NULL-shared copy-on-import, atomic rollback, provenance, AI-conflict
  refusal, full-catalog end-to-end). Skips the DB section only when
  `pdo_sqlite` is missing locally; **CI enforces it runs**.
- `tests/repo/script_catalog.test.js` — repo guard: runs the PHP test in CI, pins the import-only SQL
  surface, the lib's purity (one parameterized-PDO function, no `db()`), the page's admin-first /
  CSRF / single-action / PRG shape, the unchanged hub POST action set, and this document's honesty.

## Future (not in this slice)

Persisted stable catalog identity/revision, immutable community publication snapshots, source-tenant
attribution, withdrawal, and a Mine / Community / Built-in UI are future slices. Imports will continue
to copy into private tenant-owned rows; ordinary script/execution queries must never be widened to read
another tenant's source row. Category columns and script parameters are also future work. The AI
Scripting Assistant continues to save its own scripts through its existing reviewed path; the catalog
is deliberately separate, human-authored content.
