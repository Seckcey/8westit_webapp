# Customer device self-service

Implementation in progress; this document is not a production acceptance receipt.

Safeharbor owns the customer session and customer screens. Milepost owns enrolled
computers and endpoint execution. Coastmark owns commercial offers, orders and
financial records. The Security Gateway owns Bitdefender provider credentials
and evidence. No customer account is inserted into Milepost's technician users.

## Enrollment and device status

Safeharbor rechecks its OIDC session, signed revocation inventory, active portal
binding and managed-customer lifecycle on every request. It resolves the suite
customer UUID through its own active customer sync binding. It signs a bounded
request to a dedicated Milepost service route with a separate secret. Browser
parameters cannot select a provider, customer, identity or role.

Milepost independently resolves the provider slug, stable customer UUID and
immutable identity-tenant mapping. It checks the signed authorization inventory
against the immutable subject and session version. Missing/stale evidence fails
closed. The existing Central read channel and credentials remain separate.

Customer owners and admins can issue and revoke enrollment grants. Staff and
viewers can read device status for their business; ticket-writing permission
does not grant device execution. One grant lasts four hours, enrolls one device,
and uses the existing immutable Windows installer and Authenticode policy.
Replaying an issuance request returns its original grant, including a revoked,
expired or consumed result; it never silently issues another credential.

The grant records scope, issuer, session version, request digest and a nonsecret
reference. The enrollment secret remains only in the existing enrollment-key
store. Signed links and install tickets are returned only on an explicit
authorized download action with no-store/no-referrer responses. Audit records
contain actor/scope/reference/outcome, never enrollment keys or download links.
Revocation disables the corresponding enrollment key. Enrollment consumes it
under the existing tenant/key locks. Reinstallation cannot move an existing
device between customers. Download and enrollment recheck the issuer's current
authorization and the immutable customer mapping.

Normal customer deletion already removes its enrollment secrets under the same
tenant lock. Grant rows cascade with their customer/key so this feature does not
block that existing lifecycle. Nonsecret audit events remain in the provider's
audit ledger. Revoking an individual link retains its grant and audit history.

Installation, a later heartbeat and fresh inventory are separate states. Device
status omits user names, IP addresses, remote credentials, raw inventory, job
payloads and logs. Offline and unsupported computers remain visible with useful
next steps. Mac/Linux enrollment will only be offered when their reviewed
delivery and native acceptance requirements are satisfied.

## Subsequent slices

The [customer-approved computer-check contract](CUSTOMER_DEVICE_DIAGNOSTICS.md)
describes the separate default-off diagnostics and exact print-service repair
implementation, release sequence and rollback behavior.

Device troubleshooting must use reviewed diagnostic recipes and the existing
durable execution/recovery controls. Model text never becomes shell authority.
Disruptive actions require a review bound to the exact target and script hash.
Completion requires recovery evidence, not merely a successful job exit.

The latest approved standard Secure Plus selling price is $15/device/month for
AV/EPP, EDR and MDR Foundations. The older $7.50 MDR-only documentation does not
override that decision. Supplier cost remains configurable and unverified as a
current recurring invoice. A payable offer requires an authoritative Coastmark
record, terms and customer confirmation. Enrollment itself creates no charge.
The managed-computer count is not protection usage. Package installation,
licensed bundle, applied policy and observed protection remain distinct facts.

The separate [Secure Plus order and installation
contract](CUSTOMER_SECURITY_ORDERS.md) implements review, commercial acceptance,
provider preparation and explicitly confirmed native installation. Its shipped
defaults remain off; the October 3 production deployment is enabled, with
[runtime and customer-view acceptance recorded separately from a real purchase
or installation](CUSTOMER_SECURITY_ORDERS_RELEASE_2026_10_03.md).

## Validation and rollout

Use synthetic Coastline tests for cross-customer/provider access, role denial,
expired/revoked/replayed grants, concurrent issuance/consumption, identity
revocation, reassignment, transport replay and response projection. Verify the
rendered customer flow at desktop and mobile widths. No production endpoint
command or provider purchase is a test fixture.

Migration-first deployment follows the protected Milepost release procedure:
exact reviewed source, backup and restore proof, additive migration and replay,
matching source, separate service secret provisioned on the host, then enabled
customer scope and live customer acceptance. The coordinator sequences shared
operations. Retain additive grant/audit records on rollback; disable the new
service and outstanding customer grants without affecting old technician links.
