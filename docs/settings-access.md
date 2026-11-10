# Milepost settings and access

The shared account menu has one suite **Settings** entry in an ID
session, going to ID's `settings.php`; **My Milepost preferences** in a local session
goes to Milepost `account.php`. The sidebar always names the local page
**My Milepost preferences**. The existing
Milepost page retains personal Westy preferences and local recovery controls,
with links to ID for suite profile/preferences. An issuer
session receives identity-provider password guidance, including on a direct
password POST. An admitted house-local admin or technician retains the existing
local password recovery/change path. No role or login admission is changed.

| Area | Existing admitted audience | Controls |
|---|---|---|
| My Milepost preferences | All existing Milepost users | Personal Westy preference; ID profile/preferences link; house-local password only |
| Technician Workspace | Admin and technician | Normal support, deployment/enrollment, monitoring views, rename, existing client tools |
| MSP Admin | Own-MSP admin | Operational recipients, staff access, company branding, policies, monitoring rules, integrations and Westy capabilities |
| Platform Operations | Existing house tenant 1 admin | MSP tenancy and global mail diagnostics |
| Client Admin in ID | Current native or personal CSA client owner/admin | ID owns delegated ordinary-member People/report-contact operations; MP service owns operational name only |

Alert rule add/edit/delete and agent client reassignment remain admin-only on the
server; the visible controls now match those checks. Technicians retain agent
rename and ordinary enrollment/support. Existing maintenance and alert viewing
permissions are unchanged. Email transport diagnostics use the house boundary
before loading global transport data or sending a test.

## Settings presentation

The ID hub owns personal settings, People, native Organization/report contact,
and delegated Clients and company. Its Organization and Clients and company
sections replace the separate account-menu **Client Admin in 8 West ID** shortcut.
Milepost's normal support navigation stays in place. This is a staged entry-point
consolidation: MSP Admin, Platform Operations and My Milepost preferences remain
available until their app-owned controls have equivalent authorized discovery.
The ID hub does not yet render all Milepost settings.

My Milepost preferences offers one page-content link to the ID Settings hub for
suite profile, security and preferences. Suite sessions keep their identity-provider
password-recovery and ID passkey/MFA guidance beside that link. House-local recovery
keeps its separate Milepost password form and the same suite-preferences link.
Personal Westy controls and the shared account menu remain available.

People are added once, in 8 West ID: `users.php` leads with **Invite a teammate**, which
opens ID's People page, and lists everyone who has signed in to Milepost. A local password
signs in only for the house workspace, so only the house workspace is offered the
**Local Milepost sign-in (backup)** form, folded below the list. Other workspaces are told
their team signs in with 8 West ID; their add handler is unchanged and no decision about who
may sign in has changed.

On the house client's detail and client-management pages, **Manage Users for This
Client** opens `https://id.8westit.com/settings.php?section=people&provider=8west&customer_id=<uuid>`.
The existing Milepost admin, current tenant, unique identity binding and active
current-version outbox checks are unchanged. Only canonical lowercase v4 UUIDs
are emitted. Missing, malformed, ambiguous or foreign bindings produce no link;
the page never guesses a customer or repairs identity data while rendering.
ID resolves the exact provider/customer using the original signed-in actor's
current grant to its opaque checked client reference. A URL supplies no authority.

### Cross-app integration and release order

The ID hub must be available first, including the checked selected-client GET
resolver and equivalent native Organization/report-contact and delegated Clients
and company discovery. Verify those routes at the exact ID candidate before
integrating this Milepost navigation change. Publish Milepost only after ID's
normal runtime and signed-in acceptance gates pass. Source tests do not establish
that live state. The earlier People/launcher candidate `bc3f9af2` remains a separate
release; this change does not amend it or its acceptance requirements. If ID must
roll back the hub, restore compatible Milepost navigation first through the
normal release procedure. Existing ID compatibility routes and all guarded
Milepost endpoints remain available.

### Remaining Milepost panels: contract draft, not implemented

