# Milepost guided experience

Frankie approved implementation on September 4, 2026 after reviewing the light Home and dark Add computer concepts. The primary audience is 8 West IT staff with little IT experience.

PR #453 was merged and deployed with Frankie's approval on September 5, 2026.

## Accepted design

- A midnight navy rail with Home, Needs attention, Clients & computers, Reports, and a collapsed Advanced tools section. Settings and the signed-in account stay easy to find. Existing authorization controls still decide which links and actions are available.
- Bright white or refined midnight surfaces according to the existing central appearance preference. Ocean blue is the primary action color; coral is reserved for problems and destructive actions, amber for caution, and green for confirmed success.
- Home leads with a greeting, a short status summary, current work to review, a real setup to continue, and a compact client table. A bounded coastal highway illustration adds a sense of place without putting artwork behind work or text.
- Add a computer has three steps: choose client, choose system, connect computer. Download and copy are clear actions. Commands and long tokens live in contained technical details. Preparing a link never means a computer has connected.
- Westy offers contextual help using the existing permission and availability boundaries. Secret-bearing setup responses use only local help and assets.

The two approved visual references were generated in Codex: `exec-59146d20-982b-4d3d-8073-02b796695bc4.png` (Home) and `exec-ed5a5227-5ce6-470c-8483-f6138a36c290.png` (Add computer). Their example records and concept labels are not product copy. Production displays the current authenticated, tenant-scoped records.

## Implementation boundary

This is a PHP and vanilla JavaScript presentation redesign, with focused corrections to setup discoverability, content containment, work freshness and issue navigation. It preserves tenant isolation, staff-only access, customer identity provisioning, enrollment delivery, CSRF, remote authorization, switch states, and destructive-action safeguards. It adds no database migrations, endpoint rollout, customer login, or automatic execution.

The existing fleet view remains accessible as Computers under Advanced tools and from Clients & computers. A staff-only Reports index provides access to existing client reports.

## Acceptance

Compare real rendered Home and Add computer screens with the accepted concepts at desktop size and on a narrow phone. Inspect navigation, spacing, typography, color, artwork, panel hierarchy, primary actions and copy. Exercise client selection, system selection, local help, copy, technical details, safe review links and mobile navigation using disposable local fixtures. Run the repository guards and relevant PHP/JavaScript tests. Verify both central themes, compact density, high contrast and reduced motion. Document material limitations and release evidence in the implementation handoff.

## Implemented behavior

- Home uses real scoped reports, the staff member's central time-zone preference, and resumable setup records. Unknown or missing reports never become a healthy status. Reserved reclaimed-device clients remain visible but are excluded from setup suggestions.
- Home's four tiles show online computers, current attention work, computers with updates or a restart waiting in the displayed queue, and clients awaiting their first connection. Attention uses the same reader limit and pre-cap headline as Needs attention; the updates tile matches its filtered rows. Clients to finish opens the complete pending list from Home's existing records. Only administrators can reopen a prepared setup link; technicians continue at that client's Add a computer page. Recently connected keeps the existing remote-access history and role checks.
- Clients has a prominent administrator-only Add client entry, review/edit with preserved inputs, and a direct return to the selected client's computer setup. This creates a client inside the current Milepost organization through the existing managed-customer identity contract; it does not create another Milepost tenant.
- Setup separates client selection, enabled operating systems, and installation instructions. Existing links resume without minting another link. This computer and Another computer have different instructions; technical commands wrap inside their container, and clipboard refusal falls back to selecting visible text.
- Needs attention separates current work from older command failures. A command failure older than seven days belongs to History; unresolved alerts remain current regardless of age. Review actions open relevant information, never launch a remote connection or restart.
- Alerts, Automatic fixes, and Endpoint security lead with relevant status and actions. Provider details and technical explanations are disclosed on demand, while uncertainty, license/coverage limitations, and risk warnings remain visible. Existing action gates remain authoritative.
- Alerts filters the loaded list by priority, client, assignee, and text. Each row offers "I'm on it" while open or "Mark resolved" while being reviewed, when that alert supports manual resolution. Assignment and notification pauses live in the row menu and use the existing single-alert actions. Network incidents still resolve through readings. Rules and quiet hours open from a separate administrator settings button; the list's explanation is at its foot. Computer-name links open the corresponding alert on the computer's Activity tab.
- The Automatic fixes scope picker now safely encodes saved names in its inline JavaScript, including names containing a closing script tag. Displayed names and scope values are unchanged.
- The fleet view retains its live refresh, filters, remote readiness, and controls at `computers.php`. Reports links to the existing scoped report. Onboarding's final computer-list link now opens that fleet view.

