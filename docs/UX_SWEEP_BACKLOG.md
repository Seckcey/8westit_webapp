# UI / UX Sweep Backlog

Founder-requested items (Frankie, 2026-07-21) for the next UI & User Experience sweep. Recorded here
so they survive between sprints; each becomes its own bounded slice with normal review. **Recording an
item here activates nothing and approves nothing.**

## 1. Trusted device / browser — persistent login

Users on a trusted computer should not have to log in every time they open the dashboard.

- This is an **authentication-surface change**, so it gets a real design, not a quick cookie:
  long-lived rotating remember-me tokens (`selector:validator`, hashed validator server-side,
  per-device rows, revocation UI, absolute lifetime cap, re-auth for sensitive actions), never
  "session that lasts forever."
- Needs a small schema addition (device-token table) → protected-migration path.
- Security review + Mary/Frankie sign-off required before it ships.

## 2. Resizable sidebar

Drag-to-resize the main navigation sidebar, with the chosen width persisted (localStorage) and a
double-click-to-reset affordance. Touches `app.css`/`app.js` (vanilla JS, no build step) → bump
`MP_ASSET_VER`. Keep the existing mobile behavior intact (the mobile-UX guard pins it).

## 3. Script library view menu (explorer-style views)

(Added 2026-07-21, after the first real catalog import.) The script library's single list view is
limiting. Add a Windows-Explorer-style view menu: at minimum **list / details (sortable columns:
name, category prefix, language, risk, review-required, version, last run) / compact grid**, with
the chosen view persisted (localStorage). Applies to the library list on the Automatic Fixes hub
and the Script Catalog page. Vanilla JS + `app.css` → bump `MP_ASSET_VER`; keep the mobile-UX
guard's responsive requirements intact.

## 4. Modernize the AI model dropdowns

(Added 2026-07-21, after the multi-provider AI assistant went live.) The Provider → Model → Effort
selects on the Automation Assistant page (`portal/public/automation_assistant.php`, the `#ai-picker`
row) are bare native `<select>` elements — functional but visually dated. Restyle them to match the
Milepost design language: clean, modern controls (consistent height/padding/focus states, a proper
custom-styled select or a lightweight accessible dropdown), sensible widths, and a tidy inline layout
that also reads well on mobile. Keep the cascading behavior and the values unchanged — this is styling
only. Touches `app.css` (and possibly a small `app.js` enhancement) → bump `MP_ASSET_VER`; keep the
mobile-UX guard green.

## 5. Sticky action buttons (portal-wide sweep)

Primary action buttons (Import / Save / Update) should stay visible — sticky at the bottom of the
viewport — on any page where the user ticks/edits things in a long list and would otherwise scroll
back down to submit.

- **Done 2026-07-21:** the Script Catalog import bar (`portal/public/script_catalog.php`) is sticky.
- **To sweep:** the Automatic Fixes hub editors (`automation.php`), Policies (`policies.php`),
  device-group membership, user management, and any other long-form page with a bottom submit.
  Prefer one shared `.mp-sticky-actions` class in `app.css` (with `MP_ASSET_VER` bump) over
  per-page inline styles once the pattern repeats.
