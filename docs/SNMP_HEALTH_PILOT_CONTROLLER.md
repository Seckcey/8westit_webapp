# SNMPv3 health monitoring controller

The owner starts and stops health polling for a fixed set of saved devices. Deployment alone leaves
polling off. Availability alerts and interface rules ship ON in the sample config; the strict
start/audit transition temporarily requires them off, then the controller enables each below. Use `start-monitoring` for ongoing health monitoring and `start` for a finite pilot.

## What it protects

- Only the tenant, client, RPM-DC02 agent, profiles, collectors, saved devices, and private IPs named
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
  LLDP, network rules and network alerts must be off at start/audit. Once ongoing monitoring is
  admitted, the reviewed enable steps restore the selected operations. The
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

**Before rollback to code older than these opt-ins, disable rules, alerts, interfaces and LLDP
(in that order), then Stop before deploying the older source.** Older code refuses unknown
`alerts_device_ids` / `rules_device_ids` and their evidence-start members as malformed admission,
and also rejects alerts/rules literals in the composed overlay, even when false. The new disable
steps remove literals inserted by their matching enables before removing the opt-ins. Verify that
inverse before deploying older source. A refused admission reports `admission_unreadable`.
Stop removes the admission but does not reset the four extra literals: run their disable steps
before the next audit/start, including after an emergency Stop. Restore only extras supported by
the rollback target. The [release recipe](deployment/SNMP_ALERTS_RULES_RELEASE.md) covers the order.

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
health polling, plus port listing, link mapping, availability alerts and interface rules only for
the devices that their respective steps opt in.

### What silently stops health checks

While ongoing monitoring is admitted, the effective gate turns polling off for every device if
v2c is on, if port listing or link mapping is on without its own admission opt-in,
if `polling_enabled` is off, or if the credential key is missing. A literal-true availability-alert
or interface-rule switch without its opt-in reports the non-blocking warning `on_without_opt_in`.
Opted-in rules without interface collection report `interfaces_required`; health also continues.
Notification consumers still require their own device opt-ins. Discovery can run beside a valid
ongoing admission through the existing client-consent path. Administrators
of the owning tenant see a warning on Network, Network monitoring and the Health board naming the
switch. The `audit` and `audit-monitoring` receipts carry the same `monitoring_gate` status and
print one line to stderr, for example
`snmp-monitoring-gate: blocked by lldp_topology_enabled (ongoing admission tenant=1 client=1 targets=2)`.

The admission file can also exist but be refused by every request path. Causes include malformed
JSON, a forged or foreign opt-in, wrong ownership, an expired pilot that is not cleaned up, or a
rollback below the opt-in schema. Health is then off. This is reported as `admission_unreadable`,
never as "no active admission". The warning goes to admins of the tenant and client that the file
claims. If the file names no usable owner, only the audit line reports it.

## Replacing the collector computer

The replacement RPM collector is **RPM-DC02 / agent 28**. RPM-DC1 / agent 10 is retired.
Move only collectors 3 and 4 (profiles 2 and 3); old disabled collector 1 is not part of this move.
The saved credential is encrypted for its tenant/client, not an agent or site. This mode never
reads or rewrites its secret. After a separate monitoring start, the existing assignment path
delivers a fresh, short-lived credential envelope encrypted for the replacement agent.

Finish Stop first using the old `--agent-id=10` if any agent-10 admission or Stop marker remains:

```bash
sudo /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php stop \
  --tenant-id=1 --client-id=1 --agent-id=10 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

Verify Stop cleanup before the move. Both named profiles and collectors must be disabled, every
lease field clear, and their credential tests, discovery, health, interface and LLDP work finished.
Both computers must belong to this tenant/client. The source must match each non-null profile
site. If the replacement has no site, the move assigns the one non-null site shared by all named
profiles, after verifying that it belongs to the same client. For RPM this is site 1,
"9647 Prospect Dr.". The dry-run receipt shows this as `site_assignment` with `status: "would_assign"`.
A different existing replacement site or mixed profile sites is refused. A profile with no site
requires identical source and replacement sites (both null counts as identical); it cannot supply
an inferred site. The replacement must be unarchived,
not isolated, recently seen, and advertise `snmp_collector` on stable Windows 1.x at `1.26.24` or
newer. “Recently seen” uses `collector_stale_after_sec` (default 180 seconds) for both computers.
A recently seen source requires the explicit `--source-retired` flag, which is recorded in the
receipt and audit. Use it only when that computer's retirement is intentional.

Dry run (the default; no confirmation or password):

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php move-collector \
  --tenant-id=1 --client-id=1 --from-agent-id=10 --to-agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

After it returns `"ok":true`, apply that same exact scope under the deploy lock:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php move-collector \
  --tenant-id=1 --client-id=1 --from-agent-id=10 --to-agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=MOVE_SNMP_COLLECTORS_TO_REPLACEMENT_AGENT
```

