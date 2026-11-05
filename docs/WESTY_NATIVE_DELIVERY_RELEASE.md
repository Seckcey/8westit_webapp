# SYSTEM delivery native release

## Current release boundary

[PR #782](https://github.com/Seckcey/8westit_webapp/pull/782) adds one bounded way
for the SYSTEM peer to recover the same short-lived claim after a lost HTTP
response. It creates no second job or execution. The
[protocol contract](WESTY_TERMINAL_DELIVERY.md) records the exact transport,
ownership, authority and rollback behavior.

The release lead allocated Agent **1.26.24**, MSI **1.26.24.0** and Companion
**0.1.20**. Both Windows assemblies link the changed peer code, so both need new
normal package identities. The Codex execution runtime remains **0.160.1**.
The versioned release merged as `8cd4c4358ca5d81e2d9329004e6f0258ab77dcc3`.
All ten main CI jobs and 87 steps passed. The normal signing workflow
[run 41930589618](https://github.com/Seckcey/8westit_webapp/actions/runs/41930589618)
produced the verified packages; the portal and signed media were published on
November 4, 2026 UTC. The sealed source inventory, six valid signatures,
timestamps, package payloads and unchanged execution runtime were independently
verified. The signing artifact contains a source-inventory binding, not a source
archive.

Completed classic inspection **11520** verified Agent 1.26.24 and Companion
0.1.20 installed on agent 4, their exact signed payloads, and the running SYSTEM
agent service. It found no running Companion process. That inspection does not
prove native command execution or user-context Companion/Cua acceptance.

Only **8WV-FRANKIE, tenant 1 / agent 4**, is in the internal device test scope.
Automatic alert intake, tenant-1 event fixes, weekly maintenance and fleet updates
remain off. Existing monitoring stays on. NEXGEN-JOSHK's cleanup Stop remains;
there is no client-PC test or new command on that device.

## Qualified source and running server floor

Implementation head `f15cf3d12226d4b20d7dc284390eeb4bf72fad9b` was independently
reviewed across all 22 changed files. All nine CI jobs and 75 steps passed with
no skips: [Milepost CI](https://github.com/Seckcey/8westit_webapp/actions/runs/41921404602),
[Windows](https://github.com/Seckcey/8westit_webapp/actions/runs/41921404403) and
[browser contracts](https://github.com/Seckcey/8westit_webapp/actions/runs/41921404317).
This qualification precedes the lead's version and documentation commit; the final
versioned head must pass its own PR and main checks.

The actual SYSTEM lane passed 132 identity, storage and delivery checks. It tested
initial and retried claims creating one receipt, Start and executor, plus receipt
contention in another Windows process. The Windows agent harness passed 957
assertions. Canonical server suites passed cumulative totals of 330 alert SYSTEM,
325 terminal/customer, 450 desktop/Cua and 438 connection assertions. The focused
parser/lifecycle and real loopback modes passed 48 and 23 checks. These are
disposable CI/fixture results, not installed-device acceptance.

The server compatibility floor is already published and verified at
`3b022025a86dde3209e59e7f8be2282d72100789`: 493 runtime files, stock zero-drift and
HTTPS health checks, allocation hard-disabled, rollback archive readback and
preserved controls/history. Publication proof SHA-256 is
`79cb8ca300895d0062827542e72d6ee09bd462ecea45264c96e4133c4c9d1546`.
After any delivery-v1 record exists, actual server source rollback must remain at
this floor or a later compatible source. Configuration OFF alone is not rollback.

## Internal activation and routing correction

The protocol selector was activated for tenant 1 / agent 4 only at
**2026-11-05 02:14:29 UTC**, after live ownership, readiness, source and idle checks.
The protected configuration inverse remains available; every other evaluated
setting, the installer catalogue and all six trusted certificates were preserved.
Activation proof SHA-256 is
`8ed2c16c3bcad9f3c349ec79de06aab52e6106e821f9ee37d1b3dd73999d0b86`.
This narrow activation is not fleet rollout.

The first freeform check, session **36** / probe **61**, exposed a source routing
gap: native selection required an alert workflow, so **Ask Westy about this
computer** used the older command gate. At 02:33:26 UTC it remained pending with
no job, native action or execution receipt. Browser confirmation handling also
prevented the normal Abort action from saving. Those facts are not an execution
failure or a successful diagnostic result.

[PR #783](https://github.com/Seckcey/8westit_webapp/pull/783) prepares the correction:
new supported staff sessions use native review whether or not they have a ticket,
and the explicit Approve and run and Abort buttons use their existing handlers
without a second browser dialog. Current actor, device, policy and ticket ownership
when present are still rechecked. Pending legacy proposals retain their original
bytes, review and decision; publication does not convert or execute them.
The new regression failed against unchanged source, then the synthetic SYSTEM
suite passed 349 assertions, including ordinary maintenance, Ask, explicit Deny,
Stop and changed authority. These fixture results are not device acceptance.

## Evidence still required

The prior installed Agent 1.26.23 / Companion 0.1.19 checks do not attest to this
new candidate. Historical job 11518 remains stored expired, with its native action
cancelled after expiry. Its physical outcome and cause remain unproved; it must
not be reconstructed or replayed. The later successful classic read-only job 11519
is a separate evidence tier and does not prove native execution.

Fresh native execution, an applicable repair, symptom-specific recovery and
accepted linked ticket evidence remain outstanding. Frankie authorized controlled
repair testing on 8WV-FRANKIE and a complete investigation, repair, verification
and case-learning loop. Controlled cases must be labeled; they cannot establish
recovery of an unrelated historical alert. A later similar case must demonstrate
useful prior-case retrieval and a fresh applicability check. Learning means
retained case evidence, not model-weight retraining. A confirmed hardware limit
requires an upgrade and remains unresolved until actual recovery. Client rollout
still requires a separate explicit decision.
