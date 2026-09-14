# Bitdefender workspace implementation

Status: in progress, September 13, 2026. The first workspace and internal client-connection pilot
are deployed; this is not product v1.0. See [pilot acceptance](BITDEFENDER_CLIENT_CONNECTIONS.md).

The next [client-specific installation slice](BITDEFENDER_CUSTOMER_DEPLOYMENT.md) is implemented
for review and testing. It adds scoped package/module reads, one-computer confirmation and
immutable receipts through background reconciliation. Its additive migrations and Gateway
activation remain approval gated; the source release authorizes no endpoint installation.

The approved direction is a dedicated Bitdefender workspace, available from primary navigation
and from each client, with product choices, deployment tracking and clear license/billing evidence.
The inspection found a working installer but an incomplete client-company and commercial model.

## First release

- Primary Bitdefender navigation for administrators and technicians; existing w365 shell preserved.
- Products & add-ons, Clients & computers, Deployments, and Licenses & billing tabs.
- Read-only filters over real approved installation packages. Filters cannot purchase modules,
  edit a package, or claim that a license is enabled. Existing per-computer installation controls
  retain their administrator, tenant, capability, CSRF and typed-confirmation requirements.
- Tenant- and client-filtered inventory and deployment receipts, including conservative display
  links from the existing deployment ledger. Conflicts stay unresolved, never matched by name.
  This display projection does not change provider mappings or Quick Scan POST authorization.
- Current device license evidence replaces the obsolete fixed licensing warning. Installation
  receipts remain distinct from current protection and licensing.
- Account license slots, EDR/MDR facts and dated product usage; stale/mock evidence is explicit.
  Aggregate endpoint usage is a control total, not another invoice line. No universal client price
  is invented or hard-coded. Coastmark remains the agreement/invoice owner.
- A default-off CLI worker reconciles already-linked, provider-owned installation states.
  It reads provider evidence, uses the existing compare-and-swap transition/event ledger, and
  never requests an installation, retries a failed job, or guesses an endpoint mapping.

