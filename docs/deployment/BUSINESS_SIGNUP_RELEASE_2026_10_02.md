# Business signup and customer portal — production acceptance

On October 2, 2026 UTC, automatic business signup was activated on `milepost-ec2`
(`ip-172-31-31-195`). An approved owner completed real email verification, password
setup, normal MFA and Safeharbor customer-portal sign-in. The public website now
separates business IT support signup from the existing MSP workspace signup.
An account alone does not purchase services, establish an agreement or enroll devices.

## Exact source and validation

| Component | Merged and deployed revision | Pull request | Exact-revision CI |
| --- | --- | --- | --- |
| Milepost | `f7dbdce47f4709a6622445eee55817c6669374f8` | [559](https://github.com/Seckcey/8westit_webapp/pull/559) | [37004254276](https://github.com/Seckcey/8westit_webapp/actions/runs/37004254276) |
| 8 West ID | `94f6fc3332ebec327a78d49b8a400398fae1d9d6` | [139](https://github.com/Seckcey/8_west_id/pull/139) | [37003153487](https://github.com/Seckcey/8_west_id/actions/runs/37003153487) |
| Safeharbor | `c1064992526b39e4c93c771b589d13e8ce11af59` | [147](https://github.com/Seckcey/8_west_helpdesk/pull/147) | [37003159681](https://github.com/Seckcey/8_west_helpdesk/actions/runs/37003159681) |
| Public website | `878adcfed781f35d8f6706a44f82e12ad4ce799a` | [33](https://github.com/Seckcey/8westit-website/pull/33) | [37003289414](https://github.com/Seckcey/8westit-website/actions/runs/37003289414) |

All four CI runs passed. Isolated Coastline tests passed 27 Milepost, 49 ID,
18 Safeharbor and seven cross-app cases using the actual worker CLIs and receiver
validators. Synthetic test mail/transport did not count as live customer acceptance.
The website's 41 Python checks, analytics validation and generator checks passed.

Milepost's protected [migration](https://github.com/Seckcey/8westit_webapp/actions/runs/37006270502),
[deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/37006715967) and
[post-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/37006879546) passed.
The post-audit matched all 382 deployable files with no changed/deleted files.
ID's 319 installed artifact files matched its exact built archive; Safeharbor's
source/deployed artifact hashes and active scheduler evidence matched its release.

## Activation and real customer evidence

The additive Milepost schema installed one provenance table and three guards;
ID installed two signup tables, six guards and the signup lifecycle routine.
Safeharbor needed no schema change. Milepost's ordinary app account reached an
expected trusted-trigger permission boundary after an empty DDL prefix. The pinned
root applier resumed that exact prefix under the production locks and original
verified backup intent; protected workflow attempt 2 verified the completed schema
and wrote the strong receipt. No populated object was dropped or acceptance gate bypassed.

Four dedicated localhost database accounts were installed with restricted grants.
Their credential files remain root-owned `0600` under `/etc/8west-customer-signups`
(`0700`); four real connection checks passed and four forbidden-write probes were
denied. The existing identity dispatcher received only the required provenance
SELECT grant. Each application's new signup gate was enabled. Milepost's empty
database-port setting was normalized to integer `3306` only after proving the
same server endpoint; unrelated protected config values were preserved.

The reviewed `8west-customer-signups.timer` is active and its root worker completes
successfully. The existing
suite onboarding timer remains active. Safeharbor's report scheduler passed its
active-evidence check after a narrowly scoped config-hash rebind; its customer,
recipient, schedule, original delivery evidence and cron were preserved. This
release did not create a report schedule or invoke a report canary.

The one approved live signup produced exactly one client under literal provider
`8west`, successful v1 directory and v2 identity delivery receipts, one active ID
admission and one active Safeharbor portal binding. The entered business name was
preserved. Its active `client_owner` has only the intended tenant products
`safeharbor` and `coastline_control_panel`, with no per-user product additions.
Historical held delivery rows and existing client records were preserved.

The owner directly reported the portal open. Nonsecret ID metadata independently
showed password plus OTP authentication, `suite-mfa-v1`, and a production
Safeharbor Customer Portal OIDC grant consumed at **13:52:13 UTC**. Sanitized
Safeharbor access metadata showed callback `302` followed by portal `200` at the
same time. The exact-user OIDC record plus the human report establish the account
association; path-only access logs alone do not identify a signed-in customer.
Passwords, codes, MFA material, cookies and tokens were not inspected or exported.
Account identifiers and the exact controlled identity are retained only in protected receipts.

## Website publication and rollback

At **14:09:03 UTC**, the website switched to
`/srv/8west/www/8westit.com/releases/business-signup-20261002T140903Z-878adcf`.
The candidate was seeded from the prior release, then overlaid with exactly
`index.html`, `sitemap.xml`, `signup.css`, `business-signup/index.html` and
`start-here/index.html`. All five origin hashes matched the reviewed Git archive;
217 unrelated filesystem entries and the prior release were preserved.

A brief initial switch was automatically rolled back when the new directories
returned `403`: a private deployment umask had restricted them to `0700`.
Explicit public-directory permissions and an Apache-user readability preflight
fixed the deployment packaging; application source and protected-file permissions
did not change. The corrected release passed 18 plain-public-URL checks, new-route
canonicals/sitemap/links and the existing attribution-preserving `/365` redirect.
Four public files matched byte-for-byte. The homepage matched after reversing only
Cloudflare's existing email-protection transformation; no cache-buster was used.

The coordinator's live browser acceptance passed at desktop `1280x900` and phone
`390x844`: homepage, chooser, business page, desktop/mobile START HERE navigation
and exact business/MSP/portal destinations. There was no horizontal overflow or
console warning/error; the business page's keyboard skip link focused main.
The viewport override was reset and the existing administrator session preserved.

Retain website rollback
`/srv/8west/www/8westit.com/releases/app-discovery-20260927T203759Z-c417d6e`.
For application rollback, disable new signup/its worker, restore the retained
application/config versions, and preserve verified customers, bindings, outboxes
and additive schema. Website rollback alone does not revoke customer access.

## Protected evidence and operating instructions

- `/srv/8west/backups/business-signup-20261002T111508Z`: complete application,
  config, grants and trigger/routine-inclusive database backups. Scratch restore
  verified all 204 existing tables and 2,718,809 rows on isolated Coastline MySQL;
  existing table checksums/counts were unchanged after the additive migration rehearsal.
- `/srv/8west/backups/business-signup-release-20261002T124000Z`: historical staged
  release receipt, exact source/artifact hashes and migration evidence.
- `/srv/8west/backups/business-signup-activation-20261002`: historical activation
  receipt, protected config backups and restricted-grant evidence. Its pending
  acceptance/website fields describe that earlier checkpoint, not the final state.
- `/srv/8west/backups/business-signup-publication-20261002T140903Z`: exact private
  customer/OIDC acceptance, before/after website inventories, overlay archive,
  publication receipt, public verification and supplemental final acceptance.
  Publication-time pending fields remain historical; the supplement records later
  browser/documentation completion. Access is restricted to root.

Use the [Milepost runbook](../BUSINESS_SUPPORT_ENROLLMENT.md),
[ID worker/activation runbook](https://github.com/Seckcey/8_west_id/blob/94f6fc3332ebec327a78d49b8a400398fae1d9d6/docs/business-customer-signup.md),
[Safeharbor portal runbook](https://github.com/Seckcey/8_west_helpdesk/blob/c1064992526b39e4c93c771b589d13e8ce11af59/docs/customer-signup-portal.md), and
[website enrollment runbook](https://github.com/Seckcey/8westit-website/blob/878adcfed781f35d8f6706a44f82e12ad4ce799a/ops/SUPPORT_ENROLLMENT.md).
Temporary Coastline test containers, restore data, previews and owned desktop
tunnels were removed. Persistent production credentials, timers, release controls
and verified rollback material remain intentionally installed.
