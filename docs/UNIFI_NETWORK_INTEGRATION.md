# UniFi Network in Milepost

This first release adds an administrator-only UniFi page to every customer's Network monitoring page. Each connection belongs to one MSP tenant and one customer. A customer can have several connections for different consoles or UniFi sites. RPM is the first intended live pilot; no other customer is connected automatically.

## Account-wide Site Manager option — deployed, owner key connected

The deployed release adds a separate, tenant-owned **UniFi account sites** page linked from each client UniFi page. An administrator can enter one Site Manager key, review its discovered sites, and explicitly assign each site to one Milepost client. Assignments are reversible and cannot silently move a site between clients. Saved Site Manager counts appear on the mapped client's page with their last successful check and stale/error context. The existing per-client Network connections, keys, detailed device/client inventory and RPM monitoring continue unchanged.

The additive `2026-09-25_unifi_account_sites.sql` migration and original portal release shipped at `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`. The owner subsequently connected a separate Site Manager account key and discovered 18 sites. The provider UX and friendly-name release shipped at `b671af852a9ee8f529ec561542e7c1d0a92ead65`; an ordinary signed-in refresh enriched all 18 saved sites without changing the encrypted key, revision, site IDs or zero client mappings. Release evidence records both protected deployments and signed-in checks. In an earlier read-only probe, the existing RPM Network-scoped key received HTTP 403 from Site Manager `GET /v1/sites`; it was preserved and is not the account-wide key.

The account-sites migration follows the already deployed `unifi_network` schema and ships as plain SQL with its code: `bash deploy/deploy.sh --migrate portal/db/migrations/2026-09-25_unifi_account_sites.sql`. The deploy script dumps the database before it applies the file ([deploy/README.md](../deploy/README.md)). Apply it before enabling the new page, then verify the existing `unifi_connections` rows are unchanged. If the app must roll back, disable account reads and restore the prior application release while retaining the additive tables, their encrypted key and the database dump; do not drop mapped history as a rollback shortcut.

