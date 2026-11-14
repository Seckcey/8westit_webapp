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
  and LLDP wire contracts. Interface and LLDP also require their dedicated capabilities. Both stay
  off when monitoring starts; each has its own reviewed step below.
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

**Before any rollback to code older than the per-device opt-ins, run `disable-interfaces` and
`disable-lldp`, or Stop, first.** Older code does not know the `interfaces_device_ids` or `lldp_device_ids` members. It refuses the whole admission
as malformed, so health checks stop. It also reads either switch left `true` without an opt-in as a
blocking switch. Current code reports a refused admission file as `admission_unreadable`, with an
admin warning and an audit line. Older code cannot report it.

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
health polling, plus port listing and link mapping only for the devices that their steps opt in.

### What silently stops health checks

While ongoing monitoring is admitted, the effective gate turns polling off for every device if
v2c, interface rules or network alerts is on, if discovery is on without its admission opt-in, if port listing or link mapping is on
without its own admission opt-in, if `polling_enabled` is off, or if the credential key is
missing. Administrators
of the owning tenant see a warning on Network, Network monitoring and the Health board naming the
switch. The `audit` and `audit-monitoring` receipts carry the same `monitoring_gate` status and
print one line to stderr, for example
`snmp-monitoring-gate: blocked by lldp_topology_enabled (ongoing admission tenant=1 client=1 targets=2)`.

The admission file can also exist but be refused by every request path. Causes include malformed
JSON, a forged or foreign opt-in, wrong ownership, an expired pilot that is not cleaned up, or a
rollback below the opt-in schema. Health is then off. This is reported as `admission_unreadable`,
never as "no active admission". The warning goes to admins of the tenant and client that the file
claims. If the file names no usable owner, only the audit line reports it.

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

### Port listing beside ongoing monitoring

`interfaces_enabled` may be on while ongoing health runs only when the admission also records a
per-device interface opt-in (`interfaces_device_ids`). The admission is validated as a whole: the
list must be non-empty, strictly increasing and contain only admitted device IDs, or the whole
admission fails closed. `start-monitoring` never writes an opt-in and still requires the switch to
be off. Health and port listing share each profile's fenced lease: health claims first, port
listing takes a profile only while health is not holding it, and every report, renewal and
release is bound to its own lease generation. One interface generation can hold its lease for at
most 300 seconds from its claim (`MP_SNMP_INTERFACE_MAX_LEASE_SEC`), however often it renews.

The config must already contain a literal `'interfaces_enabled' => false` in the edited SNMP
literal (or the composed three-gate overlay); the step refuses to insert a key. Enable for the
named admitted devices (one or both RPM targets), under the deploy flock:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php enable-interfaces \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES
```

Enable refuses unless all of these hold: health is admitted and its gate is open right now; every
named target is an exact admitted target; port listing is off with no opt-in yet; both interface
tables exist; and the gate would still be open afterwards (LLDP, rules, alerts, discovery and v2c
off). **It refuses while `interfaces_enabled` is already `true`.** Fix live drift (the switch on
with no opt-in, which stops health) with `disable-interfaces` first, then enable. It writes
the opt-in into the admission first, then changes only the `interfaces_enabled` literal, verifies
both, and writes a `snmp_interfaces_enabled` audit row for the tenant. Any failure puts the
switch and the admission back. Health keeps polling throughout: an opt-in change leaves the
admission's health identity unchanged, so in-flight health generations stay valid.

Disable with the full admitted scope:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php disable-interfaces \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES
```

Disable closes the switch first, then cancels only running interface generations for those
profiles and clears only the leases they hold, then removes the opt-in and writes a
`snmp_interfaces_disabled` audit row. Health runs and leases are not touched. It works in any
gate drift and also without an admission (the named profiles fence the cleanup). Stop still
cancels interface runs as before. After Stop, run `disable-interfaces` before the next
`start-monitoring`, which refuses while the switch is on.

### Link mapping beside ongoing monitoring

`lldp_topology_enabled` follows the same pattern with its own opt-in (`lldp_device_ids`), its own
steps and its own 300-second total lease cap (`MP_SNMP_LLDP_MAX_LEASE_SEC`). It never depends on
port listing: link mapping can run with `interfaces_enabled` off, one operation's opt-in never
admits the other, and the gate accepts each switch only with its own opt-in. With both on, both
opt-ins must be present. The config must already contain a literal
`'lldp_topology_enabled' => false`.

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php enable-lldp \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES
```

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php disable-lldp \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=DISABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES
```

