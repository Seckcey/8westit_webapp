# Customer Secure Plus orders and installation

Status, October 3, 2026: deployed and enabled in the verified four-service
production release. The shipped sample configuration remains default off.
Signed-in customer navigation and the offer page passed; a genuine commercial
order, provider fulfillment, installation and protection acceptance remain
unproven. See the [production receipt](CUSTOMER_SECURITY_ORDERS_RELEASE_2026_10_03.md)
for exact source, CI, runtime, recovery and readiness evidence. Commercial
authorization remains restricted to verified **8west** customer owners/admins,
independently of generic MSP portal eligibility.

## Customer flow

Safeharbor opens Secure Plus from a selected Windows computer in Your devices.
Review shows one computer, **$15 USD/month**, versioned terms and a ten-minute
approval window. Explicit acceptance records a Coastmark commercial order.
It does not issue an invoice, collect payment or run an installer.

Each Continue setup submission advances at most one Gateway provider-write
stage. The Gateway verifies the company, deterministic package and current Secure
Plus/EDR/MDR service entitlement. A separate Install on this computer confirmation
creates one typed native bitdefender_install polling job. Competitor removal is
disabled; scan-before-install is enabled. The fixed protection profile leaves
device control disabled.

Installation, current protection and MDR enrollment are separate facts.
Installer success permits provider verification; it does not prove protection.
A unique, complete and current endpoint match confirms enrollment. Policy,
modules, product/signature currency and license determine protection. MDR
enrollment uses a separate provider observation. Protection/MDR observations older
than fifteen minutes render as unknown.

## Authority and recovery

- Browser input cannot choose customer, tenant, actor, price, package or command.
  The existing signed portal service channel carries the actual customer UUID,
  identity tenant, subject, exact session version and role.
- Fingerprints bind the actor, device UID hash, immutable Gateway plan and fixed
  offer. Execution rechecks current bindings, issuer authorization, ownership,
  capability/version, online status and maintenance/support/diagnostic exclusions.
- Approval, provider progression, job creation, claim and URL handoff require the
  current generation's authorization window. Local authority is checked again after
  remote responses.
- Uncertain commercial acceptance recovers the same durable Coastmark request,
  including after expiry. It cannot create a second order or renew installation
  authority. Historical status/provider evidence is read-only.
- A native job contains only deployment_id, opaque package_ref and a one-use
  ticket. Customer provenance is the protected ledger, with created_by NULL.
  Generic job creation cannot mint that provenance.
- The authenticated agent must hold the exact claimed job/ticket. A locked
  compare-and-set records private URL delivery before returning it. Concurrent or
  repeated requests cannot receive a second delivery. Lost responses stay consumed.
- Only closed outcome/stage/exit/reboot fields are stored. Raw output, private
  URLs, provider credentials and signed commercial receipt secrets are excluded
  from jobs, customer projections and audit details.
- An unknown/timed-out installation keeps its device reservation. Later reports
  cannot clear it. Provider reconciliation requires a recorded successful terminal
  result; preexisting provider enrollment cannot release a running/timed-out
  installer. Uncertain work needs support review.

An accepted order can outlive its execution approval. After expiry, a new sign-in
or a safe refusal before link delivery, **Review setup for existing order** creates
a fresh ten-minute plan under the actual current customer owner/admin. A separate
**Approve setup for existing order** checkbox confirms it. Installation still
requires its own click. This never purchases another order or changes the original
commercial quote, receipt hash, accepted time, price or terms.

The local ledger retains commercial-root, predecessor and successor IDs. Confirming
one successor atomically supersedes the prior intent and terminalizes only a queued
or claimed job whose link and result were never delivered. Competing confirmations
cannot replace the winner. Old tickets/jobs remain fenced, including through source
rollback; history is retained. Consumed links, uncertain provider writes and unknown
installation outcomes cannot be reset or renewed by this flow.

Coastmark's read-only `resolve` action recovers a lost original commercial response
by its original request key. Gateway's locked `activation-status` resolves a lost
execution-confirmation response without provider creation or authorization replay.
If it was never activated, that generation must expire before another review.
Current identity/device/billing authority is checked on both sides of remote reads.
Gateway retains the exact original provider execution and permits only safe-stage
supersession, using an exact predecessor comparison and fresh post-lock expiry.

## Service actions and configuration

The existing customer_portal.php HMAC/nonce endpoint admits these closed inputs:

| Action | Input |
| --- | --- |
| security_orders | device_reference |
| security_review | request_key, device_reference |
| security_accept | reference, approval_fingerprint |
| security_continue | reference |
| security_install | reference, approval_fingerprint |
| security_refresh | reference |

History is selected-device scoped before its 50-row limit and makes no remote
request. Owner/admin roles can request commercial/provider actions and fresh
provider evidence. Read roles can view stored status. Gateway status and
installation-evidence never grant execution or return a private URL.

The customer_security_orders sample configuration is default off and requires
tenant 8west, exact HTTPS Gateway/Coastmark origins, a dedicated Gateway key ID
and distinct channel secrets. The Gateway's independent Coastmark receipt
verification secret is never placed in Milepost. Preserve all four independent
service gates. Coastmark needs exactly one existing active customer billing
mapping; this flow cannot create a financial identity.

## Protected migration and release

The 2026-10-03_customer_security_orders.sql selection adds three tables and seven
rollback-runtime guards. Existing tenant/client/agent/job tables and the legacy
Bitdefender deployment ledger are prerequisites. Use the established protected
deployment procedure with selection **customer_security_orders** and its dedicated
apply_customer_security_orders_migration.php verifier/applier.

The contract pins full/executable SQL, manifest size, table metadata, columns,
indexes, foreign keys, checks, generated expressions and trigger bodies.
Only pristine **S0** can apply. Partial DDL or weakened same-name guards become
**DRIFT** and stop. Exact **S2** requires the matching protected receipt for
recovery; unreceipted replay is refused. Backup/checksum/restore proof,
source-bound package, operator-tool attestation, advisory/release locks and
receipt gates remain required.

The generated active-agent key and shared device lock serialize customer, legacy
staff and generic script/native paths. Triggers stop rollback runtimes from
bypassing unresolved installations, modifying bound job payloads or storing raw
output. Disabling the gate preserves enforcement of existing receipts. Runtime
rollback must retain these additive tables/guards; never delete uncertain
receipts to unblock execution.

The commercial owner key remains unique to the original local intent; successor
rows refer to that same commercial order. Self-referencing keys and immutable
lineage/supersession guards preserve the complete consent chain. These definitions
are part of the protected SQL and exact schema catalogue, not a follow-up runtime
migration or a cleanup of prior receipts.

The release owner reviews all four exact candidates, source drift, configuration
prerequisites and migration receipts before assigning a production window.
No announcement, bulk activation, live commercial order, invoice/payment,
provider provisioning or agent installation is a source-validation smoke test.
Real customer acceptance remains distinct from automated fixtures.

## Verification

The PHP contract shares the exact synthetic Coastmark/Gateway receipt fixture.
The real MySQL test exercises production authority/ledger helpers and the
protected applier in a disposable database, replacing only remote services.
Coverage includes partial DDL, drift, old-runtime fences, acceptance recovery,
reassignment/revocation, competing PHP installers/ticket requests, private-data
exclusion, ambiguous matching and separate protection/MDR evidence.

Run the customer_security_order_contract_test.php and
customer_security_orders_mysql_test.php portal tests, the deploy
customer_security_orders_verifier_test.php, and the repository
customer_security_orders.test.js with their disposable DB environment.
The repository guard packages exact Git HEAD and audits the real migration
entry point without a production database connection.
