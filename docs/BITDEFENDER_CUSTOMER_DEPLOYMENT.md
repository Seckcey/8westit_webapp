# Client-specific Bitdefender installation

September 14, 2026 UTC. Source implementation is authorized. New production migrations, Gateway
activation and another endpoint installation require separate approval. The existing pilot
proves the client/company assignment, not a fresh installation or healthy protection.

## Implemented behavior

The branded workspace reads packages for the selected client's verified company. It shows exact
modules, warnings and competing-antivirus removal before an administrator chooses one compatible
Windows computer and types `INSTALL BITDEFENDER`. Existing CSRF, role, tenant, capability and
version checks remain. No company, package, policy, license or add-on is created or modified.

An immutable `bitdefender_customer_deployments` sidecar retains tenant slug, local client ID,
suite customer UUID, mapping revision, opaque company reference and exact package/module facts,
bound to the existing deployment and canonical job. The installed agent's strict payload stays
exactly `deployment_id`, `package_ref`, `ticket`; no agent release or generic execution is needed.
Foreign keys retain the referenced client, receipt and canonical job; routine archival preserves
history, and hard deletion of those referenced rows is refused.
A server review token freezes the computer and package the operator saw. Exact retries reuse the
receipt and job; substitutions require another review.

Claim re-reads computer ownership, current admin authority, stored job payload and fresh client
package evidence. Outages leave queued claims retryable; changed ownership/mapping/package fails
closed. Private-link issuance repeats these checks and forces fresh Gateway package evidence.
Final ticket delivery locks tenant/computer ownership and returns the URL once to the authenticated
agent. No URL enters listings, receipts, events or audit logs. Progress refuses moved/archived devices.

Background reconciliation uses the receipt's customer inventory. Only a unique exact match can
link automatically; ambiguity requires fresh administrator confirmation. Completion requires
fresh enrollment, applied policy, installed BEST and every explicitly enabled package module:
`policy_applied → modules_active → succeeded`. AV-only packages do not falsely require EDR;
EDR packages do require it. Installer exit status cannot complete a receipt. Licensing, current
protection and MDR operation remain separate facts. History retains its original client after moves.

Customer caches and references are separate from legacy account packages/mappings. Customer mode
never falls back to an account installation. Until the new Milepost table exists, client installation
is unavailable and the existing workspace/legacy receipt reads continue. Package lists are capped
at 50, complete customer inventories at 500, and Milepost transports at 15 seconds. The existing
small pilot worker's limits remain; fleet expansion is outside scope.

## Commercial decision

Frankie approved **$15/device/month** as the standard Secure Plus price for AV/EPP, EDR and MDR
Foundations. The corrected Rain quote supports a **provisional $5.70 supplier allowance including
its fee**; actual recurring terms and bundle assignment still need verification. Supplier cost
remains configurable in future Coastmark commercial records, never a hard-coded Milepost billing
rule. Included components must not be charged again as add-ons. No invoices or charges are authorized.

## Validation and release

Local checks execute the real PHP receipt, claim and reconciliation functions against isolated
SQLite rows, real DDL against MySQL 8.0.46, and checksum/tamper guards. Gateway tests cover memory
and MySQL isolation, signed HTTP identity boundaries, exact retries and provider evidence. Linux
Go race checks use a disposable MySQL database. Browser preview uses the actual view and synthetic
records; it issues no provider or endpoint action. Final CI/PR/browser/release evidence follows here.

