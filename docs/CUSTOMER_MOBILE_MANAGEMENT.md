# Customer mobile management

This slice adds a separate, read-only customer channel for Android management
reports and Microsoft Intune Apple inventory. Safeharbor supplies the signed-in
customer experience. Android continues to use the existing AMAPI implementation;
Apple enrollment is performed by Intune and the device, not a custom iPhone daemon.

**October 3, 2026 provider context:** the owner reports signing up for Jamf.
The exact Jamf product and customer pilot are unverified. This branch's Intune
adapter remains a default-off implementation candidate; it does not connect that
Jamf subscription or establish the provider to activate for the pilot.

**Implementation is not production or physical-device acceptance.** No Microsoft
tenant consent, license assignment, APNs certificate, Android quota approval,
customer binding, enrollment profile, or phone enrollment is created by this code.
The release coordinator owns integration and release order. Existing Windows
customer diagnostics, agents, enrollment receipts, and actions remain separate.

## Identities and permissions

Every request preserves three separate identities: the MSP's provider slug and
local tenant, the immutable suite customer UUID, and the customer's Microsoft Entra
tenant UUID. The browser supplies none of these. Safeharbor derives its scope from
the authenticated customer binding; Milepost resolves it independently and checks
the current signed subject/session authorization before and after work. A binding
change or revocation during a provider call suppresses its result.

`POST /api/svc/customer_mobile.php` accepts only `devices` (`offset`),
`enrollment_plan` (`platform`, `ownership`), and `support` (`reference`). It uses
the existing dedicated Safeharbor customer credential with a distinct
`safeharbor-customer-mobile-v1` signature context and exact path. The signature
covers the timestamp, one-use nonce and body hash. A Windows customer-service
signature cannot authorize this endpoint. Existing nonce storage is the only
write; no new schema is required.

Device references are HMACs bound to MSP tenant, local customer, immutable customer,
provider, provider binding, and provider device identity. They grant no access on
their own. Support resolves a reference against current owned inventory. No
administrator user is invented or impersonated, and no mobile request enters the
Windows job or repair ledger. Current customer roles may read company-scoped
status; this is not a per-employee personal-device sharing model.

## Intune adapter

Use `portal/config/customer_mobile.sample.php` for the separate configuration
blocks. Activation requires the reviewed `customer_mobile.enabled` gate and
existing `customer_portal` service configuration. A Microsoft tenant can occur
in exactly one configured customer binding. Duplicate or ambiguous bindings fail
closed; names, hostnames and email domains never establish ownership.

The customer-specific Entra application needs only the application permission
`DeviceManagementManagedDevices.Read.All`, with administrator consent in that
exact Microsoft tenant. Use a dedicated application for this connector: tokens
with delegated scopes or additional application roles are rejected. The protected
credential JSON contains the required `tenant_id`, `client_id`, and
`client_secret` values. Store it outside all source and web directories, mode 0600
and readable by the application account. Never put it in this repository, browser,
database, diagnostics, or chat.

OAuth is requested only from the configured tenant's Microsoft TLS endpoint.
The returned token is additionally checked for tenant, application, Graph audience,
least-privilege role, activation, and expiry. This claim check is not a standalone
JWT authentication mechanism; the only token input is the pinned token endpoint.
Opaque/encrypted tokens are conservatively refused. No bearer is cached or returned.

Graph requests use the stable v1.0 managedDevices collection, GET only, and a
minimal `$select`. Pagination is confined to that exact Graph origin/path and a
closed query vocabulary, with no redirects, a nine-second overall deadline,
three-second requests, a one-MiB response limit, ten pages and 1,000 total records.
Cycles, duplicate Apple device IDs, malformed pages and incomplete scans are errors,
not evidence of device removal. Only iOS/iPadOS and macOS records are projected;
this connector does not replace existing Android or Windows inventory.

The customer projection excludes user names, email addresses, serial/phone numbers,
IMEI, app inventory, raw provider objects, OAuth values and provider device IDs.
It exposes a label, OS version, ownership, management/supervision, compliance and
last report time. Graph DateTimeOffset reports accept `Z` or numeric offsets through
`+/-14:00`, with optional fractions, and normalize to whole-second UTC. Invalid
calendar/offset values and dates before 2000 remain unknown; normalization must
also stay within years 2000-9999. A report time is never an online/offline indicator. Intune and
Milepost Mac-agent records remain separate; automatic correlation by name is unsafe.

## Enrollment, privacy and removal

| Platform and ownership | Implemented guidance | External setup |
|---|---|---|
| Personal Android | Existing Android Device Policy work-profile flow | Approved enterprise, policy, short-lived administrator-issued code and Google quota |
| Company Android | Existing fully managed provisioning | Approved policy and new-device setup; no automated reset |
| Personal iPhone/iPad | Intune account-driven Apple User Enrollment | Licensed user, APNs, Managed Apple Account, discovery, JIT registration and assigned enrollment policy |
| Company iPhone/iPad | Apple Automated Device Enrollment into Intune | Correct Apple Business device assignment and Intune enrollment profile; new/erased-device setup |
| Mac | Intune Company Portal/user-approved profile | Customer Intune setup, APNs and licensed user; Milepost agent stays independent |