Apply rechecks inside one transaction and writes a `snmp_collectors_moved` audit with both agent
IDs and the exact targets (large scopes split into bounded audit rows). It changes the named
collectors' `agent_id`, `assigned_at` and `last_success_at` (cleared), and, when needed, assigns the
replacement's missing `site_id` in that same transaction with a `snmp_collector_site_assigned`
audit naming the agent and site. The collectors remain disabled, so
their generated `active_primary_profile_id` remains null. Profile lease generations, credentials,
saved devices, health history, discovery runs, interfaces and LLDP results retain their identities
and provenance. An unchanged retry reports `"status":"already_moved"` without another audit or
assignment-time reset. JSON refusals name the failed preconditions in `failures`.

RPM-DC02's currently empty `local_ip` does not block exact-device health polling. Discovery's
own-network checks do use that address; this move does not enable scans or alter their rules.
With the move complete, audit and start with the **new** agent ID:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php audit-monitoring \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51

# Only after the audit returns "ok":true:
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php start-monitoring \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING
```

Observe two fresh, naturally completed polls per target from agent 28 as described below.
A successful move receipt proves reassignment; it does not prove reachability or resumed polling.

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
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51
```

Start after the audit returns `"ok":true` for the same scope.

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php start-monitoring \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING
```

Verify effective polling with the deployed runtime identity. Observe two naturally completed
cycles for each selected profile from agent 28. Check that the assigned target, lease generation,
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
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES
```

Enable refuses unless all of these hold: health is admitted and its gate is open right now; every
named target is an exact admitted target; port listing is off with no opt-in yet; interface and history
tables exist; and the gate would still be open afterwards (other extras need their own opt-ins;
v2c stays off). **It refuses while `interfaces_enabled` is already `true`.** Fix live drift (the switch on
with no opt-in, which stops health) with `disable-interfaces` first, then enable. It writes
the opt-in into the admission first, then changes only the `interfaces_enabled` literal, verifies
both, and writes a `snmp_interfaces_enabled` audit row for the tenant. Any failure puts the
switch and the admission back. Health keeps polling throughout: an opt-in change leaves the
admission's health identity unchanged, so in-flight health generations stay valid.

