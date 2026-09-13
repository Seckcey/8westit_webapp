# Shared suite UI (w365) — Milepost integration record

## What this is

The one thing every 8 West IT 365 app shares in its chrome: the app drawer (the 3 by 3 squares that
list the suite apps you are licensed for) and the account menu, in the same place in every app, the
right end of the page header, squares then avatar. Each app keeps its own logo, colours, typeface and
layout. The package is **w365** from [`Seckcey/8_west_suite_ui`](https://github.com/Seckcey/8_west_suite_ui);
its placement contract is the package's `docs/DESIGN.md`, its consumer rules `docs/CONSUMING.md`.

Founder direction, 2026-09-12: uniformity of where the account menu and the app drawer are, and
nothing else about the apps' look. (An earlier, broader draft that restyled the whole chrome was
withdrawn the same day.)

Milepost was the first consumer.

## Where the cluster sits in Milepost

In the workspace bar at the top of the content column, at its right end: **Add computer**, then the
squares, then the account menu. The account menu (name, username and role, Suite settings when a
suite session exists, Settings, Sign out) replaces the identity block and the Sign out button that
used to sit at the bottom of the sidebar. The sidebar, the painted logo, the colours and the type are
unchanged.

## How it is delivered

The package is **vendored**, not hot-loaded: `portal/public/assets/w365/` is an exact copy of one
tagged release (`w365.css`, `w365-launcher.js`, `w365-products.json`, `marks/*.png`,
`w365-manifest.json`). Everything is served from Milepost's own origin, so the Content Security
Policy in `portal/lib/bootstrap.php` did not change. `tests/repo/w365_vendored.test.js` pins the
vendored copy to the release (the manifest's sha256, the version, every file's hash); editing a
vendored file in place, a half-synced copy or a stray file fails CI.

The panels take Milepost's colours through hooks mapped in `app.css` (`--w365-surface: var(--surface)`
and so on), so they follow the light, dark and system themes with everything else.

### Bumping the package

```sh
bash tools/w365/sync-suite-ui.sh --tag vX.Y.Z --dest portal/public/assets/w365
```

(or `tools/w365/sync-suite-ui.ps1 -Tag vX.Y.Z -Dest portal/public/assets/w365`). The script downloads
the GitHub Release asset, verifies every file against the manifest, replaces the directory atomically
and prints the manifest sha256. Then update `PINNED_VERSION` and `PINNED_MANIFEST_SHA256` in
`tests/repo/w365_vendored.test.js`, bump `MP_ASSET_VER` in `portal/lib/render.php`, and commit the
three together. Never hand-edit anything under `assets/w365/`.

## What changed in Milepost

- `portal/lib/render.php`: `layout_header()` loads `w365.css` before `app.css`; the workspace bar's
  right end is Add computer, then the shared cluster (`mp_app_drawer()` in the shared markup, and
  the new `mp_account_menu()`); the sidebar's identity block and Sign out button are gone;
  `layout_footer()` loads `w365-launcher.js`. `MP_ASSET_VER` bumped.