Site Manager [lists account-visible sites](https://developer.ui.com/site-manager-api/listsites/) and summary counts. [UniFi distinguishes that API from detailed per-application Network APIs](https://help.ui.com/hc/en-us/articles/30076656117655-Getting-Started-with-the-Official-UniFi-API). **One account key currently supplies discovery and saved summary counts only; it does not replace the per-client Network credentials for detailed inventory.** The IDs from Site Manager are not the detailed Network site's UUIDs. Mapping an account site does not by itself enable detailed inventory, actions, or Internet tests. A Network key and console supported by the connector remain necessary for those details. Coverage depends on the account's actual permissions, remote management and console firmware; sites absent from discovery remain unassigned. Only explicit admin selections create a Milepost mapping.

The account key is encrypted server-side with the existing dedicated UniFi master key and tenant/account authenticated data. Only a bounded allowlist of site labels, host identifiers, permission labels and count fields is cached. Cursor pagination must complete before replacement of the cache; a failed read retains the previous snapshot and timestamp. The existing UniFi sync worker refreshes a configured account approximately every five minutes under its global lock and request budget. Keep the original customer Network key until its replacement has independently passed detailed inventory acceptance.

## What it does

- Lists adopted gateways, switches and access points, their reported connection state, model, IP/MAC address, firmware version and available updates.
- Lists currently connected wired, wireless, VPN and Teleport clients returned by UniFi.
- Refreshes approximately every five minutes, with an explicit last-success time, paused state and stale/error state.
- Links a device to an existing SNMP record only when its MAC matches exactly one record in the same customer and selected location. It does not create or modify SNMP records.
- Lists the site's networks (name, VLAN, private IPv4 range, on or off), read about once an hour, which Device scan can offer as suggestions.
- Opens the console in UniFi for administrative changes.

This version does not change networking, restart devices, install firmware, control Wi-Fi, create alerts/tickets, or show cameras. It does not claim independent WAN availability or internet-quality measurements. Network configuration and Protect viewing are later releases.

## Connect a customer

1. Open the customer profile, Network monitoring, then **UniFi Network**.
2. In UniFi Site Manager API settings, create a key scoped to Network and the intended customer's site for detailed inventory. A separate account-wide Site Manager key may be used for the mapped summary view above; the RPM Network key is not such a key. Confirm the actual selected permissions before creating either key. A personal key must have owner access to the console; an organization key needs access in that organization.
3. Enter a connection label, the console link (or its ID), and the API key into Milepost's password field. Do not send the key through chat, tickets or source control.
4. **Verify and save key** checks the official site-list endpoint and stores an encrypted key. Monitoring is still off.
5. Select the verified UniFi site and optionally the customer's Milepost location. **Save and start monitoring** explicitly enables that connection.
6. Wait for a complete refresh and verify devices against the console. A saved key or queued refresh is not proof of an operational connection.

Keys are not redisplayed. Replacement keys are verified before storage and pause the connection until its site is confirmed again. Pausing retains cached data; removing a connection deletes its saved key and cache and releases the site assignment. Revoke the provider key in UniFi when it is no longer needed.

The database prevents one tenant's same console/site from being assigned to two customers. Customer and tenant ownership are checked on every operation. Administrators must still select the correct site during setup.

## API and credential boundaries

The transport uses the official cloud connector at `https://api.ui.com/v1/connector/consoles/{id}/proxy/network/integration/v1/...`, with `X-API-Key`. Only GET reads of sites, devices, clients and WAN names are allowlisted, plus one adopted device's details (`GET /v1/sites/{siteId}/devices/{deviceId}`, getAdoptedDeviceDetails), which is the only read endpoint in the official Network API that reports a device's uplink parent (`uplink.deviceId`). The API reports no uplink or downlink port, so none is stored. Uplinks are read for sites of up to 32 devices, one read per device after the inventory, from their own budget of 64 detail reads per worker run (separate from the 80-request inventory budget, so three sites still refresh per run); if any of those reads fails, the inventory is still saved and the previous complete set of uplinks is kept with its older time. This release collects sites, devices, clients and device uplinks. TLS verification stays on, redirects are forbidden, and arbitrary destinations/configuration endpoints are unavailable.

**Networks (for Device scan).** The reader also lists the site's networks (`GET /v1/sites/{siteId}/networks`, getNetworksOverviewPage) and reads each gateway- or switch-managed network's details (`GET /v1/sites/{siteId}/networks/{networkId}`, getNetworkDetails) for its `ipv4Configuration.hostIpAddress` and `prefixLength` (field names from the official OpenAPI spec, Network API 10.4.57). Only each network's id, name, VLAN, how UniFi manages it, whether it is on, and its private IPv4 range are stored, in the snapshot's `networks` block. DHCP, NAT/WAN, zones, Wi-Fi settings and public ranges are never stored; a VLAN-only (UNMANAGED) network is kept with no range. Networks are read after the inventory and uplinks, at most once an hour, for sites with at most 32 networks, from their own budget of 40 network reads per worker run, and they stop while fewer than 20 seconds of the run remain, so a slow console never takes the time later sites need for their inventory. A failed read keeps the last complete list with its older time and the reason, never fails the inventory refresh, and is not tried again for 30 minutes (the block records `attempted_at`), so a console that refuses, limits or times out is not asked up to 33 times every five minutes. Only a read cut short by the worker's own budget or time reserve tries again at the next refresh. The client's UniFi page lists them under **Networks**. Device scan offers them as suggestions only, and counts one as the client's only while its list was read in the last 24 hours from the connection's current site, with the connection enabled and still this client's ([controller](SNMP_HEALTH_PILOT_CONTROLLER.md#network-scanning-for-every-client)). A console whose Network version lacks these endpoints, or a key without the permission, shows a plain reason; Device scan then takes networks typed by hand.

Credentials use AES-256-GCM and a dedicated 32-byte master key, with tenant, customer, console and random connection reference authenticated in the envelope. Only selected inventory fields are persisted. Provider bodies, API keys and encrypted keys are excluded from the browser projection and audit messages.

Complete pagination is required. Duplicate IDs, changing totals, malformed or oversized responses fail without replacing the previous complete inventory. The initial supported per-site size is 500 network devices and 2,000 connected clients. A global worker lock, request/time budget, five-minute rescheduling and rate-limit handling bound the reader. Large deployments may refresh later than five minutes and are explicitly stale after fifteen minutes without success.

Disabling, replacing a key or reassigning a site increments the connection revision. A delayed response cannot overwrite that newer state. Site reassignment clears the former site's cache and successful-read time. Tenant suspension or closure also pauses its connections and increments their revisions; reactivation does not resume polling automatically. Activation locks the tenant row to serialize with those transitions. No API write operation exists in this transport, even if the supplied UniFi key itself has broader privileges.

## Release and operations

The additive migration is `portal/db/migrations/2026-09-25_unifi_network.sql`. It ships as plain SQL with its code: `bash deploy/deploy.sh --migrate portal/db/migrations/2026-09-25_unifi_network.sql`. The deploy script dumps the database before it applies the file and puts the code back by itself if its checks fail ([deploy/README.md](../deploy/README.md)).

Runtime configuration is separate from application deployment:

```php
'unifi_network' => [
    'enabled' => true,
    'credential_master_key_b64' => '<dedicated random 32-byte key, base64 encoded>',
],
```

Generate and store that key directly on the server, with the existing protected config ownership and permissions; never print it. Back it up securely before saving customer keys. Losing it makes the saved keys unusable. Do not replace it as an ordinary key rotation.

Run `current/cron/unifi_sync.php` as `www-data` once a minute. Output contains counts/fixed error categories only. Setting the global switch false stops reads and new setup; pausing or removing existing connections stays available. Rollback disables the worker/global switch before restoring the application release; preserve the additive table and encryption key.

## Evidence and limits

Synthetic MySQL 8 tests cover two customers in one MSP plus another MSP, IDOR read/write/removal denial, foreign location denial, duplicate site assignment, ambiguous MAC matches, encrypted credential rotation, stale-data preservation, delayed-response fencing, site reassignment and suspension. Pure tests cover encryption/AAD tampering, URL/header validation, pagination failure and HTML escaping. Repository guards verify admin/CSRF entry, GET-only transport and migration pins.

No synthetic test substitutes for a real RPM API read. Release acceptance and provider acceptance are recorded separately below.

Official references: [Network API 10.6.106](https://developer.ui.com/network/v10.6.106/openapi.json), [UniFi connector](https://developer.ui.com/protect/v7.3.47/connectorget), [Site Manager](https://developer.ui.com/site-manager/v1.0.0/overview).

## Release evidence — 2026-09-25 UTC

- [PR #545](https://github.com/Seckcey/8westit_webapp/pull/545) merged as `06e4351d8bfe27230b627ce1998d0c74eeccdb1e`. [PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/36085096761) and [main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/36085665985) passed.
- [Protected deployment 36086282808](https://github.com/Seckcey/8westit_webapp/actions/runs/36086282808) verified the logical backup, applied the additive empty table, verified its exact S2 schema and deployed that same SHA. The verified production host was `milepost-ec2` / `ip-172-31-31-195`; its release-state file matches.
- Migration receipt: `milepost-migration-receipt-20260925T022718Z-06e4351d8bfe27230b627ce1998d0c74eeccdb1e.json`. Application rollback backup: `milepost-backup-20260925T022726Z-06e4351d8bfe27230b627ce1998d0c74eeccdb1e.4U7N7r`.
- Runtime setup enabled only the new UniFi section and generated its encryption master directly on the server. All other configuration compared equal. Protected before/after copies are in the existing root-only config-backups directory; the live config remains `mpdeploy:www-data 0640`.
- `/etc/cron.d/milepost-unifi-network` runs the reader once a minute as `www-data`. Both the manual empty run and scheduled runs returned `checked=0 failed=0 failed_tenants=0`. Apache is active and the public login returned HTTP 200.
- Signed-in navigation passed for RPM (customer 1) and Nexgen (customer 4): customer profile → Network monitoring → UniFi Network. Each page displayed its own customer and independent empty setup form. No page error overlay or new application console error appeared; older browser-extension message-channel errors predated this deployment.
- Synthetic desktop, 390px mobile and dark-mode checks verified inventory tables, connected-client disclosure, connection settings and no horizontal page overflow after the mobile fix. Real production rendering was also inspected. MySQL isolation tests include separate customers in one tenant and another tenant; tenant lifecycle tests passed all 146 assertions.
- Older long-form console IDs observed in other customer sites are accepted as well as RPM's UUID console ID. Console IDs are canonicalized before storage.

At the initial 02:30 UTC release checkpoint there were zero connections. A Network-only, RPM-only key with October 24 expiration had been prepared but not created. The following acceptance supersedes that waiting state and records the actual owner-created key settings.

## RPM provider acceptance — 2026-09-25 03:11 UTC

The owner created the key and supplied it through the signed-in Chrome page. The displayed value was transferred directly to RPM's Milepost password field without printing it or placing it in source, logs, documentation or chat. The provider accepted the site-list read and Milepost saved the credential encrypted.

The actual key is named `8 West IT 365 - RPM Network`, scoped only to RPM, with **Network and Protect** application access and **Never** expiration. These differ from the previously prepared form. No provider permissions were changed during acceptance. This implementation still calls only its allowlisted Network inventory GET endpoints.

Connection 1 belongs to tenant 1 / customer 1 and is explicitly assigned to the verified UniFi `Default` site and Milepost location 1 (`9647 Prospect Dr.`). It is enabled. A database check confirmed exactly one connection, with zero connections for all other customers.

The scheduled worker's first complete read succeeded at **03:11:02 UTC**, reporting `checked=1 failed=0 failed_tenants=0`. The persisted snapshot and signed-in RPM page agree:

- Three network devices, all ONLINE: RPM (UDM Pro), Server Closet AP (AC Pro), and Shop AP (AC Pro). Device names, models and online state were compared with the live UniFi device list.
- Nine connected clients; expanding the client section rendered nine rows.
- Zero available firmware updates. Firmware displayed as 5.1.33 for the gateway and 6.8.2 for both access points.
- No connection failure code. The next refresh was scheduled five minutes after success.
- The page displayed Connected and the successful-refresh timestamp, with meaningful rendered content, working disclosure controls and no new application console errors.

RPM's two existing SNMP records remain unchanged. Both have an empty saved `base_mac`, so the integration correctly leaves the SNMP-history link blank rather than guessing by IP or name. The gateway address shown by the API is its reported WAN address; the UniFi device-list UI shows its LAN address. Neither value is rewritten by this reader.

This completes the RPM read-only Network pilot. Other customers remain available for individual connection setup. Camera viewing, network-changing commands and SNMP identity enrichment are not part of this acceptance.

## Provider UX follow-up — deployed and visually accepted (2026-09-25)

The Astra follow-up keeps the existing Milepost theme and read-only provider transport.
Account discovery now shows separate discovered, mapped, unassigned and missing-site counts.
Search and mapping-state filters operate on the saved, tenant-scoped list; missing mappings
remain reviewable. When no clients exist, the page links to client setup instead of showing
an empty required selector. Account-key replacement is a collapsed secondary control.
The extracted `portal/lib/unifi_account_view.php` receives the same scoped projections;
authentication, CSRF, credential handling and writes remain in `unifi_account.php`.

Client Network views label recent results as **Recent saved inventory**, reject future or
invalid timestamps as freshness evidence, and explain when no inventory has arrived.
Refresh and Open in UniFi remain primary review actions. Pause/removal live in connection
settings, with the existing removal confirmation preserved. Device rows stack with labels
on narrow screens. Add-connection setup is collapsed when connections already exist.

Optional JavaScript provides site filters and an explicitly unconfirmed pending state for
POST forms. It prevents repeated submission of the same pending form, respects canceled
confirmations and restores controls after browser back navigation. It creates no background
requests; forms still work without JavaScript. Server authorization is unchanged.

Validation: `php portal/tests/unifi_network_test.php` covers rendering, escaped provider/client
labels, mapping counts, empty states, CSRF preservation and freshness boundaries.
`node --test tests/repo/provider_views.test.js tests/repo/unifi_network.test.js` covers filters,
canceled confirmations, pending submissions, restoration and existing controller/transport guards.
These are source/contract checks, not visual acceptance.

The signed-in production baseline was inspected in Chrome at desktop and 390px widths.
At 390px the Network table needed horizontal scrolling (415px content in 305px), and
expanding saved connected clients worked with no captured console warnings/errors.
That paragraph records the pre-release baseline. After the protected release, signed-in Chrome
desktop and 390px checks confirmed the changed Network cards and labelled device rows without
horizontal page overflow or captured application console errors. The earlier security-rejected
local synthetic preview was not retried. The release changed no account key, mappings,
monitoring setting or per-client Network credential.

## Site names and card directory — deployed and visually accepted (2026-09-25)

Site Manager may return `meta.name=default` even when its console has a useful name. Discovery now
reads both `/v1/sites` and `/v1/hosts` on the fixed `api.ui.com` HTTPS destination. Each list is bounded
to ten pages and 1,000 records; cursor validation, response-size limits, TLS verification and GET-only
transport remain enforced. Duplicate or malformed identities and incomplete pagination fail discovery.
Only the sanitized `reportedState.name` is retained from host records, joined to the site's canonical
`hostId` by exact equality. No IP/name guessing, raw host payloads or provider writes are involved.

Useful site descriptions take precedence over internal site names. Generic, numeric or unnamed sites
use the matched console name; unavailable names show a distinct site-ID suffix and an explicit
unavailable label. Existing JSON snapshots remain readable without migration. A normal **Refresh
discovered sites** after release populates their new `host_name` field. If either provider list fails,
refresh preserves the complete saved inventory, successful timestamp and assignments and surfaces
the error. A missing host match keeps the site with an empty console name instead of inventing one.

The responsive directory presents one card per site, with title, mapping state, three saved counts,
expandable identity and an explicitly labelled client selector. Missing counts say **Not reported**.
Saved counts are not live Network health, and mapping state does not imply protection or connectivity.
Mapped cards link to their client view and keep removal behind **Manage mapping** with confirmation.
Search includes saved site and console names plus identities; existing filters and CSRF forms remain.

Pure PHP regressions cover title precedence, exact host matching, escaping, projection minimization,
pagination, transport allowlisting, unavailable names/counts and retained mapping IDs. The MySQL
lifecycle suite covers enrichment without key/revision/mapping changes and failure after a successful
site read without snapshot loss. Existing JavaScript contracts cover filters and pending forms.

Signed-in production acceptance confirmed readable titles on all 18 cards after one ordinary
administrator refresh, search and clear-filter behavior, 390px single-column layout without
horizontal overflow, and keyboard expansion with visible focus. No client mapping was submitted.
The rejected synthetic preview remains unused. See the deployment receipt for exact release and
owner-activation evidence.
