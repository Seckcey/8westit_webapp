# SYSTEM terminal claim delivery compatibility

This server-only stage establishes a rollback floor for future delivery-version-1
records. It cannot allocate a new delivery binding, even if configuration from a
later release remains present. The authenticated `terminal_delivery_capabilities`
probe returns `unsupported`. Existing native versions continue their current
one-shot terminal polling. User-context execution is unchanged.

There is no schema migration, native binary change, runtime pin change, timeout
increase, payload reconstruction, or execution retry in this stage. The existing
30-second private noswap tmpfs content lifetime and action authority remain intact.

## Records the floor understands

Future SYSTEM metadata may contain `delivery` with exactly `version: 1`,
`id_sha256`, and integer `expires_at`. The hash binds a random delivery identifier
to the authenticated tenant, client, device, and SYSTEM context. The deadline is
no later than the original volatile envelope expiry or action expiry.

A versioned `terminal_poll` includes `delivery_version: 1`, a 32-character
lowercase hexadecimal `delivery_id`, and `delivery_attempt: 1` or `2`, alongside
the existing runtime, TTY and recovery fields. An exact binding is looked up
across retained history, independently of the old twenty-row active poll limit.
Unknown phase-two identifiers always return idle without allocation. This floor
also refuses an unknown phase-one identifier with `unsupported`.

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
future native implementation must never persist or reuse a retired identifier.
Phase two must remain non-allocating even after history pruning. This floor does
not claim permanent deduplication.

Qualify and record this server-only commit before any native or allocation stage.
After the first versioned claim has been persisted, roll server code back only to
this qualified compatibility floor or a later compatible release. Returning to a
pre-floor parser can reject the additional metadata. Keeping later configuration
in place cannot activate allocation on this floor.

The following native/allocation stage requires its own source review, protocol
tests and release-owner approval of version, media and activation. Installing or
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