Disable with the full admitted scope:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php disable-interfaces \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES
```

Disable rules first if they are opted in. Interface disable then closes the switch first and cancels only running interface generations for those
profiles and clears only the leases they hold, then removes the opt-in and writes a
`snmp_interfaces_disabled` audit row. Health runs and leases are not touched. It works in any
gate drift and also without an admission (the named profiles fence the cleanup). Stop still
cancels interface runs as before. After Stop, run `disable-interfaces` before the next
`start-monitoring`, which refuses while the switch is on.

### Availability alerts and interface rules beside ongoing monitoring

`enable-alerts` / `disable-alerts` control `alerts_enabled` with `alerts_device_ids` and
`alerts_started_at`. `enable-rules` / `disable-rules` control `rules_enabled` with
`rules_device_ids` and `rules_started_at`. Both use the same exact tenant/client/agent/target
arguments, operation lock, deploy flock, typed confirmations and audit records as interfaces.
The enable confirmations are `ENABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES` and
`ENABLE_SNMP_RULES_FOR_ADMITTED_DEVICES`; the disable forms begin with `DISABLE_`.
See the [complete production commands](deployment/SNMP_ALERTS_RULES_RELEASE.md).

Each enable requires an active ongoing admission, its evaluated switch false, no existing opt-in,
all consumed schema present, and a healthy gate before and after the change. Rules also require
interface opt-ins for every rule device, `interfaces_enabled=true`, and both interface history
tables. No rule or notification policy is created or changed by the controller. Existing exact
policies and `alerts.enabled` remain in force. The sample defaults are true; actual admission
must still be established through these steps. Starts, audits and post-start verification without
an admission remain strict, including finite-pilot starts.
The enable receipt's `runtime_after.ok` also requires strict notification opt-in checks, even when
an unrelated hand-flipped notification switch only warns during ongoing health polling.

For the recognized composed config, the notification enables can insert their missing literal
into the gate overlay on this source. Their disable/compensation removes that insertion exactly.
Never add those overlay keys while older source is live. The protected writer retains private
original-byte backups, preserves owner/mode/ACL, checks full evaluated-config equality except for
the requested switch, and uses the existing atomic compare-and-swap publication. Interfaces and
LLDP still require an existing literal. See the release recipe for dependencies and rollback.

The opt-in is written before the literal turns on. Publication failure compensates the switch,
proves it off, then restores the admission. If the inverse fails, the opt-in stays in place and
the receipt reports `extra_enable_recovery_required` with the failed
checks. Refused enable/disable steps retain their specific precondition checks. Disable requires
the full admitted target scope, closes the switch before it removes
the opt-in and skips this scope's pending deliveries. Disable rules before disabling interfaces.
Neither operation claims a polling lease, adds a poll or changes the health admission identity.
A health request that reads the old true switch before disable/compensation and the admission
after opt-in removal also continues polling, with the same non-blocking warning.
Notification publication/removal and pending-delivery cleanup serialize with producers and
delivery through the tenant row. Availability evaluation, interface-rule evaluation (including
failed reports) and delivery all check the actual device's tenant, client, profile and admission.
The existing scoped finite-pilot evidence path is retained; the new enable steps accept ongoing
monitoring only. No admission authorizes new notification evaluation or delivery. Without an
opt-in, valid recovery evidence can still close an existing incident quietly within the exact
health admission. After re-enable, an incident opened before the current opt-in can send recovery
only if its exact tenant/incident has an `open` delivery recorded as `sent`. An opening that was
never sent stays quiet; recovery during the disabled gap also stays quiet.

A timestamp paired with each opt-in separates fresh evidence from the disabled gap. A run begun
before or in the same second as opt-in cannot open an incident. Availability needs three new
consecutive failed runs after that boundary, even if health already recorded many failures. An
already-down device at the one-hour poll backoff may therefore take roughly 2–3 hours to alert.
Rules rebuild their sustain/clear streaks; rates require both interface observations after the
boundary. Unknown evidence is never recovery. Old incidents and health evidence are retained;
pre-opt-in pending deliveries are skipped, and delivery rechecks scope and incident/edge times
before send, allowing a fresh recovery for a previously sent opening across re-enable.
Unreadable/transient admission state holds the delivery pending for 60 seconds,
without consuming a send attempt; only a readable exclusion is permanently skipped.
Re-enabling starts a new evidence window. Gate status preserves `alerts_off` / `rules_off` and
adds `alerts_ok` / `rules_ok` plus opted-in counts. Those keys keep their strict opt-in meanings;
overall preflight `ok` excludes a literal-true notification switch without opt-in as a health
blocker only when an ongoing admission is supplied. Gate status reports `on_without_opt_in` in
`warnings`, not `blocking`; opted-in rules with port listing off report a non-blocking
`interfaces_required` warning. Neither warning closes ongoing health polling. Callers without an
admission still require both notification switches false.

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
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES
```

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php disable-lldp \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=DISABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES
```

They check, order and compensate exactly like the port-listing steps (`enable-lldp` also refuses
while `lldp_topology_enabled` is already `true`; fix drift with `disable-lldp` first), cancel only LLDP generations
on disable, and write `snmp_lldp_enabled` and `snmp_lldp_disabled` audit rows. Stop cancels LLDP
runs as before. After Stop, run `disable-lldp` before the next `start-monitoring`.

### Network scanning for every client

Each client's scan permission is a row in `network_scan_consents`. An active admin of the tenant
records it for one scan profile's exact ranges. That row is the client's scan admission: no file
names scanned profiles any more. `discovery_enabled` is the server-wide switch for all clients'
scans. With it on and no consent rows, nothing is scanned. It no longer closes health polling:
beside an open ongoing admission, health, port listing and link mapping keep running.

Every scan, for every client, needs all of these, checked at each claim and renewal:

- a valid consent: unrevoked, ranges equal to the profile's ranges, and the approving admin still
  an active admin of the tenant. A lapse is permanent, as before;
- enabled profile and collector rows, an active SNMPv3 authPriv credential and `v3_only`;
- a profile health monitoring has never used;
- the client's own collector computer, on 1.26.24 or newer and recently seen;
- each range private and at most a /22, and shown to be the client's by one of these rules (Device
  scan for more VLANs, Frank, 2026-11-15):
  - **own:** it contains the collector's current address, its reported `local_ip`. The agent
    reports it itself, so this rule trusts the agent; the consent for the exact ranges covers that.
    A LAN-scan sighting of the computer never makes a range its own (it counts only for nearness
    below), so a computer that moved stops scanning its old network as its own at once;
  - **unifi:** it lies inside an enabled network of the client's own enabled UniFi connection
    (same tenant and client), whose network list was read from the connection's current site
    within the last 24 hours, and the collector's current address is inside a network of that list;
  - **computer:** another computer of the same tenant and client (not archived, never reclaimed,
    seen in the last 7 days) is on it, and it is in the same /16 as the collector's address (or a
    recent sighting of it);
  - **typed:** it is in that same /16 and its consent says `ROUTED` right after it, so the admin
    knowingly stated it is the client's;
- within a client, only its Device scan networks are compared: a Device scan network may not
  overlap another one whose consent is older (the older one keeps scanning), and a client has at
  most 6 of them and 4,096 addresses, older consents counted first. A Device scan network is a
  profile the page made: named `Device scan` or `Device scan <its range>`, scanned every 360
  minutes, with a creator. The client's health profiles (its /32s inside a scanned /24) and any
  other scan never block one and are never blocked by one, as in phase 1;
- a range added beyond the collector's own network (unifi, computer or typed) never overlaps any
  range of another client anywhere in the tenant: its enabled scan or health profiles (with or
  without a consent), every profile health has used (even turned off) and every health target the
  admission names. The computer's own network is exempt (`MP_SNMP_DISCOVERY_OWN_NETWORK_EXEMPT`):
  clients at different places often reuse the same private LAN, so two clients' identical own
  networks are both allowed.

The range rules are checked again at every renewal, so a scan stops at its next renewal when the
computer moves off its own network, the other computer is archived or reclaimed, the UniFi list
goes stale or its connection is paused or moved, or another client's overlapping range appears.
The page says which. Health renewals never run these checks.

**Health first.** A collector holding any live lease (health, port listing, link mapping or a
scan) gets no scan. On the collector the health admission names, a scan also waits while an
admitted device is due within the scan's time budget. Other clients' collectors never wait for
RPM's health.

**Limits.** At most one scan per profile per hour, 24 scans per client per UTC day, and 96 per
tenant per UTC day. A collector starts at most one scan every 10 minutes, so a client's networks
are scanned one after another with room between them. The agent gets gentle limits in the lease
(concurrency 8, 1500 ms, 1 retry, 150 s deadline, at most 1,024 addresses), which is why each
network is its own profile and lease: one lease never has to cover several networks.

**Where it stops.** A Stop marker, or a health state file that request paths refuse, stops every
client's scans. Without any health state file, scans are still consent-restricted. The old
unrestricted scope no longer exists at runtime.

Turn the switch on beside the admitted health. Dry run first; it prints every check and the number
of consent admissions on the server, and changes nothing:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php enable-scanning \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --check
```

