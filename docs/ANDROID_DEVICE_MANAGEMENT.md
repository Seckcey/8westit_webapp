# Android device management

> **No provider access yet.** Google denied Android Management API quota for the pilot
> project `west-milepost-android-pilot` on September 25, 2026 and said the decision is
> final. That answered the original application; a new application went in the weekend of
> October 17–18, 2026 and is pending, possibly on the same project. Until Google approves
> it, this path has no provider access: do not retry signup or provider calls from that
> project. Android phones and tablets are managed through each customer's Microsoft
> Intune tenant meanwhile: see [customer mobile management](CUSTOMER_MOBILE_MANAGEMENT.md)
> and the [Android-on-Intune plan](ANDROID_INTUNE_PLAN.md). The admin page described here
> is the **Google Android** view inside **Phones & tablets**, and the code stays until
> Google answers.

Milepost manages Android through Google's Android Management API (AMAPI) and Google's Android Device Policy. There is no custom Android daemon and Android devices never enter the desktop `agents` table.

The implementation covers the customer enterprise signup callback, enrollment tokens and locally rendered QR codes, validated policy revisions, managed Play app install/configuration, device policy assignment, read-only inventory, normalized compliance/security findings, and a closed list of administrator-confirmed device commands. It does not provide remote screen control, shell access, an arbitrary provider JSON proxy, or a way to enter an enterprise resource name from the browser.

The separate [customer mobile channel](CUSTOMER_MOBILE_MANAGEMENT.md) reuses this
inventory for customer status and enrollment guidance. It does not impersonate an
administrator or turn guidance into a customer-issued token or command.

Google's current primary references for these contracts are:

