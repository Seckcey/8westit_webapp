# Android device inventory foundation

Milepost's first Android track is a server-side connection to Google's Android Management API (AMAPI). Google supplies and maintains Android Device Policy as the on-device policy controller. Milepost does not install the Windows, Linux, or macOS agent on Android, and Android records never enter the desktop `agents` table.

This release is deliberately an **Android inventory connection**. It can map a preexisting Google enterprise to one active suite-managed customer and synchronize the read-only `enterprises.devices.list` inventory. It does not create enterprises, issue enrollment tokens, assign policies, send commands, open remote-control sessions, wipe devices, or delete provider devices. Google documents `devices.list` as a paginated GET endpoint with a maximum requested page size of 100, and deleted devices are absent from its results: [devices.list reference](https://developers.google.com/android/management/reference/rest/v1/enterprises.devices/list).

## Ownership and readiness

Every mapping stores all three ownership facts: `tenant_id`, the Milepost `client_id`, and that client's immutable `suite_customer_id`. The Google `enterprise_name` is globally unique in Milepost, so it cannot be mapped to two customers. Reads join all ownership facts again. A customer must have completed the normal managed-customer identity onboarding; legacy name-only client rows are not eligible.

Tenant administrators cannot type an arbitrary Google enterprise resource. An operator first adds a trusted server binding that names the exact `suite_customer_id`, `enterprise_name`, and connection profile. The page exposes only bindings matching a canonical customer in the signed-in tenant. This prevents a tenant admin from probing enterprises accessible to a broad service account.

The page reports three distinct states:

- **Setup required**: the migration, protected connection, approved enterprise binding, or local mapping is missing.
- **Configured, waiting for provider verification**: the local mapping exists but Google has not returned one complete successful device-list response.
- **Verified**: every currently approved mapped enterprise has a ready current binding and connection, and a complete read-only sync has succeeded for each. This is provider access evidence; it is not proof that a physical phone was enrolled or that management policies are working.

Android has no desktop heartbeat in this design. The UI shows Google's `lastStatusReportTime` as **Last reported** or shows **Unknown**. It does not label a phone online or offline.

## External Google prerequisites

Before production use, the operator must:

1. Confirm the commercial service fits Google's [AMAPI permissible-use policy](https://developers.google.com/android/management/permissible-usage), including a direct customer agreement and required user/customer notice. The current policy requires a business justification for an initial quota up to 500 devices and documents API rate limits.
2. Follow Google's [release process](https://developers.google.com/android/work/release-solution) for a customer-facing EMM solution: join the EMM Provider Community, implement at least one qualifying solution set, complete product review, and meet ongoing compatibility requirements before general availability.
3. Create the intended Google Cloud project, enable Android Management API, create a service account with the Android Management User role (`roles/androidmanagement.user`), and store its key securely. Google documents the required `androidmanagement.enterprises.manage` permission in its [service-account guide](https://developers.google.com/android/management/service-account).
4. Complete Google's administrator signup flow for the customer and retain the resulting `enterprises/{enterpriseId}` resource. This slice consumes an existing enterprise; it does not run the signup or enterprise-creation flow.
5. Install the service-account JSON as a mode `0600` regular file outside the Milepost repository and web root. Never paste the key into source, a fixture, a command line, an audit record, or the database.

## Server-only configuration

`config.php` is untracked server configuration. Use this shape, replacing the examples with nonsecret identifiers and an operator-installed credential path:

```php
'android_management' => [
    'connections' => [
        'production' => [
            'project_id' => 'example-android-project',
            'credential_file' => '/srv/8west/secrets/android/production-service-account.json',
        ],
    ],
    'enterprise_bindings' => [
        'customer_android' => [
            'connection_ref' => 'production',
            'enterprise_name' => 'enterprises/REPLACE_WITH_GOOGLE_ENTERPRISE_ID',
            'suite_customer_id' => 'replace-with-existing-canonical-customer-uuid',
        ],
    ],
],
```

The code rejects credential paths inside the repository or web tree, symbolic links, non-regular files, files larger than 32 KiB, and files with any group/other permissions on Linux. Only the path and public project identifier appear in configuration. The private key is read from the protected file for a short-lived OAuth assertion and is never logged or stored in MySQL.

## Sync behavior

The connector requests OAuth scope `https://www.googleapis.com/auth/androidmanagement`, then calls only `GET /v1/{enterprise}/devices` with `pageSize=100`. It caps a run at 100 pages, 10,000 devices, one MiB per provider response, 15 seconds per HTTP call, and a 45-second overall provider-list deadline.

A sync obtains a per-mapping revision before network access. After the provider response it re-locks the active tenant, canonical customer, and mapping and verifies the customer identity, enterprise, connection, binding, and revision are unchanged. An older or changed sync is refused. Provider resource names must remain under the configured enterprise. A resource already owned by another tenant, customer, or mapping cannot be overwritten. Devices are marked missing only after a complete successful paginated response; failures and partial responses preserve the last complete inventory.

## Database and deployment

Apply `portal/db/migrations/2026-09-23_android_device_management.sql` only through the Android-specific protected migration tool after the normal backup and exact-release checks. Both Android tables directly carry `tenant_id`. Client foreign keys use `ON DELETE RESTRICT`: deleting a managed customer must not silently erase the mapping or local record of managed phones. A future explicit retirement workflow must reconcile provider ownership and retained records before customer deletion can proceed.

No live Google project, service-account file, enterprise, or enrolled device is created by the migration or tests. The automated connector tests use a fake transport and synthetic device payloads.
