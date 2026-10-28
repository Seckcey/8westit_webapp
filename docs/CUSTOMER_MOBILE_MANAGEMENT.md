# Customer mobile management

This slice adds a separate, read-only customer channel for the phones, tablets and
Macs that the customer's own Microsoft Intune tenant reports. Safeharbor supplies the
signed-in customer experience. Enrollment is performed by Intune and the device, not a
custom phone daemon. Android enrolls into Intune through managed Google Play, the same
way Apple devices enroll through Apple's services; Google denied Android Management API
quota for the Milepost pilot project on September 25, 2026, so the older AMAPI path in
[Android device management](ANDROID_DEVICE_MANAGEMENT.md) has no provider access
([plan](ANDROID_INTUNE_PLAN.md)).

**Production checkpoint — October 3, 2026, 5:07 AM Pacific:** the mobile source
and both application gates are deployed. The protected Intune binding list and
Android mappings/device inventory are empty, so provider setup and a physical
pilot remain pending. Defaults for new installations remain off.

**Provider context:** the owner tentatively identified the signup as Jamf Now.
The exact subscription and customer pilot are unverified. The implemented Intune
adapter does not connect that Jamf subscription or establish the provider to
activate for the pilot.

**This deployment does not establish customer or physical-device acceptance.** No Microsoft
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
exact Microsoft tenant. Use a dedicated application for this connector. The protected
credential JSON contains the required `tenant_id`, `client_id`, and
`client_secret` values. Store it outside all source and web directories, mode 0600
and readable by the application account. Never put it in this repository, browser,
database, diagnostics, or chat.

Before any provider request, a protected `permission_review` with `status=approved` must match the
credential's exact `tenant_id` and `client_id`, contain only
`application_permissions => ['DeviceManagementManagedDevices.Read.All']`, and
name a nonsecret `evidence_reference` for the operator's protected receipt.
`checked_at` records a valid historical check, never a future one. Missing,
mismatched, explicitly revoked or contradictory evidence fails closed before
the token exchange. An optional `review_due_at` is an operator reminder only;
the runtime does not interpret it or expire inventory because the date passes.
No scheduler is added. The reference is a 1–128 character identifier using letters, numbers,
periods, underscores, colons or hyphens, starting with a letter or number.

The operator independently reviews the dedicated application's configured API
permissions and the consented grants on its enterprise application in the exact
customer tenant, including absence of unrelated application/delegated grants.
Record tenant/application identity, grant type/resource/permission, administrator
consent, reviewer and time in that protected receipt. Review it at activation
and application/grant changes. This is historical operator evidence, not a
runtime guarantee that permissions have not changed since review. A changed or
uncertain grant requires setting the evidence `status` to `revoked` until reviewed. No additional
directory permissions are requested to automate this check.

OAuth uses only the configured tenant's pinned Microsoft TLS endpoint, the exact
protected application credentials, `client_credentials`, and the fixed Graph
`.default` scope. Graph access tokens remain opaque: no JWT decoding, claims,
audience or role inspection. The response must carry a safe nonempty ASCII bearer
of at most 16 KiB, a Bearer token type and integer `expires_in` between 31 and
86,400 seconds; elapsed exchange time must leave more than 30 seconds. These are
local response/expiry limits, not a claim about token internals. No bearer is
cached, logged or returned. Microsoft Graph authorizes the read at runtime;
provider refusal is distinct from the operator's permission review.

This supersedes the initial proposal to hard-expire inventory permission evidence
after 30 days. Actual credential/provider refusal and current customer revocation
still stop access. Enrollment-method prerequisite reviews below retain their
separate expiry rules; they control setup readiness, not inventory authorization.

Graph requests use the stable v1.0 managedDevices collection, GET only, and a
minimal `$select`. Pagination is confined to that exact Graph origin/path and a
closed query vocabulary, with no redirects, a nine-second overall deadline,
three-second requests, a one-MiB response limit, ten pages and 1,000 total records.
Cycles, duplicate device IDs, malformed pages and incomplete scans are errors,
not evidence of device removal. iOS/iPadOS, macOS and Android records are projected;
Windows records are skipped because Windows computers report through the Milepost agent.
Graph v1.0 has no Android values for `deviceEnrollmentType`, so Android ownership comes
from `managedDeviceOwnerType`, which Intune sets from the enrollment profile. The
selected `manufacturer` and `model` give an Android device a label when it has no name.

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
| Personal Android | Intune personally owned work profile through Company Portal | Licensed user, Intune connected to managed Google Play, work-profile enrollment allowed for the user |
| Company Android | Intune fully managed or corporate-owned work profile, enrolled during device setup | Managed Google Play connection, enrollment profile and its QR code or token; new or reset device, no automated reset |
| Personal iPhone/iPad | Intune account-driven Apple User Enrollment | Licensed user, APNs, Managed Apple Account, discovery, JIT registration and assigned enrollment policy |
| Company iPhone/iPad | Apple Automated Device Enrollment into Intune | Correct Apple Business device assignment and Intune enrollment profile; new/erased-device setup |
| Personal Mac | Intune Company Portal/user-approved profile | Customer Intune setup, APNs and licensed user; Milepost agent stays independent |
| Company Mac | Intune Automated Device Enrollment guidance | Apple Business/School Manager assignment, ADE token, Mac profile, chosen authentication and reviewed new/existing-device route |

Personal Macs use `macos_company_portal`; company Macs use
`macos_automated_device`. A review of one cannot mark the other ready. Corporate
guidance permits support to choose an appropriate existing-device route and
authentication method, including Company Portal where required. It does not
assert every company Mac needs an erase, but discloses that one may be required
and directs the user to support before any reset or management removal.

