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

## 2. Resizable sidebar — DONE (UX sweep 2026-07-21)

Drag-to-resize the main navigation sidebar, with the chosen width persisted (localStorage) and a
double-click-to-reset affordance. Touches `app.css`/`app.js` (vanilla JS, no build step) → bump
`MP_ASSET_VER`. Keep the existing mobile behavior intact (the mobile-UX guard pins it).

- **Shipped:** `.mp-side-resize` drag handle (app.js creates it only when a topbar exists; desktop
  ≥781px only), width persisted as `mp-sidebar-w` (clamped 180–420px) via the `--mp-sidebar-w` CSS
  variable, double-click/Home resets, ArrowLeft/ArrowRight keyboard resize. Mobile layout untouched
  (handle is `display:none` ≤780px); mobile-UX guard green.

## 3. Script library view menu (explorer-style views) — DONE (UX sweep 2026-07-21; sortable columns limited to existing data)

(Added 2026-07-21, after the first real catalog import.) The script library's single list view is
limiting. Add a Windows-Explorer-style view menu: at minimum **list / details (sortable columns:
name, category prefix, language, risk, review-required, version, last run) / compact grid**, with
the chosen view persisted (localStorage). Applies to the library list on the Automatic Fixes hub
and the Script Catalog page. Vanilla JS + `app.css` → bump `MP_ASSET_VER`; keep the mobile-UX
guard's responsive requirements intact.

- **Shipped:** List / Details / Grid view menu on both pages (persisted as `mp-lib-view`,
  shared), with click/keyboard-sortable columns on the Automatic Fixes library table
  (`data-sortable` in app.js; datetime columns sort by a `data-sortval` UTC key).
- **Deliberately not done:** the wished-for details columns *category prefix, risk,
  review-required, last run* don't exist on the `scripts` table today — adding them is a data
  change (schema/derivation), not a view change, so the details view sorts the columns the page
  already has (name, type, description, version, times run, updated). Revisit if those fields land.

## 4. Modernize the AI model dropdowns — DONE (UX sweep 2026-07-21)

(Added 2026-07-21, after the multi-provider AI assistant went live.) The Provider → Model → Effort
selects on the Automation Assistant page (`portal/public/automation_assistant.php`, the `#ai-picker`
row) are bare native `<select>` elements — functional but visually dated. Restyle them to match the
Milepost design language: clean, modern controls (consistent height/padding/focus states, a proper
custom-styled select or a lightweight accessible dropdown), sensible widths, and a tidy inline layout
that also reads well on mobile. Keep the cascading behavior and the values unchanged — this is styling
only. Touches `app.css` (and possibly a small `app.js` enhancement) → bump `MP_ASSET_VER`; keep the
mobile-UX guard green.

- **Shipped:** custom-styled `#ai-picker` selects in `app.css` only (appearance:none + inline-SVG
  chevron with light/dark variants, consistent height/weight/hover, sensible per-select widths,
  full-width stacking ≤780px). Markup, values, and the cascading JS are unchanged.

## 5. Outbound email / SMTP setup (functional — prerequisite for #6 and alert emails) — DONE 2026-07-22: VERIFIED WORKING in production via Microsoft Graph

(Added 2026-07-21.) The portal has a hand-rolled mailer but production has no working outbound email
configured, so it can't send anything. Stand up SMTP delivery (server-side `config.php` SMTP settings —
host/port/TLS/auth/from — plus a small send/verify path) so the portal can send mail. This unblocks the
password-reset flow (#6) **and** the alert-email lifecycle that was deferred at v1.0 (issues #96/#97,
in-app alerts shipped, email deferred). Not UI styling — it's mail infrastructure + a bit of config;
keys/creds stay server-side in gitignored `config.php`.

- **Shipped (2026-07-21):** the hand-rolled SMTP mailer (`portal/lib/mailer.php`: STARTTLS/SSL +
  AUTH LOGIN) already covered the transport; this slice added the missing **verify path** — the
  admin-only `portal/public/email_test.php` page (non-secret config summary + send one test email
  through the same `mailer_send()` path the alert dispatcher uses; CSRF, PRG, audited; inventoried
  in `CONTROL_PLANE_API_V1.md`) — plus the Microsoft 365 recipe in `config.sample.php`.
