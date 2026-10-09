# 1.26.13 bounded CSV export remediation

Status: source fix and focused synthetic validation complete; integration and deployment pending.
This is the CSV work unit for the 1.26.13 release, not a claim that the release or G20 is complete.

## Findings and verified scope

Reviewed source baseline: `d83c9403d27a80f732c786045f4f9039b5f2998f` in
`Seckcey/8westit_webapp`. At that baseline, the three scripts below sent untrusted
text directly to `fputcsv`. CSV quoting preserved delimiters but did not make a
formula-prefixed value literal. No existing neutralization helper was found in
`portal/lib`. No production exploit, customer data, or spreadsheet application was used.

| Original audit ID | Selected sink and proof | Source coverage |
| --- | --- | --- |
| M03-10 | Audit computer label from hostname/display name | `portal/public/audit_export.php`: all emitted cells |
| M06-03 | Patch client/site names in detail and total rows | `portal/public/patches_export.php`: all emitted cells |
| M09-03 | Audit labels/detail and compliance client metadata | `portal/public/audit_export.php` and `portal/public/compliance_export.php`: all emitted cells |

M03-10 and M09-03 overlap on the **same audit writer**; they are two original
finding IDs, not two independently fixed audit exporters. Compliance catalog
rows use the same helper as their metadata. These are exactly three covered
public scripts. Other exports, integrations, generated downloads, and future
writers are outside this bounded change and have not been certified safe by it.
The shared remediation ledger remains under the held security owner's existing claim and is unchanged.

## Behavior

`portal/lib/csv_export.php` adds a pure cell transform and CSV row writer. A
leading apostrophe marks potentially executable text as literal in the exported
data. This covers `=`, `+`, `-`, `@`, their full-width counterparts, formula
operators behind Unicode whitespace/invisible characters, and leading ASCII
control characters (including tab, CR, LF, NUL and DEL). Invalid UTF-8 is retained
with a literal prefix rather than discarded. Original bytes remain after the
prefix; database values and audit facts are not rewritten or trimmed.

Native integers/floats, nulls, ordinary text, already literal text, date strings,
headers, and fixed warning messages retain their existing meaning. A text value
such as `-42` is treated as text; a typed numeric `-42` remains numeric. The real
patch report already produces typed counts and percentages. No numeric parsing
of untrusted labels is introduced. `fputcsv` remains responsible for structural
escaping, with its proprietary backslash escape disabled so embedded quotes and
backslashes round-trip with standard doubled quotes.

The existing authorization, tenant/filter queries, feature switch, catalog row
coverage, audit row cap, no-store headers, and honest empty/unavailable/capped
messages are unchanged. This work adds no execution guard or permission gate.

CSV does not carry spreadsheet cell types. The apostrophe is visible to programmatic
CSV consumers, and spreadsheet import/save/re-import behavior varies. No universal
spreadsheet-client guarantee or Excel save/reopen acceptance is claimed. See
[OWASP CSV Injection](https://owasp.org/www-community/attacks/CSV_Injection) for
that limitation and [PHP fputcsv](https://www.php.net/manual/en/function.fputcsv.php)
for the empty escape-parameter recommendation.

## Focused validation

Run `php portal/tests/csv_export_test.php`. The new CLI-only test copies the three
public scripts byte-for-byte into a random temporary fixture tree, executes each
in a child PHP process, then parses the emitted CSV. It retains the real helper,
audit normalizer/filter, and compliance catalog/gatherer; auth, data access and
patch report inputs are synthetic. These tests do not prove live authorization,
database tenant isolation, or spreadsheet UI acceptance.

Validated on `ssh coastline`, PHP 8.3.33, at `2026-10-09T08:03:37Z`:

- 2,069 focused assertions passed, including all three actual writers, malicious
  prefixes, controls/whitespace, commas, quotes, backslashes, newlines, Unicode,
  literal text, empty/null cells, typed numbers, dates, catalog rows, filters,
  existing auth-call behavior, and empty/unavailable/unsourced/capped messages.
- Independently substituting each baseline writer while retaining the other
  fixed writers failed at the corresponding audit-user, compliance-client, or
  patch-client/site assertion. This proves the regression suite detects each
  selected original sink, not only the helper.
- Six changed/new PHP files passed syntax checks; existing audit tests passed
  27 checks and compliance pack tests passed 363 checks. `git diff --check` passed.
- No CI workflow was edited. The new focused test command was run explicitly;
  it is not claimed to be automatically registered in CI by this PR.

Receipt: `/srv/8west/tests/csv-export-01a11fab3325/validation-locked.log`, SHA-256
`b9a3730e92df2dfb47b56d396a7b39c646c1cecb8ffef91c2dadd9a1451d35b8`.
The receipt includes tested file hashes. The final run held nonblocking `flock`
on existing `/tmp/8west-coastline-heavy-tests.lock` inode `917510` through cleanup.
It used pinned image `sha256:b2d7e3153c8a96f90305a3102fb6439335237fb1a9655b617d15c5168ce2f7a3`,
container `csv-export-01a11fab3325`, network disabled, read-only filesystem,
256 MiB memory, one CPU, 64 PID limit, and a 45-second timeout per invocation.
No ports, database, persistent volumes, desktop Docker, or shared stack were used.
The task container was verified absent and the lock descriptor closed at exit.
Earlier bounded runs completed before the coordinator supplied the mutex path;
that sequencing deviation was reported, and the final receipt above used the lock.

## Integration and release

Changed paths are the three public export scripts, the new pure helper, two
dedicated test files, and this document. No schema, dependencies, secrets, flags,
shared auth/bootstrap/render/config, CI, or ledger edits are included.

The Milepost coordinator owns documentation review, normal PR integration, and
the source cut for the paired release. Deployment must include the new helper
alongside all three callers. Production remains pending until the agreed release
executor verifies the actual runtime and export path; no source test substitutes
for that evidence. Rollback is the prior application source through the normal
release procedure; there is no data migration. Held PR #610 and other owners'
native-control, signing, and release claims remain outside this work unit.
