# Set up Google Cloud for the Milepost Android pilot

Checked against Google's documentation on 2026-09-23. These steps prepare the provider connection;
they do not enroll or reset a phone. Use one pilot project now. A separate production project can be
added later; do not create one project per customer.

## 1. Create the pilot project

1. Open [Google Cloud Console](https://console.cloud.google.com/) with the Google account that should
   administer this business integration.
2. Click the project selector at the top, then **New project**.
3. Enter **8 West Milepost Android Pilot** as the project name.
4. Review **Project ID**. It must be globally unique; the name above and the ID are different values.
   An example format is `milepost-android-pilot-1234`. Use the actual ID Google accepts.
5. Select the 8 West organization/folder if your account has one. Otherwise use the available
   **No organization** option.
6. Click **Create**, wait for completion, and select the new project.
7. Open the project dashboard and record its **Project ID** and **Project number**.

Source: [Google project creation](https://docs.cloud.google.com/resource-manager/docs/creating-managing-projects).

## 2. Enable Android Management API

1. Check that the new pilot project is selected at the top.
2. Open **APIs & Services → Library**.
3. Search for **Android Management API** and open that exact result.
4. Click **Enable**. If the button says **Manage**, it is already enabled.
5. Confirm it appears under **APIs & Services → Enabled APIs & services**.

No virtual machine, database, Kubernetes cluster, or Cloud Run service is needed for this connector;
Milepost's existing server will call the API.

Source: [Google Android API setup](https://developers.google.com/android/management/service-account).

## 3. Create the service account

1. Open **IAM & Admin → Service Accounts** in the pilot project.
2. Click **Create service account**.
3. Use name **Milepost Android Pilot** and account ID **milepost-android-pilot**.
4. Click **Create and continue**.
5. Under project access, select **Android Management User** (`roles/androidmanagement.user`).
6. Complete the wizard. The optional user-access section can remain blank.
7. Copy the service account email shown in the list. It normally ends in
   `@YOUR_PROJECT_ID.iam.gserviceaccount.com`.

Sources: [Create service accounts](https://docs.cloud.google.com/iam/docs/service-accounts-create),
[required Android permission](https://developers.google.com/android/management/service-account).

## 4. Create the pilot credential file

The current connector uses a protected service-account JSON file on the Milepost server.

1. Open the service account, then **Keys**.
2. Choose **Add key → Create new key → JSON → Create**.
3. Keep the downloaded JSON in a private local folder outside the source repositories and shared/synced
   folders. Do not paste its contents or upload it into chat.
4. Send only the file's full local path. Codex can read it without printing it and arrange a protected
   server copy when configuring the pilot.
5. If Google reports that organization policy prevents key creation, send the error text. Leave that
   policy intact so a permitted authentication method can be chosen.

Source: [Google service-account key creation](https://docs.cloud.google.com/iam/docs/keys-create-delete).

## 5. Request device quota and verify provider eligibility

Enabling the API does not grant device-enrollment quota automatically. Google's current quickstart
requires an initial quota request. Open the request form linked under **Quotas and Restrictions** on
[Permissible Usage](https://developers.google.com/android/management/permissible-usage).

Use the real pilot project ID/number. Request the small device count needed for the pilot. Describe
8 West's actual commercial MSP/device-management product for external business customers and its planned
management functions. State which functions are still being developed. Google excludes solutions used
only for internal applications and solutions exclusively for monitoring independent of enterprise management;
do not describe this as an already approved production EMM.

Record whether the request is submitted, approved, or still pending. Public EMM release also has Google's
[provider-community and product-review process](https://developers.google.com/android/work/release-solution).

## 6. Get the enterprise ID after project setup

The `enterprises/…` resource name is **not** the Cloud project ID or project number. It is returned when
an Android Enterprise organization is bound to the management project.

For this pilot, Google's [official quickstart](https://developers.google.com/android/management/quickstart)
links to a Colab notebook that walks through enterprise creation. Its test signup requires a Gmail
account not already associated with an enterprise. Follow the notebook's project authorization and
enterprise-creation steps; record the returned enterprise resource name.

Stop before device provisioning or cleanup/reset steps until the exact test device and ownership mode
are confirmed. Google's [enterprise binding guide](https://developers.google.com/android/management/create-enterprise)
explains the signup-URL → administrator signup → enterprise-creation sequence. Signup tokens and
enrollment tokens are credentials; send the resulting resource name, not those tokens.

## Send these details back

- Project ID and project number.
- Service account email.
- Full local path of the downloaded JSON file, or the key-creation policy error.
- Initial device-quota request status.
- Enterprise resource name, if created; otherwise say **not created yet**.
- Exact Milepost customer that owns the pilot device.
- Phone/tablet model and Android version.

The project/service-account steps can be completed first. The enterprise name can follow afterward.
