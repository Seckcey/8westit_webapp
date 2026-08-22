# Script Community and Self-Healing v2 — Resume Handoff

**Checkpoint date:** 2026-08-21

**Feature source baseline:** `f23ddb01aa60cf651915f733a223a970bc5c707d` (merged to `main`)

**Operational state:** merged source only; not deployed

This is the canonical restart point for the larger approved script library, tenant-to-tenant script
sharing, and the remaining Self-Healing v2 rollout. It records what reached GitHub, what is deliberately
still off, and the next bounded slice. It is not a production release authorization.

## Merged GitHub chain

| PR | Merged capability |
| --- | --- |
| [#371](https://github.com/Seckcey/8westit_webapp/pull/371) | Tenant-bound Mine publisher-history read model |
| [#372](https://github.com/Seckcey/8westit_webapp/pull/372) | Server-held, single-use review-intent tokens |
| [#373](https://github.com/Seckcey/8westit_webapp/pull/373) | Protected Mine publisher-history index path |
| [#375](https://github.com/Seckcey/8westit_webapp/pull/375) | Admin-only, read-only Mine / Community / Built-in hub |
| [#376](https://github.com/Seckcey/8westit_webapp/pull/376) | Default-off, import-only private-copy action |

PR #376 completed the source chain at `f23ddb01aa60cf651915f733a223a970bc5c707d`. Its
[GitHub Actions run](https://github.com/Seckcey/8westit_webapp/actions/runs/32547299488) completed
successfully, including the required `ci-gate`. A clean LF checkout also completed the full Node repository
suite: 1,307 tests total, 1,029 passed, 278 skipped, and 0 failed.

## What is now source-complete

- The code-defined built-in library contains 47 reviewed scripts, including five Windows-only Self-Healing
  v2 repair candidates.
- Self-Healing v2 measures fresh alert recovery and failure outcomes; a job status of `done` alone is never
  accepted as proof that an alert healed.
- Community storage contracts define immutable publication snapshots, append-only withdrawal, publisher
  attribution, private-copy import provenance, and confirmed forward-only upgrades.
- The admin-only library hub reads Built-in, Community, and tenant-owned Mine data without exposing one
  tenant's mutable private script to another tenant.
- The import action is source-reachable only behind the literal boolean
  `script_community.import_enabled=true`. It consumes a server-bound, single-use review token and creates a
  private tenant-owned copy. It does not approve, schedule, automate, dispatch, or execute the script.

## What is not live

- No Self-Healing v2, catalog-provenance, community-foundation, or Mine-index migration has been applied to
  production, and none has a successful live receipt.
- Production migration tools have not been synchronized for this chain; no portal bytes from these slices
  have been deployed.
- The community import release gate has not been enabled in production.
- No production community publication, withdrawal, import, or confirmed upgrade has occurred.
- Publish, withdraw, and confirmed-upgrade controllers remain unreachable.
- No Self-Healing v2 policy, named-device canary, client rollout, or fleet-wide rollout has been authorized.

## Next bounded implementation slice

Implement **publish and withdraw together** on a fresh `codex/` branch from the then-current `origin/main`.
Before editing, verify that `f23ddb01aa60cf651915f733a223a970bc5c707d` is an ancestor of that branch.
Publication creates cross-tenant visibility, so the same slice must include its immediate recall path.

The slice must preserve these boundaries:

- Publish only an exact current, tenant-owned human script whose exact version has a current approval.
- Freeze an immutable snapshot; never let a subscriber execute against the publisher's mutable row.
- Require a server-held, single-use reviewed intent. Tenant, actor, publication, script revision, and
  approval authority must come from authenticated server state, not browser fields.
- Burn the intent durably before the storage mutation, and close the session write lock before database
  work, matching the proven import concurrency boundary.
- Keep withdrawal available as an emergency recall even when new publishing is disabled.
- Withdrawal is append-only and stops future imports; it never edits or deletes existing tenant copies.
- Keep publishing and withdrawal separate from confirmed upgrade. Upgrade is the following slice and must
  require an explicit review and replacement confirmation.

Suggested restart prompt:

> Continue tenant script sharing from the latest `origin/main`, verifying that it contains feature baseline
> `f23ddb01aa60cf651915f733a223a970bc5c707d`. Begin the publish/withdraw slice on a new `codex/` branch. Do
> not deploy, apply migrations, or change production gates without separate approval.

## Later release order — separately authorized

Implementation completion is not deployment approval. A future release must first reconcile the exact
production host, checkout, accepted SHA, database shape, migration tools, configuration, cron inventory,
automation switches, approvals, and enabled rows. The current planned database order is four separate
database-only protected runs:

1. Self-Healing v2 storage
2. Built-in catalog provenance
3. Community foundation
4. Mine publisher-history index

Only after all four verified receipts may a separately authorized portal release re-verify the full chain
and stream code. Self-Healing v2 still requires a dark deployment, a separately authorized named Windows
house-device canary, fresh recovery and failure evidence, and a soak period before any named-client
expansion. Tenant sharing still requires its own production release and gate decisions.