## Visual comparison and copy ledger

The implementation's visual comparison used the Codex in-app browser against a disposable local PHP/MySQL installation. The accepted concepts and final browser screenshots were inspected with `view_image` at the concepts' native **1588 × 992** dimensions. Additional inspection covered **1280 × 800** and **390 × 844**. The final desktop references are `home-final.png` and `setup-final.png` in the operator's external Codex visualization directory; these review screenshots and local fixtures are excluded from the deployable tree.

| Comparison point | Accepted concept and implemented evidence | Resolution |
|---|---|---|
| Navigation and hierarchy | Navy 264px rail; four everyday destinations; Advanced tools and Settings below; Add computer in the top bar | Preserved existing permission checks, resize preference, app launcher, and mobile menu. Fixed the app launcher's old full-width rule that overflowed the header. |
| Home composition | Greeting and coast above Start here / Continue setup, followed by the client table and help strip | Adjusted vertical spacing and table density to retain the composition. Real row counts determine page length. |
| Setup composition | Three steps, installation choices and numbered instructions, primary download and secondary copy, status below, Westy beside the main panel | Removed duplicate system-change controls and excess card margins; kept the system chooser beside the selected system when another system is enabled. |
| Typography and controls | Strong readable heading scale, quieter supporting copy, deliberate button and form sizing | Inspected computed font family and sizes; retained the suite system-font stack so secret-bearing pages need no third-party font. |
| Palette and artwork | White Home, refined navy setup, ocean-blue actions, coral problems, amber restarts, coast and laptop illustrations | Generated standalone art from approved references; no illustration sits behind task text. Both central themes and high contrast were checked. |
| Narrow screens and long content | Work and setup remain readable when stacked | At 390px the document fits the viewport. Open technical details keep long setup links contained and Copy reachable. |

Above-the-fold copy was compared against both accepted concepts. Section titles and primary task labels are retained. The following are intentional functional differences:

- Greeting, names, counts, statuses, and issue titles come from scoped records. The concept's example data and "Design concept" label are absent. Real alert opening times are described as "Opened", not an invented "Last checked" time.
- The concept's organization dropdown is replaced by existing authenticated account and suite-app controls; no organization-switching feature is invented.
- "A link is ready. Creating a link does not connect a computer" avoids claiming connection state from link creation. "Refresh status" performs a real scoped read. The token-bearing page retains its restrictive CSP, so this release does not add a polling endpoint to imitate the concept's automatic update sentence.
- Westy help follows actual availability and permission. Installation pages use local instructions; Home offers the existing assistant only when available. No AI request receives an enrollment token.
- System change is shown only when another platform is enabled. Mac/Linux availability, readiness, and command delivery still follow their existing gates.
- Existing suite icons and brand assets are retained for continuity with advanced pages. This release does not introduce new organization identity or personalized avatar sources.

The implementation was faithfully verified against the accepted design direction, including layout, type hierarchy, palette, artwork, controls, and responsive behavior. No material clipping or unfinished visual placeholders remained in the checked primary screens.

## Verification boundary

The local browser exercised administrator client create → review → edit → create → first-computer setup, existing-client selection, link generation and resume, install-location tabs, copy, local help, open technical details, mobile menu, Needs attention filters/history/review links, and Reports search/detail. The local creation stayed inside the existing fixture tenant and did not install an agent or queue a computer action. The fixture database contained a separate tenant sentinel; it was not shown in these views.

