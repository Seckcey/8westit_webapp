# Automatic client network maps

Milepost builds a network map for each client from what it already sees. Nobody has to ask for one.
Building a map is deterministic code. It needs no AI provider, calls no device and changes nothing on
the network.

## Sources

| Source | What the map uses |
|---|---|
| UniFi Network | Devices (gateway, switches, access points), each device's uplink parent, and connected clients with the device they are attached to |
| SNMP | Saved devices (name, address, base MAC, vendor object identifier), LLDP links with ports, and unmanaged LLDP neighbours |
| Milepost agents | Each computer's name, operating system, addresses, subnet masks and adapter MACs |
| LAN scans | Hosts the latest scan still sees, the scan's gateway, and which agent a host is |

Phones and tablets from Intune are not a source: Milepost stores no network data for them.

The same sources, merged by the same one-device rules, are listed as a table on the client's
**All devices** tab ([All devices](NETWORK_ALL_DEVICES.md)).

## One device, one node

Records are merged by MAC first, then by IP within the client.

- A MAC that two records of the same kind claim (two agents, for example cloned virtual machines)
  is ambiguous and is never used.
- Two agents, two SNMP devices or two UniFi devices are never merged into one node.
- An IP merge happens only when at most one of the records carries a MAC. Two different MACs on one
  address are two devices.

A node's stable key is its managed record (`unifi:<id>`, `snmp:<id>`, `agent:<id>`), otherwise its
MAC. Every other identity it has is kept as an alias, so edits and first-seen dates follow a device
when, for example, a scanned host later gets an agent.

The device type comes only from an explicit field:
- UniFi features;
- a short list of vendor object identifiers (FortiGate, Palo Alto, SonicWall, Check Point);
- the agent's operating system;
- the scan's gateway flag.

Anything else is "unknown".

## Links

| Class | When |
|---|---|
| Confirmed | LLDP from both ends, or a UniFi device uplink |
| Reported | LLDP from one end, or a UniFi client whose MAC matches a device on the map |
| Inferred | A UniFi client matched only by address, or a device in the same subnet as the one gateway the scan found there |
| Manual | Added or confirmed by a person (the editor, a later release) |

Inferred links are labelled as inferred and say why. A device gets one only when it has no other
link, and inferred links never feed an alert, a job or any other action. UniFi reports no uplink or
downlink port, so UniFi links have none. Wired or wireless is shown only where UniFi reports it.

A link is stale when its source has not refreshed recently (UniFi: 15 minutes; LLDP: three hourly
checks), and missing when the latest data no longer has it.

## Saving and refreshing

`cron/network_map_build.php` rebuilds every active tenant's maps, oldest first, within a 4-minute budget.

- **When it runs:** every 10 minutes.
- **Install it** with this line in `/etc/cron.d/milepost` on the application host (a release does not
  install it). It runs as `eightwest-milepost`, with the same lock and log layout as the SNMP health
  rollup:

  ```
  3,13,23,33,43,53 * * * * eightwest-milepost /usr/bin/flock -n /srv/8west/logs/milepost/.network-map-build.lock /usr/bin/php /srv/8west/apps/milepost/current/cron/network_map_build.php >> /srv/8west/logs/milepost/network-map-build.log 2>> /srv/8west/logs/milepost/php-error.log
  ```

  Output is counts only. Exit code 1 means a client or tenant failed and is worth a look in the log.

  `/srv/8west/logs/milepost` is not group-writable, so create the lock and log files first, owned by
  `eightwest-milepost` with mode 0640, exactly as for the SNMP health rollup:

  ```
  sudo install -o eightwest-milepost -g eightwest-milepost -m 0640 /dev/null /srv/8west/logs/milepost/.network-map-build.lock
  sudo install -o eightwest-milepost -g eightwest-milepost -m 0640 /dev/null /srv/8west/logs/milepost/network-map-build.log
  ```

  Without them the job cannot take its lock or write its log, and fails before it builds anything.

- **When the page rebuilds it:**
  - A client with no map yet gets one built when the map is first opened, so maps appear even before
    the cron line is installed.
  - A saved map is always shown at once, with when it was last updated. If it is more than 30 minutes
    old it is rebuilt after the page has been sent (PHP-FPM); without PHP-FPM the cron job refreshes it.
    Nobody waits for a rebuild.