Then run the same command with `--confirm=ENABLE_SNMP_SCANNING_ALL_CLIENTS` in place of `--check`.
It changes only the `discovery_enabled` literal, verifies the health gate is still open, writes a
`snmp_scanning_enabled` audit row, and puts the literal back on any failure. It never writes the
admission, a consent or a row.

Turn it off. This is safe in any state and can be run twice:

```bash
sudo flock -n /run/lock/8west-deploy.lock \
  /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php disable-scanning \
  --tenant-id=1 --client-id=1 --agent-id=28 \
  --target=2:3:1:192.168.0.145 \
  --target=3:4:2:192.168.0.51 \
  --confirm=DISABLE_SNMP_SCANNING_ALL_CLIENTS
```

It closes the literal first. Then it cancels every client's unfinished scans and clears their scan
leases, and writes `snmp_scanning_disabled`. Consents, rows, the admission and health work are left
alone, so each client's scans resume after `enable-scanning`.

**Turning one client on or off** happens in Milepost, on the client's **Network > Device scan** tab
(`network_device_scan.php`, admins only). The admin picks the client's computer that scans and its
networks: the client's UniFi networks are offered as checkboxes (suggestions only), and others are
typed, one per line. **Check these networks** saves nothing; it shows what admits each network or
why it is refused, and the exact permission to type, for example
`SCAN 192.168.0.0/24 192.168.3.0/24 ROUTED 192.168.4.0/24` (`ROUTED` after each typed one). The
admin then picks an SNMPv3 authPriv login and types it. In one transaction that gives each network
its own Device scan profile (`Device scan`, then `Device scan <range>`) with the chosen computer as
its only collector, records the consent on each, and revokes and disables any network that left
the list. A permission that would not fit its 128 characters is refused, never shortened. **Stop
device scan** revokes every network's consent, stops any scan in progress and disables the rows. It
never touches a hand-made profile that only borrows the name, or one health uses.
The tab lists each network with what admits it and its last scan, and says in plain words why one
is not scanning right now. Audit rows: `snmp_device_scan_range_added` and `_removed` per network,
with its rule (`own`, `unifi`, `computer`, `typed`), and `snmp_device_scan_turned_on` with counts.