The logo is the vendor's existing wordmark from its public MSP page:
[Bitdefender PNG](https://www.bitdefender.com/content/dam/bitdefender/bitdefender-blue-logo-png.png).
It is used to identify the integration, not to assert a new reseller agreement or endorsement.

## Runtime release and rollback

Portal release: normal protected exact-main-SHA workflow, green CI, pre/post audit, application
backup and existing rollback protections. No schema change is required for this release.
The original checkout's unrelated missing Westy test must not be staged or removed from Git.

Background checks require the reviewed CLI script and an explicit protected runtime configuration
change: `security_gateway.reconcile_enabled = true`. The approved internal pilot uses five-minute cron under www-data,
using `/srv/8west/apps/milepost/current/cron/bitdefender_reconcile.php`; retain all existing jobs.
The worker uses only the configured reader's existing tenant allowlist. MySQL connection-scoped
locks prevent overlapping workers for a tenant. It limits each tenant to 200 checked receipts and
a 40-second budget, keyset-paged in groups of 50. Budget/backlog, unavailable provider evidence,
and tenant failures return nonzero; logs contain counts only. This is a bounded pilot worker;
persistent fair scheduling is required before a rollout that can exceed those limits. Unlinked
receipts still require a technician's explicit verification in the computer page.

Rollback the portal through the existing protected release process. Disable receipt checks and
remove only this cron entry when rolling back to a release without this script. Neither rollback
uninstalls BEST nor erases already recorded deployment history.

## Validation

Local: PHP 8.3 lint; 145 existing deployment checks; 7 store seam checks; 42 workspace checks;
19 executed SQLite store/worker checks, including two tenants, two clients, inconsistent ownership,
archived devices, stale evidence, provider-confirmed completion, event scope and repeat passes.
Focused Node guards cover reader/deployment contracts and the tenancy seam/predicates.
The SQLite checks supplement the repository's MySQL CI; they do not claim production DB acceptance.

Browser: actual production view with isolated synthetic data on localhost; EDR package filtering,
empty filter result, client navigation/filter persistence, completed receipt wording, license scope,
desktop and 390px viewport checks. No horizontal document overflow or browser errors observed.
No real endpoint installation or provider mutation was issued in these checks.

## First workspace release — deployed and verified

PR [#492](https://github.com/Seckcey/8westit_webapp/pull/492) merged as
`c9278787c83aeb584a52b8bef9089a382e2b2ea6`. PR CI `34781809322` and exact-main CI
`34782396438` passed all required lanes, including the two-tenant MySQL guard. Local full Node
testing is not reported as passing: Windows lacks the Linux shell used by deployment tests,
CRLF checkout affects a vendored asset hash, and local endpoint protection removed an unrelated
Westy test file. The unrelated deletion was not staged; Linux CI tested the committed file.

Protected pre-audit `34782862682`, deploy `34783009371`, and post-audit `34783071841` passed.
Deployment completed at **2026-09-13T21:10:57Z** on `milepost-ec2` / `ip-172-31-31-195`.
Apache's `support.8westit.com` vhost serves `/srv/8west/apps/milepost/current/public`;
`deploy-state/current.sha` was read back as the exact merge SHA above. The previous live SHA was
`f328e20c6a698e619f6b062eec10f71c81b128b9`. Protected release backup and rollback receipt:
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260913T211057Z-c9278787c83aeb584a52b8bef9089a382e2b2ea6.MZ7K7u/deploy-receipt.json`.

Signed-in acceptance on the deployed site confirmed primary navigation and the official wordmark,
all four tabs, two real package/module reports, EDR filtering, the completed pilot receipt and prior
failures, client-filtered computer records, explicit update requirements on an older agent, and the
client dashboard shortcut. Account license evidence reported two used slots and separate endpoint,
EDR and MDR quantities; the endpoint control total is visibly excluded from product charges.
Selecting a client withheld account-wide license totals and retained the client across tabs.
The shared suite app launcher/account controls remained present. A 390px viewport check had no
document overflow and rendered usable wrapping tabs; the viewport was reset. The fresh live tab
reported no browser warnings/errors. No installation, scan or license mutation was issued.

**At this first release, the background worker remained OFF.** Running the installed CLI as `www-data` printed
`Bitdefender receipt checks disabled.` No cron entry or feature activation was installed by this
release. Frankie subsequently approved the `8west` five-minute pilot; its activation and observed
scheduled run are recorded in [client connection acceptance](BITDEFENDER_CLIENT_CONNECTIONS.md).

## Remaining work and boundaries

The legacy provider account binds one GravityZone company to each MSP tenant. A Milepost client
is not an MSP tenant. The new client assignment is verified separately, and customer-scoped
packages are now live through the [client deployment slice](BITDEFENDER_CUSTOMER_DEPLOYMENT.md).
Customer usage remains incomplete. Account totals cannot be labeled as an individual client's.
Only packages from the client's verified company are available to its guarded installation path.

The default-off [client connection follow-up](BITDEFENDER_CLIENT_CONNECTIONS.md) now binds stable
suite customer identities to verified companies; the migration and internal pilot are deployed.
The deployed customer contract carries those verified provider company assignments,
with mapping revision checks at request, agent claim and reconciliation. Fresh endpoint acceptance
still needs its separate computer/package approval. The gateway owns raw
provider identifiers and credentials; Milepost receives opaque references. Existing installations
need explicit adoption. Client reassignment must not carry a queued job or package into another
company. No synthetic tenant identifiers or hostname-only company matching are acceptable.

Product selection and bulk deployment depend on that binding, licensed package configuration,
current partner permissions and a verified product catalogue. A selected add-on, a licensed add-on,
an installed module and an active service must remain separate states. AV-only packages cannot
inherit the existing EDR-required success predicate. No package, licensing, policy, company or
provider task mutation is activated by this first release.

Commercial activation additionally requires current supplier SKU/rate/period rules and explicit
Coastmark agreement mappings. The current managed-endpoint count is not Bitdefender consumption.
An immutable period/customer/product usage contract must handle bundled components, adjustments,
reversals, stale data, uninstall timing and unknown products before automatic invoicing.
