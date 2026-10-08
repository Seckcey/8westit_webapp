# Milepost pre-marketing backlog

Frankie requested these thirteen improvements on October 7, 2026 and delegated
their implementation order to the coordinator. This records requested outcomes,
not confirmed defects or completed features. Verify existing behavior before
changing it. Priority sets the order; it does not waive pre-marketing scope.

The coordinator owns documentation, worker assignments, file claims, PR review
and normal integration. Astra workers own application design, code and focused
tests. The active Westy acceptance repair keeps its current owner and scope.
Separate held authentication-cache/UID work must not be bundled into this release.

## Order and ownership

| ID | Requested outcome | Priority | Status / next step |
|---|---|---|---|
| MP-PRE-001 | Client owners can add employees with individual portal accounts | P1 | Queued; map 8 West ID invitations, customer membership and Safeharbor roles |
| MP-PRE-002 | Employees remotely access their own authorized computers from home | P1 | Queued; depends on membership and device authorization; verify supported transport |
| MP-PRE-003 | Copy button on each Westy response | P2 | Queued for companion UI batch |
| MP-PRE-004 | Computer-related times use the target computer's local timezone | P1 | Queued; verify device timezone metadata and shared formatting |
| MP-PRE-005 | Companion stops repeatedly logging out | P0 | Acceptance worker `01a118a1-2165-7932-bb9f-55df1544ca2c`; [Milepost repair PR #621](https://github.com/Seckcey/8westit_webapp/pull/621) and [Safeharbor PR #183](https://github.com/Seckcey/8_west_helpdesk/pull/183) merged with focused checks and ordinary CI passed; paired backends deployed. [Private signing #37718271692](https://github.com/Seckcey/8westit_webapp/actions/runs/37718271692) succeeded and the downloaded Full 1.26.8 installer passed independent signature/source/payload verification. Frankie's laptop installation/acceptance remain pending |
| MP-PRE-006 | Westy lists and operates only computers authorized for the signed-in user | P0 | Queued verification/correction; server enforcement as well as picker filtering |
| MP-PRE-007 | Westy starts and maintains connection at ordinary Windows sign-in | P0 | Queued startup continuity check after current renewal repair |
| MP-PRE-008 | More supported AI models, requested Sol 6.1, and catalog refresh | P1 | Queued; verify actual provider model identifiers, capabilities and prices |
| MP-PRE-009 | MSP tenant AI selection is restricted to authorized tenant admins | P0 | Queued verification first; admin-only account-page placement is acceptable |
| MP-PRE-010 | Much more compact companion footer | P2 | Queued UI batch; preserve visible status, consent and Stop |
| MP-PRE-011 | Westy-blue perimeter on the controlled screen or browser tab | P2 | Queued native/browser feasibility and scoped indicator design |
| MP-PRE-012 | Sortable thumbs-up/down feedback tied to response and generating context | P2 | Queued evidence schema, access/retention and review workflow |
| MP-PRE-013 | Westy control-panel tab immediately below Bitdefender | P1 | Queued; consolidate existing alert, computer and diagnostic workflows |

Finish the current acceptance repair first. Then address computer isolation,
tenant AI administration and startup continuity. Next come employee membership,
customer remote access, local-time display, model catalog and the Westy workspace.
The copy/footer/control-indicator improvements and feedback collection follow in
bounded UI/data batches. Independent read-only discovery may run sooner;
concurrent application edits need nonoverlapping agreed claims.

Do not open a duplicate logout repair. Link existing acceptance defect IDs and
their eventual PRs here; retain historical failed/unknown outcomes.

## Requirements and acceptance

### MP-PRE-001 — Employee portal accounts

Provide client owners/admins a clear invite, role assignment, resend/revoke and
disable path. Use current 8 West ID/customer-portal membership; customer identities
must not enter Milepost's operator user store or legacy Mission Control action
paths. If the flow already works, document and expose it clearly.

Demonstrate two employees with individual accounts and permitted portal views,
denial of membership administration and cross-client access, and revocation on
existing sessions/actions with an audit record.

### MP-PRE-002 — Customer remote access

Let employees connect from home to assigned or explicitly shared computers through
the supported authenticated remote-access path. Separate customer permissions
from MSP technician permissions, scope each session, and verify transport,
licensing and support prerequisites. Do not expose Windows remote services
publicly as a shortcut.

Demonstrate an assigned computer connection, refusal of another employee/client's
computer, truthful offline/unsupported states, session end and assignment/account
revocation. A remote handoff alone does not prove a usable session.

### MP-PRE-003 — Copy response

Provide an accessible copy control for completed responses, preserving useful
text/code/table formatting and line breaks. Copy only the selected visible
answer, excluding hidden metadata. Demonstrate keyboard access, success feedback
and a truthful clipboard-permission failure without disturbing running work.

### MP-PRE-004 — Device-local time

User-facing observations, events and approval expiries use the selected computer's
timezone and daylight-saving rules, with local date/zone when needed. Label each
target in multi-computer answers. Keep canonical UTC in storage/audits; missing
device timezone must be identified rather than silently replaced with server or
operator time. Test different zones, date boundaries and daylight-saving changes
in both response prose and visible receipts.

### MP-PRE-005 — Connection stability

The active repair addresses the fixed pairing cutoff and in-flight task handling.
October 7 sampling became unknown at connection expiry while the native process
remained running. Preserve that unknown outcome and never replay it for a pass.

Connection maintenance stays within original approved identity/current authority;
it cannot renew task consent, extend an already dispatched command, bypass
revocation or resurrect Stop. Record source/CI proof separately from sustained
live connection. The original manual Stop test was not exercised.

### MP-PRE-006 — Authorized computers only

Enforce current user/tenant/customer membership and device assignments/sharing in
enumeration, search, caches, deep links and every action/result endpoint. A filtered
picker alone is insufficient. Recheck before control, work creation/claim and
private-result delivery. Demonstrate cross-user/client references, stale choices
and revoked access while preserving legitimate technician/admin scope. Do not
clear unknown device holds or unresolved jobs.

### MP-PRE-007 — Startup continuity

Use the ordinary Windows user's existing supported startup path. Restore or
maintain a permitted connection after prior valid sign-in, and show accurate
reconnection guidance for genuine expiry/revocation. Preserve human MFA, absolute
authentication expiry and ordinary-user/SYSTEM boundaries; no stored password
or weakened timeout. Demonstrate sign-in, temporary network recovery and service
restart without resuming old tasks, renewing consent or duplicating commands.

### MP-PRE-008 — Model catalog

Include requested Sol 6.1 if the actual tenant provider API supports the exact
model and Westy's required tools/streaming/policies. Codex's model label does not
prove hosted API identity, availability or lower cost; verify official pricing.
Use bounded cached discovery where supported, capability validation, reviewed
aliases/retirements and a known-good catalog fallback. Discovery never selects
a model automatically or bypasses material approval. Test refresh failure,
unsupported capability and retirement while preserving current configuration.

### MP-PRE-009 — Tenant AI administration

Provider credentials, model/effort, policy and costs belong to the MSP tenant.
Admin-only account-page placement is acceptable when clearly tenant-scoped.
Verify current behavior before moving it: placement may be the issue, rather
than storage. Ordinary staff/client users must not see or mutate tenant AI
settings, including constructed URLs/API requests. Demonstrate admin change,
denied ordinary-user/cross-tenant access and required approval invalidation.
Never fall back to another tenant's provider key.

### MP-PRE-010 — Compact footer

Reduce the reported footer area (about a third of the companion window), giving
the conversation materially more room. Keep input, selected computer, active
control/connection status and Stop usable; disclose infrequent settings compactly.
Measure before/after at normal/minimum window size and Windows scaling, with
keyboard/focus checks. Earlier companion screenshots are initial references;
no new image was attached to this message.

### MP-PRE-011 — Control perimeter

Show Westy blue around each screen actually controlled. For browser-only work,
mark the exact controlled tab/window without implying other tabs or the desktop
are controlled. Remove the indicator on Stop, takeover, disconnect, expiry and
companion failure; include accessible status beyond color. Verify multi-monitor,
DPI and full-screen behavior using supported mechanisms. Record a real limitation
if the browser transport cannot supply a tab-specific boundary; do not paint a
misleading indicator or install an unreviewed extension.

### MP-PRE-012 — Feedback and improvement evidence

Add editable/idempotent thumbs up/down and optional comments to completed replies,
bound to the immutable response and generating turn, with a visible selected
state. Define sortable/exportable fields: response/turn/conversation IDs,
tenant/customer scope, authorized actor, reaction/revision/time, provider, exact
model/effort, prompt/template version, relevant tool/result references,
latency/error/outcome and comment. Retain necessary prompt/response context via
authorized references or redacted/versioned snapshots.

Define retention/access first; exclude credentials, recovery codes and unnecessary
private screen/command content. Support filters by model/version, task, outcome,
date and reaction. Demonstrate attribution, repeat/edit behavior, isolation,
deletion/retention and useful export. Turn patterns into reviewed backlog items
and evaluations; reactions do not automatically train a model or prove improvement.
Training export or automatic prompt/behavior changes need separate review.

### MP-PRE-013 — Westy control panel

Add the primary Westy navigation tab below Bitdefender, serving as the operator
home for alerts, permitted computer selection, diagnostics/tests, queries and
task/history state. Reuse existing supported workflows and approval engine.
Demonstrate alert-to-current-session navigation, authorized computer work,
truthful stopped/unknown/retired states and desktop/mobile usability. Ordinary
authorized troubleshooting remains available by default; dangerous/disruptive
actions retain exact approval.

## Closing an item

Record owner, source roots/claimed files, branch/PR/reviewed head, documentation,
focused checks, merge/default CI, actual deployed identity and remaining user
acceptance. A visible button, configuration, successful preview or signed MSI is
not end-to-end acceptance. Preserve Frankie's accepted existing recovery backup,
waived separate verification and user-owned laptop installation/live testing.
Use relevant focused checks and normal required CI; do not repeat the entire
manual suite for each small patch or create another backup merely for this list.

The separately requested `$coordinator` skill is operational tooling tracked in
the shared coordinator record, not an application feature or an immediate change
of coordinator identity.