**Phase 1 steps.** `enable-discovery` is retired. It refuses and points at `enable-scanning`,
because turning the switch on now starts every consented client's scans. `disable-discovery` still
revokes the named profile's consent and removes a legacy `discovery_profile_ids` opt-in. Like
`disable-scanning`, it turns the switch off and stops every client's scans. Consents of other
clients are kept.

**Stop** is server-wide. It closes the literal and stops every client's scans (cancelled runs,
cleared leases). It disables only the admitted health client's opted-in rows. Consents stay.

**Release order with scanning on:**
1. Record the current opt-in device lists and switches. Disable rules, alerts, interfaces and LLDP
   with their full-scope commands, then Stop. After an emergency Stop, run those disable commands
   before audit/start; Stop itself leaves these four literals unchanged.
2. Verify the inverse.
3. Deploy. The first release of scanning for every client ships the consent table with its code:
   `bash deploy/deploy.sh --migrate portal/db/migrations/2026-11-15_snmp_discovery_consents.sql`.
   It dumps the database first. Later releases use plain `bash deploy/deploy.sh`.
4. `audit-monitoring`.
5. `start-monitoring`.
6. Restore `enable-interfaces`, then `enable-lldp`, then `enable-alerts` and `enable-rules` for their
   recorded device sets if they were on. Rules follow interfaces for those same devices.
7. `enable-scanning --check`, then `enable-scanning`.
8. Verify two natural health polls per device, interface reports, gate status, and scoped alert/rule
   rows and deliveries. Healthy devices need not create an incident.

`start-monitoring` still needs the switch off and no live lease or unfinished run anywhere. Stop
quiets those. Other clients' enabled scan rows no longer block it, but only while their consent is
**valid**. A row whose consent has lapsed (its admin was removed or demoted, or its range changed)
still blocks it. Turn that client's Device scan off, or on again with a fresh consent, first. A
finite pilot (`start`) still needs every profile off.

**Before any rollback to code older than scanning for every client, run `disable-scanning`, or
Stop, first.** Older code reads the switch on, with no opt-in in the admission, as blocking, and
health would stop. Neither step disables any client's Device scan rows: they stay enabled. Older
code also needs every profile off before `start-monitoring`. So also turn off each client's Device
scan (Network > Device scan > Stop device scan) before the rollback's `start-monitoring`. Below phase
1 (d), also run `disable-discovery` if an opt-in exists.

**Before a rollback to code older than Device scan for more VLANs**, turn off Device scan for every
client with more than one network. Older code only scans ranges that hold the collector's address,
so it never scans the extra networks, but its Stop device scan revokes only the `Device scan`
profile and leaves the others consented. Nothing else changes: this release has no migration.

Applying the consent migration, turning the switch on and turning scanning on per client are
covered by Frank's yes of 2026-11-14. Each client still needs an admin's typed consent.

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
  --tenant-id=1 --client-id=1 --agent-id=28 \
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

The root-only `0700` directory
`/srv/8west/apps/milepost/deploy-state/snmp-health-pilot-receipts` holds JSON receipts and
`config-extra-*.bak` byte copies of `config.php`. The backups contain secrets and are root-owned
`0600` files. After a successful extra-switch publication, only the newest five backups are kept;
pruning touches only that pattern directly in this directory. A failed attempt before the atomic
rename deletes its own backup and does not prune older backups; a failure after rename retains
its backup for recovery. The JSON receipts themselves are secret-free: they record scope, checks,
timestamps, row counts, and the canonical auto-stop command hash, with no username,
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
through each client's consent, with `enable-scanning` as the server switch (above).
