# Internal four-app backlog board

## Current Site: tracker simplification, version 6 (October 9, 2026)

The tracker simplification is published at the existing private origin:
https://eight-west-suite-backlog.sugarydaisy2.chatgpt.site. The coordinator's native
publication receipt records deployment success on October 9, 2026 at 9:54 AM
Pacific (`2026-10-09T16:54:28.968883Z`). Publication is verified; Frankie's
acceptance remains separate. At that receipt, the publisher's bounded signed-in
inspection was still underway.

- GitHub implementation PR: [#664](https://github.com/Seckcey/8westit_webapp/pull/664),
  merged normally at `2026-10-09T16:49:38Z` as
  `6dd3791ce224c569d1ae5d921c0a81288288a378`, from reviewed head
  `a2816debb7ad38ed2d7a0525a3969b866509f8af`.
- Published Site source: `60eac97e5f71253dcb265e29731f99adfd6eb6fa`.
- Saved version: `appgprj_6ac80f323ea4819195b28fa5cb27a4f0~appgver_d696c8bb311881918cd5d3456faf2858`.
- Succeeded deployment: `appgdep_6ac91c0e55748191b867ceed1c1c34c4`.
- Native archive: 716,800 bytes, 8 files, SHA-256
  `c769d0ef6a783603930edca6189695e2acf463c327cb50faf4feb42cca6b7622`.
- Audience remains custom/private, owner access, one allowed user, zero groups
  and zero external visitors; access-policy revision 1 is unchanged.

MAIN reports verification of all 57 source-file and 8 tested-build hashes and
retention of the 33 shared tasks and their history. These live-count and mapping
facts are publisher-reported, not additional worker UI acceptance. The coordinator
accounted for Windows CRLF versus canonical Git LF when comparing source; raw
file hashes are not asserted to equal Git blob identities. At the closeout
handoff, main CI `37961902807` was pending; mobile `37961902790` succeeded at
`2026-10-09T16:50:16Z` for merge `6dd3791`. Pending CI is not a passing receipt.

Tasks now show their name, one short summary, current planning status and
**My test results**. Open a task to choose **Pass**, **Fail** or **Not tested**, add
test notes and choose **Save test results**. Board, list and calendar use the same
tasks. Long wording, dependencies, notes, technical evidence and previous test
entries are under the keyboard-accessible, initially collapsed **Details**.
The full stored outcome remains intact even when its display summary is shortened.

`myTests` is an optional planning field containing `status`, `notes` and `history`.
It uses the existing authenticated revision/receipt save protocol and D1 JSON
records; no schema migration or production data rewrite is required. Old plans
keep the same version, seed version and task IDs and display Not tested without
inventing a result from historical evidence. Changed results append a UUID/time
entry. Progress changes and task reset preserve test results and history. The
existing 1 MB plan limit still applies; exceeding it reports a failed save rather
than trimming history.

Older saves/imports that omit test records retain current records. Unknown
planning extensions and extra test metadata are preserved; protected original
source/evidence fields remain read-only. Conflicting results require an explicit
choice and retain both submitted histories. Existing import review, Keep both,
recovery, export, All Apps, search and calendar behavior remain supported. A
cached older frontend may reject unfamiliar fields and require a page reload;
it does not silently remove them. These are synthetic compatibility checks, not
claims about Frankie's task acceptance or current live data.

Pre-implementation source provenance: supported Sites opening fetched
`6b6e02d9cc6860d3f63495855fc0937f51c22490` for the existing
`appgprj_6ac80f323ea4819195b28fa5cb27a4f0`. All shared tracked files matched
`internal/backlog-board/` at GitHub base
`220dfcde11b186c85529f6706c1082c7683c5084` byte for byte. The Site-only
`.openai/hosting.json`, `README.md` and `CALENDAR-GUIDE.md` are retained unchanged;
the hosting manifest keeps `DB`, `r2: null`, `mcp` and the existing Site identity.
That pre-implementation native Site metadata read confirmed version 5, the same
origin and custom private audience. No live plan reads/writes, seed replacement,
audience changes or source publication were used for worker QA.

Focused validation: 35 model/merge/storage checks, 15 synthetic Worker/D1 API
checks and 17 Chromium UI scenarios passed, with a production build. Browser
coverage includes desktop 1536 x 1024, mobile 390 x 844, doubled text, keyboard
Details/focus, result save/reload, two-browser conflicts, original wording,
All Apps, calendar, export and recovery. The Browser plugin was unavailable;
the existing Playwright suite ran in the task-owned Coastline container at
`http://127.0.0.1:4173` (container loopback only). No host port was published.
Actual signed-in hosted acceptance remains with the publisher and Frankie.

Worker `01a1217c-59b9-7b51-8123-31a2745c9e07` prepared source on
`codex/tracker-simplification`. Milepost coordinator
`01a1211a-5b8b-7952-a34f-74fa1176fd47` owns normal GitHub review/integration.
MAIN `01a12151-7a43-7c02-893a-9f87ccbb8705` performed the sole Site source push and
publication through the supported workflow. The earlier local candidate archives
remain handoff artifacts; the native saved-version/archive identifiers above are
the publication evidence. Nothing in this tracker update changes Westy release
scope. This factual documentation closeout changes no runtime source and needs
no rebuild or runtime deployment.

## Historical shared Site and calendar update: version 4

The following preserves the October 8 calendar publication record. Its references
to live/current state describe that historical checkpoint; version 6 above is
the current publication receipt.

Shared saving is live at https://eight-west-suite-backlog.sugarydaisy2.chatgpt.site
in owner-private Site version 4 (October 8, 2026 at 7:15:48 PM Pacific), Site source
`da9643f74eb9c49948160f6a732c0331b6f3b8a3`, deployment
`appgdep_6ac84e4a7e288191942bbe2d619b7e9d` succeeded. D1 binding `DB` and
`backlog_revisions` were verified. This supersedes the historical pending-release
wording below; actual signed-in cross-device acceptance remains a separate tier.

The published calendar adds a month view, month agenda and unscheduled tasks to
the same board, filters, task details and shared plan. See
[the calendar guide](IT365_TASK_CALENDAR.md) for scheduling and superintendent
access. No database migration, historical rewrite, task seeding, device execution
or recurring automation is part of this update. PR #643 merged as
`c700d25f5adef70e7157e1545c83e7b77c133fbf` before native publication; 54 focused
checks and the production build passed. The original request chat displayed the
private plugin's Install/Connect step. Authenticated tool access still needs
connection and a read-only `list_tasks` verification.

Worker `01a11e50-f683-7953-be97-00f1d122b8ae` completed calendar source in isolated
`2d88`, branch `codex/suite-task-calendar`. The suite superintendent deliberately
handed its bounded calendar source/private publication lane to the Milepost
coordinator, who acknowledged delegation to this actual bound worker. The
coordinator completed GitHub integration. The root retains factual board upkeep
and received the usage handoff; the worker returned the bounded publication lane
after delivery. Revision identity preservation is verified, while native row
truncation limits claims about complete latest plan contents and signed-in use.


## Historical shared-saving candidate before Site version 3

The earlier candidate kept the existing private Site and its reviewed React board.
It adds owner-authenticated shared planning in a Sites Worker backed by D1. It
was prepared source at this assessment. Frankie paused Site updates on
October 8, 2026 in message `01a11dcd-c3e4-7270-98b2-43598e584bdb`. Later that day,
his direct message `01a11df6-a627-7d30-9b7f-3f3f94eaa392`, "go ahead and publish.
Ill check everything", lifted that hold. Publication is authorized, but this
shared-saving candidate subsequently deployed as version 3; the version 4
calendar release above is current. Source readiness alone does not establish
hosted behavior.

Worker `01a11dd0-fa4f-7b41-9eb2-98c4266f7dbd` owns this candidate in isolated
worktree `5fab`, branch `codex/backlog-shared-saving`, based on the deliberately
released UX head `998dc1bcf62199757767fa00d2556610f6db860e` (PR #638).
The Milepost coordinator owns normal documentation review and PR integration.
Suite superintendent `01a11706-186d-7ed3-a321-f68b628eef03` alone owns the managed
Site checkout, factual updates, source push, version save, migration/deployment
and live verification. Source merge alone does not establish deployment or live
acceptance.

Integration record (October 8, 2026): PR #638 merged into main at
`9fc9a72acac8230f4b4706e737d2d7b6b3939667`. Normal merge
`631b5c800cc4c66443f49368c2e58dd6adb13771` reconciles this same PR #639 branch with
that exact base and preserves frozen commits `407b6145322e72d4e6e2b85095ba3c3100864d37`
and `8de759c7e90d41ca8d95f2e19b8f3e14b25c1a90`. The merge required no conflict
resolution and changed neither the board package nor this guide. Package tree
`ae986c265286f8dba49c94caf9449ecb17a553e2` remains identical to the tested source;
the existing 43-check, build and audit evidence remains applicable without a
repeat. This documentation addendum records the reconciliation. The earlier
source/build archives and receipts remain unchanged; current-head CI and
coordinator integration are separate gates.

### What the candidate does

- A signed-in browser loads the owner's current shared plan. Saving a task
  persists it on the server; another browser using the same account sees it on
  load, when the page regains focus, or through **Refresh shared plan**. There is
  no recurring job or continuous polling. A loading or unavailable response is
  never presented as an empty saved board.
- **Original request**, **Added by you**, the plain-language details/forms,
  unique overview counts, manual progress and all original evidence retain the
  reviewed UX. The thirteen IDs, full requirements, `source.json`, seed history,
  dated update and fixed historical checkpoint are unchanged.
- A stale save opens **Review changed plan**. Changes to other fields are kept;
  divergent values require a choice. Resetting an original task is an explicit
  removal of its override, including during conflict review. A second concurrent
  save can require a fresh review; there is no force-overwrite operation.
- A failed or unknown save retains its exact request, baseline and operation ID
  as temporary recovery data in the tab's session storage, bound to its original
  account. **Check this save** repeats that operation idempotently; it cannot
  create another task. A receipt for an earlier operation is distinguished from
  the latest head so checking it cannot roll the board backward. Draft download
  remains available. If browser storage is inaccessible, the draft remains in
  memory with a warning to keep the page open/download it; tab/session recovery
  is then unavailable. Corrupt recovery text is not overwritten.
- Plans and export files keep format `1` / source snapshot `2026-10-08.1`, with
  the existing 250-task/1 MB limits and dependency validation. Planning still
  cannot change requirements, test results, release state or work ownership.

### Bring older browser plans together

The candidate reads but never writes or clears `it365:backlog-planning:v1`.
It does not silently migrate anything. On each browser that contains older
work, open **Save or load a file** and **Review this browser's old plan**. For
another browser/origin, export there and choose the file here. Invalid old text
can still be downloaded exactly as stored for recovery.

The merge preview shows additions and differences. Incoming omissions never
delete shared tasks or fields. Divergent original-task fields require **Keep
shared version** or **Use incoming version**. Different custom tasks with the
same ID also offer **Keep both as separate tasks**. Keep-both assigns a new ID
once per review and remaps only accepted incoming dependencies; retained shared
references keep their original targets. The entire result must still pass
missing/self/cycle checks. Skip an incoming value or revise a choice if the
combined links would form a cycle.

Applying the reviewed result uses the exact shared revision that was reviewed.
If it changed meanwhile, the incoming plan is retained for a fresh review.
An owner-scoped import fingerprint and ID mapping are recorded atomically with
the accepted revision, preventing the same exact plan from being added twice.
That fingerprint includes plan metadata; edited/new exports are new inputs and
receive another explicit review. An import does not delete older files or the
original browser data. This candidate provides additive imports, not deletion
through replacement files.

### Storage and authenticated access

`server/worker.js` requires the documented Sites dispatcher identity header
`oai-authenticated-user-id` for every route. All database reads and writes use
that server-resolved identity, never a client-selected owner. The client account
field only binds recovery requests to their original identity. It is not an
authorization credential. Owner-private Site access remains a required, separate
platform control; the app's per-user rows also prevent another identity from
reading or overwriting the owner's plan. No custom auth provider, public access,
account enrollment or service-token bypass was added.

The Worker validates Origin and JSON content type for writes, bounds request and
stored-plan sizes, uses bound SQL parameters, and returns no-store responses.
Storage failures return an unavailable result rather than empty data. Diagnostics
use a fixed event name and contain no SQL values, account identity or task text.
Production trust depends on the Sites dispatcher controlling the identity
header; it must never be deployed directly on an untrusted public HTTP origin.

`db/schema.ts` and generated `drizzle/0000_fixed_darwin.sql` define one new
append-only `backlog_revisions` table. A single conditional SQL statement compares
the expected current revision and appends the validated new plan, unique
operation receipt and optional import receipt together. Unique indexes enforce
owner/operation and owner/import identities. Read-then-unconditional-write is
not used. Revision history is retained; no pruning, destructive migration,
runtime schema initialization, automatic backfill or live import is included.
Plan export remains available, but this does not claim an independently tested
backup/restore service or indefinite platform retention.

### Hosting choice and publisher handoff

The installed Sites contract supports durable structured D1 state, prepared SQL,
stable per-Site user identity and conversion of the same Site from static output
to a Worker. Cloudflare documents transactional D1 batches and SQLite-compatible
queries ([D1 API](https://developers.cloudflare.com/d1/worker-api/d1-database/),
[SQL](https://developers.cloudflare.com/d1/sql-api/sql-statements/)). The 1 MB plan
limit fits below the documented 2 MB maximum row size
([D1 limits](https://developers.cloudflare.com/d1/platform/limits/)).

Keeping Sites preserves the URL, origin and existing sign-in/audience, with no
new production VM service, port, tunnel or separate authentication system.
Coastline offers more server control but adds service/storage/auth operational
ownership that this small board does not need. This is a capability comparison,
not a performance benchmark. Root's read-only metadata check confirmed the same
Site active/owner-private at version 1 with sign-in configured, one owner and no
editors/groups/external visitors. Future Worker binding, auth forwarding, D1
provisioning and hosted cross-device behavior are still unverified release gates.

The build retains Vite/React and emits public assets in `dist/client` plus a
Cloudflare-compatible ESM Worker at `dist/server/index.js`. The small assets are
bundled into the Worker's explicit route map; it does not expose repository,
schema or metadata files and needs no guessed static-asset binding. Generated
logical hosting metadata declares `d1: "DB"`, `r2: null`, with migrations under
`dist/.openai/drizzle`. No Site identity or credentials are added to this repo.

With publication authorized, the sole publisher must open/reuse the
existing Site through the supported source workflow, preserve project
`appgprj_6ac80f323ea4819195b28fa5cb27a4f0` and owner-private audience, deliberately
remove the old manifest's `static` configuration, set logical D1 binding `DB`,
and build/package the reviewed source and migrations. `build-worker.mjs` rejects
a stale static manifest. Preserve applied migration files and their metadata;
publishing may apply schema before Worker upload, so a failed publish must be
checked before retrying. No real browser plan is imported automatically.

Retain the existing version/source as the publication rollback reference.
Reverting the old static UI does not migrate newer shared planning back into
browser-local storage; avoid accepting writes through two divergent versions.
The release owner must preserve/export the shared state and review migration
status before selecting recovery. Worker rollback alone does not undo schema.
Native deployment success and actual signed-in load/save across two browsers
must be recorded separately from these synthetic tests. No such receipt is
claimed here.

### Synthetic validation and resource limits

Only the claimed Coastline directory
`/srv/8west/tests/backlog-shared-01a11dd0` and container prefix
`it365-backlog-shared-01a11dd0` are used, with 1 GiB RAM / 2 CPU ceilings and no
published ports or tunnel. D1 and browser profiles are synthetic/disposable.
Docker Desktop, production databases, real browser storage, screenshots, video,
traces, laptop execution and scheduled jobs are outside these tests.

The first completed run passed 16 model/merge/legacy checks, 8 actual
Miniflare/workerd D1 API checks, the production build and all 10 Chromium flows.
Browser checks covered separate signed-in contexts and identity isolation,
lost-response recovery with a newer head, duplicate-ID merge and dependency
remapping, full original wording/evidence, older-plan preservation/export,
ordinary add/edit/filter flows, stale conflicts/reset and mobile keyboard/200%
text sizing. Browser plugin was not available; the existing Playwright workflow
ran in the authorized synthetic container. Screenshots remain disabled by owner
instruction, so this is functional/DOM evidence rather than pixel sign-off.
The final candidate passed **22 model/merge/recovery checks, 9 D1 API checks and
12 Chromium flows**, plus the production build. Added regressions cover
implicit starting values during concurrent first edits, transitive duplicate-ID
links, save metadata at the 1 MB boundary, account switching and browser storage
denial. The first new concurrency test exposed a false-conflict case; the helper
was corrected before the final passing run. Exact source/build hashes and
command receipts are recorded in the worker handoff. The package audit reports zero
known vulnerabilities after pinned test-tool dependency corrections.

`npm test`, `npm run build`, `npm run test:server` and `npm run test:ui` are the
package checks. The UI adapter `preview-server.mjs` requires
`BACKLOG_SYNTHETIC=1`, uses local Miniflare scratch D1 and is never deployed.
It accepts injected test identity only because it runs inside the no-port test
container; it must not be published as an authentication service. `compose.yaml`
now defines a disposable `qa` service with the same limits and no ports.
The Dockerfiles are test/build helpers, not Coastline production deployment.
Use the exact lockfile, generate/review migrations only when schema changes,
and stop only the task's test containers after use. No host-wide cleanup is
authorized. Required GitHub checks and coordinator integration remain separate.

## Historical browser-local design and delivery records

The remainder preserves the earlier implementation and its actual receipts.
Its browser-local saving, static publication instructions, preview commands and
test counts describe those earlier versions. The candidate behavior and future
publisher procedure above supersede those instructions; no historical receipt
is upgraded to shared-saving or current production acceptance.

The standalone board in [`internal/backlog-board`](../internal/backlog-board/) is
a private planning board for Milepost, 8 West ID, Safeharbor and Coastmark. It
does not connect to application APIs, control a computer, assign a worker or
change a release. No portal, native-agent, signing, authentication, database or
production workflow is changed by this addition.

The board is published on [Codex Sites](https://eight-west-suite-backlog.sugarydaisy2.chatgpt.site).
Sites reports deployment success and owner-only access; the former Coastline
preview and Windows tunnel have been stopped. The Site does not depend on either
machine remaining online. Application planning remains browser-local.

The usability changes documented below are a reviewed source candidate until the
suite superintendent records their publication. The initial live version's
receipt remains in the historical delivery record below.

## Use the board

- **All tasks** shows each task once, grouped as **To do**, **In progress**,
  **Needs attention** or **Done in my plan**. Needs attention includes waiting,
  testing and review. **List** offers the same tasks in a table.
- Choose an app to see its own tasks and a separately labelled section for work
  in other apps that affects it. Those related cards are the same tasks, not
  additional requests. Empty views do not mean that an app has no other work.
- Search readable task names, original wording, reference numbers, people, next
  steps and notes. **Filter tasks** opens priority, progress and responsible-person
  choices. **Clear filters** retains the selected app.
- Open a task to read its purpose, progress, responsible person, next step,
  waiting-on tasks and test results. Select **Edit task** to change the plan.
  **Save changes** saves it; Cancel, Escape and close discard unsaved edits.
- **Add task** starts with a name, desired result, app, progress and priority.
  Person, next step and notes are optional. **Choose tasks to wait for** opens a
  searchable checklist only when needed. Selected tasks are shown first.
- **Original request** means one of the 13 initial requirements. Its permanent
  `MP-PRE-XXX` number and full wording live under **Original wording & reference
  details**. **Added by you** means a browser-created task (previously called a
  local item). Planning edits to **both** kinds are saved only in this browser.
- Original requests keep their names, app and requirements. Added tasks allow
  name, app and desired-result edits. **Reset my edits to the starting plan**,
  inside reference details, removes only that original task's planning edits.
- **Test results** shows readable summaries, with every original report available
  under **Original test record**. The old timestamped progress report remains
  available separately and is not presented as the current release state.
- **Save or load a file** downloads a plan or reviews a compatible file before
  replacing the current browser plan. Download first when retaining both matters.
  **Saved-data recovery** downloads the exact stored text, including invalid data.
- **About this board** explains task origins, saving, progress and app connections.

**Done in my plan** is the display label for the unchanged stored value
`Complete (planning)`. It persists through reloads and file transfers. It never
changes test results or proves implementation, release or successful laptop use.
Editing a responsible person's name does not assign work or transfer ownership.
Waiting-on links remain until edited, even when a linked task is marked done.
Circular, self-referencing and missing links are rejected. Added tasks can be
removed through a reviewed file import; there is no separate delete control.

## Persistence and access limits

Planning is stored under `it365:backlog-planning:v1` in localStorage, separately
for each browser profile and origin (scheme, host and port). It survives reloads
on the same origin. Clearing site data removes those edits. Another browser,
computer, port, or hostname starts with an independent copy. There is no shared
backend, application account system, live polling, cloud sync, or durable server
backup. Sites separately authenticates access to the hosted page.

Exports contain only local planning overrides and additions, not editable copies
of source requirements or acceptance evidence. Imports require format version 1
and source snapshot `2026-10-08.1`; incompatible versions are reported rather
than silently migrated. The preview accepts at most 250 local items and 1 MB of
planning JSON. Text fields are bounded and rendered as text, not HTML.

Save errors are visible. Corrupt stored data is preserved and never silently
reset. Download it before importing a valid replacement. Cooperating tabs use
Web Locks plus revision checks to prevent stale edits from overwriting newer
ones. Browsers without Web Locks use revision comparison, which cannot guarantee
atomic writes across simultaneous tabs; use one editing tab on those browsers.

The hosted Site is **owner-private**. Its verified custom access policy includes
only Frankie as owner, no editors, groups or external visitors. This protects the
hosted page but does not synchronize planning. Anyone using the same browser
profile can read its saved planning. Do not place credentials, private clips,
raw command logs or sensitive customer data in notes or exports. The interface now clearly states that the Site requires sign-in while planning remains saved only in this browser.

### Sites delivery record

- User-authorized migration: message `01a11d78-8d48-7c20-9937-ff932d292ede`.
- Site: `appgprj_6ac80f323ea4819195b28fa5cb27a4f0`.
- Site source commit: `a11203ac925e2d1556751c6851e42b9b20073806`.
- Saved version: `appgprj_6ac80f323ea4819195b28fa5cb27a4f0~appgver_a24f4d4c9d148191a4a6c49886d835f9`.
- Deployment: `appgdep_6ac80faa55ac8191b584e4431ec9137f`, succeeded at
  `2026-10-08T21:48:36Z` according to the native Sites deployment status.
- Application source: unchanged package from PR #635 commit
  `62db83322bfca8b3948712654a94362a1b5a8dfd`. The tracked static export is the
  already-tested production build copied from the owned Coastline container.
- Separate managed source checkout:
  `C:/Users/FrankGonzalez/.codex/visualizations/2026/10/08/01a11d59-33be-7133-9d4a-05beb899ca7a/backlog-site`.
  It contains the Site manifest and source; the Milepost checkout does not acquire
  Sites identity, credentials or generated deployment output.
- The original browser plan was exported before handoff and verified to have
  zero overrides and zero local items. No import was needed. Original-origin
  browser storage was not cleared. Future transfers use Save or load a file.
- The native Site status establishes publication; opening the hosted URL in
  the existing Codex tab was queued. No screenshot or additional hosted browser
  acceptance is claimed.

Future Site changes must preserve its project ID and owner-private audience,
use the Sites source workflow, and publish the exact pushed source/build.
Application changes still build/test in isolated Coastline containers. The
Sites checkout README documents the static-export refresh procedure.

## Source and evidence

All thirteen original requests retain IDs `MP-PRE-001` through `MP-PRE-013`,
their verbatim requested outcomes, original priorities and full requirements.
The frozen sources were read from the preserved `7464/8_west_milepost` worktree;
their file SHA-256 values are recorded in `src/data/source.json`. The linked
GitHub documents are pinned to board base
`3c607109151006a994e73abe219cc68bfc21f990`, not a moving default branch:

- [`MILEPOST_PRE_MARKETING_BACKLOG.md`](MILEPOST_PRE_MARKETING_BACKLOG.md)
- [`WESTY_ACCEPTANCE_FAILURES.md`](WESTY_ACCEPTANCE_FAILURES.md)

The board preserves WB-001 through WB-006: test 4's expired cleanup and no
removal, the wrong temporary-file scope, test 5's stopped browser selection,
test 6's stopped Notepad connection, test 7's unrequested disconnect and partial
unknown outcome, and test 8's retired/STOPPED historical diagnostic handoff.
Tests 1–3 have no explicit owner pass in the source. Manual laptop Stop remains
untested. The later 1.26.9 owner report of false first-connect behavior, disabled
tools and automatic disconnection is attributed to the coordinator handoff.

The displayed 1.26.10 release checkpoint is **October 8, 2026, 2:10:33 PM PDT
(21:10:33 UTC)**, from the Milepost coordinator's paired-readiness review:

| Evidence tier | Recorded checkpoint |
|---|---|
| Milepost reviewed source | `71b20143bed6760e0faeb70482e1f5a31890c519` |
| Safeharbor reviewed source | `9c5e6b25728a2d4bb28ca8dcd52453155b1a506a` |
| Milepost installed backend | `44d441439433a3253f5938755f897697dfd32916` |
| Safeharbor installed backend | `eb7d18515f2d801834b93dab85a06f602a3f4df4` |
| Actual provider readiness | Both passed |
| Private signing | Pending at the checkpoint |
| Owner installation and laptop acceptance | Pending / open |

This is a fixed checkpoint, not current monitoring or a new provider probe.
Later signing dispatches do not silently change it. A signed or installed package
must never be presented as laptop acceptance. App documentation and coordinator
records remain authoritative.

Only Milepost owns the thirteen seeded requests. 8 West ID and Safeharbor display
planning links inferred from those requirements. No independent ID or Coastmark
requests were supplied; empty states say so without asserting those apps have no
work. These planning links and suggested next actions do not create file claims
or change a coordinator's implementation order.

## Implementation

The preview is a self-contained React/Vite package, separate from the portal's
vanilla-JavaScript frontend. Its package, lockfile and configuration are inside
`internal/backlog-board`; there are no root package or workflow changes.

- `src/data/source.json`: frozen thirteen-request source snapshot and hashes.
- `src/data/seed.js`: app metadata, planning links, observed findings and checkpoint.
- `src/model.js`: immutable-source materialization, validation, filters and edits.
- `src/storage.js`: versioned persistence, conflict checks and JSON transfer.
- `src/components/`: navigation, board/list, filters, editor, evidence and transfer.
- `src/tokens.css` / `src/styles.css`: responsive design system.
- `preview-server.mjs`: static files only, no mutation API; no-store responses and
  a restrictive content policy. Only `dist` is served, never repository files.

The interface preserves the white surfaces, cool gray canvas `#f6f8fc`, navy
`#142448`, blue `#0868f5` and app colors from the original design. A 214px app rail
leads to progress columns, readable task cards and a right-side detail drawer.
Below 1400px the overview uses two columns; below 540px it uses one. App navigation
wraps on small screens. Main text is 16px, regular labels at least 14px and only
secondary references use 12px. Text enlargement and reduced motion are supported.
The native dialog contains keyboard focus, closes with Escape and restores focus.
No imagery, screenshots, recordings or new dependencies are introduced.

`src/presentation.js` supplies readable titles, summaries and display labels.
Stored status/priority values, browser key, source version and import format are
unchanged. `src/model.js`, `src/storage.js` and `src/data/source.json` are unchanged.
Full original wording stays in expandable records. Plain-language next-step
translations apply only to exact known starting strings; other saved text is
shown as entered. No read-only visit rewrites an existing plan.

## Historical initial preview setup and cleanup

Container builds, tests and previews belong on `ssh coastline`. Do not start
Docker Desktop. Copy only this package to a separate task directory. Use a
unique Compose project and an unused loopback port. No database or synthetic
volume is required because this app has no server persistence.

From the task's package directory on Coastline:

```sh
docker compose -p it365-backlog-01a11d59 build preview
docker compose -p it365-backlog-01a11d59 up -d --no-build preview
docker compose -p it365-backlog-01a11d59 ps
curl -fsSI http://127.0.0.1:14419/
```

Compose binds `127.0.0.1:14419` by default (override with `BACKLOG_PORT`), caps
memory at 192 MiB and CPU at 0.5, and uses a read-only filesystem. It uses Docker's
existing default bridge to avoid allocating a new subnet; it does not alter
Docker networking or another app's networks. The service has no host mounts,
credentials, restart policy or production connection.

Open a local tunnel from Windows (or use the already-owned active tunnel):

```powershell
ssh -N -L 127.0.0.1:14419:127.0.0.1:14419 -o ExitOnForwardFailure=yes -o ServerAliveInterval=30 coastline
```

Open `http://127.0.0.1:14419` in the same browser/profile when retaining planning.
If launching a background tunnel with `Start-Process`, use `-WindowStyle Hidden`
and retain the returned process ID. For this optional development preview, the
loopback SSH tunnel is its access boundary. The published Sites board uses the
separate authenticated URL above.

### Retired preview ownership and cleanup

- Owner: backlog worker `01a11d59-33be-7133-9d4a-05beb899ca7a`.
- Coastline directory: `/srv/8west/tests/backlog-board-01a11d59`.
- Compose project: `it365-backlog-01a11d59`.
- Container: `it365-backlog-01a11d59-preview-1`.
- Local/remote loopback port: `14419`; Windows tunnel PID at creation: `25972`.
- After Sites reported success, this preview container was stopped and removed;
  the matching tunnel process was verified and stopped. Its process and local
  port listener are absent. Temporary test containers used `--rm`; no test
  database or persistent test volume exists. The task source directory remains.

If this optional development preview is started again, stop only its container:

```sh
docker compose -f /srv/8west/tests/backlog-board-01a11d59/compose.yaml -p it365-backlog-01a11d59 down
```

Close the task's preview tab. Verify the recorded Windows process is still the
SSH tunnel for this exact loopback mapping before stopping it; PIDs can be reused.
Do not stop unidentified SSH processes, prune shared Docker resources or remove
another task's network, volume, directory or lock. Export browser planning before
clearing site data; stopping the container alone does not clear it.

## Historical initial-board validation and limits

### Additive owner follow-up, October 8

The later owner reports append WB-007–010: cleanup passed without a repeat;
Chrome selection/read reached `browser_origin_unavailable`; Notepad showed
`support_busy`, an unknown outcome beside Complete, and paused computer checks;
ordinary mouse/keyboard use must never trigger takeover for any MSP or client.
Screenshot minutes are report context, not exact operation timestamps. Raw
screenshots, chat, credentials and device content are not included.

The original thirteen requirements, earlier findings, planning overrides and the
fixed 21:10:33 UTC readiness checkpoint are unchanged. Cleanup success does not
erase its older failure records or establish browser/desktop acceptance. The
Westy repair worker prepares this additive source. The board UX worker prepares
technical source and builds; the Milepost coordinator reviews and integrates
repository PRs. Suite superintendent `01a11706-186d-7ed3-a321-f68b628eef03`
maintains factual board content and owns final Site publication and live
verification under `C:/Users/FrankGonzalez/.codex/coordinators/13854fecdc95cbf027f9f453/it365-pilot.md`.
This repository change alone is not a hosting receipt.

This additive snapshot passed 10 model/storage checks, the production build and
all 7 existing Chromium flows in isolated Coastline containers. Screenshots,
video and traces remained disabled. The source snapshot and original checkpoint
were verified unchanged; no device acceptance actions were run.

### Earlier board validation

Focused checks run in isolated Coastline containers:

```sh
# Production build also runs the nine model/storage tests.
docker compose -p it365-backlog-01a11d59 build preview

# Chromium uses its own disposable container and internal port.
docker build -f Dockerfile.qa -t it365-backlog-qa:01a11d59 .
docker run --rm --name it365-backlog-ui-01a11d59 --memory 1g --cpus 2 it365-backlog-qa:01a11d59
```

| Check | Result |
|---|---|
| Production build and dependency audit | Passed; no audit findings at lock generation |
| Model/storage checks | 9 passed: source integrity, manual completion with unchanged acceptance, imports, dependency validation, corrupt/quota failure behavior and stale writes |
| Browser flows | 7 passed in Chromium: all 13 detail/requirements drawers; four app lanes and evidence; manual completion/filter/reload with laptop acceptance still open; restore; local creation/completion/dependency/list; import/export and text rendering; two-tab conflict; mobile keyboard dialog |
| Page identity, meaningful render, framework overlay, console | Correct title and content; no overlay or runtime/console errors in page-load flow |
| Viewports | 1536×1024 desktop and 390×844 mobile; mobile page/dialog horizontal overflow absent |
| Original private preview | Loopback HTTP 200 verified through SSH tunnel; retired after Sites publication |
| Codex Sites hosting | Native deployment succeeded; verified owner-only access; same tested application build |
| Screenshots, video and traces | Disabled per owner instruction |

Browser tests first found mobile navigation overflow and an ambiguous select
accessible name; both were corrected before the passing run. Single-paragraph source requirements were normalized to arrays and every original detail drawer was then exercised. An additional test
locator was scoped to the open dialog. The Codex in-app browser invocation timed
out, so isolated Playwright/Chromium provided interaction and DOM verification.
The preview was queued for opening in Codex, not falsely reported as a successful
IAB inspection.

Screenshot comparison and visual sign-off were not performed because of the
owner's no-screenshots instruction. DOM/computed layout and functional checks do
not establish pixel-level fidelity to the concept. Firefox, Safari, real mobile
devices, assistive-technology use and shared hosted access are untested.

One broad Windows repository test run failed in untouched PHP and pinned-migration
fixtures, including the multi-provider PHP test and migration hash checks.
These are not presented as passing or repaired. The coordinator explicitly
scoped remaining validation to this isolated board; unrelated investigation and
reruns stopped. Required hosted repository CI and documentation/integration review
remain separate PR gates. This worker leaves the PR open and performs no merge,
default-branch push, suite application production deployment, signing or laptop
operation. The separately authorized owner-private Sites publication is recorded
above and does not establish suite release or laptop acceptance.

## Usability sweep validation and publication handoff

Worker `01a11dab-aa4a-71f0-a141-01df0c9cb206` owns the isolated UX source and
review package. The suite superintendent owns the final Site source checkout,
push, publication and live verification; the Milepost coordinator owns normal
repository documentation review and integration. No Site publication was made
by this UX worker. The attempted separate opener was cancelled at its input
prompt before receiving a credential or cloning source; its empty folder remains.

- Exact incoming evidence: repair commit `062648a4660e1f1024ff15fb0286c76b3cf8d03b`,
  deliberately handed off and reviewed. It adds WB-007 through WB-010 and a
  preservation check. The UX changes leave those records intact.
- Production build and all **10 model/storage checks passed** on Coastline.
- **7 changed browser flows passed** in Chromium: every original request and full
  wording; unique overview counts and connected/empty app views; old-plan load,
  unrelated edit, reload and download/import round-trip; new task with optional
  waiting-on link and progress/search/list filters; all original test records and
  historical report; invalid imports, stale tabs, cancel/reset; mobile keyboard,
  focus restoration and doubled text size.
- Desktop viewport: 1536×1024. Mobile viewport: 390×844. Page and dialog horizontal
  overflow checks pass on mobile at normal and 200% text size. No runtime or
  console errors in the all-original-request flow.
- Initial checks found form-label ambiguity and initial/tab-wrap focus issues;
  these were corrected. Test harnesses now await completed asynchronous saves,
  imports and resets before checking storage or reloading. Text enlargement uses
  a browser style property; the preview content policy is unchanged.
- No screenshots, video or traces were generated. No physical laptop testing or
  real saved user data was used. Pixel-level visual sign-off, screen-reader use,
  Firefox, Safari, real mobile devices and hosted interactions remain unverified.
- Container resources: `/srv/8west/tests/backlog-ux-01a11dab`, image
  `it365-backlog-ux-qa:01a11dab`, disposable container
  `it365-backlog-ux-qa-01a11dab`, 1 GiB RAM / 2 CPUs. The container runs the static
  preview internally with no host ports, database or volume. Synthetic browser
  data is disposable. No tunnel or long-running preview was started; candidate
  loopback port 14429 was never bound. Owned test containers use `--rm`.

Reproduce in a newly claimed test-host directory with the same source:

```sh
docker build -f Dockerfile.qa -t it365-backlog-ux-qa:01a11dab .
docker run --rm --name it365-backlog-ux-qa-01a11dab --memory 1g --cpus 2 it365-backlog-ux-qa:01a11dab
```

The two last affected tests were rerun against the unchanged built product with
the corrected test file mounted read-only; both passed. The other five had
already passed against that same product. Source, test and artifact hashes in the
handoff packet bind these results; unchanged passed checks were not rerun merely
for a single all-green transcript.

The publisher must reuse Site `appgprj_6ac80f323ea4819195b28fa5cb27a4f0` and its
existing manifest (`static.directory: "dist"`). Copy the reviewed package and
matching built `dist` into its supported source checkout, preserve project identity
and owner-private access, then use the normal Sites source/package/save/deploy
workflow. Do not publish test artifacts, screenshots, this operational packet or
credentials. The origin and browser key remain unchanged, so existing plans need
no transfer or migration. Add the new native publication receipt only after the
root publisher verifies it; repository merge or build success is not publication.

### Final dated content correction

The final content review adds a separate **Coordinator update · Oct 8, 2026**:
private 1.26.10 delivery is complete; cleanup has an owner pass; browser work
failed, Notepad remains uncertain and deliberate-only takeover still needs laptop
proof. At that reported point, Safeharbor PR #187 was merged as `36f1f21` with
main checks passed but its runtime still old; Milepost PR #637 at `ec8` had been
reviewed with merge/release pending. This is an attributed report, not a live
release monitor or an assertion about the laptop's installed version.

The current starting next step for MP-PRE-005 now calls for the 1.26.11 repair,
both server updates, private installer signing/preparation for delivery, then
Frankie's installation and live testing. Existing saved next-step overrides take
precedence exactly as before; no browser data is rewritten or migrated. The
21:10:33 UTC historical checkpoint, all original requirements and WB history
remain unchanged and separate from this dated update.

Validation for this content-only correction: **11 model/storage checks**, the
production build and **2 affected Chromium flows** passed (old-plan preservation
and file round-trip; current next step, dated update and all historical records).
Other unchanged UX checks retain their earlier passing evidence. Same isolated
Coastline resources and cleanup policy; root remains the sole Site publisher.
