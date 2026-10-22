# Shared suite UI (w365) in Milepost

The app drawer (the 3 by 3 squares) and the account menu that every 8 West IT 365 app shows at the
right end of its header. The package is **w365** from
[`Seckcey/8_west_suite_ui`](https://github.com/Seckcey/8_west_suite_ui); its placement contract is
the package's `docs/DESIGN.md`, its consumer rules `docs/CONSUMING.md`. Each app keeps its own logo,
colours, typeface and layout.

## Where it sits

In the workspace bar at the top of the content column, at its right end: **Add computer**, then the
squares, then the account menu (name, username and role, one issuer-aware My settings entry, eligible workspace
links, and Sign out).

## How it is delivered

`portal/public/assets/w365/` is an exact copy of one tagged release, served from Milepost's own
origin, so the Content Security Policy in `portal/lib/bootstrap.php` does not change. The panels
take Milepost's colours through hooks mapped in `app.css` (`--w365-surface: var(--surface)` and so
on), so they follow the light, dark and system themes.

`portal/lib/suite_apps.php` reads the product registry from the vendored `w365-products.json`
(generated from 8 West ID's catalog). It keeps only https entries with durable keys, reduces marks
to same-origin file names, and leaves the current app out of its own drawer.

## Taking a new package version

```sh
bash tools/w365/sync-suite-ui.sh --tag vX.Y.Z --dest portal/public/assets/w365
```

(or `tools/w365/sync-suite-ui.ps1 -Tag vX.Y.Z -Dest portal/public/assets/w365`). The script
downloads the release, checks every file against its manifest and swaps the folder in one step.
Then bump `MP_ASSET_VER` in `portal/lib/render.php` so browsers fetch the new files, and commit.
Never hand-edit anything under `assets/w365/`.

## Tests

- `php portal/tests/suite_apps_test.php`: entitlement filtering, the three drawer states, the
  registry read from the vendored JSON, current-app exclusion, fail-closed on a missing file.
- `php portal/tests/suite_chrome_test.php`: the drawer and account menu for every session shape.
- `tests/repo/suite_app_drawer.test.js`: the drawer stays entitlement-driven, same-origin and inside
  the shared cluster.

## Current settings release

Vendored from the published `v0.4.0` release, reviewed source
`4b1d7108dcb0a7b053a149e48db142d2fedd180a`. All 10 payload files match
the manifest; manifest SHA-256 is
`8f0e12f0448a04cd01539b59386258dfdb27cd2e515e304ab98e55cec213e3d5`.
`MP_ASSET_VER=20261021-settings-v040` refreshes browser assets.

An admitted ID session's account-menu My settings points to ID `/settings.php`;
local recovery keeps `account.php`. Existing account/Westy links remain usable.
Milepost's current staff role renders its guarded Technician Workspace/MSP Admin
links; only the house admin receives Platform Operations. A validated optional
settings context can display the fixed ID Client Admin destination; it grants no
resource authority. See [settings access](settings-access.md) for storage and roles.
