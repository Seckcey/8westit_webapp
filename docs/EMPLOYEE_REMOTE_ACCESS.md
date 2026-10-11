# Employee remote access and Companion computer selection

Employee computer assignments are available through the existing customer
membership and `customer_device_access` contracts. A grant permits access to an
assigned or shared computer in the customer workspace. It does not by itself
create a remote desktop transport.

## Current remote desktop capability

The repository's `relay/docker-compose.yml` uses RustDesk Server OSS (`hbbs` and
`hbbr`). `portal/public/remote.php` is an administrator/technician route. Its
handoff opens an installed RustDesk viewer and reveals the endpoint's stored
unattended password after the existing readiness checks. The readiness contract
checks platform support, heartbeat freshness, current RustDesk identity, service,
provisioning and credentials; macOS also requires its current verification
receipt. Those checks establish support-staff readiness.

This handoff cannot satisfy employee work-from-home access as currently
implemented. Giving employees the same reusable endpoint password would allow
connections outside the customer's current device grant. Revoking a
`customer_device_access` row stops customer API and command access; it neither
invalidates a RustDesk password already disclosed nor ends a RustDesk connection.
There is no employee remote-session start/end API or transport session receipt
in this source. Closing a portal tab is not proof that a remote session ended.
Westy's AI computer-control session is a separate capability.

A usable employee implementation requires a supported transport that binds each
connection to the current employee, customer and computer grant; supports the
actual employee viewer; and can end and revoke that employee's session without
resetting other employees' or technicians' access. It must report offline,
unavailable, disconnected and unknown outcomes truthfully. Revocation must also
prevent reconnecting outside the portal. Neither passwords nor transport tokens
belong in device lists, URLs, logs or reusable browser storage.

## Transport decision required

The source does not establish a deployed Pro license or another employee-session
provider. The existing deployment record explicitly distinguishes historical
repository claims from verified runtime evidence. An SSH alias alone does not
establish the current relay inventory or ownership. The actual relay product,
version, configured Pro API and license therefore remain unknown here. No relay
host was entered, and no license purchase, live provider change, credential reset,
real connection or endpoint action was made for this source work.

The bounded OSS alternative assessment found:

- RustDesk's temporary password is an endpoint password. Its documented settings
  choose temporary, permanent or both password modes; they do not create a
  Milepost employee/device-grant credential or a session-end receipt.
- The documented `--password` command sets the permanent password. Rotating that
  endpoint-wide value would affect other users and technicians; it is not
  selective employee revocation and does not prove an existing connection ended.
- Upstream connection-manager source handles an internal per-connection Close
  message. Milepost has no supported bridge that binds that internal connection
  to the employee grant, authenticates an end request, confirms termination and
  prevents reconnect. That code is evidence of an internal mechanism, not an API
  guaranteed for the deployed client version.
- `RustDeskManager` maintains a private OSS relay configuration and writes an
  empty `api-server` field. An existing Pro license, if one exists, would still
  need a reviewed client configuration and identity/session integration.

Reusing the current staff password, changing global password modes or stopping
the entire RustDesk service would not meet the shared-computer contract. No such
source or device change was made.

The first option is to verify an already licensed supported RustDesk Pro
integration, including its actual API contract, identity mapping and active
session termination. The vendor documents user/device access control and
central administration, but those pages alone do not prove that changing a grant
ends an active session. A second option is an owner-selected supported remote
access provider. An independent transport would require separate scope and
delivery work. None is represented here as an implemented employee session.

References checked October 10, 2026:

- [RustDesk Server OSS](https://rustdesk.com/docs/en/self-host/rustdesk-server-oss/)
- [RustDesk Pro access control](https://rustdesk.com/docs/en/self-host/rustdesk-server-pro/permissions/)
- [RustDesk Pro web console](https://rustdesk.com/docs/en/self-host/rustdesk-server-pro/console/)
- [RustDesk client settings and command line](https://rustdesk.com/docs/en/client/)
- [RustDesk password modes](https://rustdesk.com/docs/en/self-host/client-configuration/advanced-settings/#verification-method)
- [Upstream connection-manager Close handling](https://github.com/rustdesk/rustdesk/blob/master/src/server/connection.rs)
- [Milepost runtime evidence record](deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md)

## Authenticated local-computer default

The native Companion already connects through the verified local agent broker.
`desktop_pair` uses that authenticated agent's database identity and the verified
Windows/logon session to create a random pairing and native capability. The
fixed Safeharbor workspace URL carries that pairing, and the signed-in browser
attaches it through the existing desktop binding. A hostname, user-entered
device ID, offered agent version or ordinary browser visit is not local identity.

The selection contract uses this exact browser's authenticated
`desktop_companion_session`, rechecks it through the existing server state
operation, and matches the returned device reference to the current authorized
device list. The reference must use the same `mp_cp_device_reference` calculation
as that list. Milepost's bind and state responses now add `device_reference` only
after their existing authority checks. Other projections, including Stop, retain
their existing fields and behavior. A disconnected state retains exact device
identity with `connected=false`; the consumer must keep that distinction.
The reference itself conveys no new execution authority. Existing
actor, membership, device ownership and employee-grant checks remain required.

Only the initial choice defaults to the bound local computer. Explicit dropdown
choices, including clearing the selection, take precedence. An expired, revoked,
offline or missing pairing must not silently select a different computer.
Ordinary browser sessions retain the authorized computer picker without being
treated as native Companion sessions. Safeharbor owns the consumer changes;
Milepost owns the server device-reference projection. The agreed Safeharbor
device-list response adds nullable `default_device_reference` and
`local_device_state` (`ready`, `offline`, `expired`, `unavailable` or
`not_companion`). `ready` requires this exact live pairing and a matching current
authorized device in `reporting` state. Other Companion states supply no default
and must not fall back to a different computer. Consumer implementation and
its focused selection tests are delivered by the Safeharbor worker.

## Delivery and acceptance

This server change depends on the frozen Cua integration baseline and must merge
after that integration. The additive reference does not require a new native
report, another database migration or a native version bump. The combined
release owner coordinates backend compatibility,
normal signing and publication. Focused synthetic tests can verify authorization,
identity, freshness and selection behavior. They do not prove a real home-to-work
remote session or a customer's installed Companion. Employee remote-session
acceptance remains pending the transport decision and actual start/end/revoke
verification. Frankie performs the actual package-creator and endpoint-update
acceptance after the coordinated release.
