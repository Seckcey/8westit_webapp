# Shared Westy layout — Milepost integration and release record

## Status

**LIVE 2026-08-12.** Milepost production runs accepted SHA
`e72cad03df9656903f3bb7998e8f3d914f7c9685` from PR #320.

- Pull-request CI: `31585338244` — all required jobs green.
- Push-to-main CI: `31585538096` — all required jobs and `ci-gate` green.
- Protected read-only production audit: `31585753803` — success.
- Protected production deployment: `31585818642` — success, `migration=none`.
- Production preimage: `779b23f8bca1588205bdfe1226c903751dcd4fdd`.

No configuration, database, migration, tenant, billing, provisioning, agent, installer, or chat-provider
state changed in this release.

## What is shared

Milepost emits one versioned suite asset:

```html
<script src="https://westy.8westit.com/v1/westy-layout.js" defer></script>
```

That script injects its matching `/v1/westy-layout.css`. Together they own only Westy's browser
presentation behavior:

- drag and remembered position;
- desktop panel resize;
- on-screen direction and edge handling;
- mobile safe inset and near-full-screen sheet;
- the shared browser-layout version stamp.

The stable `/v1/` channel is intentionally updateable by the separately governed
`Seckcey/8_west_westy` repository. A reviewed publication there can update those layout assets for
every participating 8 West IT 365 app after the asset cache expires; Milepost does not need a portal
deployment merely to receive a compatible v1 layout revision.

## What remains Milepost-owned

The shared channel is not a remote application engine. These surfaces remain versioned and deployed
from this repository:

- Westy's authenticated chat endpoint, provider selection, system prompt, rate limit, audit row, and
  permissions;
- all tenant context and product data;
- every product action, approval, form submission, and mutation;
- the deterministic first-endpoint onboarding facts, scenes, state endpoint, Driver.js runtime, and
  four local Westy poses;
- the HTML contract in `portal/lib/westy.php` and local interaction code in
  `portal/public/assets/js/westy.js`.

A future shared-layout revision must stay compatible with that HTML contract. Changes to chat logic,
product actions, data exchange, new origins, or the major `/v1/` contract require a normal Milepost
review and deployment.

## Security boundary

Milepost's Content Security Policy grants `https://westy.8westit.com` to `script-src` and
`style-src` only. The origin is deliberately absent from `default-src`, `connect-src`, `img-src`,
`frame-ancestors`, `base-uri`, and `form-action`.

Consequences:

- shared code cannot widen Milepost's network/API destination through CSP;
- Westy images remain same-origin;
- forms remain same-origin;
- the app cannot be framed by the shared host;
- no shared-provider key or secret is present in the browser.

`tests/repo/westy_chat_bubble.test.js` pins both the exact v1 script tag and the narrow directive set.

## Browser and CI contract

`portal/tests/westy_layout_contract_test.mjs` renders Milepost's real Westy markup and local CSS under
the production CSP, loads the live hosted v1 JavaScript and injected stylesheet, and verifies:

- both shared assets return HTTP 200 and initialize without CSP, console, page, or request failures;
- drag, persistence, navigation restore, resize, open, and close behavior on desktop;
- safe bottom-right inset, on-screen sheet, and disabled desktop resize grip on mobile;
- a semantic version is stamped on the widget.

GitHub runs that contract with pinned Playwright 1.62.0 and Chromium under
`MP_REQUIRE_WESTY_LAYOUT=1`; an unreachable or blocked shared asset fails the required
`Westy browser contracts` job rather than skipping.

## Production verification

After deployment, the protected receiver recorded the exact accepted SHA. Read-only checks then
confirmed:

- `/srv/8west/apps/milepost/deploy-state/current.sha` equals the accepted SHA;
- Apache configuration syntax is valid and the service is active;
- the deployed CSP contains only the intended script/style allowance;
- the deployed Westy renderer emits the exact shared v1 script;
- public Milepost responses contain the new CSP;
- `/v1/westy-layout.js` and `/v1/westy-layout.css` both return HTTP 200 with their correct MIME types.

The available browser profiles were not authenticated to Milepost, so the final owner acceptance is
deliberately simple and credential-free: refresh an authenticated page, open Westy, drag the bubble,
resize the desktop panel, navigate, and confirm the position survives. The same interaction contract
already passed locally and in both exact-head GitHub browser runs.

## Operational checks

When Westy appears fixed in the corner or loses shared behavior:

1. Confirm the page response CSP allows `https://westy.8westit.com` in `script-src` and `style-src`.
2. Confirm both `/v1/` assets return HTTP 200 and correct JavaScript/CSS MIME types.
3. Check the browser console for CSP, request, or initialization errors.
4. Check `#westy-root[data-westy-version]` after initialization.
5. Run `portal/tests/westy_layout_contract_test.mjs` with `MP_REQUIRE_WESTY_LAYOUT=1` before changing
   application code.

Do not fix a shared-host outage by adding broad CSP wildcards, enabling another origin, moving chat
or data APIs to the asset host, or silently falling back to a different major channel.