- **Founder decision (Frankie, 2026-07-21):** deliver via the Microsoft 365 mailbox
  `missioncontrol@8westit.com` (Exchange Online Plan 1) using basic-auth SMTP client submission
  (`smtp.office365.com:587`, STARTTLS). Verified against Microsoft's 2026-01-27 timeline update:
  basic-auth SMTP works unchanged through Dec 2026, then default-off (tenant re-enablable);
  **follow-up:** migrate to OAuth (XOAUTH2 or Graph sendMail) before Microsoft's final removal.
  (The mailbox name is coincidental — plain M365 mailbox; no Mission Control system involvement.)
- **Remaining (founder-executed, production):** add the `alerts.smtp` block + password and the
  `from`/`email_to` values to production `config.php`, confirm "Authenticated SMTP" is enabled on
  the mailbox, then verify from `/email_test.php`.
- **2026-07-22 course change — Graph API delivery (OAuth app-only) added and PREFERRED.** Basic-auth
  SMTP was configured and tested against the live tenant and failed at the identity layer:
  `535 5.7.139 … user is locked by your organization's security defaults policy` — Entra security
  defaults block ALL password sign-ins (per-mailbox "Authenticated SMTP" and the tenant SMTP-AUTH
  setting were both correctly enabled and are not sufficient; app passwords do not exist under
  security defaults). Rather than weaken tenant security, `mailer_send()` gained a Microsoft Graph
  `/sendMail` transport (client-credentials token; `alerts.graph{tenant_id,client_id,client_secret,
  sender}`; wins over `smtp` when fully configured; SMTP kept as the provider-agnostic fallback).
  This also retires the Dec-2026 basic-auth cliff for Milepost. The original founder steps used an Entra
  app registration (`Mail.Send` application permission + admin consent + client secret), the staged
  `set-graph-config.sh`, and `/email_test.php`; the mailbox password still needed rotation (its old value
  was exposed base64-encoded in a debugging transcript on 2026-07-21; with Graph, no mailbox
  password is stored in config at all). That tenant-wide permission model was superseded on 2026-08-16
  by the exact-mailbox Exchange Online Application RBAC setup recorded below.
- **VERIFIED WORKING 2026-07-22:** round-18 (`b65eeb3…`, deploy `29884567878`) live; founder ran the
  staged `set-graph-config.sh` (an initial paste of the client-secret *ID* instead of its *value*
  produced `AADSTS7000215` and was fixed with a fresh secret) and the `/email_test.php` send
  succeeded via Graph. Outbound email was operational. The old mailbox credential is no longer used by
  Milepost and should remain rotated; the separate alert-email lifecycle decision remained independent.
  #6 (forgot password) was unblocked.
- **2026-08-16 least-privilege production replacement:** created the dedicated single-tenant Entra app
  `Milepost Transactional Email - Production` and REST-capable shared mailbox `milepost@8westit.com`.
  Exchange Online Application RBAC grants only `Application Mail.Send` through an exact-mailbox recipient
  scope; the app has no configured Entra API permissions. A positive Graph canary sent as Milepost,
  while the same app was denied with HTTP 403 when attempting a second valid shared mailbox. Production
  `alerts.graph` and `alerts.from` now use the dedicated app/mailbox, and the admin-only `/email_test.php`
  accepted a message through the same `mailer_send()` path used by alert dispatch. Exchange message trace
  reported that exact `Milepost test email` as `Delivered` at 03:52 on 2026-08-16. The client secret uses a
  180-day lifetime and must be replaced before 2027-02-12; no secret value is stored in this repository.

## 6. "Forgot password" on the sign-in page (functional — depends on #5) — DONE 2026-07-22: VERIFIED WORKING in production (migration applied, end-to-end reset tested)

