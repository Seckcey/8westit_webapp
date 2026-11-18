# SNMP alerts and interface rules beside ongoing health

Prepared source procedure, not a production receipt. No new migration or agent build is included.
The existing availability, rule, interface and interface-history schemas must already be present;
enable refuses missing schema. The coordinator owns CI, review, publication and live verification.

## Why the old gates existed

`2e135b80` (2026-08-16) added `rules_off` with the initially default-off interface-rule slice,
keeping new behavior out of the health-only start transition. `bc2d7ade` / `f9718fcd`
(2026-11-05) added `alerts_off` when restoring ongoing, health-only monitoring. The historical
[activation record](MILEPOST_FEATURE_ACTIVATION_20261105.md) explicitly accepted health only,
leaving rules and alerts off. There is no separate `spec/` directory in this checkout.

Both consumers reuse completed poll evidence, so they add no poll or lease. Real hazards were
unscoped evaluation/delivery, a missing interface/history prerequisite for rules, and old failure
counts, rule streaks, counters or pending notifications being reused after activation. Exact
admission checks and paired evidence-start timestamps now handle those hazards. Availability
waits for three fresh failed polls; rule streaks restart and rate calculations need both samples
after opt-in. Existing policies and notification preferences remain unchanged. For a device already
down at opt-in, the retained health backoff can be one hour: collecting three fresh failures may
take roughly **2–3 hours**. This delay is intentional; enabling alerts does not reset polling times
or reuse pre-opt-in failures. Bounded pilot audit/start also continues to require alerts off.

## Scoped publication and switch-on

Verify the live admission still matches tenant **1**, client **1**, RPM-DC02 **agent 28**, profiles
**2/3**, collectors **3/4**, devices **1/2**, at **192.168.0.145 / 192.168.0.51**. These are the
scope values in the repository's current collector runbook, not a new live observation. Record
the admission, opt-in sets, switches, latest run IDs and current policies before changing anything.
The task brief reports both notification switches false live. Keep them false through publication.

Under the established release ownership/locks, retain a verified rollback, drain in-flight work,
disable interfaces/LLDP if on, then run scoped Stop and verify zero unfinished work, leases and
markers. On subsequent releases with this code already installed, disable rules, alerts,
interfaces and LLDP in that order before Stop. On the first upgrade, the old controller has no
alerts/rules modes; their evaluated values must remain false in the dynamic source. **Do not add
alerts/rules literals to the composed overlay while older source is live:** its parser rejects
them, including in Stop. After an emergency Stop, run the
supported disable steps before audit/start because Stop leaves these four literals unchanged.

Publish the reviewed, CI-qualified source using the normal deploy procedure. The effective
`network_snmp` values immediately before audit/start must be these exact booleans (notification
values may still come from the dynamic source, without overlay literals):

```php
'discovery_enabled' => false,
'polling_enabled' => false,
'allow_v2c' => false,
'interfaces_enabled' => false,
'lldp_topology_enabled' => false,
'alerts_enabled' => false,
'rules_enabled' => false,
```

