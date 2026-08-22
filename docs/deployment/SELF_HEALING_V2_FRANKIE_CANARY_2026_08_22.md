# Self-Healing v2 — Frankie success canary and passive verifier

**Status: PASS on 2026-08-22.** Self-Healing v2 detected one deliberately stopped Print Spooler service
on the named house device `8WV-FRANKIE` (agent 4), dispatched one exact approved repair, observed fresh
healthy telemetry, waited for the original alert to resolve, and then let the passive verifier—not the
script exit code—record `healed`. The temporary automation and monitoring assignment were returned Off.
There was one v2 run, zero runs on any other device, zero cross-tenant runs, and zero runs on an archived,
isolated, Mac, or Linux endpoint.

This was a production-state activation of the already deployed application at
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e`; it did not modify portal source, `config.php`, database schema,
or a production secret.

## Passive runtime installation

The EC2 cron inventory was checked before mutation. `/etc/cron.d/milepost` was root-owned, mode `0644`,
and its initial file digest was `03b2f77ef62e6a6f23569b557e704d4dc7a49d5133c18f07123559533ecc1f85`.

- Added `cron/automation_verify.php` every minute with the existing PHP path, service account, and quiet
  redirection. Rollback copy:
  `/etc/cron.d/milepost.bak-20260822T-self-healing-verifier`.
- A manual verifier pass across both active tenants returned `tenants=2, attempted=0, updated=0,
  unchanged=0, failed=0` before the canary.
- Automatic execution was then proven from the cron journal.
- The existing `cron/automation_run.php` line was still `*/24 * * * *`, despite the source contract saying
  every minute. It was changed to `* * * * *` before disturbing the endpoint. Rollback copy:
  `/etc/cron.d/milepost.bak-20260822T-self-healing-runner-cadence`.
- Final cron-file SHA-256:
  `25a39c33556ab279f73c682580fe0da1649de8eb89c1ba41716d59089ae596a5`.
- At final verification, cron was active and its journal contained 15 verifier launches and 14 runner
  launches in the preceding 15 minutes.

The verifier stays installed. It is passive: it never dispatches a repair, and it continues converging
already-created v2 outcome records even when an individual automatic fix is Off.

## Catalog and approval preparation

The explicit house-tenant Built-in import processed all 46 available selections:

- 29 new tenant-owned scripts created;
- 17 exact legacy copies safely linked to their built-in provenance;
- 0 script executions, schedules, automatic fixes, or enablements caused by import; and
- 1 existing local name conflict (`Diagnostics — Pending reboot check`) deliberately left untouched.

The exact canonical script `Repair — Restart Print Spooler` (script 15,
`catalog_key=fix_restart_spooler`) was approved at its current version as decision 28. Approval did not turn
it on or run it.

## Device-only canary setup

- Policy 11, `Self-Healing v2 — 8WV-FRANKIE spooler watch`, monitored only `Spooler` and was assigned only
  to device 4 at priority 200 (assignment 15).
- Effective-policy review proved the new directive did not remove the device's existing AV posture,
  ransomware-canary, or USB-storage sensors.
- Automation 2, `Self-Healing v2 — Spooler — 8WV-FRANKIE`, used exact trigger
  `svc_running:Spooler`, severity `critical`, script 15, and device scope 4. Its safety values came only from
  the code-defined catalog profile. It was created Off and separately approved before enablement.
- A fresh healthy baseline (`svc_running:Spooler = 1`) was present before the controlled stop.

## Outcome evidence

| UTC time | Evidence |
| --- | --- |
| 07:52:35 | One audited standard PowerShell job (2352) was sent by the existing real-time-first job path to agent 4. |
| 07:52:38 | The bounded stop job finished `done`, exit code 0. |
| 07:54:04 | Fresh endpoint telemetry reported `svc_running:Spooler = 0`. |
| 07:56:04 | Alert 321 opened after the configured three-minute breach dwell. |
| 07:57:02 | Automation run 8 atomically reserved one repair job (2353) for alert 321 and agent 4. |
| 07:57:26 | Repair job 2353 finished `done`, exit code 0; the outcome became `verification_pending`, not healed. |
| 07:58:04 | Fresh endpoint telemetry reported `svc_running:Spooler = 1`. |
| 08:01:04 | Alert 321 resolved after the configured healthy-clear dwell. |
| 08:02:01 | The passive verifier recorded run 8 as `healed / alert_resolved`, with evidence observed at 08:01:04. |
| 08:03:04 | Post-containment telemetry still reported `svc_running:Spooler = 1`. |

Final lineage was exactly automation 2 → run 8 → alert 321 → job 2353 → agent 4. There was one linked
run/job total; foreign-device count was 0, foreign-tenant count was 0, and ineligible-platform/archived/
isolated count was 0.

## Containment and remaining gates

After `healed` was proven:

- automation 2 was turned Off through the normal unconditional containment path;
- assignment 15 was disabled and the device policy etag refreshed;
- policy 11, automation 2, approval decisions, and run/outcome history were retained for audit; and
- the Print Spooler remained healthy.

This closes the named-device **success** canary. It does not authorize fleet or client expansion. The next
Self-Healing gate is a separately designed safe failure/duplicate/circuit/kill-switch exercise that does not
manufacture a dangerous endpoint fault, followed by soak and explicitly named-client rollout approval.

Tenant-to-tenant sharing is also a separate gate. The community publish/import/upgrade switches remain Off.
The next sharing slice needs one named publisher tenant, one named receiving tenant, one reviewed low-risk
script publication, an import-as-private-copy proof, approval-staleness proof, owner withdrawal proof, and
zero cross-tenant edit or execution authority.
