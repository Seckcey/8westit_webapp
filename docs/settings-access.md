# Milepost settings and access

The shared account menu has one **My settings** entry: an ID session goes to ID's
`settings.php`, while a local session goes to Milepost `account.php`. The existing
Milepost page retains personal Westy preferences and local recovery controls,
with links to ID for suite profile/preferences. An issuer
session receives identity-provider password guidance, including on a direct
password POST. An admitted house-local admin or technician retains the existing
local password recovery/change path. No role or login admission is changed.

| Area | Existing admitted audience | Controls |
|---|---|---|
| My settings | All existing Milepost users | Personal Westy preference; ID profile/preferences link; house-local password only |
| Technician Workspace | Admin and technician | Normal support, deployment/enrollment, monitoring views, rename, existing client tools |
| MSP Admin | Own-MSP admin | Operational recipients, staff access, company branding, policies, monitoring rules, integrations and Westy capabilities |
| Platform Operations | Existing house tenant 1 admin | MSP tenancy and global mail diagnostics |
| Client Admin in ID | Current native or personal CSA client owner/admin | ID owns delegated ordinary-member People/report-contact operations; MP service owns operational name only |

Alert rule add/edit/delete and agent client reassignment remain admin-only on the
server; the visible controls now match those checks. Technicians retain agent
rename and ordinary enrollment/support. Existing maintenance and alert viewing
permissions are unchanged. Email transport diagnostics use the house boundary
before loading global transport data or sending a test.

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

Optional signed `8west:settings_context` v1 is display guidance only. Unknown or
missing context preserves the existing local authorization. The original subject,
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
is the exact published v0.4.0 package, verified by its manifest.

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
