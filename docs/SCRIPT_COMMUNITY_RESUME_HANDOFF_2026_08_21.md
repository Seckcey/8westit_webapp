# Script Community and Self-Healing v2 — Resume Handoff

> **Superseded operationally on 2026-08-22:** the dark restart point below was completed. Both active tenants
> now have all 47 Built-in scripts and six approved/enabled v2 rules; Community publish/import/upgrade gates
> are live. See the
> [`production activation record`](deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md).

**Checkpoint date:** 2026-08-21

**Merged feature baseline:** `2470415280e8eda2638d62c5a9ad17ca2d7fe36a`

**Latest merged source slice:** [PR #384](https://github.com/Seckcey/8westit_webapp/pull/384), merged as
`2470415280e8eda2638d62c5a9ad17ca2d7fe36a` (confirmed private-copy upgrade)

**Database foundation:** applied in four protected, database-only production runs; exact evidence is in
[`deployment/SELF_HEALING_SCRIPT_LIBRARY_DB_FOUNDATION_2026_08_21.md`](deployment/SELF_HEALING_SCRIPT_LIBRARY_DB_FOUNDATION_2026_08_21.md).

**Operational state at this historical checkpoint:** database foundation live and empty; dark feature
application deployed at `17b8fadf7eb1f468b7e9760aa32a488c36686b3e`; activation had not started

This is the canonical restart point for the larger approved script library, tenant-to-tenant script
sharing, and the remaining Self-Healing v2 rollout. It records what reached GitHub, what is deliberately
still off, and the next bounded slice. It is not a production release authorization.

## Merged GitHub source chain

| PR | Capability |
| --- | --- |
| [#371](https://github.com/Seckcey/8westit_webapp/pull/371) | Tenant-bound Mine publisher-history read model |
| [#372](https://github.com/Seckcey/8westit_webapp/pull/372) | Server-held, single-use review-intent tokens |
| [#373](https://github.com/Seckcey/8westit_webapp/pull/373) | Protected Mine publisher-history index path |
| [#375](https://github.com/Seckcey/8westit_webapp/pull/375) | Admin-only, read-only Mine / Community / Built-in hub |
| [#376](https://github.com/Seckcey/8westit_webapp/pull/376) | Default-off, import-only private-copy action |
| [#380](https://github.com/Seckcey/8westit_webapp/pull/380) | Default-off reviewed publish plus always-available owner withdrawal |
| [#384](https://github.com/Seckcey/8westit_webapp/pull/384) | Default-off confirmed upgrade of an unchanged same-lineage private copy |

PR #376 completed the source chain at `f23ddb01aa60cf651915f733a223a970bc5c707d`. Its
[GitHub Actions run](https://github.com/Seckcey/8westit_webapp/actions/runs/32547299488) completed
successfully, including the required `ci-gate`. A clean LF checkout also completed the full Node repository
suite: 1,307 tests total, 1,029 passed, 278 skipped, and 0 failed.

PR #380 extended that chain at `963a3d27253223f02a2c5a8c815e0a681970399a`. Its
[GitHub Actions run](https://github.com/Seckcey/8westit_webapp/actions/runs/32550974190) completed successfully,
including the required `ci-gate`, full repository guards, two-tenant MySQL proof, and Windows installer and
agent checks.

PR #384 completed the application source chain at `2470415280e8eda2638d62c5a9ad17ca2d7fe36a`. Its
[PR run](https://github.com/Seckcey/8westit_webapp/actions/runs/32553360339) and
[post-merge `main` run](https://github.com/Seckcey/8westit_webapp/actions/runs/32553653973) both completed
successfully, including the required `ci-gate`, repository guards, and native two-tenant MySQL proof.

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
- Human-authored scripts can declare Low, Medium, or High risk. The declaration is version-bound, changing it
  makes the old approval stale, and a human editor cannot lower mandatory review on an AI-created script.
- A separate admin-only, GET-only share review displays one exact tenant-owned body, declared risk, derived
  risk signals, and current approval evidence. Only an exact approved, human-authored, non-imported version
  may receive a single-use publish intent.
- The publish POST action is source-reachable only behind literal boolean
  `script_community.publish_enabled=true`, which ships default off. It freezes the reviewed version through
  the closed transactional store and cannot approve, schedule, automate, dispatch, or execute it.
- An active owned Mine detail can issue a single-use withdrawal intent even when publish/import gates are off.
  The POST action accepts one finite reason code, preserves the full publication identity, and appends the
  terminal withdrawal through the closed store. It never changes an existing tenant copy.
- Native same-session race proofs show that publish and withdrawal each burn one reviewed intent durably
  before the database/store boundary, so two replays can produce only one matching store call.
- Confirmed upgrade now has a separate GET review that shows the complete current local body beside the target
  frozen body, binds the exact local fingerprint and target revision in one single-use reviewed intent, and
  requires an explicit replacement confirmation behind independent default-off `upgrade_enabled`.
- The locked upgrade replaces only an unchanged private copy with a newer active publication from the same
  publisher/source lineage. It increments the local version so old approvals become stale and cannot approve,
  schedule, automate, dispatch, or run the replacement.
- Native same-session race proof now includes confirmed upgrade, so two replays can reach only one matching
  replacement store call after the durable token burn.

## What remains off

- The four migrations, exact server-side tools, and dark portal source are live. The database foundation is
  still empty and inert.
- The community publish, import, and upgrade release gates have not been enabled in production.
- No production community publication, withdrawal, import, or confirmed upgrade has occurred.
- Publish, withdrawal, import, and confirmed-upgrade controllers are deployed but unreachable for normal use
  while their independent release gates remain off. Owner withdrawal still requires an owned live publication;
  none exists.
- No Self-Healing v2 policy, named-device canary, client rollout, or fleet-wide rollout has been authorized.

## Completed bounded implementation slice

Confirmed upgrade was implemented on its isolated `codex/` branch and merged through PR #384. An upgrade replaces an existing
private tenant copy with a newer frozen publication from the same publisher/source lineage; it must never be
an unattended update.

The slice must preserve these boundaries:

- Upgrade only an unchanged local private copy with exact current local fingerprint evidence.
- Require a newer active publication from the same publisher and original source lineage.
- Show the complete current local body and target frozen body plus risk/provenance differences before action.
- Require a server-held, single-use reviewed intent and an explicit replacement confirmation. Tenant, actor,
  local script, publication, fingerprints, and revisions must come from authenticated server state, not browser fields.
- Burn the intent durably before the storage mutation, and close the session write lock before database
  work, matching the proven import/publish/withdraw concurrency boundary.
- Increment the local script version so every previous approval becomes stale; never approve, schedule,
  automate, dispatch, or run the upgraded copy.
- Keep publish/import gates and owner withdrawal independent of the upgrade gate and workflow.

All local, CI, same-session replay, exact-store-call, and real-MySQL proofs passed. All three
sharing/replacement gates remain off pending a later, separately reviewed activation decision.

## Completed database order and next release boundary

The database order completed successfully as four separate protected runs:

1. Self-Healing v2 storage — run `32554087421`
2. Built-in catalog provenance — run `32554130808`
3. Community foundation — run `32554169787`
4. Mine publisher-history index — run `32554210713`

All four verified receipts now exist. The divergent live installer/RustDesk branch was reconciled by range and
tree evidence, not merged: all eight changes have reviewed mainline counterparts, and the only changed deployed
overlap (`api/jobs.php`) adds v2 claim/result safety. PR #387 then merged the remaining installer release fix;
exact-main CI `32556047632`, pre-deploy audit `32556411324`, protected deploy `32556446765`, and post-audit
`32556536097` passed. The application is now dark-deployed with all new gates still off. Self-Healing v2 next
requires a separately authorized named Windows house-device canary, fresh recovery and failure evidence, and a
soak period before any named-client expansion. Tenant sharing still requires a named-tenant acceptance test and
separate gate decisions.
