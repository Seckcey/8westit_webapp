# Ignore alerts and create Bitdefender clients/packages

Status: deployed September 23, 2026. Required CI and protected production checks passed; Frankie elected to perform hands-on acceptance himself. No live provider creation or Ignore decision was made for testing. See the [release evidence and rollback record](deployment/ATTENTION_BITDEFENDER_CREATION_RELEASE_2026_09_23.md).

## Needs attention

Each endpoint alert has an **Ignore** dropdown for active administrators and technicians:

- **Ignore Once** hides the current alert occurrence. Recovery followed by a new occurrence shows a new alert.
- **Ignore for this Device** hides this exact alert rule/metric instance on this computer until restored.
- **Ignore for this Client** hides the same rule/instance on current and future computers assigned to this client until restored. Moving a computer to another client uses the destination client's rules.

Decisions are shared within the tenant. They remove matching alerts from Needs attention and its home-page totals; filtering happens before the source limit. Offline alert decisions also suppress the queue's duplicate computer check-in item. Other disks, services, alert types and clients are unaffected.

**Manage ignored alerts** restores individual decisions. If another decision overlaps, it remains effective. Monitoring and incident state continue; All alerts labels ignored rows and preserves history. Ignore does not resolve a problem or close an existing ticket. Future matching notifications and queued opening-ticket deliveries are suppressed. A delivery already sent cannot be recalled. Existing diagnostics, commands and tickets retain their own lifecycle. Network-device incidents and synthetic patch/command items retain their current controls.

The additive `alert_ignores` migration uses the existing protected migration workflow. Select `alert_ignores`, run audit first, validate the exact source/tool hashes, retain the backup/intent/receipt, then apply the same exact SHA. The table retains restored decisions for audit. The Ignore controls remain absent until the table exists.

## Bitdefender

Select an existing Milepost client in **Bitdefender → Clients & computers**. If it is not mapped, **Create in GravityZone & Connect** creates a managed customer beneath the tenant's verified partner company, verifies the resulting company, then maps the exact company to this Milepost client. No invitation email is sent. Select the available monthly protection model and review the subscription text before typing the confirmation.

For a connected client, **Products & add-ons → Create Package** creates a detection/prevention installer package with explicit protection modules, competitor-removal and pre-install-scan choices. It verifies the company, name, description, product type and selected settings before reporting success. Creating a client or package never starts an endpoint installation.

**Creation results** records submitted, created-but-pending, verified, rejected or uncertain outcomes. **Check result** only verifies/makes the pending company mapping; it never calls create again. A repeated identical submission recovers the original operation. After a definitive rejection, a new explicit form submission may retry with corrected fields. An uncertain delivery or response cannot be blindly retried. Check the existing company/package catalogue; a verified existing company can be connected through the existing mapping form. Preserve the operation reference if manual investigation is required.

## Runtime configuration and rollout order

1. Release the Security Gateway companion with additive migration `007_customer_provisioning.sql`. Its required Go checks, race suite and MySQL contract tests must pass.
2. Keep existing reader, mapping and deployment identities unchanged. Configure a **new**, independent HMAC identity with only `customer-provisioning` and an explicit tenant allowlist. The provider API key remains server-side. Enable `GATEWAY_CUSTOMER_PROVISIONING_ENABLED=true` only for the existing verified customer-company configuration. Package creation also requires the tenant's deployment gate.
3. In Milepost's protected runtime `security_gateway` configuration, set `customer_provisioning_enabled`, `customer_provisioning_key_id` and `customer_provisioning_hmac_secret` for that identity. Reader/mapping/deployment credentials must not be reused.
4. Apply the protected Ignore migration, then release the exact tested Milepost SHA through its standard workflow. Retain source, migration, backup and health evidence. Frankie elected to handle signed-in admin/technician views, Ignore/Restore and current totals himself.
5. Frankie also owns live provider acceptance, choosing the client and protection product/package settings. Company ownership, automatic mapping and package read-back can be checked through Creation results. No live test customer or package is required for release; no such object was created by the assistant.

Rollback: disable the provisioning flag first, then roll back application releases if required. Keep both additive ledgers and audit records. Already-created provider objects remain; rolling back code must not delete them or replay their writes. Ignore restoration is an operator action; application rollback alone does not undo decisions already used to suppress deliveries.

## Verification

Automated coverage includes all three scopes, recurrence after recovery, future-device inheritance, moving clients, overlapping rules, restoration, role/tenant denials, MySQL constraints/locking/drift, filtering before the queue limit, exact provider request contracts, no mutation retry after uncertain delivery, recoverable mapping, explicit retry after rejection, and concurrent database reservation.

The browser fixture serves the actual Needs attention page/action handler and actual Bitdefender creation forms with synthetic auth/data. It tests desktop and 390px layouts, persistent Ignore/Restore, form payloads and browser/PHP errors. It makes no live Bitdefender request.

See [the API capability inventory and proposed sequence](BITDEFENDER_API_CAPABILITIES_2026-09-22.md) for future coverage.
# Existing-package recovery after an unknown creation result

An administrator can choose **Review existing package** on an unknown package
receipt. The review shows fresh facts from one package in that client's connected
company. The Gateway requires the original requested name, description, product,
settings and reported modules to match; duplicate names, contradictions and
unreported requested-enabled modules block the action.

Unreported requested-disabled modules remain **Unknown**. The administrator must
acknowledge that uncertainty and type `LINK EXISTING BITDEFENDER PACKAGE` to link
the existing identity. This does not claim that the uncertain request created the
package. The receipt reads **Existing package linked by an administrator; full
settings verification is still pending** until the Gateway can verify every
requested field. An omitted EDR Sensor is never inferred disabled.

The review uses the current authenticated administrator and tenant-owned client,
CSRF protection, and a one-use session token bound to user, tenant, client,
operation and reviewed facts. It expires after five minutes. Submitted package
IDs/facts are taken from the server-held review, and the Gateway independently
refetches provider evidence before its atomic receipt/audit update. An expired,
changed or lost-response review requires checking the existing result, never
automatically resubmitting creation.

Unknown creation and **Check result** refresh the catalogue without adopting a
package. Existing catalogue packages remain usable through the separate normal
computer/package installation review; recovery does not install anything or
relax the current administrator/technician installation gates.

Release ordering: the companion Gateway adds scoped `review`/`adopt` routes and
the safe `package_verification_pending` code. Ship this portal decoder before any
operator adoption. Old Gateway versions safely reject the new routes; old portal
versions cannot decode an adopted pending receipt. No schema, provider write,
license, agent-update, configuration or grant change is part of this repair.
Actual production adoption is a separate, explicit administrator decision.
