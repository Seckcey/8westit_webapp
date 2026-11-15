# One device list per client: All devices

**All devices** is the first tab of a client's Network row, for administrators only
(`network_inventory.php?id=<client>`). It lists every device Milepost already knows on the client's
networks, one row per real device. It is read-only: it changes no device and no saved record, and it
reads nothing new from UniFi or any device. Technicians keep the Found by scan page.

## Sources

| Source | What the list uses |
|---|---|
| Milepost computers | Name, local address, last check-in, and the adapter MACs from the saved inventory |
| LAN scan | Address, MAC, host name, the scan's system guess, open ports, gateway flag, and the computer the scan matched |
| SNMP | Saved devices, including those Device scan found on a client's other networks: name, vendor, model, base MAC, primary address, reachability |
| UniFi Network | The snapshot this client's own connections already saved: network devices (name, model, address, MAC, state, firmware, updates) and connected clients (name, address, MAC, connection type) |

Every read carries the tenant and the client and goes through the tenancy seam
(`portal/lib/network_inventory.php`):
- Computers and LAN scan nodes are read only through the client row (`lan_nodes` has no tenant column).
- A scan node counts only when a computer of the same tenant reported it.
- A scan node's matched computer counts only when it is one of this client's computers.
- A UniFi snapshot is the client's own connection's. A site change clears it.

## One device, one row

The merge is pure code (`portal/lib/network_inventory_merge.php`). In order:

1. The same record is one device. So is the same Milepost computer, which includes its adapters'
   MACs and a scan node matched to it, if the match can be trusted. The LAN scan matches a node to a
   computer by address before MAC, with no recency or site check. So a phone on an offline laptop's
   old address could carry the laptop's id. The list keeps the match only when all of these hold:
   - The node and the computer are not at known, different sites.
   - The node has no MAC, or its MAC is one of the computer's own adapter MACs.
   - If the computer has no known adapter MAC, the node is at the computer's current address and the
     computer is online.
2. The same MAC is one device, but two Milepost computers never share a row. A MAC that two computers
   report belongs to neither (the LAN scan matcher's rule). The same MAC joins even across sites:
   that is a laptop that moves between offices.
3. Rows at the same IPv4 address join only when two things are true:
   - Both were seen in the last 7 days.
   - Nothing at that address says they are different devices.

   These pairs are different devices:
   - two MACs
   - two Milepost computers
   - two records from the same source
   - two rows at known, different sites (the same 192.168.1.1 in two offices, for example)

   When any such pair is at an address, nothing there joins. Apart from sites, this is the network
   map's rule too ([network map](NETWORK_MAP.md#one-device-one-node)).

Each record's site is the Milepost site it was seen at:
- a computer: its own site
- an SNMP device: its own site
- a LAN scan node: the site of the computer that ran the scan
- UniFi: the connection's local site

An unset site is unknown, and an unknown site never splits rows. All-zero, broadcast and multicast MACs
never identify a device.

## Names and status

- A Milepost computer always names its row. Its own check-in gives the row's status and its last seen.
  Nothing from a scan, SNMP or UniFi renames it.
- Other rows are named by SNMP, then the UniFi device, then the UniFi client, then the scan's host name.
  A row with no name shows its address (or MAC) in quiet text.
- **Type** is the most specific one any source gives, in this order: Milepost computer, Router, Switch,
  Access point, Network device, Computer (the scan's guess), Unknown.
- **Online** means:
  - for a computer: checked in within 2.5 times its check-in interval
  - for an SNMP device: reachable
  - for a scan node: online in the latest scan
  - for a UniFi device or client: online in a snapshot from the last 15 minutes

## On the page

`portal/lib/network_inventory_view.php` draws the page:
- **Columns:** Name, Type, Address, Status, Seen by, and **Show details**. Show details lists other
  addresses, MACs, the scan's guess, open ports, vendor, model, firmware, updates and connection type.
- **Links:** a computer's name opens the computer. Each "Seen by" tag opens that source's own record:
  the computer page, the saved SNMP device, the UniFi page, or Found by scan.
- **Filter:** by source, with a count for each source (`&seen=Milepost`, `SNMP`, `UniFi` or `Scan`).
  The address is checked as strictly as the client id: any other field, order or value is a 404.
- **Phones:** each device becomes a card, using the shared `data-phone="stack"` table.
- **Empty list:** names the next step (connect UniFi, turn on Device scan, or run a LAN scan). A read that
  fails says so plainly and logs only the error class.
- **Escaping:** every device string is cleaned of control, bidi and zero-width characters
  (`network_inventory_text()`, the network map's rule), and is printed only through `e()`.

## Limits

- 1,000 rows on the page, with "Showing the first 1,000 of N devices."
- 5,000 records read per source, newest first.
- 8 UniFi connections per client, and 16 adapter MACs per computer.
- No Westy tool reads the list, and there is no export.

## Tests

- `portal/tests/network_inventory_test.php`: the merge.
- `portal/tests/network_inventory_view_test.php`: the address and the markup.
- `portal/tests/network_inventory_db_test.php`: MySQL. Another tenant's or client's same MAC or address
  never merges or shows, and every table's checksum is the same after a read.
- `tests/repo/network_inventory_page.test.js`: runs the real page under PHP's built-in server.
- `tests/repo/network_inventory.test.js`: the guard. No writes, reads only through the seam,
  administrators only, every printed value through `e()`, and nothing else uses the list.