(Added 2026-07-21.) The login page has no self-service password reset. Add a "Forgot password?" link →
enter email → emailed a single-use, expiring reset token → set a new password. Requires working SMTP
(#5). Security must match the existing auth model: tokens hashed at rest, short expiry, single-use,
rate-limited, no account-existence disclosure, CSRF-protected, and audited — same rigor as the rest of
`lib/auth.php`. Reset is for the single-tenant 8 West staff accounts only.

- **Shipped (2026-07-22):** `portal/public/password_reset.php` (public-special, inventoried) with a
  "Forgot password?" link on the sign-in page, plus per-user email management on the Users page.
  Design: **stateless single-use tokens** — the emailed link carries `uid.expiry.HMAC(app_secret,
  uid|expiry|current password_hash)`, so nothing is stored, tokens are "hashed at rest" by
  construction, expiry is 30 min, and ANY password change instantly voids all outstanding links
  (single-use without a token table). No account-existence disclosure (identical generic response
  always), coarse global rate cap (5/15 min via the audit log), CSRF-protected, audited (outcomes
  only). Delivery uses the #5 Graph mailer.
- **Remaining (founder-executed):** apply the one-column migration
  `portal/db/migrations/2026-07-22_user_email.sql` via the staged fail-closed script
  (`ops-staging/apply-user-email-migration.sh` — users-table backup first, idempotent, additive
  only; precedent: the founder-executed 2026-07-04 migration), then set each staff account's email
  on the Users page and test the flow. Until then the endpoint is inert (generic response, no email
  ever sent) and the Users page hides all email UI.
- **VERIFIED WORKING 2026-07-22:** round-19 (`fef19db…`, deploy `29886689009`) live; the founder
  applied the `users.email` migration via the staged script (users-table backup taken), set the
  staff email on the Users page, and completed a full reset from the emailed link on the first try.

## 7. Sticky action buttons (portal-wide sweep)

Primary action buttons (Import / Save / Update) should stay visible — sticky at the bottom of the
viewport — on any page where the user ticks/edits things in a long list and would otherwise scroll
back down to submit.

- **Done 2026-07-21:** the Script Catalog import bar (`portal/public/script_catalog.php`) is sticky.
- **Done (UX sweep 2026-07-21):** shared `.mp-sticky-actions` class added to `app.css`; the Script
  Catalog import bar converted from inline styles to it; applied to the three Automatic Fixes hub
  editors' action rows (`automation.php` script / schedule / automatic-fix forms) and the Policies
  "Save policy" submit (`policies.php`).
- **Reviewed, no change needed:** device-group membership and user management submit per-row
  (each row's Save sits beside its own inputs), so a page-bottom sticky bar doesn't apply there.

## 8. Approval flow: say the ORDER, link the subject

(Added 2026-07-28, from the founder's first real approval-gate exercise.) The version-bound approval
gate works exactly as designed, but the UI never tells the operator the required order: **approve the
exact revision on the Approvals page FIRST, then the On toggle will accept.** Instead the operator
discovers it by tripping the refusal banner ("This item's current revision is not production-approved…"),
which names no subject and links nowhere. Also easy to miss: a schedule needs BOTH its own approval AND
its referenced script's approval — two separate rows on the Approvals page.

- The refusal flash should deep-link to the exact subject row on `automation_approvals.php`
  (schedule #N / script #M), not just name the page.
- Each unapproved row in the Automatic Fixes lists (scripts / scheduled tasks / event fixes) should
  carry an inline "Approve" shortcut to its Approvals row.
- Consider one combined "Approve & enable" affordance for schedules (still two recorded decisions,
  still version-bound — the gate's semantics don't move an inch; only the clicks do).
- The readiness panel should name the specific unapproved items, not only the counts.

## 9. Plain-language pass on the heavy-governance pages

(Added 2026-07-28, verbatim founder friction: "We need a MASSIVE UX and UI sweep soon — using this is
gonna be impossible to anyone reading it.") The Phase 4A panels on Automatic Fixes (readiness panel,
master-switch explainers, approval explainer) are legally precise but read like a contract. During
controlled rollout that precision mattered; for daily operation it's a wall.

- Rewrite operator-facing copy in plain language: short sentences, one idea per line, the actual
  consequence first ("nothing runs until you approve it — here's where") and the governance rationale
  collapsed behind a "why?" disclosure.
- Apply to: Automatic Fixes hub panels first, then the same pass on Approvals, Safety review, and
  Policies. Copy only — no behavior, no guard-visible strings that tests pin (check the repo guards
  before touching exact phrases).


## 10. Alert badge should clear the moment an operator resolves — not on the next refresh

(Added 2026-08-05, founder friction observed live during the 6.1b b4 re-drill: *"The alerts number in
the left sidebar needs to go away right when a user resolves. Right now it doesn't update until you
refresh."*)

Resolving an alert updates the server immediately, but the sidebar's open-alert count is rendered
server-side once per page load (`alerts_open_count()` via the shared layout), so the badge keeps
showing the old number until the operator navigates or refreshes. During an incident that is exactly
the wrong signal: the operator has just handled the thing and the UI still says it is outstanding.

- Update the badge client-side as soon as the resolve/ack action succeeds — the action endpoints
  already return JSON, so the count can ride the response (or be re-read from a small existing JSON
  read endpoint) and the nav badge re-rendered with `textContent`. Remove/hide the badge at zero.
- Apply to every path that changes the count: resolve **and** acknowledge, from the Alerts page, the
  NOC board, and the device page.
- Vanilla JS + shared layout only; build the DOM with `textContent`/`createElement` (never
  `innerHTML` on server strings) and bump `MP_ASSET_VER`.
- Presentation only: no change to who may resolve, to the server-side permission checks, or to the
  alert state machine. In particular this must **not** touch the human-resolve-only rule for
  ransomware-canary alerts (`alert_human_resolve_only()`, Phase 6.1b b4 F3) — the badge is a
  display of state, never a way to change it.

## 11. Collect endpoint power state (AC vs battery) — sensing only

**Why this exists.** The F6 battery drill (2026-08-06) proved that agent self-update now completes
while a laptop is on battery — but Milepost **cannot verify its own precondition**. There is no
battery or AC-power signal anywhere in the agent's telemetry, so "the laptop was on battery" rests
entirely on the operator having physically unplugged it. For a fix whose entire subject is battery
behaviour, that is a real blind spot: the drill is founder-witnessed rather than self-evidencing,
and it cannot be re-run unattended or regression-tested.

**Shape (sensing only, no execution surface).** A sampled signal on the 6.1a template — power source
(AC / battery), and optionally battery percentage — behind a policy key, DEFAULT OFF by omission,
with the usual honest-blank rule: a desktop with no battery **omits** the sample rather than
reporting a fabricated "on AC".

**What it would unlock.** The battery drill becomes self-evidencing; a future "update stalled on
battery" regression is detectable from telemetry alone rather than by recreating the conditions by
hand; and it is a genuine operational signal in its own right (a laptop running flat during a long
job is worth seeing).

**Not in scope:** any power *action* (sleep, hibernate, wake). This is a sensor, not a control.

## 12. LAN push-deploy: enable and drill it (founder request 2026-08-06)

**Founder's words:** *"We need to get the local LAN scan and deploy to compatible endpoints working.
We got the scanner down but we need to be able to propagate our agent across a trusted LAN. We can do
that later though. Just don't forget about it."*

**It is not unbuilt — it is built and switched OFF.** Measured in production 2026-08-06:

| Piece | State |
|---|---|
| `lan_discovery` | **ON**, `scan_interval_hours: 6` — this is the "scanner" that works |
| `lan_deploy` | **`enabled: false`** — the push half, dark since it shipped |
| Portal code | `lib/lan_deploy.php`, `public/network.php`, `public/installer_patched.php`, `api/jobs.php` claim path |
| Agent code | `LanDeployer.cs` (shipped in agent 1.8.0) |
| Tests | `portal/tests/lan_deploy_test.php` |

So the work is **not** "write LAN deploy". It is: rule on the switch, enable it, and drill it on a
real LAN — the same built-but-never-switched-on pattern that criterion C2 of
`PHASE_6_COMPLETION_BOUNDARY.md` exists to catch.

### The blocker nobody should trip over later

**LAN push-deploy installs the agent on endpoints that do not have it. That is widening the install
base, which is exactly what the Authenticode wider-rollout gate governs** — and that gate is
**CLOSED** (`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`; `CLAUDE.md` states existing
dogfood/canary endpoints are the only permitted install base, and that widening needs a separate
explicit founder decision).

Turning on `lan_deploy` without that ruling would route around the gate rather than pass through it.
**So the order is: founder rules on wider rollout → then enable `lan_deploy` → then drill it.** Not
the other way round.

### What a drill has to prove (none of it exercised yet)

1. Discovery finds a real candidate endpoint on a trusted LAN and names it honestly (no fabricated
   "compatible" claim for a machine it only guessed at).
2. The deploy credential path works unattended AND cannot cross a client boundary — the design keeps
   `secret_enc` under `app_secret`-derived AES-256-GCM, decrypted in exactly one place, with a
   client-match check at claim time. That check has never been exercised against a real second client.
3. A pushed install produces a correctly enrolled agent that appears in the portal, with the signed
   MSI delivered through the Phase 1D immutable path (a byte-patched installer would break the
   signature).
4. A refusal path: an endpoint that should NOT receive the agent is refused, visibly.

### Manual installs remain the supported path meanwhile

The founder is on the RPM site 2026-08-07 and will reinstall agents by hand. That is the existing,
approved install route and needs none of the above. It also incidentally resolves the C2 finding that
no customer machine can run Phase 6 sensors (all are below the 1.12.0 minimum) — a hand-install of
1.15.0 makes RPM-001 eligible.

## 13. The policy form has three sharp edges that bit the founder three times in one sitting

Found 2026-08-06 while enabling the 6.2b USB sensor. None of these is exotic — the founder hit all
three inside a few minutes, on a form he has used before. Each is a case of the page holding the
information needed to prevent the mistake and not showing it.

**(a) Selecting an existing policy pre-fills nothing, but saving overwrites everything.**
Choosing a policy in "Existing policy to update" leaves Name and Description blank. Saving then
writes those blanks over the stored values (`policies.php` UPDATE sets `name`, `description` and
`doc_json`). So a routine settings edit silently renames the policy and erases its description
unless the operator happens to retype both exactly — including an em dash in
`Ransomware canary — 8 West endpoints`, which cannot be typed on a normal keyboard.
*Fix:* pre-fill Name and Description from the selected policy.

**(b) The JSON box replaces the ENTIRE authorable set — omissions delete settings.**
The save drops every authorable key from the stored document and overlays only what was typed
(`foreach (policy_admin_authorable_keys() as $ak) unset($curDoc[$ak]);` then `array_merge`). So
typing just the setting you want to add **removes the ones you left out**. In this instance, adding
`sensor_usb_storage` alone would have **switched off the live ransomware canary on both dogfood
devices** — a security sensor, disabled by an edit that looks additive. The read-modify-write is
correct and deliberate for server-only keys (thresholds, patch rings); the gap is that nothing tells
the operator the authorable half is wholesale replacement.
*Fix:* pre-fill the box with the policy's current authorable document, so an edit starts from what
is there instead of from empty.

**(c) The help text documents neither `sensor_usb_storage` nor the interval bounds.**
The grey "Authorable settings:" paragraph lists `sensor_av_posture` and `sensor_rw_canary` but not
`sensor_usb_storage`, which shipped the same day — while the page states "Unknown settings are
refused", so an operator would reasonably conclude USB is unsupported. Nor does it give the accepted
range; the founder was told to use `interval_minutes: 1` and the validator refused it with
"must be a whole number between 5 and 1440". **Undiscoverable is indistinguishable from unbuilt.**
*Fix:* add `sensor_usb_storage` to that paragraph with its bounds, and state the accepted range for
every interval it documents.

**Severity:** (b) is the serious one — it can silently disable a live security sensor. (a) is data
loss on a policy record. (c) is discoverability. All three are presentation-layer fixes; none needs a
schema or validator change, and the strict server-side validation stays exactly as it is.

## 14. App-drawer logos need light/dark variants (founder note 2026-08-07)

The drawer tiles render each product's real logo, self-hosted. But a single artwork file cannot suit
both themes: a logo drawn for a light background disappears (or halos) on the dark theme, and vice
versa. The current mitigation is a white tile behind every logo, which keeps them legible but looks
like a patch — white squares on a dark sidebar.

**Founder's words:** *"They should use dark background logos for dark backgrounds and light
background logos for light background environments."* Recorded as a real point, deprioritised by him
in the same breath ("but whatever") — so it is a backlog item, not a defect.

**Shape of the fix:** carry two filenames per registry entry (e.g. `logo_light` / `logo_dark`) and
pick with the theme already on `<html data-theme>`, or use a `<picture>` with a
`prefers-color-scheme` source. Either way the assets must be **self-hosted** — the CSP is
`img-src 'self'`, and the guard pins same-origin logos.

**Blocked on artwork, not code.** 8 West ID ships one mark per product; someone has to produce the
second variant (or a mono/knockout version that works on both). Until then the white tile stands.

## 15. Serve the suite avatar from THIS origin, so it can actually display

**Why the avatar is a letter today.** 8 West ID serves avatars from `https://id.8westit.com/uploads/
avatars/<n>.png`. Milepost's CSP is `img-src 'self' data:`, so the browser **refuses to load it** — the
topbar rendered a broken-image box, which is worse than the letter mark it replaced. The renderer now
requires the avatar URL to be same-origin and falls back to the letter otherwise; correct and honest,
but it means the photo never shows.

**Two ways to fix it, and the first one is wrong:**

1. ~~Add `id.8westit.com` to `img-src`.~~ Weakens the CSP for every page, and hands another host a
   request on every page load. Rejected.
2. **Serve it from Milepost.** A session-authed endpoint fetches the avatar for the CURRENT user's
   suite subject **server-side** (server-to-server, not CSP-bound), caches it on disk, and serves it
   same-origin. The renderer's existing same-origin check then passes unchanged.

**Design notes for whoever builds it:**
- **Resize it.** The founder's avatar is **1,062,889 bytes** — over 1 MB for a 26-pixel circle. Cache
  a small square (64px is ample); never proxy the original.
- **Key the cache on the suite subject**, not the username, matching how the renderer decides whose
  avatar it is.
- **Fetch only from the configured 8 West ID issuer** — never a URL taken from a claim verbatim, or
  the portal becomes a request forwarder for whatever a token says.
- **Fail to the letter mark**, never to a broken image: a fetch failure, a non-image response, or an
  oversized body must all degrade to the existing fallback.
- This adds an **outbound HTTP path** to the portal. That is not unprecedented (AI providers, Graph
  mail) but it deserves its own review rather than being slipped in with a UI tweak.

**Related:** backlog 14 (light/dark product logos) has the same shape — self-host, do not weaken the
CSP.

## 16. Automatic Fixes — plain-language controls and truthful status

This is the current evidence and acceptance detail for items 8 and 9, not a
separate duplicate work assignment.

During the November 5 weekly-maintenance activation, Frankie reported that the
page was hard to understand and dominated by AI language. Signed-in inspection
confirmed that maintenance was buried among script, approval and schedule
controls, similar cleanup names obscured their different scopes, and generic
"on but unverified" text conflicted with the individual approved schedule.
Implementation phase labels and configuration keys also appeared in the primary
operator flow. This records a follow-up; no redesign has shipped.

- Put the task, affected computers, schedule and current state together. Distinguish
  scheduled maintenance from fixes triggered by an alert, using ordinary language.
- Clearly distinguish a device-only cleanup rule from a tenant-wide weekly
  schedule, including where and when each will run.
- Show one consistent state with the reason and next useful action. An enabled
  schedule, a queued run and a completed result must remain distinguishable.
- Keep configuration keys, fingerprints and implementation phases in a secondary
  technical view. Use clear buttons and concise labels in the normal flow.
- Preserve existing server authority, explicit Stop and user-selected preferences.
  Do not add optional confirmation prompts or a new discretionary execution guard.
- Verify the actual signed-in page on desktop and mobile, keyboard navigation,
  normal save/toggle feedback and fresh server state. Use synthetic fixtures or
  the authorized internal test device for execution; a UI review is not authority
  to send a client-PC command.