Personal iPhone enrollment uses account-driven **User Enrollment**. Do not replace
it with broader Device Enrollment merely to obtain more control. Intune's older
Company Portal User Enrollment method is deprecated for new Apple enrollments.
For a personal Android phone, a work profile protects personal apps/data; a Google
`PROFILE_OWNER` report alone does not prove that the hardware is personally owned.
Company-owned work-profile devices also exist, so the projection keeps ownership
unknown where the current stored Android schema lacks proof.

Setup guidance defaults to `administrator_setup_required`. An Apple method can
become `ready_for_device_consent` only when a protected, customer-bound
`enrollment_review` names the method and approved account domain, carries current
operator checks no older than 30 days with an explicit expiry, and current read-only
Graph access succeeds. Record license eligibility and assignment for this customer's
users/devices, APNs expiry/renewal ownership, exact domain/discovery proof, enrollment
profile assignment, privacy/offboarding policy and pilot identity in the protected
operator receipt before configuring that review. Its expiry must not exceed APNs
expiry or 30 days. Eight West's own license is not evidence for another customer's
users. A review is not physical acceptance or a fabricated enrolled-device record.

`mp_intune_discovery()` builds the official `mdm-byod` JSON document for the exact
tenant UUID. It does not publish anything. The approved account domain must serve
it at `/.well-known/com.apple.remotemanagement` with JSON content type, following
Microsoft's setup instructions. Publishing on a customer domain, accepting Apple
agreements and configuring APNs remain explicit external setup work.

The CLI helper `php tools/intune/enrollment_discovery.php --provider=APPROVED_SLUG
--customer=APPROVED_UUID --domain=APPROVED_DOMAIN` prints only that artifact, after
matching all three values against the protected binding and its configured
`enrollment_review.account_domain`. Configure that approved domain first; leave
the review dates absent until discovery is published and all prerequisites pass.
Artifact preparation does not require or establish enrollment readiness. Run it
in the configured application checkout; it neither contacts a provider nor installs
a domain file. Review the result before authorized publishing.

Westy receives a plain, fixed vocabulary prompt explaining reported status and
safe steps. Untrusted device names are not inserted into that prompt. This slice
does not execute lock, restart, retire, wipe, policy assignment, scripts or remote
control. Existing administrator Android actions retain their own exact-device
confirmation, approval, idempotency and reconciliation workflow. Customer device
actions require a later durable approval workflow; chat text is not approval.

Removing a work profile or Apple User Enrollment is distinct from erasing a company
device. The page explains that difference and directs users to support. It never
automatically removes management or uninstalls the Milepost Mac agent.

## Verification and release

- `php portal/tests/intune_management_test.php`: provider boundary, secret-file
  handling, token fences, personal-data projection, pagination and capability tests.
- `php portal/tests/customer_mobile_test.php`: SQLite customer/MSP isolation,
  signed-request separation/replay, stale identity and mid-call revocation tests.
  The same file runs against a disposable MySQL server with the existing
  `MILEPOST_TEST_DB_*` test guard/environment.
- `.github/workflows/mobile.yml` executes the pure, SQLite and real-MySQL checks.
- Safeharbor has corresponding closed-response, binding, signed-request and
  renderer tests and an isolated desktop/mobile browser verification.

Release both components under the coordinator's sequence. No DDL is needed.
Validate current source gap, protected configuration, rollback and signed-in
customer path before enabling the gates. Disable only these two gates for a
bounded rollback; preserve existing Windows workflows and provider enrollments.
Provider setup, browser fixture tests, real customer sign-in, real phone enrollment,
management reporting and eventual approved actions are separate acceptance levels.

## Primary references checked October 2, 2026

- [Intune in Microsoft 365 Business Premium](https://learn.microsoft.com/en-us/microsoft-365/admin/security-and-compliance/m365bp-devices-enrollment?view=o365-worldwide)
- [Intune licensing requirements](https://learn.microsoft.com/en-us/intune/fundamentals/licensing)
- [Graph managedDevices list and permissions](https://learn.microsoft.com/en-us/graph/api/intune-devices-manageddevice-list?view=graph-rest-1.0)
- [Account-driven Apple User Enrollment and discovery](https://learn.microsoft.com/en-us/intune/device-enrollment/apple/setup-account-driven-user)
- [User Enrollment capabilities and limits](https://learn.microsoft.com/en-us/intune/device-enrollment/apple/user-enrollment-methods-ios)
- [Apple push certificate for Intune](https://learn.microsoft.com/en-us/intune/intune-service/enrollment/apple-mdm-push-certificate-get)
- [Mac enrollment with Intune](https://learn.microsoft.com/en-us/intune/device-enrollment/apple/guide-macos)
- [Apple enrollment methods](https://support.apple.com/guide/deployment/enrollment-methods-for-apple-devices-dep08f54fcf6/web)
- [Android provisioning](https://developers.google.com/android/management/provision-device)
- [Android initial device quota](https://developers.google.com/android/management/quickstart)
