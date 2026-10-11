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

Frankie identified the AWS resource named `app-relay` as the relay VPS on
October 10, 2026. He confirmed there is no RustDesk Pro license and excludes
paying for RustDesk; reasonable paid alternatives are welcome. This supersedes
the earlier proposal to verify an existing Pro license.

The saved October 2 coordination record reports `app-relay-aws` telemetry and
the relay DNS move to `3.101.1.156`. It also records that a trusted SSH path and
the new relay key were not verified. The current saved `milepost-rt` SSH alias
still targets the historical Linode address; it must not be treated as AWS
`app-relay`. No current AWS instance ID, region/account mapping or established
trusted access was found in the bounded saved-record check. The actual running
relay image and version remain unverified. The existing deployment record is
historical evidence, not a current AWS access receipt. No relay host was entered,
and no purchase, provider change, credential reset, real connection or endpoint
action was made for this source work.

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

The current OSS integration cannot deliver the required selective lifecycle
through an established supported interface. Adding a portal session row or a
temporary endpoint password would not fill that gap. The assessment does not
claim that every possible future OSS extension is impossible; a new bridge or
transport is additional implementation and acceptance work.

## Two concrete alternatives

The bounded comparison considers one paid service and one free software route.
Neither has been purchased, installed, enrolled or integrated.

| Option | Verified interface and remaining fit | Recurring price basis | Integration footprint |
| --- | --- | --- | --- |
| Splashtop Enterprise Remote Access | Published Open API can set a specific user's computer permissions, identify active sessions and disconnect a selected session ID. Subscription entitlement and actual end/reconnect behavior still need validation. | Enterprise is quote based. The public Pro comparison price is US $8.25 per user/month, billed $99 annually, but Pro is not the API-enabled implementation price. Obtain an Enterprise end-user quote including Open API, tenant administration and required SSO. | Vendor-hosted service, Streamer on work computers, employee viewer/accounts, and a Milepost adapter for identity, device mapping, grant updates, session start/end and verified receipts. No replacement RustDesk relay is needed for this option. |
| Self-hosted MeshCentral | Apache 2.0 software with a browser desktop and MeshAgent. Its published MeshCtrl device-sharing command can remove one share ID; pinned upstream relay code closes connections for that share and enforces expiry. A share URL is a bearer credential, not authenticated employee identity or a one-use grant by itself. | No software subscription fee. Hosting capacity, bandwidth, patching, monitoring and operational work remain costs; capacity on AWS `app-relay` has not been established. | A separate maintained server/TLS/database and endpoint agent, plus a Milepost broker that owns each share, maps it to the employee/customer/device grant, controls authenticated launch, removes it on end/revoke, and reconciles termination/reconnect receipts. This is a provider integration, not an existing-agent switch. |

For the owner's paid-service decision, Splashtop Enterprise is the more direct
fit because it documents both permission management and active-session
disconnection. Recommend evaluating that exact API-enabled subscription if its
written quote is reasonable. Do not substitute the cheaper Pro plan or assume
API permission changes themselves end an active connection. The adapter must
remove the relevant device permission, disconnect every active session owned by
that employee/device grant, and verify closure and denied reconnection while
other staff sessions remain usable.

MeshCentral is the concrete free alternative if self-hosted operation is
preferred. The selective share-removal mechanism is materially stronger evidence
than RustDesk's endpoint-wide password controls, but a guest name does not prove
employee identity. A version-pinned proof must establish authenticated launch,
share ownership and replay behavior, selective teardown, expiry, revocation and
other-user isolation before it can be called a fit. Do not distribute reusable
share links as the finished employee feature. Neither option authorizes a new
platform deployment or an independent remote engine in this PR.

The next decision is a bounded integration scope for the selected provider,
including tenant/account ownership, employee count and commercial entitlements
where applicable. Real start/end/revoke acceptance remains required. This PR
delivers the local-computer contract independently and records the remote-access
gap; it does not silently redefine an employee assignment as a remote session.

References checked October 10, 2026:

- [RustDesk Server OSS](https://rustdesk.com/docs/en/self-host/rustdesk-server-oss/)
- [RustDesk client settings and command line](https://rustdesk.com/docs/en/client/)
- [RustDesk password modes](https://rustdesk.com/docs/en/self-host/client-configuration/advanced-settings/#verification-method)
- [Upstream connection-manager Close handling](https://github.com/rustdesk/rustdesk/blob/master/src/server/connection.rs)
- [Splashtop pricing and Enterprise quote basis](https://www.splashtop.com/pricing)
- [Splashtop Open API subscription eligibility](https://support-splashtopbusiness.splashtop.com/hc/en-us/articles/16772899906459-Splashtop-Open-APIs)
- [Splashtop Open API reference, permission and session endpoints](https://files.splashtop.com/doc/Splashtop_Open_API.pdf)
- [MeshCentral documentation and browser/agent model](https://docs.meshcentral.com/)
- [MeshCtrl administration guide](https://docs.meshcentral.com/meshctrl/)
- [Pinned MeshCtrl device-sharing interface](https://github.com/Ylianst/MeshCentral/blob/029b7338ecfeeacc65da3b5a1a4cc069baeb2f65/meshctrl.js#L970)
- [Pinned MeshCentral share removal](https://github.com/Ylianst/MeshCentral/blob/029b7338ecfeeacc65da3b5a1a4cc069baeb2f65/meshuser.js#L4404)
- [Pinned MeshCentral relay removal and expiry](https://github.com/Ylianst/MeshCentral/blob/029b7338ecfeeacc65da3b5a1a4cc069baeb2f65/meshrelay.js#L175)
- [MeshCentral Apache 2.0 license](https://github.com/Ylianst/MeshCentral/blob/029b7338ecfeeacc65da3b5a1a4cc069baeb2f65/LICENSE)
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