| Existing destination | Authority retained by Milepost | Remaining form/read surface |
|---|---|---|
| `account.php` | Current admitted user; password only for admitted house-local session | Personal Westy preference; local password recovery stays local |
| `msp_settings.php` | Active own-MSP admin | Operational alert recipients, rendered-version save and audit |
| `users.php` | Own-MSP admin | **Invite a teammate** opens ID's People page; local operator lifecycle and Westy preference controls; the house workspace alone keeps a folded local backup sign-in form; distinct from ID client People |
| `branding.php` | Own-MSP admin and current provider | Multipart logo upload/reset, revision and shared branding delivery |
| `policies.php` | Own-MSP admin | Groups, policy documents and assignments |
| `westy_settings.php` | Own-MSP admin | Capability save; separate queue Resume under existing lock/revision |
| `audit_trail.php` | Own-MSP admin | Scoped read-only filters and CSV export |
| `customer_monitoring.php?id=…` | Own-MSP admin and scoped existing client | Client monitoring configuration and version checks |
| `network_integrations.php?id=…` | Own-MSP admin and scoped existing client | Credentials, profiles, monitoring and distinct test/operation actions |
| `tenants.php` | Existing house tenant 1 admin | Tenant registry and lifecycle |
| `email_test.php` | Existing house tenant 1 admin | Transport diagnostics; test Send is a separate operation |

These destinations retain their existing local discovery: personal/sidebar,
MSP Admin/sidebar cards and client-specific navigation. Audit Trail stays in the
sidebar. Per-client pages require their actual local selection; a numeric client
ID must not be copied across applications. Operational alerts, updates and
automation remain in normal support navigation.

A future reviewed contract would let Milepost return fixed authorized panel keys,
then structured state, to an ID renderer. Milepost must independently resolve the
original principal to an existing active local operator and tenant, preserving
signature, MFA, entitlement and revocation checks. ID roles and presentation hints
cannot grant Milepost access. Do not provision, bind by email, invent a session,
or reuse the customer-name-only company service as generic settings authority.
The draft transport uses a fixed HTTPS origin, strict private JSON requests,
bounded nonce and expected actor, with no CORS or HTML proxy; no endpoint or token
forwarding for these panels is introduced here.

Discovery/read should precede writes. The proposed first ordinary form is alert
recipients using the existing `mp_msp_recipient_state/save` service, active locked
admin checks, rendered version and tenant audit. Each later mutation needs its
own reviewed actor/target, retry/receipt and transaction/lock contract. Client
panels need exact provider plus immutable customer binding; legacy unbound
clients keep their local route. Password recovery, local staff lifecycle, tenant
lifecycle and diagnostic sends remain on their original routes during the first
transition. No broad action dispatcher is proposed. For that later integration,
sequence Milepost provider first, ID consumer second, and duplicate removal last
after signed-in role parity. This draft grants no implementation or release
authority for those additional surfaces.

MSP Admin groups Team and company, Monitoring and integrations, and eligible
Platform Operations destinations in labeled navigation cards. These remain real
links; destinations outside Milepost name 8 West ID. Save controls remain buttons.
The account menu groups Personal, Workspaces and eligible Platform controls, with
an exact current-page marker only on the matching destination. Scope hints use
existing context, not a new company or membership lookup.

The top bar holds search (one icon button at narrow widths), Add computer and the suite menu.
Settings controls have 44px targets, visible keyboard focus and selected-state
radio cards. Cancel changes resets a form to its rendered values without saving
or showing a new confirmation. Recipient failures offer Reload current settings;
this discards the failed form and fetches the latest values. Existing Platform
Operations lifecycle confirmations and all server checks remain unchanged.

Personal Westy choices retain the raw `ask`, `auto` and `yolo` values. **Ask first**
asks before every diagnostic probe. **Auto** and **Legacy automatic mode** currently
share approval rules: reviewed checks and independently reviewed ordinary task
actions may run when the workspace permits them; dangerous, disruptive or unknown
actions need exact approval. Legacy automatic is retained for existing preferences
and does not bypass approval. This reflects `westy_diag_probe_gate()` and the
reviewed-action gate in `westy_diag_driver.php`, not a policy change.

