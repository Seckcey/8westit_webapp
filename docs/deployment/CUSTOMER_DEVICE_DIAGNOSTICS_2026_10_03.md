# Customer diagnostics release — October 3, 2026 UTC

Customer computer checks are deployed and both diagnostics gates are enabled.
The runtime release passed independent verification. Genuine customer page
acceptance and a customer-approved physical check/repair remain pending. The
release smoke created no device command, customer operation or repair receipt.

The [implementation contract](../CUSTOMER_DEVICE_DIAGNOSTICS.md) defines the
bounded Windows checks, separate exact repair approval and durable execution
fences. The production provider allowlist remains `8west`. This release does not
activate the six pending customer identity bindings or add-on ordering.

## Source and workflow evidence

Production host: `milepost-ec2`, verified hostname `ip-172-31-31-195`; Milepost
application `/srv/8west/apps/milepost/current`.

| Checkpoint | Exact evidence |
| --- | --- |
| Prior Milepost source | `c54ca67f840accebdbf271b68cf8c13f57ca58e7` |
| Released Milepost source | `056e0b2beff9cfb8dc5f7f4ef1cf4e7c7061c99f` |
| Diagnostics implementation | [PR #570](https://github.com/Seckcey/8westit_webapp/pull/570) |
| Test synchronization correction | [PR #573](https://github.com/Seckcey/8westit_webapp/pull/573) |
| Exact-main CI | [37109988521 — success](https://github.com/Seckcey/8westit_webapp/actions/runs/37109988521) |
| Corrected predeployment audit | [37111469712 — success](https://github.com/Seckcey/8westit_webapp/actions/runs/37111469712) |
| Protected migration | [37111573793 — success](https://github.com/Seckcey/8westit_webapp/actions/runs/37111573793) |
| Source deployment | [37112122801 — success](https://github.com/Seckcey/8westit_webapp/actions/runs/37112122801) |
| Post-deployment audit | [37112177391 — success](https://github.com/Seckcey/8westit_webapp/actions/runs/37112177391) |
| Safeharbor counterpart | `0adde180fe2bae2a9a699fa81085cc90f3e1621d`, [PR #154](https://github.com/Seckcey/8_west_helpdesk/pull/154), [exact-main CI 37108339920](https://github.com/Seckcey/8_west_helpdesk/actions/runs/37108339920) |

PR #573 changed browser-test synchronization only. The immediate assertion race
was reproduced on the prior green base with a deliberately delayed response
body. The fix waits for the expected visible result, retains the original
assertions and changes no runtime product code.

The first [audit 37111340839](https://github.com/Seckcey/8westit_webapp/actions/runs/37111340839)
stopped at client-side input validation because the migration-tooling attestation
was missing. Remote migration/source steps were skipped. The immutable amendment
records the corrected audit input; this was not a migration retry.

The migration receipt at `09:00:45Z` matches `customer_device_operations`, the
exact target and executable checksum. Its 177,983,022-byte database backup was
independently rehashed. Independent introspection confirmed exact empty S2,
valid prerequisites and no schema drift. Source deployment at `09:10:36Z`
changed eight files and deleted none, preserving configuration. The post-audit
and coordinator independently matched all 398 live deployable files.

## Activation and preservation

The runtime window began `08:54:52Z`; final worker invariants were verified at
`09:19:06Z`. Both applications' source and trigger-inclusive database backups
were independently restore-tested in disposable scratch locations before use.
Source bytes, ownership, modes and symlinks matched; database schema and row
bytes matched. The scratch databases were removed.

Safeharbor's maintenance/report-stop interval was `09:13:43Z–09:15:39Z`
(116 seconds). Reporting was stopped and its existing lock acquired before the
HTTP/account freeze. HTTP 403, the locked runtime account and zero remaining
connections were verified at `09:13:44Z`. No process or connection was killed.
Source extraction succeeded at `09:13:45Z`; the full installed artifact, original
configuration and grants passed verification before activation.

The empty-ledger reconciler returned `failures=0` without changing command/job
counts. The backend and frontend diagnostics booleans were enabled in that
order at `09:14:47Z`; every other loaded configuration value remained unchanged.
The dedicated one-minute reconciler cron was installed at `09:14:50Z`.

Safeharbor's account was unlocked and its original grants verified while HTTP
remained denied. Its original vhost was restored and HTTP 200 verified at
`09:15:37Z`; reporting was verified active at `09:15:39Z`. Apache was reloaded.
The existing report recipient, customer, schedule and real delivery evidence
were preserved. Only its verified source/configuration bindings and review time
changed. All 67 pre-existing cron files and both original vhost files matched.
The existing report lock inode was retained and the Milepost deploy token released.

Both public and certificate-verified origin login routes returned 200. Apache,
MySQL and cron were active. All seven customer identity/enrollment/sync table
fingerprints remained unchanged. The coordinator independently verified the
source, schema, activation, grants, reporting, cron and live routes before
accepting the runtime handoff.

## Acceptance boundary and recovery

At `09:16:11Z`, the live signed empty request returned `400 invalid_request`,
its replay `401 service_replay`, and an unsigned request
`401 service_authentication`. Before/after counts remained 4,695 jobs, zero
customer command receipts and zero customer operations. Pending mail and recent
pending customer chat were zero. No announcement or provider/billing action ran.

The normal browser sign-in used a staff Owner session and was correctly refused
by the customer role guard (`local_policy_rejected`). The genuine customer GET
check awaits the correct customer login. The selected laptop is expected to
show `support_review` because 12 staff-owned cases remain open. Those cases were
not edited or cleared for acceptance. A health check requires the customer's
explicit consent; repair requires a separate exact approval and later physical
verification. Runtime deployment and synthetic tests do not establish either.

Protected recovery evidence and phase records remain at
`/srv/8west/backups/customer-diagnostics-20261003T075703Z-01a0ff5c`, root-only.
Containment disables both diagnostics booleans and stops only the new reconciler
schedule while retaining its lock, additive table, operation rows, approvals,
jobs and uncertain receipts. Rebind reporting to the actual contained source
and configuration while preserving its original scope. Source recovery follows
the established protected release procedure; never overwrite later customer
history with the pre-release database backup or replay an uncertain command.

See the [Safeharbor release receipt](https://github.com/Seckcey/8_west_helpdesk/blob/main/docs/customer-device-checks-release-2026-10-03.md)
for its installed artifact and portal maintenance details.
