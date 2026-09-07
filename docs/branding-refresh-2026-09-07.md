# Milepost branding refresh

Frankie requested coordinated branding across the other 8 West IT 365 apps,
then specified the earlier cursive headline style and a fancier suite endorsement.

## Artwork

The production PNGs are in `portal/public/assets/brand/`:

- `milepost-logo-horizontal-20260907.png`: horizontal app/header artwork.
- `milepost-logo-square-20260907.png`: square app artwork, also used by 8 West ID.

The built-in image generation tool created both assets. The typography reference
was the connected West script in the original 8 West horizontal artwork.
The images use a midnight navy background, ivory script with blue edging,
turquoise technology details, an amber sun and the WEST/8 highway shield.
The subtitle reads exactly **8 West IT 365**, with gold numerals and ornament.
These are opaque raster assets; retain their proportions and navy frame.
The previous assets remain available. Browser favicon designs are separate.

## Final image prompts

Horizontal: Preserve the application's new emblem, colors, WEST/8 shield,
navy background and horizontal layout. Replace the headline with bold,
forward-slanting connected cursive brush script, ivory face, dimensional blue
edging and a graceful underline swash, matching the earlier West lettering.
Use the exact product name. Below it place "8 West IT 365" in elegant italic
ivory and gold lettering with 365 gold and delicate balanced gold flourishes.
Keep all lettering legible within safe margins. No extra imagery or wording.

Square: Preserve the matching square emblem and stacked arrangement. Apply
the horizontal version's exact cursive headline and decorative endorsement.
Rebalance lettering only as needed for the square; keep the emblem prominent,
with no overlap between the emblem, headline and endorsement.

## Application integration

The artwork replaces product branding in the existing application layouts.
Responsive CSS preserves image proportions and trims only outer navy space
where a short header requires it. Accessible image/link names identify the app.
No product permissions, customer records or workflow behavior change.
Production acceptance follows below.

## Production acceptance — 2026-09-07 UTC

Frankie's suite branding and cursive typography requests authorized this release.
PRs #462, #463 and #464 shipped the artwork, responsive drawer fit and CDN/browser
cache version. Final application commit: `ce25e36c011d4f404171e1dc3f05122f34c73960`.
Exact-main CI `34091798962` and protected deployment `34091974124` passed.
Read-only post-deploy audit `34092158514` passed against the same exact commit.
The canonical receiver state marker matches that commit. Every deployment used
`migration=none`; production configuration, data and agents were not changed.

Protected receiver backup:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260907T064214Z-ce25e36c011d4f404171e1dc3f05122f34c73960.2CppXb`.
Earlier successful branding deployments `34090090533` and `34091191726`
remain historical recovery points.

The ID tile opened signed-in Home. At 1280 x 800 and 390 x 844, the horizontal
wordmark fit without stretching. Opening the suite drawer displayed all five
56px square images with readable names and no page overflow. Acceptance found
an inherited automatic-width phone drawer and CDN-cached CSS; both were fixed.
Final QA used normal caching and confirmed `experience.css?v=20260907a`.
The drawer stayed within the phone viewport with 16px side margins. Public PNG
responses matched the committed files byte for byte. The existing 28 PHP suite
policy checks and 21 focused drawer/mobile checks passed, followed by full
applicable CI. Browser extension asynchronous-listener messages were observed;
there was no associated application error or broken state.

The refresh keeps product entitlements and links intact. It makes no statement
about the status of unrelated business or remote-agent workflows.
