# Plan: Android management through Microsoft Intune

Frankie approved phases 1 and 2 on October 19, 2026; they are built. Phases 3 and 4 each
need a separate decision.

## Why the plan changed

On September 25, 2026, Google's Android Enterprise team denied initial Android
Management API (AMAPI) quota for the Cloud project `west-milepost-android-pilot`.
Google's email says the decision is final. Without quota,
the AMAPI code from #529/#532 cannot enroll or manage any device. Google's email
also warns that misuse can lead to restricted access, so nobody should retry
signup or provider calls from that project.

**Update, October 20, 2026:** that denial answered the original application. A new
application went to Google the weekend of October 17–18, 2026, and the answer is pending.
It may use the same Cloud project. Until Google approves it, the warning above stands. The
AMAPI code stays in place while we wait (phase 4 waits for the answer); if Google grants
access, it becomes a second Android source next to Intune.

Intune solves this. Microsoft is Google's EMM partner, so a customer's Intune tenant
connects to managed Google Play under Microsoft's partnership. 8 West never needs its
own AMAPI quota. It is also the model we already use for Apple devices: the customer
owns the Intune tenant, the device enrolls with Intune, and Milepost reads the results
through Microsoft Graph with a read-only application per customer.

## What stays the same

- One Intune binding per customer Microsoft tenant, in the protected
  `intune_management.bindings` config. No customer is inferred from names or domains.
- The same dedicated Entra application, the same single permission
  (`DeviceManagementManagedDevices.Read.All`) and the same `permission_review` gate.
  Android devices come back from the same Graph `managedDevices` call we already make,
  so **no new Microsoft permission is needed for read-only Android**.
- Inventory is read live and not stored. **No database migration is needed** for phases 1 and 2.
- The customer projection still leaves out user names, email addresses, phone numbers,
  IMEI, serials and app lists. The device name is Intune's, as for Apple devices, so it
  can include a person's name when the customer's Intune naming template uses one.
- Real-time remains additive and polling is unchanged.

## What each client needs (outside Milepost)

For each client, done once in the client's own Microsoft 365 tenant:

1. **Intune licenses** for the users whose devices will be managed (Intune Plan 1,
   included in Microsoft 365 Business Premium, E3 and E5). 8 West's own license does
   not count for a client's users.
2. **Connect Intune to managed Google Play**: Intune admin center → Devices → Android →
   Android enrollment → Managed Google Play. Use a Google account owned by the client
   or by 8 West on the client's behalf (decision below). This is the step that replaces
   our AMAPI enterprise signup.
3. **Enrollment profiles** for the device types the client has:
   - *Personal phones*: personally owned work profile (the user installs Intune
     Company Portal from Play). Personal apps and data stay private.
   - *Company phones and tablets*: fully managed, or corporate-owned work profile,
     enrolled with a QR code or token during setup. A device already in use has to be
     factory reset first.
   - *Shared tablets or kiosks* (optional): dedicated device profile.
   - Samsung Knox Mobile Enrollment or Android Zero-touch, if the client buys devices
     through a reseller that supports them.
4. **Basic policies** in Intune: a compliance policy (PIN, encryption, minimum OS) and a
   device restrictions policy. Optionally, the apps to push from managed Google Play.
5. **The read-only Entra app** for Milepost, consented by the client's admin, with the
   permission review receipt recorded (the same steps as Apple).

Cloudline owns Microsoft 365 in the suite. If Cloudline already has delegated admin
access (GDAP) to client tenants, steps 2–5 might be done from there. That needs
checking before we design a single setup screen around it.

## Phase 1: read-only Android inventory from Intune (code)

Small and contained, mostly in files that already exist:

- `portal/lib/intune_management.php`: project `operatingSystem = Android` records as
  `platform = android`. Ownership comes from `managedDeviceOwnerType`, which Intune
  sets from the enrollment profile. This is more reliable than AMAPI, where a work
  profile alone did not prove a device was personal. Graph v1.0 has no Android values
  for `deviceEnrollmentType`, so it is not used. `manufacturer` and `model` are added to
  the Graph select so an unnamed Android device still gets a label. Keep the
  duplicate-device and page-limit checks for all platforms.
- `portal/lib/mobile_capabilities.php`: point Android enrollment guidance to Intune.
  Personal: install Company Portal and sign in with the work account. Company: scan
  the QR code from your technician during setup (and the device may need a reset).
- `intune_management.php` `mp_intune_enrollment_review()`: accept the Android methods.
  They keep their existing names, `android_work_profile` and `android_fully_managed`,
  so the response Safeharbor already validates does not change. A method shows as ready
  only after its operator review passes, the same as Apple.
- `portal/lib/customer_mobile.php`: Android rows come from Intune. While AMAPI is
  unused the AMAPI branch stays empty; it does not run because no enterprise mapping
  exists.
- Tests: extend `intune_management_test.php` and `customer_mobile_test.php` with Android
  fixtures, personal and company ownership, and mixed Apple/Android pages.
- Update `docs/CUSTOMER_MOBILE_MANAGEMENT.md`; mark `docs/ANDROID_DEVICE_MANAGEMENT.md`
  as superseded.

Release: normal PR, green CI, `deploy.sh`. It does nothing for a client until that
client's binding exists.

## Phase 2: technician view (code)

Before this, Intune data reached only the customer channel. `mobile_devices.php`
(**Phones & tablets** in the main menu, for administrators and technicians) is a
session-authed, tenant-scoped, read-only page listing a client's Intune devices: Apple
and Android, ownership, compliance, OS version and last report time. No actions. It counts
the devices by type and compliance, names the ones that need attention and lists them
first, and carries the steps for connecting a customer. The AMAPI page,
`android_devices.php`, is no longer its own menu entry: it is the **Google Android** view
inside Phones & tablets, for administrators only.

## Phase 3: device actions (needs a separate decision)

Lock, restart, retire (remove work data) and wipe through Graph need an additional
permission, `DeviceManagementManagedDevices.PrivilegedOperations.All`, in each client
tenant. That is a remote-command capability, so it is your call and comes later. If
approved, it reuses the receipt, idempotency and "reconcile, do not resend" pattern
from `android_operations.php`. Wipe keeps the typed confirmation and the
destructive-approval checkbox.

## Phase 4: retire the AMAPI path (needs a separate decision)

If Google turns down the new application, the AMAPI admin pages, libraries and tests
become dead code. I recommend removing the code in a cleanup PR after Google answers and
the Intune pilot is accepted. Dropping the seven
`android_*` tables (recorded as empty on October 3) would be a migration, so it needs your approval. Leaving them in
place costs nothing.

## Pilot

1. 8 West Ventures itself (tenant 1/client 2) first: one personal phone with a work
   profile, plus one company device or tablet enrolled fully managed.
2. Check the device shows up correctly in the Intune admin center, then in Milepost,
   with the correct ownership and compliance.
3. Then a client you name. Per the rollout rules, enrolling client devices happens only
   for clients you approve.

## Open decisions

1. Whose Google account connects each client's Intune to managed Google Play: the
   client's, or an 8 West-owned account per client? Client-owned is cleaner if they leave.
2. Which client goes after the 8 West pilot, and do they already have Intune licenses?
3. Whether to look into Cloudline/GDAP for tenant setup or do it by hand per client at first.
4. Later: phase 3 (device actions) and phase 4 (removing the AMAPI code and tables, once
   Google answers the new application).