- `portal/lib/suite_apps.php`: the product registry is read from the vendored `w365-products.json`
  (generated from 8 West ID's canonical catalog) instead of a hand-copied array that had already
  drifted (it lacked Logbook and pointed Cloudline and Control Panel at retired entry URLs). Marks
  are reduced to bare same-origin file names; non-https entries and malformed keys are dropped; the
  current app is excluded from its own drawer. The three honest states are unchanged. The drawer's
  footer links to the 8 West ID launcher page.
- `app.css` / `experience.css`: the hook mapping is added; the old local drawer styles and the
  sidebar identity styles are removed. Nothing else changes.
- `app.js`: the local drawer script is removed; the shared launcher wires the drawer and the menu.
- `_style-preview.html` mirrors the workspace bar with the cluster.
- Removed: `portal/public/assets/img/brand/products/` (five 1.8 MB PNGs and three unused SVGs); the
  package ships 112px tiles of the same artwork.

## Tests

- `php portal/tests/suite_apps_test.php` — hermetic: entitlement filtering, the three states, the
  registry read from the vendored JSON, current-app exclusion, fail-closed on a missing file.
- `tests/repo/suite_app_drawer.test.js` — the drawer stays entitlement-driven, same-origin and
  presentation-only, inside the shared cluster; pins point at the vendored package files.
- `tests/repo/w365_vendored.test.js` — the vendored copy is the pinned release; the layout loads it
  first and from this origin; the cluster order in the header; no identity in the sidebar; the hooks.
- `tests/repo/mobile_ux.test.js` — unchanged.
- The browser fixtures (`onboarding_tour_browser_test.mjs`, `westy_workflow_browser_test.mjs`,
  `westy_layout_contract_test.mjs`) load `w365.css` alongside `app.css`.

## Production acceptance — 2026-09-13 UTC

Merged as `bb6670ffb44fe4ec9d2b9c03b31bb165b617658a` (PR #478, squash) after pull-request CI `34745778556` and push-to-main CI
`34746135509` passed. Protected release: read-only audit `34746474107` (`AUDIT OK` against
`1e688acc09065f498fa3b5de63bd80c438185379`), deployment `34746530050` (`DEPLOY OK`, backup
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260913T075917Z-bb6670ffb44fe4ec9d2b9c03b31bb165b617658a.gYf3my`),
post-deploy audit `34746580090` (`AUDIT OK`). `migration=none`; no configuration, database, agent or
installer change.

Read-only verification from outside: `/assets/w365/w365.css`, `w365-launcher.js`,
`w365-products.json` and `marks/safeharbor.png` return 200 with the right types; the live
stylesheet's sha256 equals the vendored manifest entry; the live manifest is version 0.2.0; the
registry contains `logbook`; `/login.php` returns 200 and `/index.php` redirects to it. The new
PHP (`mp_app_drawer()` in the shared markup, `mp_account_menu()`) was executed hermetically for all
three drawer states before merge. The signed-in check (the cluster at the right end of the bar, the
five other apps in the drawer, Sign out from the avatar menu, the local-login state) is Frank's.

## Identity release — 2026-09-13 UTC

Frank's signed-in check found the account menu showing the Milepost account name and a letter
mark while the other apps show the 8 West ID picture. PR #489 (merged as `f328e20c6a698e619f6b062eec10f71c81b128b9`) captures the
verified token's `name` and `email` beside the avatar, prefers them in the menu, renders the
picture from `https://id.8westit.com` (the CSP `img-src` now allows exactly that origin, as
Logbook, Cloudline and Control Panel already do; sensitive responses stay self-only and show
initials) and adds `portal/tests/suite_chrome_test.php`, a hermetic suite that executes the
drawer and account-menu functions for every session shape. Protected release: audit `34762877593`,
deployment `34762921089` (backup `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260913T143211Z-f328e20c6a698e619f6b062eec10f71c81b128b9.sWLRxg`), post-deploy audit `34762966346`; `migration=none`. The rule itself is
recorded in the package contract (`docs/DESIGN.md`, "Identity") so every app shows the same person.

## Rollout across the suite

Milepost was the first consumer. On 2026-09-13 the other six 8 West IT 365 apps adopted the same
package version (w365 0.2.0) and were released to production the same day: 8 West ID `06854f8`,
Safeharbor `67ea9e3`, Coastmark `211abca`, Cloudline `4ee7fa6`, Logbook `617167a` and Control Panel
`4656bc2`, each through its own reviewed release path with its own release record (listed in
`NEXT.md`). Waypoint is out of scope by Frank's ruling: it has no 8 West ID integration and is not an
8 West IT 365 app. Milepost's own production status and release evidence live only in
[`MILEPOST_PRODUCT_ROADMAP.md`](MILEPOST_PRODUCT_ROADMAP.md).

One package defect surfaced during the rollout and is queued for w365 0.2.1: the cluster's button
reset (`.w365-cluster button`, specificity 0-1-1) outranks `.w365-menu-item` (0-1-0), so a `<button>`
menu item renders without padding. Milepost's menu items are links and are unaffected; the apps with
button items carry a one-line consumer rule until the package fix is re-vendored everywhere.
