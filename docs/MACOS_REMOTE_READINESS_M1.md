# macOS Remote In readiness — M1 implementation contract

**Status (2026-08-16): implementation replayed locally onto the merged platform foundation on current
`main`. It is local and not pushed. Not merged, deployed, or accepted for customer use.** This slice adds no Jamf account, license, API client, credential, Apple
enrollment, database migration, or Linux capability.

M1 prepares Milepost for a future Jamf-managed pilot without making Jamf a runtime dependency. The Mac
agent reports bounded facts it can observe locally; the portal makes the authorization decision. Jamf can
later deliver the reviewed Milepost and RustDesk artifacts and Apple profiles without changing this
agent-to-portal contract.

## Safety boundary

Milepost does not claim to inspect RustDesk's Screen Recording, Accessibility, or Input Monitoring grants.
Apple's public permission checks describe the calling process, so a Milepost daemon check would prove the
daemon's state rather than RustDesk's state. Those permissions are evidenced by a controlled real remote
session and an explicit operator result instead.

The portal therefore separates two facts:

| State | Meaning | Normal Remote In |
|---|---|---|
| `blocked` | One or more current endpoint prerequisites are absent, stale, invalid, or mismatched. | Refused |
| `verification_required` | The current endpoint generation is locally launchable, but no matching successful test receipt exists. | Refused; an admin may perform a controlled test |
| `ready` | Current endpoint facts pass and the latest bounded test receipt succeeds for the same generation. | Allowed for an authorized operator |

There is no agent-supplied `ready` flag. The portal always derives the state again at the point of use.
Windows retains its existing Remote In behavior in M1. Linux, unknown, and ambiguous platforms remain
denied. macOS authorization also requires a stable semantic agent version at or above the registry's
`0.3.0` floor; missing, malformed, or older versions fail closed even if they advertise the capability.

## Endpoint report

The Mac agent adds a versioned `remote` object inside the existing bounded `rustdesk_status` heartbeat
member. The report contains enum-only facts for:

- reviewed RustDesk version, bundle identity, code-signature integrity, and Gatekeeper assessment;
- the machine service and the serving process in the current console-user launchd domain;
- the serving context, relay configuration match, `stop-service` state, and local credential presence;
- serving-context device-ID presence and rendezvous/relay reachability;
- an observation timestamp and opaque generation identifier.

It contains no raw device ID, password, encrypted password value or fingerprint, relay host or key,
username, path, PID, command output, Jamf state, or agent-auth token. The portal strictly allowlists the
schema and injects its own receipt timestamp plus a one-way binding to the RustDesk ID carried by that same
heartbeat. Missing, malformed, future, stale, or conflicting data fails closed.

The agent's opaque generation changes when a determinant that can invalidate a tested session changes,
including the artifact, relay configuration, serving-context ID, local credential pair, or agent token
generation. The portal then derives the receipt generation again from that value and its server-injected
RustDesk-ID binding. An untrusted agent therefore cannot carry a successful receipt across an ID change by
repeating its old generation. A process restart by itself does not change the generation.

## Credential and verification workflow

The Mac agent does not pass an unattended password in a process command line. For the license-free lab
pilot, an administrator sets the password locally in RustDesk and records the same value through a
CSRF-protected Milepost form. The value is never placed in a URL, audit detail, agent status, log, or
support note.

M1 deliberately reuses the existing `agents.rustdesk_pass` field so it needs no database migration. That
field is legacy plaintext-at-rest storage and remains a production security debt; the lab pilot must use
disposable credentials, and production rollout requires an approved encryption or external-secret design.

After all local prerequisites pass, an administrator may request a controlled test launch. That response
is private and non-cacheable, uses a self-only content policy, and omits Westy and other nonessential
scripts. The administrator records success only after proving screen view, input
control, and unattended authentication. Milepost writes a bounded receipt containing only provider, mode,
opaque generation, outcome, and source. A failure, stale receipt, or generation mismatch keeps normal
Remote In closed.

The ordinary page never constructs a `rustdesk://` URI, exposes credentials, or writes a `remote_open`
audit event until the current centralized decision allows it. Dashboard, device, client-dashboard, work-
queue, live-status, and direct-route entry points all consume the same decision.

For M1 the matching success receipt expires after 24 hours. That deliberately makes the no-license lab
workflow an on-demand verification gate rather than a permanent claim about another app's Apple privacy
state; a production interval or managed-policy proof must be chosen only after the real-Mac pilot.

The hosted Milepost installer remains default-off. Enabling it also requires separately configured
SHA-256 pins for the exact arm64 and amd64 agent builds. The server hashes the same file handle it streams,
and the Mac verifies the downloaded bytes before making them executable or running the secondary version
check. Missing or mismatched pins refuse delivery.

RustDesk 1.4.8 is an AGPLv3 third-party work; the exact reviewed tag's license is
<https://github.com/rustdesk/rustdesk/blob/1.4.8/LICENCE>. Before Milepost conveys any RustDesk binary or
copied upstream deployment material, complete a license/notice and corresponding-source review and ship
the notices or source-access directions that counsel determines are required. M1's runtime download does
not waive that release gate.

## Jamf plug-in seam

When demand justifies licensing, Jamf's first role is deployment and policy scope:

1. deliver the exact reviewed Milepost package and vendor-signed RustDesk artifact;
2. deploy the supported Apple privacy/profile configuration and guide the remaining user consent;
3. keep package/profile scope, update, removal, and rollback controlled per customer;
4. leave Milepost heartbeat, inventory, readiness, tenant ownership, credentials, and operator audit
   independent of Jamf availability.

No Jamf secret belongs in the endpoint agent. A future server-side Jamf connector remains a separate,
tenant-owned, read-only-first project after licensing and MSP isolation are proven.

## Acceptance gates

Repository tests can prove sanitization, freshness, generation binding, centralized refusal, role/tenant
checks, and secret non-disclosure. They cannot prove Apple consent or a working remote session. Before any
customer rollout, controlled Macs still must provide signed evidence for:

- Apple silicon and supported Intel, current macOS and N-1;
- admin and standard users, user switch, logout/login window, lock, reboot, and FileVault preboot limits;
- each privacy permission granted and revoked;
- correct technician-side relay configuration;
- successful and failed attended/unattended sessions;
- artifact update, relay/credential/ID change, receipt invalidation, and rollback;
- third-party license notices and source-access obligations for the exact RustDesk distribution path;
- browser history, process list, logs, audit detail, policy output, and support artifacts containing no
  unattended password.

Until that matrix passes, M1 is readiness infrastructure and a lab workflow—not a claim that unattended
Mac support is production-ready.
