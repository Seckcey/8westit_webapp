# Android management acceptance

## Release boundary

Pilot scope is exactly tenant 1/client 2 (8 West Ventures, LLC) using Google project `west-milepost-android-pilot`. Do not broaden the customer allowlist. Provider quota approval is a Google acceptance gate, not a reason to weaken or bypass the implementation. A reported “Android 17” model is unverified until the signed-in UI and Google device resource show it after enrollment.

## Automated acceptance

- PHP syntax passes for every Android library, page, endpoint, test, and protected applier.
- Fixture/contract tests prove server-bound signup, callback state hashing, no arbitrary enterprise input, closed policy/app fields, one-time enrollment secret handling and replay refusal, target confirmation, destructive approval, tenant isolation, quota/5xx classification, crash-window no-resend behavior, operation reconciliation, and alert resolution.
- MySQL 8 tests apply the additive migration to a throwaway database, verify all five tables/foreign keys/unique keys, reject cross-tenant ownership, prove token/QR plaintext columns do not exist, and exercise cascades/restrictions.
- Repo guards pin migration bytes and prevent enrollment secrets, arbitrary provider URLs, or free-form policy JSON endpoints.

## Protected pilot setup

1. Verify the active production host, exact release SHA, current backup/rollback path, and the tenant 1/client 2 canonical customer UUID.
2. Install `/srv/8west/secrets/android/pilot-service-account.json` as a regular root/service-readable file with mode `0600`; verify its public `project_id` and `client_email` match the pilot project and service account without printing the private key.
3. Use only the existing `pilot` connection and add the `ventures_android_pilot` signup binding shown in `ANDROID_DEVICE_MANAGEMENT.md`. Confirm no other customer receives an Android signup binding. Configure the web tier to suppress/redact the query string for the signup callback and prove its access log contains neither callback state nor `enterpriseToken`.
4. Run the Android operations migration protected preflight, backup, apply, exact verifier, and receipt flow. Confirm all five tables are empty before UI use.
5. Confirm Google Android Management API is enabled, `roles/androidmanagement.user` is present, the permissible-use/release obligations are accepted, and device quota is approved. If quota is pending, stop before physical enrollment and record `waiting for provider acceptance`.

## Signed-in physical-device checklist

1. Sign in as the tenant 1 administrator and confirm the Android page shows only client 2's approved signup. Sign in under another tenant and confirm no binding, mapping, policy, token metadata, device, command, or alert is visible.
2. Start Google signup. Complete it with the intended customer administrator. Confirm the callback creates exactly one enterprise mapping for tenant 1/client 2 and never presents a field for an enterprise resource name.
3. Publish a policy with a test managed Play app and one benign managed configuration value. Confirm the local revision is `published` and Google's policy resource/version is shown.
4. Create a 30-minute enrollment for the intended ownership mode. Confirm the QR is generated locally, the manual token is visible only on the one no-store response, browser back/refresh neither retrieves it nor creates a replacement token, and database/audit/log inspection contains only fingerprints/resource metadata.
5. On the factory-reset intended pilot phone, scan the QR and complete Android Device Policy provisioning. Confirm Google's device resource appears under the mapped enterprise and the Milepost sync shows the actual manufacturer/model/API facts. Record the observed OS release; do not substitute the earlier unverified “Android 17” report.
6. Confirm the managed app install/configuration and policy application on the physical device. A published policy alone is not physical acceptance.
7. Cause or use a safe policy noncompliance condition, sync, and confirm a client/device-scoped alert appears. Correct it, obtain a complete later provider report, sync, and confirm the alert resolves.
8. Send `lock` with the exact `COMMAND {device-id}` confirmation and verify the physical result. Send `reboot` only if the device management mode/API level supports it and verify the physical result.
9. Exercise policy assignment and provider-operation reconciliation. Simulate or observe quota/temporary failure and confirm the UI records failure/unknown without a duplicate mutation.
10. Do not exercise `wipe` until Frankie explicitly approves that destructive physical test and the exact disposable target. When approved, verify both `WIPE {device-id}` and the destructive checkbox are required, then confirm provider and physical outcome.

## Evidence and stop conditions

Acceptance evidence must distinguish configured, provider-verified, and physically verified. Capture public identifiers, timestamps, provider operation/resource names, exact release SHA, and signed-in screenshots without capturing tokens, QR payloads, service-account JSON, OAuth credentials, or private keys.

Stop and reconcile before continuing if an enterprise/token/command creation outcome is unknown, the provider returns a cross-enterprise resource, quota is unapproved, a tenant/customer ownership join fails, the migration is partial/drifted, a secret appears in durable storage, or the intended physical target cannot be identified exactly.