[Milepost PR #496](https://github.com/Seckcey/8westit_webapp/pull/496) merged as
`13be3e172ce85a892cf19f5132707792b4d79d35`. Its
[PR CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34800005768) passed all required
lanes: 1,492 repository checks passed, zero failed, and 23 expected platform checks skipped.
PHP syntax, realtime, shell and real MySQL suites passed. Focused local evidence includes 63
customer request/claim/link/reconciliation checks, 12 MySQL migration checks, nine payload-verifier
checks, 249 tenancy seam checks and 144 two-tenant database checks. The committed migration
package built successfully and its exact manifest passed validation.
The [exact-main CI](https://github.com/Seckcey/8westit_webapp/actions/runs/34800569472)
also passed every lane, including Windows/macOS/Linux agent validation, signing readiness and
Westy browser contracts. This slice changes no agent source or installed agent version.

The real installation view was checked with synthetic records at desktop width and a 390×844
browser viewport. Package selection, exact confirmation, all three antivirus-removal disclosures,
separate protection facts and layout were inspected; no horizontal overflow or browser warnings/
errors were observed. This was browser emulation, not a physical-device test or a real installation.
The temporary preview and disposable local MySQL instance were removed after verification.

[Gateway PR #16](https://github.com/Seckcey/8_west_it_security/pull/16) merged as
`a34bdb49cb4b72a51d6606027b941dbc5fd893ba`; its
[exact-main CI](https://github.com/Seckcey/8_west_it_security/actions/runs/34800047911) passed,
including MySQL race tests and no reachable Go vulnerabilities. Its documentation closeout is
[PR #17](https://github.com/Seckcey/8_west_it_security/pull/17), with
[green main CI](https://github.com/Seckcey/8_west_it_security/actions/runs/34800395216).
Production Gateway remains `8west-security-gateway:dcca004a43b1ce7055e327a6cfe83d665abefd53`.

The **portal portion is deployed** at `13be3e172ce85a892cf19f5132707792b4d79d35`:
[pre-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/34801036078),
[deployment](https://github.com/Seckcey/8westit_webapp/actions/runs/34801098144), and
[post-audit](https://github.com/Seckcey/8westit_webapp/actions/runs/34801168372) all passed.
The release changed 15 portal files with zero deletions, `migration=none`, and no config or agent
change. The final audit found zero changed/deleted files against the new live baseline.
Protected rollback evidence is retained at
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260914T030112Z-13be3e172ce85a892cf19f5132707792b4d79d35.drBHuu/deploy-receipt.json`.

Signed-in acceptance as Frankie Gonzalez verified the existing client 2 company assignment,
three scoped computers, the new single-computer review, and all four legacy receipts. On the
previously installed computer, the historical successful receipt, active license and current
**Needs review** protection state remain distinct. New installation is unavailable while the
customer table/Gateway routes are absent; there was no confirmation button. Desktop and 390×844
browser checks had no page overflow or browser warnings/errors. No installation was submitted.
Production reads confirmed the expected host and portal SHA, the unchanged Gateway image, no
customer sidecar table, and unchanged pilot totals: three failed receipts/jobs and one successful
receipt/done job, with no pending installation. Live client-specific package reads and fresh
customer deployment acceptance still require the activation and later endpoint approvals below.
The existing five-minute worker ran after deployment at **2026-09-14 03:05:01 UTC** and reported
`checked=0 advanced=0 unavailable=0 backlog=0 failed_tenants=0`. This confirms the scheduled
worker remains operational; with no pending receipts, it does not prove a fresh deployment.

Windows full repository testing is not reported as passing: Bash/WSL and CRLF baseline differences
affect the harness, and endpoint protection removed the unrelated Westy test. Its deletion is not
staged. Required Linux CI must pass on the committed tree before the scoped portal release.

## Exact next production approval

Target: `milepost-ec2` / expected host `ip-172-31-31-195`, existing tenant **8west**, Milepost
client **2 — 8 West Ventures, LLC**, verified existing company **8 West IT**. Re-read live host,
portal SHA, Gateway image, immutable UUID/mapping and pending jobs immediately before action.
This infrastructure approval does not include an endpoint installation.

1. Preserve protected Gateway/Milepost DB backups and current image/config/release receipts.
   Verify migrations 001–005 and the existing Milepost deployment ledger prerequisites.
   Build and verify `8west-security-gateway:a34bdb49cb4b72a51d6606027b941dbc5fd893ba` from that
   exact reviewed source before running its migration command.
2. Apply Gateway `006_customer_deployment.sql` with the protected migration identity and reviewed
   pinned image. LF SHA-256: `120470408be6c234e7124afa93db49d95a8096783ca4e24211485e85e2ed50fd`.
   It adds isolated package-cache and request-digest tables. Verify checksum history, repeat
   migration, schema health and retained legacy rows.
3. Apply Milepost `bitdefender_customer_deployments` through the protected workflow, exact target
   SHA and synced/hash-checked tooling. Artifact: `2026-09-14_bitdefender_customer_deployments.sql`,
   1,410 bytes; full SHA-256 `e871c6fabc05a4e89a17042b9cd9d49f9f6745ede1243ae1fe70826d6cfe43b0`;
   executable SHA-256 `4053881a871cfc3d39ad3ced45417b44fdc7cde27e6940970b245f1de3216794`.
   Require exact S0 pre-state and empty S2 post-state. An empty-table retry requires the matching
   protected receipt; a populated-table retry stops for review and preserves all rows.
4. Recreate only `8west-security-gateway` with that verified image and the existing protected environment.
   Keep existing tenant/partner allowlists and HMAC identities. No credential expansion is planned;
   any newly discovered permission need requires a separate decision.
5. Verify signed-in package/module and computer review displays, legacy cache isolation and the
   existing five-minute worker. Stop before installation confirmation. A later endpoint approval
   must name the exact computer, package fingerprint/modules, removal behavior and verification plan.

Rollback restores the previous pinned Gateway image and protected portal release/config; disable
customer deployment gates if containment is needed. Retain additive tables and historical receipts.
A DB restore would discard later history and needs separate authorization. No rollback uninstalls
BEST; any future endpoint uninstall requires its own explicit approval.
