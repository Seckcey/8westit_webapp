# Bounded SNMPv3 health pilot controller

This controller is the safety boundary for Milepost's first recurring SNMP device-health pilot. It
does not turn the pilot on during deployment. Discovery, recurring polling, and SNMPv1/v2c remain
off until an owner runs the exact start command.

## What it protects

- Only the tenant, client, RPM-DC1 agent, profiles, collectors, saved devices, and private IPs named
  in the command can be enabled. The database must show those exact relationships.
- Each target must use its own saved profile and collector, and that profile must contain exactly
  one saved device. A profile, collector, device, or IP cannot be repeated in the pilot scope.
- Every other SNMP profile and collector must be off. There can be no active discovery, credential
  test, health run, or lease when the pilot starts.
- The collector must be online, advertise `snmp_collector`, and run exactly agent `1.19.0`. Agent
  1.19.0 supersedes the signed-but-unpublished and unassigned 1.18.0 workflow artifact by retaining the bounded health operation and adding
  the separately gated interface-snapshot operation.
- Every selected credential must already be active SNMPv3 authPriv. The controller never reads or
  prints the encrypted credential value.
- The protected health-schema introspector must report the exact five-table schema with no drift.
- The config edit changes only the literal `polling_enabled` boolean. Discovery and v2c must remain
  false, `interfaces_enabled` must be absent or exactly false, and the credential key must already
  be ready. Interface collection has its own later approval and cannot hitchhike on a health-pilot
  start. The controller accepts only the reviewed
  `mpdeploy:eightwest-milepost` config directory (`0750`) and regular, single-link config file (`0640`).
  Secret-bearing bytes are staged as `0600`; immediately before publication, the controller verifies
  that the directory, original file identity, ownership, mode, link count, size, and content hash have
  not changed.

Start and stop share the fixed operation lock at
`/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock` with deployment and
migration tooling. Start holds that lock for the whole activation and refuses to proceed if a stop
has been requested.

If an operator separately releases and starts the earlier 1.18.0 health canary before the combined
1.19.0 release ships, that pilot must be stopped and verified quiet before deploying this controller
or updating the collector. This source change is not authorization to interrupt an active pilot.

One-time SNMP login tests share the activation fence without becoming recurring monitoring. A new
test takes the pilot's fixed database lock, so it either commits before pilot preflight sees it or is
refused while activation owns the lock. Pending offers, claims, credential materialization, and
renewals are disabled whenever the stop marker exists or the fixed pilot-state path exists in any
form, including an expired, malformed, unreadable, or symlinked object. Release remains available.
An already-returned terminal report may finish the exact fenced test because that stores no device
inventory, creates no new work, and makes a retry idempotent.

## The time limit

Start accepts only 24, 48, or 72 hours. Before anything is enabled, it atomically writes the
secret-free window to `/srv/8west/apps/milepost/snmp-health-pilot-window.json`. The file must be a
regular, non-symlink root:eightwest-milepost `0640` file under the root:eightwest-milepost `0755` Milepost directory.
Its target records pin the reviewed non-secret credential ID, SNMPv3 security and algorithm choices,
and polling interval; they never contain a username, password, encrypted secret, or credential key.

That persistent UTC deadline is the hard stop. Real config reads treat polling as off when the file
is missing, unreadable, malformed, or expired. Heartbeat work offers, claims, materialization,
reports, and renewals therefore fail closed after the deadline. A lease and its credential envelope
are also capped at that deadline. Release remains available.

A verified transient systemd timer is armed as a cleanup trigger before database or config
activation. It runs the exact scoped stop command and is created with `--collect`. A reboot can
discard a transient timer; it cannot extend the runtime window because the persistent deadline is
checked in the application itself.

## Owner commands for the approved RPM scope

Run a read-only readiness audit first:

```bash
sudo php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php audit \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

Start only after the audit returns `"ok":true`:

```bash
sudo php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php start \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --duration-hours=24 \
  --confirm=START_BOUNDED_SNMPV3_HEALTH_PILOT
```

Stop early with the identical scope:

```bash
sudo php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php stop \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

Stop first creates the fixed fail-closed marker
`/srv/8west/apps/milepost/snmp-health-pilot-stop-requested`. Runtime reads treat that marker as an
immediate polling-off fence while stop waits for the shared operation lock. Only after it owns that
lock may stop write the polling-off config bit. It then independently removes the persistent runtime
window before inspecting schema or changing database rows, so a config-path failure cannot prevent
that second hard stop. Only the process that still owns both the marker request and operation lock
may continue with database and timer cleanup.

With exact schema and scope, stop cancels only unfinished health runs for the selected profiles,
disables the selected rows, clears their leases, and keeps all run, target, sample, device-state,
and rollup history. It verifies the timer is inactive or absent; an automatic stop never tries to
stop its own running service. The marker is removed only after verified cleanup. Any incomplete stop
leaves it in place, which makes runtime polling fail closed and blocks a new start; rerunning the
identical stop command deliberately adopts that marker and retries cleanup. A start failure after
creating the persistent window also retains the marker before compensation, so a verified stop is
required before retrying. If discovery or v2c ever drifts on, the emergency polling kill still runs
under the shared operation lock and the receipt reports the separate drift.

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
A successful start receipt becomes visible only after the shared operation lock has been verifiably
released. The receipt writer has no fallible step after that final publication, so a failed lock
release cannot leave a contradictory successful receipt behind.