The shown selection is the current effective preference. Existing
`westy_policy_user_level()` honors explicit Ask choices, treats a seeded Ask with
no recorded personal choice as Auto when automatic diagnostics is enabled, and
returns Ask when that capability is restricted. There is no new default or flag
activation. Deny rejects a proposed action; Stop ends the session or stops alert
intake through its existing control. Saving preferences does not resume stopped
work. A command already delivered may finish, as the existing Stop feedback states.

## Recipient storage and rollback

MSP Admin → Operational alert recipients (`msp_settings.php`) edits only the
current tenant's existing `tenant_settings.alert_email_to` column. It requires
current active admin, CSRF, active tenant and an exact rendered-state version.
Concurrent or stale forms do not silently overwrite changes. Save and audit are
one transaction. No migration, SMTP configuration, send, schedule or alert
activation occurs. Empty is an explicit opt-out of operational email recipients.

External MSPs retain the existing JSON email array. The house continues to use
`alerts.email_to` from configuration until an explicit save writes
`{"contract":"msp-alert-recipients-v1","email_to":[...]}`. Old house arrays,
missing rows and malformed markers retain the original configuration fallback;
opening settings performs no conversion. House webhooks and unrelated branding
columns are preserved. A code rollback restores the older house reader's original
configuration behavior while leaving the saved envelope intact. Restore the
previous application build to roll back code; no data reversal is required.

## Identity and compatibility

ID's optional signed `8west:settings_context` v1 remains display guidance only.
Milepost no longer consumes its panel hints after retiring the Client Admin
shortcut; the unused local validator and its tests were removed. ID's outward
claim is unchanged, and unknown or missing context preserves local authorization. The original subject,
home tenant and raw role are never rewritten. Client contexts do not create
Milepost operator accounts. ID's primary-owner provenance, rather than a CSA
`client_owner` label, governs admin appointments/removals and subscription closure.

The [frozen client company service](suite-client-company-v1.md) uses the original
suite-cookie bearer, fresh session authorization, current exact native/CSA admin
context, active provider/client and immutable binding on each call. Its only write
is the operational company name using existing CAS/outbox/receipt primitives. ID
retains report-contact and People writes; Coastmark retains invoice/billing data.

`westy_diag.php` links to the personal Westy control instead of displaying a second
picker; its existing POST remains compatible. `westy_settings.php` remains the
MSP capability page. Existing staff metadata routes, automation/native execution and device/customer-portal
services retain their boundaries. The shared metadata numeric house mapping now reads
the established `coastmark_billing_export` layout, with unambiguous older-layout
compatibility; export credentials/flags are not used. The shared UI vendor directory
is the exact published v0.5.0 package, verified by its manifest (see
[shared suite UI](SHARED_SUITE_UI.md)).

## Validation

CI runs `settings_access_test.php` (actual PHP page handlers behind a synthetic
admitted-session fixture), `msp_settings_test.php` (disposable storage), and
`suite_client_company_test.php` (real configured token verification, native/CSA
isolation, lifecycle/revocation, receipt/CAS and atomic rollback). Existing chrome,
workspace and endpoint inventory guards cover the changed entry points. Tests
send no email and create no real customer, provider, grant or device action.

Source/CI evidence is separate from the sequenced production release and signed-in
customer acceptance. A source PR is not proof of a deployed or accepted user path.

The settings interface and company service are deployed. Production checks verified
the published v0.4.0 UI payloads and the existing house provider issuer mapping.
Anonymous requests returned the documented closed JSON responses: GET 405 with
`Allow: POST`, non-JSON POST 415, missing bearer 401, duplicate JSON keys 400 and
oversized input 413, all private and non-cacheable. These checks do not exercise an
authenticated company change or prove customer acceptance.

Live signed-in acceptance remains pending for My settings/MSP Admin and the native
or personally delegated Client Admin journey. It must verify the actual actor,
provider and customer boundaries, intended controls, and change/receipt recovery
through the normal interface. Existing tests and synthetic desktop/mobile previews
do not establish those signed-in production results.

Use `bash deploy/deploy.sh --check` and the existing server deploy history for the
current application revision, deployment time and retained rollback backup
([deploy runbook](../deploy/README.md)). A later documentation-only merge does not
change the deployed application revision.
