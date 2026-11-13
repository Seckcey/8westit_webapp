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
- **Install it** with this line on the application host (a release does not install it):

  ```
  0,10,20,30,40,50 * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/network_map_build.php 2>&1 | /usr/bin/logger -t milepost-network-map
  ```

- **When the page rebuilds it:** opening a map rebuilds it when it is missing or more than 30 minutes
  old, so maps appear even before the cron line is installed.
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

## Limits

- 160 drawn devices, infrastructure first.
- 320 links.
- 48 "not seen" devices.
- 2,000 UniFi clients read per connection. Clients that match no device are counted on their access
  point or switch, never drawn.
- 512 KB of map JSON.

Every string from a device, a provider, an agent or a scan is cleaned by `snmp_topology_text()` and
stays untrusted wherever it is shown.