- [Enterprise signup URL creation](https://developers.google.com/android/management/reference/rest/v1/signupUrls/create) and [enterprise creation](https://developers.google.com/android/management/reference/rest/v1/enterprises/create)
- [Enrollment and provisioning](https://developers.google.com/android/management/provision-device) and [enrollmentTokens.create](https://developers.google.com/android/management/reference/rest/v1/enterprises.enrollmentTokens/create)
- [Policy create/update](https://developers.google.com/android/management/reference/rest/v1/enterprises.policies/patch) and [application policy fields](https://developers.google.com/android/management/reference/rest/v1/enterprises.policies#ApplicationPolicy)
- [Device inventory](https://developers.google.com/android/management/reference/rest/v1/enterprises.devices/list), [device policy assignment](https://developers.google.com/android/management/reference/rest/v1/enterprises.devices/patch), [commands](https://developers.google.com/android/management/reference/rest/v1/enterprises.devices/issueCommand), and [operation status](https://developers.google.com/android/management/reference/rest/v1/enterprises.devices.operations/get)

## Ownership boundary

Every record carries `tenant_id`, Milepost `client_id`, and a mapping to the customer's immutable `suite_customer_id`. A customer must have completed suite-managed identity onboarding. Every device, policy, enrollment session, command, alert, and signup is resolved through that mapping again before use.

Two trusted server allowlists exist:

- `enterprise_bindings` permits mapping a preexisting exact `enterprises/{id}` resource to one exact suite customer.
- `signup_bindings` permits starting Google's signup for one exact suite customer and connection. The browser never supplies an enterprise name. The callback validates a one-time state hash, consumes Google's opaque enterprise token without storing or logging it, and binds only the enterprise returned by `enterprises.create`.

This preserves the server-side binding boundary while allowing an end-to-end customer-managed enterprise signup. A tenant cannot use the service account's broad access to claim or probe another enterprise.

## Server configuration

`config.php` is untracked server configuration. The intended Ventures pilot uses Google Cloud project `west-milepost-android-pilot` (project number `346884228174`), service account `milepost-android-pilot@west-milepost-android-pilot.iam.gserviceaccount.com`, protected credential path `/srv/8west/secrets/android/pilot-service-account.json`, and only tenant 1/client 2. Provider quota approval is still an acceptance gate; it does not block shipping the fail-closed code.

```php
'android_management' => [
    'connections' => [
        'pilot' => [
            'project_id' => 'west-milepost-android-pilot',
            'credential_file' => '/srv/8west/secrets/android/pilot-service-account.json',
        ],
    ],
    'signup_bindings' => [
        'ventures_android_pilot' => [
            'connection_ref' => 'pilot',
            'suite_customer_id' => 'd2cd5603-512e-46ab-b4c4-469563695b2e',
            'callback_url' => 'https://support.8westit.com/api/admin/android_signup_callback.php',
            'enterprise_display_name' => '8 West Ventures, LLC',
            'admin_email' => 'REPLACE_WITH_APPROVED_ADMIN_EMAIL',
            'allowed_domains' => ['REPLACE_WITH_APPROVED_CUSTOMER_DOMAIN'],
        ],
    ],
    'enterprise_bindings' => [],
],
```

The credential reader rejects symbolic links, non-regular files, files larger than 32 KiB, repository/web-root paths, project-id mismatches, and group/other permissions on Linux. Private keys, OAuth access tokens, Google enterprise callback tokens, enrollment values, and QR payloads are never written to MySQL, application audit details, application logs, fixtures, or documentation. Google's signup redirect places its callback token in the request query, so the production web tier must suppress or redact the query string for `/api/admin/android_signup_callback.php`; default combined access logging is not acceptable for this path.

`admin_email` and `allowed_domains` are required release values. The configured email must belong to one exact configured domain (or an explicitly approved wildcard subdomain entry); an empty domain list is rejected because Google otherwise permits any valid domain. Google documents that personal email domains remain usable even when `allowedDomains` is set and create a managed Google Play Accounts enterprise, so physical acceptance must verify the signed-in administrator and resulting enterprise before enrollment.

## Signup, enrollment, and QR ownership

Starting signup creates a 30-minute local record before contacting Google. MySQL stores only the hash of the callback state. If the provider outcome is ambiguous, the record becomes `unknown`; the UI must not start another signup until an operator reconciles the project.

An enrollment request is allowed only for a published policy revision owned by the same tenant/customer/mapping and the current server allowlist. A one-use form UUID becomes the nonsecret `additionalData` correlation id, preventing browser resubmission from creating a replacement token. Milepost also supplies a policy resource name, a 10-to-60-minute duration, `oneTimeOnly=true`, and one of three closed ownership modes. The provider's token value and QR JSON are returned directly to a private `Cache-Control: no-store` administrator page and rendered with the vendored local QR library. MySQL stores the provider token resource name, SHA-256 fingerprints, expiry, and ownership metadata. It has no plaintext token or QR column, so Milepost cannot display the secret again. If a bounded provider scan does not yet contain an ambiguously created token, the session remains `unknown` and can be reconciled again; absence from one scan never authorizes creating another token.

## Policy and managed app model

Policy creation is a structured form, not arbitrary JSON. The current validator accepts a policy id, bounded password quality/length, screen-capture control, one valid Android package name, a closed install-type enum, and at most one bounded string managed-configuration key/value. Milepost adds fixed untrusted-app and developer-settings controls and constructs the provider payload itself.

Each publish inserts an immutable local revision and hash before the provider call. The policy resource name is derived from the owned mapping. `policies.patch` is deterministic; ambiguous outcomes remain `unknown` for provider readback rather than being reported as successful. Device assignment uses `devices.patch` with the exact `policyName` update mask and checks the provider response. An uncertain assignment is reconciled by reading that exact device and comparing its policy name, without repeating the patch.

## Inventory, compliance, and alerts

Inventory uses paginated `devices.list` with `pageSize=100`, a 100-page/10,000-device cap, one MiB response cap, 15-second request timeout, and 45-second full-list deadline. A sync revalidates the mapping revision and all ownership facts after the provider call. Devices are marked missing only after a complete successful list.

Google's `lastStatusReportTime` is shown as **Last reported**, never as online/offline. `policyCompliant`, bounded `nonComplianceDetails`, and `securityPosture.devicePosture` become tenant/customer/device-owned alerts. Findings absent from a later complete report are resolved. Raw provider payloads are not retained.

## Commands and uncertain outcomes

The supported operation enum is `assign_policy`, `lock`, `reboot`, and `wipe`. An active administrator must select an inventory row and type `COMMAND {device-id}`. Wipe requires `WIPE {device-id}` plus the destructive-approval checkbox. The provider path is always derived from that owned device row.

Every request has a tenant-unique UUID and durable state before network access. Reusing the UUID with different target, operation, policy, approval, or actor is refused. Only the process that inserts the receipt may send the provider mutation; replaying a `sending` receipt cannot resend after a crash. Provider `429` responses record a bounded retry delay, while a mutation transport error, HTTP 408, or provider 5xx is `unknown`. When Google returned an operation resource name, **Reconcile, do not resend** reads that exact operation. If no operation name was received, the record explicitly requires manual provider reconciliation. The UI never converts uncertainty into success and never repeats a destructive command.

## Database and protected release

The released inventory schema remains byte-stable in `portal/db/migrations/2026-09-23_android_device_management.sql`. The operations schema is additive in `portal/db/migrations/2026-09-24_android_device_operations.sql` and creates five empty tenant-owned tables. After the inventory migration and an exact release check, apply it as plain SQL with `bash deploy/deploy.sh --migrate portal/db/migrations/2026-09-24_android_device_operations.sql`; the script backs up the database first. If a run stops part way, check which tables exist, and that they are empty, before running anything again.

Neither migration creates a Google enterprise, policy, token, command, or device. Automated provider tests use fake transports. Production provider mutations occur only from the authenticated administrator workflows after pilot configuration is explicitly activated for tenant 1/client 2.