- **Backoff:** a client whose rebuild keeps failing is not rebuilt on every page view. Page views wait
  5, 10, 20, 40 and then at most 60 minutes after each failure; the cron job keeps trying, and the next
  good rebuild clears the count (`2026-11-14_network_map_rebuild_backoff.sql`; until it is applied there
  is no backoff).
- **Locking:** a per-client database lock keeps two builders from running at once.

Tables (`portal/db/migrations/2026-11-13_network_maps.sql`, applied with `deploy.sh --migrate` after
approval):

- `network_maps`: one saved map per client. `map_version` goes up only when the content changes.
- `network_map_nodes`: every device identity seen, with first and last seen times.
  - A device no source reports any more is shown as "not seen since <date>" until someone hides it.
  - At most 48 such devices are shown. Rows unseen for a year are removed.
- `network_map_edits`: administrators' adjustments. The builder never writes this table, so a rebuild
  cannot wipe an edit.

The map JSON keeps a 14-day list of changes since the previous saved version: new devices, devices
gone, links lost and links new. A first build reports none.

## On the page

The client's network page draws the saved map in place of the SNMP diagram (`network_map_presentation.php`).
Until the migration is applied, the page keeps the SNMP diagram. If a map cannot be built, the page
logs the error class and keeps the diagram.

- **Icons and line patterns:** device icons, line patterns and markers all come from
  `network_map_types.php`.
  - Each link class and each stale or missing state has its own dash pattern as well as its colour.
  - Inferred links are dotted and labelled "inferred".
  - Wireless links carry a wireless glyph.
  - New and not-seen devices carry a NEW or GONE badge, and their note says the same in words.
- **Legend:** built from the same definition, so a drawing and its legend cannot disagree.
  - It lists only what this map draws, with "Show all map symbols" for the full set.
  - It is real text, with a sample of each line or icon, readable in light and dark and at phone width.
- **Text list:** says the same as the drawing. Every link has its class, source, ports, state and,
  for an inferred link, its reason. Every device has its type, address, sources and markers.
- **LLDP wording:** each saved SNMP device's LLDP check stays listed. A device that answers
  "unsupported" is described as not reporting its LLDP neighbours over SNMP, never as having LLDP off.

## Westy

Westy's read-only `get_network_topology` tool reads this same saved map, with administrators' edits
applied (`lib/westy_network_tool.php`).

- **Who:** administrators only, on the client's page, and only after an administrator turns on
  Network map in Westy settings (off by default, because it sends the map to the AI provider).
- **What Westy sees:** every device with its type, address, sources and markers; every link with its
  class, source in words, ports, state and medium; the change list with its days; and each saved SNMP
  device's LLDP check. Device text reaches the model only inside one escaped data block of at most
  48 KB. Over that, devices no longer seen go first, then inferred links, then other links, then devices.
- **What Westy says:** it calls inferred links inferred, never fact, and points out changes only from
  the change list ("2 new devices since Tuesday, the shop switch lost its uplink"). A device that
  doesn't report its LLDP neighbours over SNMP is never described as having LLDP off.
- **What Westy draws:** Milepost's own narrow drawing of the map under the reply, with the legend for
  what it draws, from the same definition as the page. The Mermaid text keeps inferred links dotted.
- **Suggested fixes:** Westy may suggest confirming or rejecting an inferred link, or adding a manual
  link, and nothing else. The suggestion is checked against the saved map Westy read, with the editor's
  own validation. The card shows Milepost's device names. An administrator's Accept posts it to
  `network_map_edit.php` like the map's own buttons, and the audit says `source=westy`. Dismiss sends
  nothing. Westy never edits a map itself.
- **Before the migration:** Westy reads the SNMP diagram, like the page. If the map can't be read,
  Westy says so plainly.

## Limits

- 160 drawn devices, infrastructure first.
- 320 links.
- 48 "not seen" devices.
- 2,000 UniFi clients read per connection. Clients that match no device are counted on their access
  point or switch, never drawn.
- 512 KB of map JSON.

Every string from a device, a provider, an agent or a scan is cleaned by `snmp_topology_text()` and
stays untrusted wherever it is shown.
