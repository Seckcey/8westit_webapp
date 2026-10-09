# Westy: selected-computer time (next release)

Westy uses the selected computer's reported timezone for human-readable time
references. A browser, technician, customer account, tenant, or server timezone
must never stand in for that computer. Date-only planning/calendar entries are
outside this contract. Stored receipts, action expiry, signatures, authorization,
and execution deadlines remain UTC and unchanged.

## Endpoint evidence

The Windows agent adds an optional `computer_clock` section to its existing
routine inventory upload. It reads `TimeZoneInfo.Local` after clearing the .NET
timezone cache; it does not run a device job or change any Windows setting.
Collection failure omits usable clock evidence without failing hardware inventory.
No heartbeat, new API route, database column, migration, or provider call is needed.

```json
{
  "schema": "milepost.computer_clock.v1",
  "timezone_kind": "windows",
  "timezone_id": "Pacific Standard Time",
  "utc_offset_seconds": -25200,
  "supports_dst": true,
  "observed_at": "2026-07-01T12:00:00Z"
}
```

The normalizer also accepts the same versioned shape with `timezone_kind: iana`.
Existing agents that do not send it remain supported and show the UTC fallback.
This change does not update the macOS/Linux collectors or claim that older agents
already supply timezone evidence. Windows inventory normally refreshes every six
hours; a timezone change is visible after the next routine inventory. It is not
a live measurement of the endpoint clock or proof of clock synchronization.

Windows IDs are translated using the 139 global (`territory=001`) mappings from
[Unicode CLDR release 48](https://github.com/unicode-org/cldr/blob/release-48/common/supplemental/windowsZones.xml).
The derived map and Unicode license live in `portal/resources/windows-timezones*`.
The mapping identifies a timezone rule set, not the person's physical location.
The reported offset must agree with the mapped zone at the reported instant.
Unknown/custom IDs, invalid dates, mismatched offsets, and disabled automatic DST
that conflicts with the mapped zone yield unavailable evidence instead of a guess.
Historical timestamps use the zone rules at their own instant, not today's offset.

## Customer computer-list contract and rollout order

The existing customer `devices` result gains an optional `computer_time` field.
It is `null` when unavailable. A valid value contains only:

```json
{
  "schema": "milepost.computer_time.v1",
  "timezone": "America/Los_Angeles",
  "reported_timezone": "Pacific Standard Time",
  "observed_at": "2026-07-01T12:00:00Z",
  "received_at": "2026-07-01T12:00:02Z",
  "expires_at": "2026-07-01T20:00:02Z",
  "server_now": "2026-07-01T12:01:00Z",
  "source": "agent_inventory"
}
```

The existing authenticated tenant/customer/device query supplies the inventory;
no browser-provided zone or device reference is trusted as timezone evidence.
Inventory older than eight hours, receipt times over 30 seconds in the future,
or endpoint/receipt clock skew greater than five minutes produce the UTC fallback.
This freshness policy affects display only, never permission to do authorized work.

Safeharbor's strict consumer must accept the optional field **before** a Milepost
producer release. Old producer/new consumer combinations keep working. New
producer/old strict consumer combinations are incompatible. Coordinate the paired
release and rollback through the app owners; do not enable the producer first.

No production release, signing, installer version cut, physical-device acceptance,
or live provider configuration change is part of this implementation task.

## Validation

Run `php portal/tests/computer_clock_test.php`,
`node --test tests/repo/computer_clock.test.js`,
`php portal/tests/computer_clock_projection_test.php`,
`php portal/tests/inventory_test.php`, and
`pwsh -File agent/EightWestAgent.Tests/ComputerClock.Tests.ps1`.
Build `agent/EightWestAgent/EightWestAgent.csproj` in Release configuration.
The synthetic checks cover UTC, Windows and IANA zones, half-hour offsets, both
DST boundaries and the repeated fall hour, different selected computers,
unknown/malformed/stale/skewed evidence, server-zone independence, and legacy
inventory. No endpoint clock/timezone or production data is changed by these tests.

The actual device projection and diagnostics driver run in a disposable config
copy and SQLite memory database. A different tenant is refused before the
inventory query; missing inventory remains unknown. Technician diagnostics
receive a deterministic current-time context and localized alert-opened times.
Their fixed system prompt, approval fingerprint, dispatch, and UTC history are
unchanged. The existing diagnostics and workflow-driver suites remain required.
