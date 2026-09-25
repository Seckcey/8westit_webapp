# UniFi Network in Milepost

This first release adds an administrator-only UniFi page to every customer's Network monitoring page. Each connection belongs to one MSP tenant and one customer. A customer can have several connections for different consoles or UniFi sites. RPM is the first intended live pilot; no other customer is connected automatically.

## What it does

- Lists adopted gateways, switches and access points, their reported connection state, model, IP/MAC address, firmware version and available updates.
- Lists currently connected wired, wireless, VPN and Teleport clients returned by UniFi.
- Refreshes approximately every five minutes, with an explicit last-success time, paused state and stale/error state.
- Links a device to an existing SNMP record only when its MAC matches exactly one record in the same customer and selected location. It does not create or modify SNMP records.
- Opens the console in UniFi for administrative changes.

This version does not change networking, restart devices, install firmware, control Wi-Fi, create alerts/tickets, or show cameras. It does not claim independent WAN availability or internet-quality measurements. Network configuration and Protect viewing are later releases.

## Connect a customer

1. Open the customer profile, Network monitoring, then **UniFi Network**.
2. In UniFi Site Manager API settings, create a key scoped to Network and the intended customer's site. Prefer separate customer keys. Confirm the actual selected permissions before creating it. A personal key must have owner access to the console; an organization key needs access in that organization.
3. Enter a connection label, the console link (or its ID), and the API key into Milepost's password field. Do not send the key through chat, tickets or source control.
4. **Verify and save key** checks the official site-list endpoint and stores an encrypted key. Monitoring is still off.
5. Select the verified UniFi site and optionally the customer's Milepost location. **Save and start monitoring** explicitly enables that connection.
6. Wait for a complete refresh and verify devices against the console. A saved key or queued refresh is not proof of an operational connection.

Keys are not redisplayed. Replacement keys are verified before storage and pause the connection until its site is confirmed again. Pausing retains cached data; removing a connection deletes its saved key and cache and releases the site assignment. Revoke the provider key in UniFi when it is no longer needed.

The database prevents one tenant's same console/site from being assigned to two customers. Customer and tenant ownership are checked on every operation. Administrators must still select the correct site during setup.

## API and credential boundaries

The transport uses the official cloud connector at `https://api.ui.com/v1/connector/consoles/{id}/proxy/network/integration/v1/...`, with `X-API-Key`. Only GET reads of sites, devices, clients and WAN names are allowlisted; this release collects sites, devices and clients. TLS verification stays on, redirects are forbidden, and arbitrary destinations/configuration endpoints are unavailable.

Credentials use AES-256-GCM and a dedicated 32-byte master key, with tenant, customer, console and random connection reference authenticated in the envelope. Only selected inventory fields are persisted. Provider bodies, API keys and encrypted keys are excluded from the browser projection and audit messages.

Complete pagination is required. Duplicate IDs, changing totals, malformed or oversized responses fail without replacing the previous complete inventory. The initial supported per-site size is 500 network devices and 2,000 connected clients. A global worker lock, request/time budget, five-minute rescheduling and rate-limit handling bound the reader. Large deployments may refresh later than five minutes and are explicitly stale after fifteen minutes without success.

Disabling, replacing a key or reassigning a site increments the connection revision. A delayed response cannot overwrite that newer state. Site reassignment clears the former site's cache and successful-read time. Tenant suspension or closure also pauses its connections and increments their revisions; reactivation does not resume polling automatically. Activation locks the tenant row to serialize with those transitions. No API write operation exists in this transport, even if the supplied UniFi key itself has broader privileges.

## Release and operations

The additive migration is `unifi_network`: `portal/db/migrations/2026-09-25_unifi_network.sql`. The protected workflow pins its checksum/size, verifies prerequisites and structural invariants, requires a verified backup and records its receipt. Partial, drifted or unreceipted existing schemas fail closed.

Before dispatching that migration, sync and hash-check these exact-target server files: `migration_lib.sh`, `remote_migrate.sh`, `apply_unifi_network_migration.php`, and `unifi_migration_invariants.php`. Use the existing protected deployment workflow with its current-main/green-CI gate, verified live SHA and normal rollback path. Tooling attestation: `SYNCED MILEPOST UNIFI NETWORK TOOLS FOR <target SHA>`. Migration confirmation: `APPLY MILEPOST UNIFI NETWORK MIGRATION`.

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

No synthetic test substitutes for a real RPM API read. Live connection and release evidence must be recorded below after acceptance.

Official references: [Network API 10.6.106](https://developer.ui.com/network/v10.6.106/openapi.json), [UniFi connector](https://developer.ui.com/protect/v7.3.47/connectorget), [Site Manager](https://developer.ui.com/site-manager/v1.0.0/overview).
