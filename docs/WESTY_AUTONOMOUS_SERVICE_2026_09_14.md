# Westy autonomous service: first build

Status: deployed September 14; the one-computer internal pilot is active.
See [the release record](WESTY_INTERNAL_PILOT_RELEASE_2026_09_14.md) for current
runtime evidence. A live incident repair has not yet been demonstrated.

Frankie authorized implementation on September 14. The target is unattended
routine service with Frankie as the sole exception owner. Slow PCs and slow
database/application servers are the first investigation priorities. This
increment adds diagnosis and a bounded history; existing execution approvals,
ownership checks, independent recovery evidence, and feature switches remain
the execution boundary.

## What changes

- An explicit `westy_workflow.agent_ids` list is required as well as tenant and
  customer scope. Missing, empty or malformed lists grant no workflow authority.
  Candidate selection filters computers before the queue limit, and continued
  actions recheck the scope. Removing a computer stops its next workflow action.
- The exact reviewed catalog adds a two-second Windows performance sample:
  current total CPU, memory pressure, disk activity and the busiest 15 processes.
  It uses a WMI refresher with an initial and a second read. The script works on
  Windows PowerShell 5.1 and never downloads software or changes the machine.
- A separate bounded check discovers common database services. Presence and
  running state do not establish application or database health.
- The workflow prompt distinguishes cumulative process CPU time from current
  use, requires evidence before blaming a process, and hands database-specific
  repair decisions to the technician. No generic database restart is authorized.
- Before each proposal, retrieve at most 24 decision rows from at most three
  recent cases for the same tenant, currently bound customer, and alert rule.
  History covers 30 days. Verified recovery, handoff, missing jobs and no-action
  outcomes stay distinct. A recognized diagnostic name accompanies its digest;
  raw commands, output, ticket prose and customer secrets are not retrieved.
- History is evidence, never command authority. Query failures are explicitly
  reported as unavailable. This is case recall, not model training, automatic
  runbook publication, or proof that a particular command caused recovery.

## Validation and activation

The sampler returned populated CPU, memory, disk and process values on the
actual Windows desktop in PowerShell 5.1, with a measured sample over two seconds.
Application tests run in isolated Coastline containers with synthetic data.
Workflow policy/driver/queue/history and diagnostics regression tests pass;
MySQL start locks, migration protections, diagnostics and follow-up tests pass.

The catalog and prompt participate in the existing assistant approval
fingerprint when workflow mode is enabled. Review the resulting material and
refresh the sponsor's exact approval through the normal UI before activation.
Do not change the agent-wide policy to bypass that gate.

The pilot remains 8WV-FRANKIE only. Exact tenant/customer/sponsor/rule settings
and the paired Safeharbor service identity are active. Real incident recovery
acceptance remains outstanding. Do not repurpose old mismatched tickets or invent a fault
to demonstrate success. Approved repair reuse and arbitration with existing
self-healing workers need the next implementation slice; this change does not
connect arbitrary generated repairs to standing approval.

Performance API reference: [Microsoft WMI performance monitoring](https://learn.microsoft.com/en-us/windows/win32/wmisdk/wmi-tasks--performance-monitoring).
