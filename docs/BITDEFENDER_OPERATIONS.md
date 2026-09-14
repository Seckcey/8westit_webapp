# Bitdefender operational integration

Scope confirmed by Frankie on September 14, 2026 UTC: close out the operational integration.
Client connections, customer-specific packages, one-computer installation and provider verification
are accepted, including RPM-STEPH. The admin/tech authorization amendment is implemented in the
accompanying release; exact CI, deployment and post-release evidence will be recorded below.
The [roadmap](MILEPOST_PRODUCT_ROADMAP.md) is the authority for the current production revision.

## Supported operations and permissions

| Operation | Who can initiate it | Behavior |
| --- | --- | --- |
| Browse clients, protection, packages and receipts | Tenant admin or tech | Scoped reads; unavailable/stale evidence stays visible |
| Connect a Milepost client to a GravityZone company | Tenant admin | Exact verified company, stable suite customer identity, typed `CONNECT BITDEFENDER CLIENT` |
| Install BEST on a selected managed Windows computer | Active tenant admin or tech | Review exact client/package/modules and removal behavior, then type `INSTALL BITDEFENDER` |
| Resolve an ambiguous installed-computer match | Active tenant admin or tech | Choose only from freshly offered endpoints in the receipt's company |
| Quick Scan from the existing endpoint action surface | Authorized admin or tech | Separate action identity/gate, exact confirmation and provider task receipt |
| Check an already-requested installation | Page load or approved receipt worker | Reads provider evidence; creates no installation job |
| Edit company/package/policy/license or MDR setup | Authorized GravityZone operator | GravityZone owns these settings; Milepost does not sell or edit them |

**There is no automatic installation across a client's computers.** Client creation, mapping,
agent enrollment, policy evaluation, scheduled sync and page reads do not create BEST jobs.
A bulk installation UI is not implemented. Any future multi-computer workflow must retain an
explicit admin/tech decision, a reviewable target list and individual receipts.

## Connect a new client

1. In Milepost, open **Bitdefender → Clients & computers**. Search the client directory and use
   its setup/review filter. The counters distinguish connected clients from those needing setup.
2. Select the exact client. If its suite customer identity is missing, finish the client's
   normal 8 West onboarding before mapping it; never invent a customer UUID or tenant.
3. An admin selects an available company from the verified GravityZone catalogue and confirms
   `CONNECT BITDEFENDER CLIENT`. Tenant and customer identity come from the signed-in session
   and server-owned client row, not browser input. Existing assignments cannot be silently replaced.
4. If the company is absent, follow the workspace's GravityZone setup guidance. An authorized
   operator verifies the correct partner/customer, licensed bundle, policy and exact Windows
   package in GravityZone, then returns to Milepost and refreshes. A name collision or ambiguous
   company must be resolved there; never substitute the MSP's internal company for a client.
5. Review the selected client's report. The all-clients directory says **Client report not loaded**
   until that report is opened; account-wide endpoint or license totals are not client evidence.

Tenant integration setup remains default-off and operator-configured: exact partner binding,
activation proof, dedicated scoped HMAC identities, tenant allowlists and migrations are required.
The enabled tenant is `8west`; this closeout does not enable every tenant or map the seven clients
still needing setup in the September 14 nine-client directory.

## Install and verify one computer

1. An admin or tech opens the selected client's computer and reviews its offered packages.
   The agent must be active, Windows, at least 1.25.2 and advertise `bitdefender_install`.
   Existing protection, ambiguous/stale evidence, another active request, an unavailable package,
   a changed client assignment or an archived computer blocks installation.
2. Review modules and the provider's competing-antivirus removal disclosure. Choose the exact
   package and type `INSTALL BITDEFENDER`. The review expires after 15 minutes and binds that
   computer, company mapping revision and package facts. One submission creates one canonical job;
   an exact retry reuses it. No generic script or private download link is shown to the technician.
