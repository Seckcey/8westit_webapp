<?php
/**
 * The one shared definition of what an automatic network map can contain: device types, markers,
 * link classes, link states and media. The builder only emits these keys. The drawing, the page
 * legend and Westy's legend all read their names and meanings from here, so they cannot disagree.
 */
declare(strict_types=1);

const MP_NETWORK_MAP_MODEL_VERSION = 1;

/** Device types, in drawing priority order (rank). A type comes only from an explicit field, never a name. */
const MP_NETWORK_MAP_NODE_TYPES = [
    'gateway'      => ['label' => 'Gateway or router', 'rank' => 0],
    'firewall'     => ['label' => 'Firewall', 'rank' => 1],
    'switch'       => ['label' => 'Switch', 'rank' => 2],
    'access_point' => ['label' => 'Access point', 'rank' => 3],
    'server'       => ['label' => 'Server', 'rank' => 4],
    'printer'      => ['label' => 'Printer', 'rank' => 5],
    'computer'     => ['label' => 'Computer', 'rank' => 6],
    'phone_tablet' => ['label' => 'Phone or tablet', 'rank' => 7],
    'unknown'      => ['label' => 'Unmanaged or unknown device', 'rank' => 8],
];

/** Markers drawn on a device as well as its type. */
const MP_NETWORK_MAP_MARKERS = [
    'new'      => ['label' => 'New since last look', 'meaning' => 'First seen after the map was last marked reviewed.'],
    'not_seen' => ['label' => 'Not seen since', 'meaning' => 'No source reports this device any more. It stays until someone hides it.'],
];

/** What a link is. Strongest first; a link that several sources report takes the strongest class. */
const MP_NETWORK_MAP_LINK_CLASSES = [
    'confirmed' => ['label' => 'Confirmed', 'meaning' => 'Both ends report it, or UniFi reports the uplink.', 'strength' => 3],
    'reported'  => ['label' => 'Reported', 'meaning' => 'One end reports it.', 'strength' => 2],
    'manual'    => ['label' => 'Manual', 'meaning' => 'Added or confirmed by a person.', 'strength' => 1],
    'inferred'  => ['label' => 'Inferred', 'meaning' => 'Worked out from addresses, not confirmed. Never used for alerts or actions.', 'strength' => 0],
];

/** Whether a link is still seen. */
const MP_NETWORK_MAP_LINK_STATES = [
    'present' => ['label' => 'Current', 'meaning' => 'Seen in the latest data.'],
    'stale'   => ['label' => 'Stale', 'meaning' => 'Its source has not refreshed recently.'],
    'missing' => ['label' => 'Missing', 'meaning' => 'No longer seen.'],
];

/** Only where a source says so; otherwise no medium is shown. */
const MP_NETWORK_MAP_MEDIA = [
    'wired'    => ['label' => 'Wired', 'meaning' => 'UniFi reports a wired connection.'],
    'wireless' => ['label' => 'Wireless', 'meaning' => 'UniFi reports a wireless connection.'],
];

/**
 * Where each link came from, in plain words. 'subnet' and 'unifi_client_ip' are the only inferred bases.
 */
const MP_NETWORK_MAP_LINK_SOURCES = [
    'unifi_uplink'    => 'From UniFi (device uplink)',
    'lldp'            => 'From LLDP',
    'unifi_client'    => 'From UniFi (connected client)',
    'unifi_client_ip' => 'Inferred: UniFi client with the same address',
    'subnet'          => 'Inferred: same subnet as the gateway',
    'manual'          => 'Added by a person',
];

/**
 * Vendor object identifiers (sysObjectID prefixes) that name a device type outright. Deliberately
 * short: a vendor prefix only, never a name, address or port guess.
 */
const MP_NETWORK_MAP_SNMP_TYPE_PREFIXES = [
    '1.3.6.1.4.1.12356.101.' => 'firewall',     // Fortinet FortiGate
    '1.3.6.1.4.1.12356.106.' => 'switch',       // Fortinet FortiSwitch
    '1.3.6.1.4.1.12356.120.' => 'access_point', // Fortinet FortiAP
    '1.3.6.1.4.1.25461.'     => 'firewall',     // Palo Alto Networks
    '1.3.6.1.4.1.8741.'      => 'firewall',     // SonicWall
    '1.3.6.1.4.1.2620.'      => 'firewall',     // Check Point
];

function network_map_node_type_valid(mixed $type): bool
{
    return is_string($type) && array_key_exists($type, MP_NETWORK_MAP_NODE_TYPES);
}
