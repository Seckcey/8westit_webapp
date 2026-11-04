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
This is source preparation: final versioned CI, production signing, publication,
installation and native execution acceptance have not yet been established.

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

## Evidence still required

Use the unchanged normal signing workflow only after final exact-head PR/main CI.
Independently verify Authenticode, timestamps, package versions, source archives,
all packaged payloads and the unchanged runtime pin. Retain the prior normal
catalog/media and protected inverses before publication. Refresh actual owner,
identity, readiness, idle state and locks before a device-only update or protocol
activation. The protocol selector defaults off with no devices; any internal
activation must bind exactly tenant 1 / agent 4 and preserve legacy work elsewhere.

The prior installed Agent 1.26.23 / Companion 0.1.19 checks do not attest to this
new candidate. Historical job 11518 remains stored expired, with its native action
cancelled after expiry. Its physical outcome and cause remain unproved; it must
not be reconstructed or replayed. The later successful classic read-only job 11519
is a separate evidence tier and does not prove native execution.

Fresh native execution, a genuine repair, symptom-specific monitoring recovery
and a later explicit client-rollout decision remain outstanding. Existing stored
agent-4 telemetry does not currently establish a repair or reboot necessity.
Do not create a fault or force an old alert into a repair merely for acceptance.