Light, dark, comfortable, compact, high-contrast, reduced-motion, and the configured time zone were exercised through an external local test harness. Production configuration and central preferences were not modified. No relevant browser console errors were observed in the checked flows. PHP and repository tests cover roles, reserved clients, foreign-tenant resume denial, immutable delivery and existing action boundaries. Onboarding browser tests exercise the adapted guide.

The paragraphs above describe implementation and local acceptance. The subsequent protected release and authenticated production walkthrough are recorded separately. Neither exercise claims a new endpoint installation, a provider action, or native Mac/Linux installation acceptance. Those existing delivery systems and gates were preserved.

Endpoint security additionally passed 13 checks against the actual rendered PHP content with synthetic provider fixtures. The fixture shell was representative, not an authenticated provider session. Browser policy did not permit opening that local HTML fixture and no alternative serving route was attempted. The later production walkthrough used the founder's actual signed-in session on the deployed Security page; the existing endpoint detail and scan control rendered without triggering a scan or modifying provider state.

Final integrated local Linux guards passed **1,414 checks**, with **24 skipped** and **zero failed**. Eight focused PHP suites passed **384 checks**, immutable installer delivery passed **172/172**, and the adapted onboarding guide passed **29 browser checks**. The scope-picker encoding regression is included. PR CI `33947079671` passed for the approved head. Exact-main CI `33947780254` passed all required jobs for deployed commit `1b62e3e4bfceeb4fa269274fe3cdc260083de64a`; its repository job reports **1,415 passed**, **23 skipped**, and **zero failed**. New Home and setup PHP suites are explicitly included in CI.

## Artwork provenance

The three shipped PNGs were generated with the built-in image-generation tool, using the accepted concept as a reference. The existing Westy and 8 West logo were reused. UI text, navigation, forms, data, and controls are real PHP/HTML/CSS/JavaScript rather than a flattened screenshot.

Final asset prompts:

**`experience-coast-day.png`**

> Create a standalone panoramic coastal highway illustration asset for the approved Milepost interface. Reference image is the approved Home mockup, use ONLY the illustration's visual style as reference, DO NOT render any UI, text, logos, mascot, panels, or buttons. Wide 1536 x 640 panorama, Pacific coast ocean on left, winding coastal two lane highway sweeping from lower right to middle distance, golden morning sun over water, warm ochre cliffs on right, small palms, elegant editorial digital painting with crisp simplified detail and gentle sun rays. This will sit to right of a white dashboard header, keep left ocean edge soft pale blue toward white; full-bleed scene with no frame. Calm optimistic adventurous premium visual, match approved art faithfully. Output only the illustration asset.

**`experience-coast-night.png`**

> Create a standalone panoramic night coastal highway illustration asset for the approved Milepost dark interface. Reference image is the approved Add computer mockup; use ONLY the night coast illustration's visual style as reference. DO NOT render any UI, text, logos, mascot, cards or buttons. Wide 1536 x 640 panorama, ocean on left, winding two lane highway swooping from lower right into distance, midnight navy and deep ocean blue scene, distant thin sunset warm glow on horizon, stars above, dark coastal cliffs and palms right, elegant editorial digital painting crisp simplified detail. Tiny warm roadside lights make the road inviting. Full bleed no frame. Calm premium evening mood matches approved dark dashboard. Output only the illustration.

**`experience-connect.png`**

> Create a standalone product illustration asset for an IT computer setup wizard, using the laptop illustration in the approved dark UI reference as visual direction ONLY. Output a sleek dark blue laptop open at a 105 degree angle, three-quarter view, screen facing slightly left, a simple luminous cyan four-pane Windows mark in the screen, a teal dotted connector line from left that bends up to a small outlined endpoint circle just left of the laptop. Clean premium detailed editorial 3D-render-like digital illustration. Isolated with real transparent background alpha; NO matte, NO square black backdrop, NO UI panels, NO text, NO mascot. Large enough at 900px wide, landscape ~4:3. Entire laptop visible with clear margin. Matching navy/sapphire/teal palette works on white and dark navy cards. Only laptop and connector asset.
