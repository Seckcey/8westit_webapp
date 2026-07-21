# Script Library v1.1 — Built-in Script Catalog (code-defined, import-on-demand)

**Status: implemented in code. Importing adds inert library rows only; it activates nothing.**
This slice ships **no migration** (the existing `scripts` table is reused as-is), flips no switch,
and leaves the Phase 4A posture untouched: **no automation is production-ready** (`production_ready`
remains false), both automation master gates stay wherever the operator set them (DEFAULT-OFF in
code), and `automation_approval_decisions` gains no rows from anything in this slice.

## What this is

A curated catalog of **40 common operational scripts** for the fleet, defined **in code**
(`portal/lib/script_catalog.php`) and imported into the database script library only by an explicit
admin action on the new **`portal/public/script_catalog.php`** page (linked from the Automatic Fixes
hub, admin-only). The repository is the catalog's source of truth — versioned, reviewable in PRs, and
the natural seed for the future multitenant shared library (catalog = global content; a tenant's
imports = its own `scripts` rows).

Categories (the `scripts` table has no category column, so the category lives in the entry and in the
imported name's prefix, which groups the library list naturally):

| Category | Prefix | Count | Character |
|---|---|---|---|
| Maintenance & cleanup | `Maintenance — ` | 10 | temp/caches/queues/update-cache hygiene |
| Diagnostics & info | `Diagnostics — ` | 12 | **read-only** health/space/network/event/SMART/inventory reports |
| Remediation & repair | `Repair — ` | 10 | spooler, network stack, SFC/DISM, WMI, BITS, search index, … |
| Security & compliance | `Security — ` | 8 | Defender, firewall, BitLocker, local-admin/stale-account audits |

Every body is written for the agent's real execution context: **SYSTEM account, non-interactive**
(PowerShell 5.1 via stdin, `-NoProfile -NonInteractive`), **hard 5-minute job window** (JobRunner).
Operations that exceed that window (SFC, DISM, Defender scans, component cleanup) are launched
**detached** and report "started" with where results land. No PS7-only syntax, no prompts, no
external downloads. Risk levels are declared honestly per entry (`low`/`medium`/`high`); the Phase
4A.5 safety audit independently re-derives signals from each body and deliberately over-flags.

## What import does — and does not do

Import (CSRF-protected POST, admin-only, PRG) creates or updates rows in the **`scripts` table only**:

- **Create**: a plain human-authored library row — `generated_by_ai=0`, `ai_review_status='none'`,
  `review_required=1` for medium/high risk (the standing review policy), `created_by` = the importing
  admin.
- **Update** (an entry previously imported whose catalog version has since changed, or whose library
  copy was hand-edited): overwrites body/description/language/risk with the catalog version, bumps
  `version`, and re-asserts human provenance. The page labels these **"differs (import overwrites)"**
  before you click.
- **Refuse**: an entry whose name collides with an **AI-generated** library script is skipped — a
  catalog import must never silently replace an AI script or mask its review status. Rename one first.
- **Idempotent**: re-importing an up-to-date entry writes nothing.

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

- `portal/tests/script_catalog_test.php` — hermetic: catalog content invariants (count, categories,
  prefixes, no PS7 syntax, no prompts, long-runners detached), validation, fingerprint/status/plan
  semantics, and the full import path against a throwaway in-memory SQLite (create/update/idempotence,
  provenance, AI-conflict refusal, full-catalog end-to-end). Skips the DB section only when
  `pdo_sqlite` is missing locally; **CI enforces it runs**.
- `tests/repo/script_catalog.test.js` — repo guard: runs the PHP test in CI, pins the import-only SQL
  surface, the lib's purity (one parameterized-PDO function, no `db()`), the page's admin-first /
  CSRF / single-action / PRG shape, the unchanged hub POST action set, and this document's honesty.

## Future (not in this slice)

Per-tenant catalogs, category columns, script parameters, and catalog versioning beyond the material
fingerprint are all future work. The AI Scripting Assistant continues to save its own scripts through
its existing reviewed path; the catalog is deliberately separate, human-authored content.