Keep the existing credential key. On the **new source**, `enable-alerts` and `enable-rules` insert
their missing literal themselves into the recognized composed overlay, then open the switch only
after recording the opt-in. No manual overlay-preparation step is needed. The controller tokenizes
the source to locate the overlay; it does not evaluate the dynamic source to discover edit points.
It keeps secret-bearing original bytes in root-owned `0600`
`deploy-state/snmp-health-pilot-receipts/config-extra-*.bak` files (newest five after a successful
publication; a pre-rename failure deletes only its attempt's backup). It stages privately,
checks the whole evaluated config differs only in that switch, preserves
owner/mode/ACL, and publishes by locked inode/content compare-and-swap and atomic rename.
Verify `/usr/bin/getfacl` and `/usr/bin/setfacl` are available (also used by normal deployment).
Existing literal switches use the same protected writer; interfaces/LLDP still require existing
literals. `alerts.enabled=true` is the existing
independent general-alert prerequisite; verify it and the exact device/interface policy settings
before expecting notifications. Do not turn on unrelated policies or change recipients.

Run on the production host, stopping on any nonzero result. This shell helper passes the full
scope on every invocation and retains the existing deploy flock:

```bash
set -e
scope=(--tenant-id=1 --client-id=1 --agent-id=28
       --target=2:3:1:192.168.0.145 --target=3:4:2:192.168.0.51)
controller() {
  sudo flock -n /run/lock/8west-deploy.lock \
    /usr/bin/php /srv/8west/apps/milepost/current/cron/snmp_health_pilot.php \
    "$1" "${scope[@]}" "${@:2}"
}

controller audit-monitoring
controller start-monitoring --confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING
controller enable-interfaces --confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES
# Restore link mapping here when it was previously on:
controller enable-lldp --confirm=ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES
# Restore previously enabled scanning BEFORE the new notification steps, so a refusal there
# cannot leave the customer's scanning off:
controller enable-scanning --check
controller enable-scanning --confirm=ENABLE_SNMP_SCANNING_ALL_CLIENTS
controller enable-alerts --confirm=ENABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES
controller enable-rules --confirm=ENABLE_SNMP_RULES_FOR_ADMITTED_DEVICES
# Now observe two natural polls per device as specified below.
```

The two optional restoration pairs above are for the documented RPM posture; omit a previously
off extra. Preserve narrower recorded opt-in sets when restoring an existing scope. For an already
running admission on the new source, skip audit/start and all previously enabled extras: with the
gate healthy and interface opt-ins covering the desired devices, run only `enable-alerts` followed
by `enable-rules`. Enable refuses an already-on switch; it is not an idempotent "ensure" command.
If either notification switch was hand-flipped on without its opt-in, health keeps polling and
the gate reports `on_without_opt_in`. Run its matching `disable-*` first to normalize it, then
follow the ordered enables. Start/audit and enable `runtime_after` validation remain strict.
The live sequence is **deploy → restore health/interfaces and prior extras → enable-alerts →
enable-rules → watch two polls**. On any refusal, retain the JSON receipt's `reason` and `checks`.
If compensation reports `extra_enable_recovery_required`, keep the opt-in in place until the
switch is proven off; retry the corresponding disable step on this source. Do not hand-remove
admission members or deploy older source over an incomplete inverse.

Expected final values: `polling_enabled`, `interfaces_enabled`, `alerts_enabled` and
`rules_enabled` are true, `allow_v2c` is false; LLDP/scanning are restored to their prior values.
Admission must contain the exact `alerts_device_ids` / `rules_device_ids` and paired
`alerts_started_at` / `rules_started_at`. No hand-edited admission or manually flipped true switch
substitutes for the controller steps. Audit/start without an admission stays strict, so a later
`audit-monitoring` need not have an overall successful readiness result while monitoring is
already running; its `monitoring_gate` must say polling allowed.

## Verify before release handback

- Observe two natural successful health polls for **each** target, advancing run IDs/generations,
  fresh state and a next due time. Verify the mid-run renewal path and no blocking gate warning.
- Observe complete interface reports with fresh history. Rules are evaluated only on their exact
  opted-in devices. Confirm the normal rollup remains scheduled and succeeds; do not create another
  polling or dispatch schedule.
- Check `network_alerts`, `network_rule_states`, `network_rule_alerts` and their delivery tables
  for the admission's tenant/client/device lineage. Healthy targets may correctly produce no new
  incident. Do not induce an outage merely to produce alert rows.
- Existing outage counts must not produce an incident before three new failed runs after opt-in.
  Rules must meet their fresh sustain count. Same-second or in-flight pre-opt-in reports are excluded.
  No old pending edge or unrelated client/tenant may be delivered. A queued delivery is not proof
  of provider acceptance or inbox delivery.
- A transient/unreadable admission holds pending deliveries for 60 seconds without consuming a
  send attempt. A readable admission exclusion skips them. Old incidents still close on valid
  recovery evidence. After re-enable, a fresh recovery can send for an older incident only when
  an `open` delivery for that exact tenant/incident was `sent`; otherwise it stays quiet.
  Recovery while the device lacks notification opt-in stays quiet even if its opening was sent.
- `on_without_opt_in` for a literal-true alert/rule switch and `interfaces_required` for opted-in
  rules with port listing off are non-blocking warnings. Health continues, including a request
  reading config before disable/compensation and admission after removal. Notification evaluation
  and delivery still require the exact opt-ins; rules also require interface collection and history.
- Preserve the controller receipts and `snmp_alerts_enabled` / `snmp_rules_enabled` audit rows,
  exact release identity and two-poll evidence in the coordinator's release report.

## Helpdesk tickets

With the helpdesk bridge on (`svc.enabled`) and `2026-11-22_snmp_ticket_delivery.sql` applied, each
incident that queues notifications also queues one `svc` delivery row. The same dispatcher pass
decides it, after the same admission, pause and technician-mute checks as its email and webhook
rows. An admitted row writes one event to `svc_outbox` (`source` is `network_alert` or
`network_rule_alert`, the key is `netalert:<id>` or `netrule:<id>`) and is marked `sent`.
`cron/svc_dispatch.php` posts it to Safeharbor and retries from there.

- The ticket carries the device's reported name, the address Milepost polls, the client with its
  customer id, and fixed wording. Interface names and aliases reported by the device are not sent.
- A recovery is sent only after that incident's own ticket opening was sent. It adds a note in
  Safeharbor, and a technician closes the ticket. Incidents already open when the migration runs
  get no ticket.
- `disable-alerts` and `disable-rules` skip pending `svc` rows together with the other channels.
  An event already written to `svc_outbox` is still posted.
- A network ticket never starts a Westy case.
- Safeharbor must accept the two key prefixes before this source is deployed.
- **Before deploying older source**, after the disable steps below, wait until this returns 0.
  Older code reads every outbox row as an endpoint alert:

```sql
SELECT COUNT(*) FROM svc_outbox
 WHERE source <> 'alert' AND delivered_at IS NULL AND attempts < max_attempts;
```

## Disable, resume and rollback

Using the same `controller` helper and full scope:

```bash
controller disable-rules --confirm=DISABLE_SNMP_RULES_FOR_ADMITTED_DEVICES
controller disable-alerts --confirm=DISABLE_SNMP_ALERTS_FOR_ADMITTED_DEVICES
controller disable-interfaces --confirm=DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES
controller disable-lldp --confirm=DISABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES
controller stop
```

For emergency Stop, invoke the supported Stop directly as described in the
[controller runbook](../SNMP_HEALTH_PILOT_CONTROLLER.md), then perform the disable cleanup.
Disable does not fabricate recovery, remove policies or erase evidence. Do not remove interface
opt-ins while rule opt-ins still depend on them. **Before deploying older source, run
`disable-rules`, then `disable-alerts` on the new source.** These remove controller-inserted
overlay literals (restoring the exact pre-insertion bytes when other settings are unchanged),
prove the inherited effective values are false, and only then remove the opt-ins/timestamps.
Existing literals are turned off. Verify neither new literal remains in the composed overlay;
older code rejects even a false alerts/rules overlay literal. Keep the private byte backups for
the release owner; do not blindly restore a whole stale config over subsequent unrelated edits.
Then disable interfaces/LLDP, Stop, verify cleanup, and deploy the verified older source.
On that older source, audit/start and restore only its supported prior extras. On this source,
resume using the full switch-on order above.

The sample config ships `alerts_enabled=true` and `rules_enabled=true`. Its defaults do not edit
an installed config or establish admission. A fresh installation follows the same temporary-off,
audit/start, enable-interfaces, enable-alerts, enable-rules sequence.
