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
2. Apply Gateway `006_customer_deployment.sql` with the protected migration identity and reviewed
   pinned image. LF SHA-256: `120470408be6c234e7124afa93db49d95a8096783ca4e24211485e85e2ed50fd`.
   It adds isolated package-cache and request-digest tables. Verify checksum history, repeat
   migration, schema health and retained legacy rows.
3. Apply Milepost `bitdefender_customer_deployments` through the protected workflow, exact target
   SHA and synced/hash-checked tooling. Artifact: `2026-09-14_bitdefender_customer_deployments.sql`,
   1,410 bytes; full SHA-256 `e871c6fabc05a4e89a17042b9cd9d49f9f6745ede1243ae1fe70826d6cfe43b0`;
   executable SHA-256 `4053881a871cfc3d39ad3ced45417b44fdc7cde27e6940970b245f1de3216794`.
   Require exact S0 pre-state and empty S2 post-state. Repeats require protected receipt validation.
4. Recreate only `8west-security-gateway` with the reviewed image and existing protected environment.
   Keep existing tenant/partner allowlists and HMAC identities. No credential expansion is planned;
   any newly discovered permission need requires a separate decision.
5. Verify signed-in package/module and computer review displays, legacy cache isolation and the
   existing five-minute worker. Stop before installation confirmation. A later endpoint approval
   must name the exact computer, package fingerprint/modules, removal behavior and verification plan.

Rollback restores the previous pinned Gateway image and protected portal release/config; disable
customer deployment gates if containment is needed. Retain additive tables and historical receipts.
A DB restore would discard later history and needs separate authorization. No rollback uninstalls
BEST; any future endpoint uninstall requires its own explicit approval.
