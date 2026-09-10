# Transparent horizontal branding — September 9, 2026

The active horizontal branding uses Frankie's supplied `milepost-logo-horizontal-transparent-20260909.png`.
The source PNG is copied unchanged, with real alpha transparency and dimensions
1802 x 487. Display rules preserve the complete artwork without cropping.

Source SHA-256: `7c6e6f81a180dba6ad42819e5e63d24a03e732258f018389c09dc4bd704885ef`.

Square app icons, avatars, historical assets and product workflows are unchanged.
Dated asset URLs avoid reuse of the earlier opaque image from browser/CDN caches.
This is a presentation-only release with no database or dependency changes.

## Production acceptance — September 10, 2026 UTC

Frankie requested the supplied transparent horizontal logos across the suite and confirmed implementation with `begin`. The existing safe-release authorization covered deployment to Milepost EC2.

- Live source: `9f97f8d5c982c11b6195c09073086965343efd7b`; [implementation PR](https://github.com/Seckcey/8westit_webapp/pull/473).
- Exact release validation: [successful CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34430676317).

The protected production workflow passed pre-deploy audit 34430863399, deployment 34431327260, and post-deploy audit 34431484514. Migration selection was none. The signed-in homepage retained its five recent endpoints and displayed the new logo at desktop and phone widths.

The public logo returned HTTP 200 and its SHA-256 matched the supplied source PNG above. The rendered logo retained its full artwork with no page-width overflow in the checked desktop and 390px layouts. This verification covers branding and the existing signed-in navigation; it does not certify unrelated product workflows.
