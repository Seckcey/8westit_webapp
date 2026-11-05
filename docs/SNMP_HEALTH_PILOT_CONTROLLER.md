# SNMPv3 health monitoring controller

The owner starts and stops health polling for a fixed set of saved devices. Deployment alone leaves
polling off. Use `start-monitoring` for ongoing health monitoring and `start` for a finite pilot.

## What it protects

- Only the tenant, client, RPM-DC1 agent, profiles, collectors, saved devices, and private IPs named
  in the command can be enabled. The database must show those exact relationships.
- Each target must have its own saved `/32` profile, collector, device and address. Every SNMP
  profile and collector starts off. An unfinished SNMP operation or a held lease blocks activation.
- The collector must be online and advertise `snmp_collector` on a canonical stable Windows 1.x
  build at or above `1.21.0`. The signed `1.26.24` build implements the existing health, interface
  and LLDP wire contracts. Interface and LLDP also require their dedicated capabilities and a
  finite pilot admission. This controller leaves both features off.
- Every selected credential must already be active SNMPv3 authPriv. The controller never reads or
  prints the encrypted credential value.
- The protected health-schema introspector must report the exact five-table schema with no drift.
- The config edit changes only the literal `polling_enabled` boolean. Discovery, v2c, interfaces,
  LLDP and network rules must be off. Ongoing admission also requires network alerts off. The
  credential key must already be ready. The controller accepts only the reviewed
  `mpdeploy:eightwest-milepost` config directory (`0750`) and regular, single-link config file (`0640`).
  Secret-bearing bytes are staged as `0600`; immediately before publication, the controller verifies
  that the directory, original file identity, ownership, mode, link count, size, and content hash have
  not changed.
- The composed production config needs a literal three-gate overlay in its existing
  `array_replace_recursive` call. A protected preparation step adds the three already-false
  booleans, verifies the entire evaluated config is identical, and retains the exact original bytes
  for rollback. The dynamic source continues to supply the key and other settings. The controller
  edits only `polling_enabled` and refuses a competing outer SNMP override.

The controller uses `/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock`
under `mpdeploy:mpdeploy` `0750` deploy-state and the fixed `milepost:snmp-health-pilot` database
lock. Run manual audits and starts under the host's `/run/lock/8west-deploy.lock` flock as shown
below. The normal deploy carrier uses that flock and refuses to run while the admission or Stop
marker exists. Stop first and verify cleanup before a portal deploy or rollback. After the release,
repeat the audit and deliberately resume the same admission. Run emergency Stop directly so it can
publish the marker immediately.

One-time SNMP login tests share the activation fence without becoming recurring monitoring. A new
test takes the pilot's fixed database lock, so it either commits before pilot preflight sees it or is
refused while activation owns the lock. Pending offers, claims, credential materialization, and
renewals are disabled whenever the stop marker exists or the fixed pilot-state path exists in any
form, including an expired, malformed, unreadable, or symlinked object. Release remains available.
An already-returned terminal report may finish the exact fenced test because that stores no device
inventory, creates no new work, and makes a retry idempotent.

## Admission and lease limits

Both start modes atomically write secret-free state to
`/srv/8west/apps/milepost/snmp-health-pilot-window.json` before enabling work. It must be a regular,
single-link `root:eightwest-milepost` `0640` file under the `root:eightwest-milepost` `0755` Milepost
directory.
Its target records pin the reviewed non-secret credential ID, SNMPv3 security and algorithm choices,
and polling interval. The state carries no username, password, encrypted secret or credential key.

`start` still accepts 24, 48 or 72 hours and creates a verified transient auto-stop timer. The
persistent UTC deadline survives a reboot and caps all leases and credential envelopes. An expired
pilot must finish Stop cleanup before either start mode can run again.

`start-monitoring` requires its own confirmation and a quiet finite timer and service namespace.
Its admission ID persists across reboots until an operator stops it. Each health poll still gets a
short lease and a shorter credential envelope. Claims, credentials, renewals and reports check
current tenant/client/agent, the pinned profile and target, credential metadata and the exact lease
generation. Missing, malformed, retired or unsafe state, Stop, and conflicting config gates
disable the relevant runtime paths. Lease release remains available. Ongoing admission grants
health polling only.

## Owner commands for the approved RPM scope

The release owner first verifies the deployed source, normal release lock and current collector
heartbeat. Before changing the Milepost directory group, record its exact device/inode, owner,
group and mode, confirm the runtime group from `getent group eightwest-milepost`, and verify that
the Stop path is truly absent. If the only mismatch is the previously observed group on the
root-owned `0755` directory, use the protected release procedure to change that directory entry's
group alone and verify the same inode afterwards. Preserve its original group as the exact
inverse. A real Stop marker requires controller cleanup.

