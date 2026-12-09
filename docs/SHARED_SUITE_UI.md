# Shared suite UI (w365) in Milepost

The app drawer (the 3 by 3 squares) and the account menu that every 8 West IT 365 app shows at the
right end of its header. The package is **w365** from
[`Seckcey/8_west_suite_ui`](https://github.com/Seckcey/8_west_suite_ui); its placement contract is
the package's `docs/DESIGN.md`, its consumer rules `docs/CONSUMING.md`. Each app keeps its own logo,
colours, typeface and layout.

## Where it sits

In the workspace bar at the top of the content column, at its right end: **Add computer**, then the
squares, then the account menu (name, username and role, one issuer-aware personal settings entry, eligible workspace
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

`tools/w365/w365.lock.json` is the provenance record for the vendored package.

1. Set the lock from the reviewed release. Record the tag, reviewed commit, zip name, byte count,
   zip SHA-256 and manifest SHA-256. Put the same values in **Current package release** below.
2. Run the sync script with the locked tag in place of `vX.Y.Z`.

   ```sh
   bash tools/w365/sync-suite-ui.sh --tag vX.Y.Z --dest portal/public/assets/w365
   ```

   In PowerShell, run `tools/w365/sync-suite-ui.ps1 -Tag vX.Y.Z -Dest portal/public/assets/w365`.
3. Run `node tools/w365/verify-suite-ui-release.mjs --remote`. It checks the vendored files,
   the commit behind the tag, the published zip and the manifest inside it. Continue only if it passes.
4. Bump `MP_ASSET_VER` in `portal/lib/asset_version.php` so browsers fetch the new files.
   Commit the lock, the vendored files, this guide and the version bump together.

CI checks the lock against the vendored files offline. The person doing the sync runs the remote check.
Use `--from` only to try an unreleased build locally. Never merge a `--from` build.
Never hand-edit files under `portal/public/assets/w365/`.

## Tests

- `php portal/tests/suite_apps_test.php`: entitlement filtering, the three drawer states, the
  registry read from the vendored JSON, current-app exclusion, fail-closed on a missing file.
- `php portal/tests/suite_chrome_test.php`: the drawer and account menu for every session shape.
- `tests/repo/suite_app_drawer.test.js`: the drawer stays entitlement-driven, same-origin and inside
  the shared cluster.

## Current package release

Vendored from the published `v0.5.1` release, reviewed source
`7b5600ddd41a03ae78fe0845b6bc2c348016222e`, using the supported sync script.
The official `w365-v0.5.1.zip` is 161,410 bytes, SHA-256
`c9d97ed74f6ed02ad1b15e85589317d53c8fcafda86c9d83ed1db4c9eb392b26`.
All 10 payload files match the manifest; manifest SHA-256 is
`6e53239e4b4973a7adc0385724b8f3ccc02c88adf3eaa2772907bce129dd74cf`.
That sync set `MP_ASSET_VER` to `20261105-launcher-v051` to refresh browser assets. Later changes have
bumped it again; the current value is in `portal/lib/asset_version.php`.

The display registry omits retired Logbook and Cloudline tiles, including when an
older token still carries their durable keys. It retains Central, Milepost,
Safeharbor, Coastmark and Coastline Control Panel (short label **Control Panel**),
with their existing keys, launch destinations and marks. Milepost still excludes
itself from its own drawer and shows only the viewer's entitled apps. Package
marks, including retired marks, remain byte-for-byte release assets. This consumer
sync changes no product grants, identity policy, login/denied/restore/revocation
or onboarding behavior. Top-right placement and the account-menu contract below
are preserved. Source vendoring is not evidence of production publication.

An admitted ID session's account-menu Settings points to ID `/settings.php`;
local recovery keeps `account.php`, labeled My preferences.
Host-rendered Personal, Workspaces and Platform groups use the package's optional
group/label/hint hooks. Only an exact current destination gets `aria-current="page"`.
The package provides bordered 44px menu items and keyboard focus; no navigation
permissions or identity discovery are added. Existing account/Westy links remain usable.
Milepost's current staff role renders its guarded Needs attention/MSP settings
links; only the house admin receives Platform operations. ID's Settings hub owns
Client Admin discovery through its Organization and Clients and company sections;
there is no separate host Client Admin shortcut. Local settings entries remain
until equivalent authorized discovery is available. The host does not use ID
panel hints to grant Milepost authority. See [settings access](settings-access.md)
for storage, roles, remaining panels and ID-first release requirements.