They check, order and compensate exactly like the port-listing steps (`enable-lldp` also refuses
while `lldp_topology_enabled` is already `true`; fix drift with `disable-lldp` first), cancel only LLDP generations
on disable, and write `snmp_lldp_enabled` and `snmp_lldp_disabled` audit rows. Stop cancels LLDP
runs as before. After Stop, run `disable-lldp` before the next `start-monitoring`.

### Network scanning beside ongoing monitoring

`discovery_enabled` may be on while ongoing health runs only when the admission also records a
per-profile opt-in (`discovery_profile_ids`). It must be non-empty, strictly increasing and free of
any admitted health profile, or the whole admission fails closed. Without the opt-in, discovery on
still turns every path off, and the admin warning names `discovery_enabled` as "on without opt-in".
Beside health a scan also needs:

- a recorded consent for the profile's exact ranges, given by an active admin of the tenant;
- collector 1.26.24 or newer;
- each range at most a /22, containing the collector's own address. That address is the agent's
  reported `local_ip` or a recent LAN-scan sighting. The agent reports it itself, so this check
  trusts the agent; the consent for the exact ranges covers that.

Health claims first, and a scan waits for a clear collector. Scans use gentle lease limits, at most
one scan per profile per hour, and at most 24 scans per tenant per UTC day.

Dry run first. It prints every precondition and what would change, and changes nothing:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php enable-discovery \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --discovery-profile=1 --approver-user-id=<admin user id> --range=192.168.0.0/24 \
  --check
```

Then run the same command with `--confirm=ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH` in place of
`--check`. The consenting admin is always named explicitly; the step never picks one. The `--range`
values must equal the profile's ranges exactly.

The step runs in this order: settle any lapsed consent and record the consent, write the opt-in into
the admission, enable the profile and collector rows, then change only the `discovery_enabled`
literal. Then it verifies everything and writes a `snmp_discovery_enabled` audit row. Any failure
puts every step back. Health keeps polling throughout, because the opt-in is not part of the
admission's health identity.

Disable is safe in any state and can be run twice:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php disable-discovery \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH
```

It closes the literal first, then revokes consent, cancels the profile's scans, clears its lease and
disables its rows. Then it removes the opt-in and writes `snmp_discovery_disabled`. Add
`--discovery-profile=ID` to also clean up a profile when no admission is left. Health profiles are
never touched. Port listing and link mapping can be on alongside scanning; each keeps its own
opt-in.

**Stop with scanning on.** Stop closes the `discovery_enabled` literal and cancels the opted-in
profiles' scans and leases. It disables their rows and removes the opt-in with the admission. It
does not revoke consent.

**Release order with scanning on:**
1. Stop.
2. Verify the inverse.
3. Deploy.
4. `audit-monitoring`.
5. `start-monitoring`.
6. `enable-interfaces` and `enable-lldp`, if they were on.
7. `enable-discovery --check`, then `enable-discovery`.

`start-monitoring` refuses while `discovery_enabled` is on, so a Stop that failed to close it needs
`disable-discovery` first. Re-enabling records a fresh consent: consent is replaced, never reused
from before.

**Before any rollback to code older than scanning beside health, run `disable-discovery`, or Stop,
first.** Older code refuses an admission carrying `discovery_profile_ids`, and reads discovery on as
blocking, so health would stop.

Only one admission exists per server. While it is admitted, other tenants' scans are held, and the
gate reports it. Running `enable-discovery` on production needs Frank's explicit yes. Applying the
consent migration needs Frank's yes.

### Retention and rollups

Health polling is driven by the collector's heartbeat and lease requests. History needs the
separate maintenance job `cron/snmp_health_rollup.php --apply`, which closes stale generations,
builds hourly and daily health and interface history, and prunes only what the retention policy
allows. **Nothing in the repository schedules it.** Neither `deploy.sh` nor a migration writes
cron, and the job refuses to run without exactly `--dry-run` or `--apply`. The 2026-11-05
activation observed natural runs on the host of that time. The current production host must
carry its own cron line, and nothing in this repository proves it is there. Until it runs, raw
samples are never rolled up or pruned and stale interface generations are closed only by the next
claim. Ongoing acceptance includes evidence that this schedule runs.

The reviewed shape of the line in `/etc/cron.d/milepost` (adjust the log directory to the host):

```
7,22,37,52 * * * * eightwest-milepost /usr/bin/flock -n /srv/8west/logs/milepost/.snmp-health-rollup.lock /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_rollup.php --apply >> /srv/8west/logs/milepost/snmp-health-rollup.log 2>> /srv/8west/logs/milepost/php-error.log
```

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
The health controller's start steps never enable the router. Scanning beside health happens only
through `enable-discovery` (above).
