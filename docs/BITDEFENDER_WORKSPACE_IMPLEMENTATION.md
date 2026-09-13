# Bitdefender workspace implementation

Status: in progress, September 13, 2026. This is a scoped capability release, not product v1.0.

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
change: `security_gateway.reconcile_enabled = true`. Install one minute cron under www-data,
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

CI, merge, release SHA, runtime worker installation and signed-in acceptance are recorded below
only after verified completion.

## Remaining work and boundaries

The current gateway binds one GravityZone company to each MSP tenant. A Milepost client is not an
MSP tenant. Account packages and usage therefore cannot be labeled as an individual client's.
The workspace keeps this limitation visible instead of granting clients the internal pilot package.

The next contract must bind stable suite tenant/customer identities to verified provider companies,
with mapping revision checks at request, agent claim and reconciliation. The gateway owns raw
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
