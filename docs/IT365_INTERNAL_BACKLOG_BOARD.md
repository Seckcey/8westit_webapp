# Internal four-app backlog board

The standalone board in [`internal/backlog-board`](../internal/backlog-board/) is
a private planning board for Milepost, 8 West ID, Safeharbor and Coastmark. It
does not connect to application APIs, control a computer, assign a worker or
change a release. No portal, native-agent, signing, authentication, database or
production workflow is changed by this addition.

The board is published on [Codex Sites](https://eight-west-suite-backlog.sugarydaisy2.chatgpt.site).
Sites reports deployment success and owner-only access; the former Coastline
preview and Windows tunnel have been stopped. The Site does not depend on either
machine remaining online. Application planning remains browser-local.

## Use the board

- Switch between four app columns and a single list. App navigation includes
  that app's owned items and its linked dependencies. Shared links do not create
  duplicate requests or transfer ownership.
- Search IDs, titles, requested outcomes, owners, next actions, notes and
  dependency IDs. Combine priority, planning status and owner filters. Items
  sort by priority, then stable ID; **Clear filters** retains the selected app.
- Open an item to read the original request, full requirements and relevant
  observed results. Edit its planning status, priority, owner, next action,
  notes and dependencies, then select **Save planning changes**. Cancel, Escape
  and close discard unsaved edits. Save before opening a dependency.
- **New item** creates an explicitly local item for an app. Source items cannot
  be renamed, reassigned to another app, deleted, or replaced through editing
  or importing. A local item's title, app and requested outcome can be edited.
- **Restore this item's source planning** removes that source item's local
  overrides. It does not modify source requirements or observed evidence.
- **Export / Import** downloads planning JSON and validates a selected file
  before replacing local planning. Export existing edits first when retaining
  both versions matters. The saved-data download preserves the exact stored
  text for recovery, even if a stored file is invalid.

Select **Complete (planning)** to manually record finished planning work on a
source item or a locally added item. It persists through reload and JSON transfer
and can be selected in the status filter. No item completes automatically from
deployment, signing or a provider result. **Complete (planning)** and **Ready for
review** are not proof of implementation, deployment or owner acceptance; original
requirements, observed results and the open laptop acceptance record are unchanged.
Editing an owner name is a planning annotation, not a coordination handoff.
Circular, self-referencing and missing dependencies are rejected as invalid
planning data. Local additions can be removed through a reviewed JSON import;
the first preview has no delete control.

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
raw command logs or sensitive customer data in notes or exports. The unchanged
application's historical "preview" and "without an account system" wording
describes its own local-storage model; Sites adds the hosting access boundary.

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
  browser storage was not cleared. Future transfers use Export / Import.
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

The concept uses white surfaces, cool gray canvas `#f6f8fc`, navy `#142448`, blue
`#0868f5`, a system sans-serif family, monospaced source IDs, a 202px navigation
rail, open app lanes and a right-side detail drawer. App colors distinguish
Milepost, ID, Safeharbor and Coastmark. Below 1180px the board uses two columns;
below 540px it uses one. The detail dialog has keyboard focus containment,
Escape/close behavior and focus restoration. Reduced motion is respected.

The generated concept was inspected with `view_image`; no raster assets ship in
the app. Real source priorities replace illustrative concept labels, all thirteen
items are present, the initial board opens without a drawer, and mobile navigation
becomes a horizontal app selector. These are intentional adaptations to the real
source data and usable viewport. All labels and controls are native HTML.

## Optional development preview: run only on the test host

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

## Validation and limits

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