3. At claim and link delivery, Milepost rechecks the current tenant-owned active requester.
   The Gateway receives the actual `admin` or `tech` role, never a fabricated admin identity.
   The final ticket transaction rechecks that same actor after the provider read. Revocation,
   tenant movement or demotion blocks delivery. A role change during an already-issued retry may
   require a fresh reviewed request because the Gateway refuses changed idempotency payloads.
4. The authenticated agent receives the private URL once, verifies the download's trusted
   Bitdefender signature and runs BEST. The URL is never in jobs, receipts, logs or listings.
   Installer completion means **awaiting enrollment**, not confirmed protection.
5. Reconciliation checks the exact company's fresh endpoint evidence, applied policy, installed
   BEST and every selected enabled module. A unique match can advance automatically; ambiguous
   matches require an admin/tech choice. The approved `8west` worker runs every five minutes.
6. Check **Installed**, **Licensed** and **Active protection** separately. A successful historical
   receipt is not current health; licensing, signatures, updates and MDR activation need their own
   provider evidence. Do not reinstall an enrolled endpoint to hide an alert or an unknown result.

## Troubleshooting and rollback

| Symptom | Next action |
| --- | --- |
| Client/company missing or unavailable | Verify onboarding, exact parent/customer and mapping; refresh verified catalogue |
| No compatible package | Review the client's Windows package in GravityZone; confirm modules and removal behavior |
| Job remains queued | Check agent presence/version/capability and requester authority; provider outages remain retryable |
| Ownership, mapping or package changed | Resolve the assignment and review a new request; do not replay an old confirmation |
| Awaiting enrollment or ambiguous match | Check the exact company in GravityZone; review only offered matches; wait for fresh provider evidence |
| Unknown outcome or reboot required | Inspect the endpoint and provider state before retrying; never presume installer failure |
| Receipt succeeded but protection needs review | Treat current evidence as authoritative; troubleshoot policy/modules/updates/licensing in GravityZone |

Rollback new portal code through the protected release workflow and Gateway code with its retained
previous container/image and unchanged runtime environment. Disable the existing deployment gate
if containment is needed. Preserve receipts and additive migrations. Code rollback neither
uninstalls BEST nor reverses a package's competing-product removal. Database restoration and AV
uninstall require a separately reviewed operation; they are not release rollback steps.

## Accepted endpoint and explicit limits

RPM-STEPH, tenant `8west`, RPM client 1, agent 7: receipt 6 / job 4353 reached `succeeded` at
**2026-09-14 04:30:04 UTC**. The exact **RPM - 8 West IT** company and **RPM - Windows Workstation -
Secure Plus** package were verified. BEST 8.26.9.664 was licensed, product/signatures current,
AV/EDR enabled and the MDR recommended workstation policy applied. GravityZone independently
showed **Active — MDR Foundations for MSP**. See the [endpoint record](deployment/RPM_STEPH_BITDEFENDER_2026_09_14.md).
This evidence does not certify CMMC/NIST compliance or test SOC incident response.

Incident retrieval/Event Push reporting, policy/package/license editing in Milepost, uninstall,
isolation/repair and automatic security-usage invoicing are outside this operational closeout.
Customer usage remains incomplete; account totals are never substituted. Coastmark owns invoicing.
The approved Secure Plus selling price is $15/device/month; $5.70 is a provisional supplier
allowance, with actual recurring invoice cost unverified. No charges were issued.

## Authorization release verification

The focused suite covers admin/tech requests, actual role propagation, revoked/foreign/missing
actors, unchanged strict agent payload, exact retry behavior, current package/company checks,
manual matching and the fact that reads/reconciliation create no jobs. Mapping still refuses techs.
Browser acceptance uses the actual view with synthetic roles and read-only signed-in production
checks. No new endpoint installation is needed to validate this permission amendment.

Release evidence: pending the exact reviewed PR/main CI and protected deployment recorded here.
