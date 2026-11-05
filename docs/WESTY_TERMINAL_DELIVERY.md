# SYSTEM terminal claim delivery

Version 1 lets the SYSTEM native peer recover a lost claim response once, using
the same short-lived delivery identity. It does not replay execution. Allocation
is off by default and requires a matching device or enrollment scope. Peers
outside that selection use the ordinary legacy protocol. User-context execution,
the Allow default, explicit user Deny and owner Stop remain unchanged.

There is no schema migration, runtime pin change, request-timeout increase,
payload reconstruction or execution retry. The existing
30-second private noswap tmpfs content lifetime and action authority remain intact.

The server-only compatibility floor is [PR #781](https://github.com/Seckcey/8westit_webapp/pull/781),
merged as `3b022025a86dde3209e59e7f8be2282d72100789`. That floor always refuses
new allocation, even with a later enabled configuration. Its retained-record
reader must be qualified and published by the release owner before activation.
A merged source commit alone is not evidence of the running rollback floor.
The release owner subsequently published and verified this exact floor: all 493
runtime files matched, the stock check reported zero drift and healthy HTTPS,
and the runtime allocation helper returned false. Publication proof
`westy-pr781-publication-verified.json` has SHA-256
`79cb8ca300895d0062827542e72d6ee09bd462ecea45264c96e4133c4c9d1546`.
The [native release record](WESTY_NATIVE_DELIVERY_RELEASE.md) tracks the later
version, media and installed-device evidence separately.

## Protocol rollout selection

`portal/config/config.sample.php` supplies the inactive default:

```php
'endpoint_terminal_delivery' => ['enabled' => false, 'devices' => [], 'enrollment_scopes' => []],
```

The original pilot scope was tenant 1 / agent 4 only. The release lead activated
`enabled => true` and `devices => [['tenant_id' => 1, 'agent_id' => 4]]` in protected
server configuration on November 5, 2026 UTC, after the signed 1.26.24 installation
was verified. The [release record](WESTY_NATIVE_DELIVERY_RELEASE.md) distinguishes
activation from the subsequently verified native execution and repair in
controlled session 37. All six native SYSTEM jobs completed, including the
renewable Windows Update operation; fresh monitoring and the linked ticket
confirmed recovery. USER-context Companion/Cua acceptance remains separate. The
release lead subsequently enabled 19 explicit Windows device pairs in tenant 1.

`devices` continues to select exact `tenant_id` and `agent_id` pairs. Optional
`enrollment_scopes` entries select an explicit `tenant_id` and may include one
exact `client_id`. IDs must be positive integers. An entry with only `tenant_id`
covers every eligible client in that tenant, including clients and devices added
later. Either selection can admit an eligible peer when `enabled` is `true`.
Omitting `enrollment_scopes` keeps the explicit device rollout.

To extend the 8 West IT rollout after publishing the compatible server code, add
this entry to the existing protected `endpoint_terminal_delivery` block and keep
`enabled` and the existing 19 pairs as configured:

```php
'enrollment_scopes' => [['tenant_id' => 1]],
```

For a client-only rollout, use an entry such as
`['tenant_id' => 1, 'client_id' => 2]` instead of the tenant-wide entry. On each
authenticated SYSTEM capability probe and each fresh allocation request, Milepost
uses the current device record. Automatic admission requires that its client
belongs to the authenticated tenant. Moves between clients or tenants are
evaluated against the new owner, and a prior claim remains bound to its original
tenant, client and device. Suspended tenants, archived or isolated devices, and
non-Windows peers are ineligible. A freshly enrolled device can negotiate the
supported protocol without waiting for a capabilities inventory heartbeat.

Verify the protected scope and runtime after activation. An authenticated probe
can verify admission without claiming work. To return to the existing
explicit-device rollout, restore the previous `enrollment_scopes` value or remove
the key if it was absent. Existing bound attempts keep their original ownership
and expiry. Device admission does not change enrollment keys or agent update scope.

This selection controls new delivery-v1 allocation, not the shared native SYSTEM
workflow's entire device scope. Unselected compatible peers retain the existing
native poll/claim protocol, with the same current authority and renewable process
lease checks. A new peer selects that protocol only after the non-dispatch
capability probe explicitly returns unsupported; an uncertain v1 dispatch cannot
trigger a fallback or replay. Actual workflow eligibility additionally requires
the supported agent version, fresh runtime presence, current sponsor/device
authority and applicable Stop controls. Intake enabled or a matching inventory
version alone is not proof that a client device executed the workflow.

The authenticated capability probe returns exactly `ok: true, state: ready,
delivery_version: 1` only for a selected SYSTEM peer. Otherwise it returns exactly
`ok: true, state: unsupported`. The probe never claims work. Unknown phase-one
requests outside the selection remain unsupported; legacy work stays available.
Disabling allocation or withdrawing a device or enrollment scope does not
invalidate an already-bound retry, Start, progress or Stop. Those still require
their original identity and current action authority.

The consolidated diagnostic driver separately adds version 3 staff review
metadata for update stages. Its long operations use the existing renewable lease
protocol on Agent 1.26.9 or later, with fresh staff/task/device authority checked
at Start and progress. They do not require a customer desktop pairing. This is
distinct from the delivery-v1 selector and its Agent 1.26.24 claim-recovery
implementation: meeting a minimum version does not prove current runtime
presence or installed-device acceptance. Existing pending reviews keep their
original route.

After new staged or renewable staff work is created, a rollback to older server
code is not a transparent continuation even if it understands delivery-v1. Keep
compatible review and renewal handlers for outstanding work. A pre-dispatch
publication rollback is different from recovery after an endpoint may have
started; retain the original action, progress and unknown-result history.

## Native attempt lifetime

The new SYSTEM worker uses a separate typed transport only for capability and
versioned poll requests. Every request keeps its existing three-second bound.
Only an explicit unsupported capability response selects one legacy poll; a lost,
refused or malformed probe cannot fall back. On a pre-floor server, only the exact
bounded HTTP 400 `unsupported_action` probe response is translated to unsupported.
HTTP refusal, redirects, schema errors and TLS/protocol failures are not retryable.
Status is captured before reading the body, so a delayed refusal stays a refusal.

After a ready probe, the peer creates one phase-one poll under its lifecycle lock.
The random ID is never persisted. Only classified timeout/transport loss permits
one phase-two poll with the same ID, after a fixed two-second delay. The first
bounded wrapper must have returned before that delay begins. An eight-second
monotonic deadline starts at admission of the first poll and covers both polls
and the delay; a late underlying response cannot extend it or accept a grant.

Stop and Dispose cancel pending attempts as well as active claims. Generation,
phase, cancellation, deadline and ownership checks share the same lock as request
admission and pending-to-active transfer. The accepted grant retains the same
cancellation owner. A duplicate active action cannot remove or cancel that owner.

An accepted grant still needs a new immutable local receipt and exactly one
matching Start acknowledgment before executor initialization. Existing/partial
receipts and cancellation before Start send no automatic Stop. A lost, refused or
mismatched Start acknowledgment is unknown and sends neither another Start nor
automatic Stop. Only the matching acknowledged owner may perform automatic Stop.
Execution, storage implementation, runtime pin and immutable progress retry policy
remain unchanged. Evidence-only recovery never enters the delivery allocator.

## Records the floor understands

SYSTEM metadata may contain `delivery` with exactly `version: 1`,
`id_sha256`, and integer `expires_at`. The hash binds a random delivery identifier
to the authenticated tenant, client, device, and SYSTEM context. The deadline is
no later than the original volatile envelope expiry or action expiry.

A versioned `terminal_poll` includes `delivery_version: 1`, a 32-character
lowercase hexadecimal `delivery_id`, and `delivery_attempt: 1` or `2`, alongside
the existing runtime, TTY and recovery fields. An exact binding is looked up
across retained history, independently of the old twenty-row active poll limit.
Unknown phase-two identifiers always return idle without allocation. An enabled,
selected phase-one request may bind only a fresh queued SYSTEM action. It never
adopts a legacy claim, creates another job or renews the original content deadline.

For an already-bound, undispatched claim, each read rechecks current authority,
approval, owner Stop, customer connection duration and the original payload
fingerprint. It returns the same five-field terminal frame with a fresh server
clock and a separate `delivery` object containing version, delivery ID, action ID
and fingerprint. Reading does not rewrite the envelope, renew its TTL, create an
event, or create another action or job. Missing or expired retained bytes return
no grant and do not cancel an earlier response that may still be in flight.

Start, progress and native Stop require the matching delivery ID for a bound
record. Original context, authorization, identity and fingerprint checks still
apply. Start changes the original action/job only once. Its transaction clears
the payload reference; after commit the wrapper best-effort deletes the volatile
file. Rollback leaves the bytes available. A crash between commit and deletion
leaves an unreferenced orphan for the unchanged volatile prune. Duplicate Start
never returns a second successful start acknowledgment.

Evidence-only recovery remains available without a delivery ID. The existing
operator cancellation authority remains separate from native owner cleanup.
Neither a Stop response nor a server cancellation proves physical process exit.

## Retention and release order

Binding deduplication lasts only while its action record is retained. Ordinary
completed, refused and cancelled records are pruned after ninety days; UNKNOWN
records retain the existing preservation rule. After deletion, a future enabled
allocator cannot distinguish a replayed initial identifier from a new one. The
native implementation never persists or reuses a retired identifier.
Phase two must remain non-allocating even after history pruning. This floor does
not claim permanent deduplication.

Qualify and record the server-only floor before activating this allocation stage.
After the first versioned claim has been persisted, roll server code back only to
the qualified compatibility floor or a later compatible release. Returning to a
pre-floor parser can reject the additional metadata. Keeping later configuration
in place cannot activate allocation on this floor.

This native/allocation stage requires its own source review, protocol tests and
release-owner approval of version, media and activation. Installing or
signing a candidate and testing an actual endpoint are separate gates. Synthetic
tests cannot prove the cause or physical outcome of a historical failed repair.

## Regression coverage

`endpoint_terminal_delivery_mysql_cases.php` runs within the existing authenticated
HTTP and real MySQL alert-terminal fixture. It creates synthetic future bindings
on actions from the actual queue. It covers inactive allocation, unchanged legacy
consumption, exact retained bytes, owner mismatches, duplicate starts, current
authority and Stop, payload loss/expiry, rollback, the post-commit cleanup gap,
concurrent phase-two commit/rollback, and history pruning. No provider or actual
endpoint executes its synthetic commands. The existing terminal, connection and
desktop-control suites retain user-context and recovery coverage.

`endpoint_terminal_delivery_allocation_mysql_cases.php` adds real initial
allocation, selected/out-of-pilot legacy behavior, disablement, phase-two ordering,
commit/rollback concurrency and finite post-prune identity coverage. It also
checks a new enrollment-shaped device through authenticated HTTP, current
tenant/client ownership, eligibility, invalid scopes and scope withdrawal.
`endpoint_terminal_delivery_customer_mysql_cases.php` covers retained and allocated
customer SYSTEM actions, current preferences/duration, pilot withdrawal and recovery.

The native focused modes are `EndpointRuntime.Tests.exe --delivery-only` (parser,
typed failures, delay/Stop/Dispose races, deadline and ownership) and
`EightWestAgent.Tests.exe --terminal-delivery-only` (disposable loopback HTTP,
including the actual Worker/ApiClient/peer delayed-response path). These modes do
not create receipts or launch an executor. Receipt contention and Start ownership
run inside the existing disposable private-storage Windows CI fixtures. The
successful SYSTEM execution check runs only in the actual SYSTEM CI identity lane.
Normal CI builds are disposable test evidence; this source change does not allocate
new package versions, sign/publish installers or modify installed executors.
