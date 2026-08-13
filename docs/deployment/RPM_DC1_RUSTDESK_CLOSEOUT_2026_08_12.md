# RPM-DC1 RustDesk Relay Repair Closeout

Date: 2026-08-12 (America/Los_Angeles)

Status: **CLOSED - repaired, permanently fixed, deployed, restart-tested, and accepted by the operator.**

## Scope and symptom

This was a narrow repair for the RPM client and endpoint `RPM-DC1` (agent ID 10). The RustDesk viewer
reported **"ID Doesn't Exist"** even though Milepost showed the endpoint online. The work did not opt
in another client or enable a fleet-wide agent rollout.

## Root cause

RustDesk runs as `LocalService`, so its authoritative configuration is the service profile's
`RustDesk2.toml`. That copy had the public RustDesk rendezvous host and no Milepost relay key, while
non-service profile copies held the correct private relay configuration.

Milepost supplied the private RustDesk relay only during enrollment. Agent 1.16.0 kept it only in
memory, so an ordinary EightWestAgent service restart could skip enrollment and construct the
RustDesk manager with blank relay settings. An enrollment-time self-update could create the same
ordering failure. The portal could therefore retain an ID learned in one rendezvous context while
the technician tried to reach it through another.

## Endpoint repair

After confirming the exact tenant, client, agent, hostname, Windows service state, and sanitized
configuration fingerprints, RPM-DC1 was forced through one controlled re-enrollment. The repair:

- restored `relay.8westit.com` in the authoritative LocalService RustDesk configuration;
- restored the expected relay-key fingerprint without recording the key itself;
- left the agent and RustDesk services running; and
- produced fresh private-rendezvous activity in the endpoint logs.

## Permanent fix

[PR #324](https://github.com/Seckcey/8westit_webapp/pull/324), merged as
`51fbe533dc2eb249bbc3ff87b90647a705f7e19e`, released agent **1.16.1** with these protections:

- persist the relay host and key in durable agent state;
- normalize older state files that do not contain the new fields;
- build the RustDesk manager from durable state before enrollment can be skipped;
- persist enrollment relay settings before a self-update can restart the agent;
- repeat the relay directive through heartbeat for already-enrolled endpoints and key rotation;
- make an unchanged heartbeat a no-op; and
- roll back the in-memory change if durable-state saving fails, allowing the next heartbeat to retry.

Regression coverage is pinned in
[`tests/repo/rustdesk_relay_lifecycle.test.js`](../../tests/repo/rustdesk_relay_lifecycle.test.js)
and the Windows agent assertion harness.

## Release and verification evidence

- Pull-request CI: run `31665813593` passed after the assertion-count gate was updated to the new
  486-test total.
- Main CI: run `31665960428` passed.
- Signed release: run `31666101640` passed for the exact merge SHA. The EXE, Lite MSI, and Full MSI
  were independently Authenticode-verified as signed by **8 West Ventures, LLC** with the approved
  leaf certificate.
- Production audit: run `31666103338` verified the expected pre-deploy baseline.
- Protected portal deploy: run `31666208949` changed only `portal/public/api/heartbeat.php`, ran no
  migration, created a rollback backup, and completed `DEPLOY OK`.
- Post-deploy audit: run `31666847978` found zero drift and matched the exact merge SHA.
- RPM-DC1 canary: the endpoint updated from 1.16.0 to 1.16.1 and checked back in. Diagnostic job 1469
  restarted only the EightWestAgent service through a one-shot SYSTEM task; job 1470 then proved a
  new agent process, durable relay settings, a running RustDesk service, the correct private
  rendezvous host, the unchanged sanitized key fingerprint, and removal of the temporary task.
- Operator acceptance: Frankie connected successfully to RPM-DC1 through RustDesk after the repair.

## Rollout boundary and retained recovery material

`agent_update.fleet_wide` remains `false`. RPM-DC1's one-device target cleared automatically after
successful update. Three RPM endpoints that were already approved and targeted before this repair
were not otherwise changed; when they reconnect, the pinned channel serves the current signed
1.16.1 build. No other client was opted in.

The production rollback backups and the previous signed 1.16.0 installer templates remain retained.
Do not delete them as part of documentation cleanup.
