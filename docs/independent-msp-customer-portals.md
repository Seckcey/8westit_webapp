# Independent MSP customer portals and manual Westy troubleshooting

This source change completes dynamic admission for the existing customer portal
and manually requested Westy workflows. It adds no schema migration and does not
change the eight-app workspace foundation, historical internal-customer activation
packet, commercial Secure Plus scope or unattended Westy policies.

When `customer_portal.managed_providers_enabled` is true, independent MSP access
requires the current immutable provider registry, unexpired eligibility lease,
active local owner and tenant, exact customer UUID/ID slug binding, and acknowledged
active directory and identity events at the client's current source version.
Every enrollment/device action resolves this binding again. Foreign providers,
unacknowledged changes, revoked owners and expired leases fail closed. Existing
internal scope remains governed by its explicit allowlist.

`westy_workflow.managed_providers_enabled` applies the same admission to manual
workflow requests and additionally verifies the device's current tenant/client
owner. All production callers pass the database handle. Existing execution
approval, repair evidence, job delivery and recovery fences are unchanged. This
flag does not expand the separate unattended-start customer/device policy.

The Add client review keeps the existing explicit report contact and optional
owner invitation. A retry of the same confirmed initial facts reuses its original
client, UUID and events; changed names, contacts, slugs or later versions cannot
be adopted as an initial replay. Failed responses retain the browser review and
do not claim that nothing was created. The success card distinguishes a saved
client from completed portal access and links to ID's provider-owned invitation
status page. Its delivery worker processes eligible opted-in invitations later.

## Release and rollback

The project coordinator owns normal integration and release sequencing. Deploy
reviewed ID/Milepost/Safeharbor heads together, verify the current source gap and
retain tested rollback. Enable the two flags only with the existing ID provider
refresh and signed service configuration healthy; preserve current customer mobile
and diagnostics flags. ID's invitation delivery uses the separate
`managed_providers` scope and private persistent cursor described in its companion
document. Safeharbor registers a per-provider controller identity and refuses
to restore a revoked identity. No per-customer or per-agent list edit is needed
for a currently admitted MSP's manual path.

Turning the new flags off returns to existing exact scopes. Retain all customer
identities, outboxes, operation records and invitation evidence. Do not repurpose
the old internal portal-only schema-3 operator upgrade as the normal MSP creation
path, and do not expand its frozen activation packet.

Validation uses the separate Coastline two-MSP MySQL harness in ID's
`tools/managed-client-acceptance`, plus operator, workflow, enrollment, customer
device-operation and repository tenant-boundary checks. The harness tests swapped
identities, current owner/lease denial, reassigned devices and lost-response replay.
Signed-in browser/device acceptance and a verified live release are separate from
synthetic checks.