Run the read-only ongoing readiness audit under the host deploy lock.

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php audit-monitoring \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

Start after the audit returns `"ok":true` for the same scope.

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php start-monitoring \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING
```

Verify effective polling with the deployed runtime identity. Observe two naturally completed
cycles for each selected profile from agent 10. Check that the assigned target, lease generation,
accepted result and fresh device sample match each saved device. Confirm `next_poll_at` advances
according to the profile cadence or the bounded failure backoff, and that no unrelated SNMP work
or notification was created. A successful start receipt proves admission. The fresh samples and
their recurrence prove live monitoring. Keep those observations separate from the historical
reachable rows.

### Retention and rollups

Health polling is driven by the collector's heartbeat and lease requests. The independent
`snmp_health_rollup.php --apply` schedule closes stale generations, builds hourly and daily
history, and prunes only what the existing retention policy allows. Ongoing acceptance includes
evidence that this maintenance schedule also runs successfully.

Verify the deployed `eightwest-milepost` cron identity can traverse the dedicated log directory,
open the existing rollup flock, and append to the rollup and PHP error logs. On hosts using
`/srv/8west/logs/milepost`, bind the rollup line to that directory's `.snmp-health-rollup.lock`,
`snmp-health-rollup.log`, and `php-error.log`. Preserve other cron lines and the existing
`7,22,37,52` minute cadence. Run `--dry-run` as the actual cron identity for a read-only check, then
observe a scheduled `--apply` completion and its bounded counters in the new log. Keep this
evidence separate from the two devices' fresh poll results.

### Stop and inverse

Stop with the identical scope.

```bash
sudo /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php stop \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

Stop first creates the fixed fail-closed marker
`/srv/8west/apps/milepost/snmp-health-pilot-stop-requested`. Runtime reads treat that marker as an
immediate polling-off fence while stop waits for the shared operation lock. Only after it owns that
lock may Stop write the polling-off config bit. It independently removes a finite window or
atomically retires ongoing admission before database cleanup. Retired admission stays unusable
even if the config write failed and preserves the exact scope for a Stop retry. Only the process
that owns both the marker request and operation lock may continue with database and timer cleanup.

With exact schema and scope, stop cancels only unfinished health runs for the selected profiles,
disables the selected rows, clears their leases, and keeps all run, target, sample, device-state,
and rollup history. It verifies the timer is inactive or absent; an automatic stop never tries to
stop its own running service. The retired admission and marker are removed after cleanup succeeds.
An incomplete Stop leaves the marker in place. Rerun the identical Stop command after correcting
the reported cause. A partial start retains the marker before compensation when it still owns the
admission. Verify Stop and quiet rows before retrying. If discovery or v2c drifts on, the emergency
polling kill still runs and reports the separate drift.

Marker creation and removal, window publication and removal, and config publication are committed by
syncing their fixed parent directories. If that durability check fails, the operation fails closed.
In particular, a stop that may have unlinked its marker before a failed directory sync immediately
recreates the marker and reports incomplete cleanup.

Before clearing the marker, stop must visit every tenant under the fixed global database lock and
terminally cancel every queued or running one-time SNMP login test. Cancellation clears its bearer
lease fields, preserves the test row and fixed receipt history, and is idempotent. This prevents a
test that was waiting before the emergency stop from silently resuming after the marker disappears.
The stop receipt records the number cancelled and the number of tenant scopes visited.

Root-only, secret-free receipts are written beneath
`/srv/8west/apps/milepost/deploy-state/snmp-health-pilot-receipts`. A receipt records scope, checks,
timestamps, row counts, and the canonical auto-stop command hash. It contains no username,
credential value, ciphertext, packet, SQL, exception text, or caller-selected path.
A successful start receipt becomes visible only after the controller verifies lock release. For
the inverse, verify polling off, both selected profiles and collectors off, no active leases or
unfinished runs, no timer or service running, and both state and marker absent. Compare retained
history and config to the preflight record. If the protected directory group repair also needs to
be reversed, restore the recorded original group on the same inode after Stop and any source
rollback complete.

## Router discovery

RPM router profile `1` and collector `1` for `192.168.0.1/32` are a separate discovery scope. Keep
them disabled for ongoing health. To run the separately controlled discovery operation, first
stop health and verify the inverse above. The release owner then verifies exact tenant `1`, client
`1`, site `1`, agent `10`, active SNMPv3 authPriv credential `2`, and quiet unrelated rows before
admitting just router profile `1` and collector `1` through the discovery-only config and profile
gates. Observe the natural discovery generation and its terminal report. Restore discovery and
both router rows to off and verify no outstanding lease before re-auditing and resuming health.
The health controller never enables the router or combines discovery with health polling.