Personal iPhone enrollment uses account-driven **User Enrollment**. Do not replace
it with broader Device Enrollment merely to obtain more control. Intune's older
Company Portal User Enrollment method is deprecated for new Apple enrollments.
For a personal Android phone, a work profile protects personal apps/data. Intune
reports the ownership recorded for the enrollment. The older AMAPI rows kept ownership
unknown because a Google `PROFILE_OWNER` report alone did not prove the hardware was
personally owned.

Setup guidance defaults to `administrator_setup_required`. An Apple or Android method can
become `ready_for_device_consent` only when a protected, customer-bound
`enrollment_review` names the method and approved account domain, carries current
operator checks no older than 30 days with an explicit expiry, and current read-only
Graph access (including the independent permission review) succeeds. The Android
methods are `android_work_profile` (personal) and `android_fully_managed` (company);
a review of one cannot mark the other ready. Record license eligibility and assignment for this customer's
users/devices, APNs expiry/renewal ownership (Apple), the managed Google Play connection
and enrollment profile (Android), exact domain/discovery proof (Apple), enrollment
profile assignment, privacy/offboarding policy and pilot identity in the protected
operator receipt before configuring that review. Its expiry must not exceed APNs
expiry, the Android enrollment token's expiry, or 30 days. Eight West's own license is not evidence for another customer's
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

## Technician view

`mobile_devices.php` (**Phones & tablets** in the main menu) is a read-only page for
the tenant's administrators and technicians. It lists the tenant's customers that have
exactly one protected Intune binding and, for one chosen customer, reads that customer's
Intune list live through the same `mp_intune_devices()` path, with the same permission
review, limits and projection. Nothing is stored and there are no device actions. A
customer outside the tenant returns 404. The session lock is released before the
Microsoft call, and the result is shown only if the customer still owns the same binding
afterwards. A refused, throttled, incomplete or over-limit read shows its reason and no
partial list. A complete list is summarized by device type and compliance; devices Intune
reports as not compliant are named (at most five) and listed first. Every view carries
the steps for connecting a customer. Administrators also see a **Google Android** view
(`android_devices.php`, the [AMAPI page](ANDROID_DEVICE_MANAGEMENT.md)) inside the same
menu entry.

## Verification and release

- `php portal/tests/intune_management_test.php`: provider boundary, secret-file
  handling, opaque tokens, metadata/permission-review gates, personal-data projection
  (Apple and Android), pagination and ownership-specific capability tests.
- `php portal/tests/customer_mobile_test.php`: SQLite customer/MSP isolation,
  signed-request separation/replay, stale identity and mid-call revocation tests,
  Intune Android inventory and enrollment readiness, and the technician view.
  The same file runs against a disposable MySQL server with the existing
  `MILEPOST_TEST_DB_*` test guard/environment.
- `.github/workflows/ci.yml` executes the pure and SQLite checks in `php-lint`
  and real-MySQL checks in `portal-db-tenancy`, sharing its existing disposable
  MySQL service. Every portal change selects these jobs, including shared
  identity, tenant, provider, configuration and database dependencies. Static
  guards and the aggregate `ci-gate` run on every PR/main push; manual or
  unavailable selection requests all checks. Unrelated native/prose changes
  no longer start a separate mobile database workflow.
- Safeharbor has corresponding closed-response, binding, signed-request and
  renderer tests and an isolated desktop/mobile browser verification.

Release both components under the coordinator's sequence. No DDL is needed.
Validate current source gap, protected configuration, rollback and signed-in
customer path before enabling the gates. Disable only these two gates for a
bounded rollback; preserve existing Windows workflows and provider enrollments.
The gates expose the page broadly to authorized customers; provider data remains
customer-bound. Broad guidance availability and a named real-device pilot are
separate rollout milestones. There is no per-customer mobile visibility switch.
Provider setup, browser fixture tests, real customer sign-in, real phone enrollment,
management reporting and eventual approved actions are separate acceptance levels.

## Primary references checked October 3, 2026

- [Intune in Microsoft 365 Business Premium](https://learn.microsoft.com/en-us/microsoft-365/admin/security-and-compliance/m365bp-devices-enrollment?view=o365-worldwide)
- [Intune licensing requirements](https://learn.microsoft.com/en-us/intune/fundamentals/licensing)
- [Graph managedDevices list and permissions](https://learn.microsoft.com/en-us/graph/api/intune-devices-manageddevice-list?view=graph-rest-1.0)
- [Opaque Microsoft access tokens](https://learn.microsoft.com/en-us/entra/identity-platform/access-tokens)
- [Client credentials and token-response metadata](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow)
- [Account-driven Apple User Enrollment and discovery](https://learn.microsoft.com/en-us/intune/device-enrollment/apple/setup-account-driven-user)
- [User Enrollment capabilities and limits](https://learn.microsoft.com/en-us/intune/device-enrollment/apple/user-enrollment-methods-ios)
- [Apple push certificate for Intune](https://learn.microsoft.com/en-us/intune/intune-service/enrollment/apple-mdm-push-certificate-get)
- [Mac enrollment with Intune](https://learn.microsoft.com/en-us/intune/device-enrollment/apple/guide-macos)
- [Apple enrollment methods](https://support.apple.com/guide/deployment/enrollment-methods-for-apple-devices-dep08f54fcf6/web)
- [Android provisioning](https://developers.google.com/android/management/provision-device)
- [Android initial device quota](https://developers.google.com/android/management/quickstart)
