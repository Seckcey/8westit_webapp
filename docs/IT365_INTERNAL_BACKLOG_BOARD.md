# Internal four-app backlog board

The standalone board in [`internal/backlog-board`](../internal/backlog-board/) is
a private planning preview for Milepost, 8 West ID, Safeharbor and Coastmark. It
does not connect to application APIs, control a computer, assign a worker or
change a release. No portal, native-agent, signing, authentication, database or
production workflow is changed by this addition.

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
backend, account system, live polling, cloud sync, or durable server backup.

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

This is an internal **loopback-only** preview, not an authenticated shared app.
Anyone with access to the local tunnel can read the seeded data; anyone using
the same browser profile can read its saved planning. Do not place credentials,
private clips, raw command logs or sensitive customer data in notes or exports.
Keep the preview off public interfaces. A shared hosted version would need a
separately scoped persistence and access design before publication.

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

## Run only on the test host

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
and retain the returned process ID. A loopback SSH tunnel is the access boundary;
there is no public URL or Cloudflare publication.

### Current preview ownership and cleanup

- Owner: backlog worker `01a11d59-33be-7133-9d4a-05beb899ca7a`.
- Coastline directory: `/srv/8west/tests/backlog-board-01a11d59`.
- Compose project: `it365-backlog-01a11d59`.
- Container: `it365-backlog-01a11d59-preview-1`.
- Local/remote loopback port: `14419`; Windows tunnel PID at creation: `25972`.
- The active preview is deliberately retained for owner review. Temporary test
  containers use `--rm`; no test database or persistent test volume exists.

When owner review is over, stop only this project's container:

```sh
docker compose -f /srv/8west/tests/backlog-board-01a11d59/compose.yaml -p it365-backlog-01a11d59 down
```

Close the task's preview tab. Verify the recorded Windows process is still the
SSH tunnel for this exact loopback mapping before stopping it; PIDs can be reused.
Do not stop unidentified SSH processes, prune shared Docker resources or remove
another task's network, volume, directory or lock. Export browser planning before
clearing site data; stopping the container alone does not clear it.

## Validation and limits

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
| Private preview | Loopback HTTP 200 verified through SSH tunnel |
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
default-branch push, production deployment, signing or laptop operation.
