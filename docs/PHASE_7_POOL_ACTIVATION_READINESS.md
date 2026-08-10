# Phase 7 / T-PA — pool activation readiness

**Status: non-activating engineering slice. Production remains `tenancy.mode = 'single'`. First-client
onboarding is NO-GO until the blockers in §2 are closed.** This document does not authorize or perform
production access, a config change, tenant creation, agent installation, client rollout, or deployment.

The existing T-0 through T-7 code and T-SR remediation have been deployed, but pool mode has never
been activated in production. Activation is two separate releases:

1. **Stage A — house-only pool activation:** flip while exactly one tenant and one ownership domain
   exist, then prove the existing 8 West paths in pool mode. A config rollback to `single` is allowed
   only inside this one-tenant stage.
2. **Stage B — first-client onboarding:** create and admit the specifically approved second tenant
   only after Stage A is accepted. From the moment its one-shot admission gate is opened, rollback to
   `single` is forbidden; recovery must remain fail-closed in `pool`.

That boundary is load-bearing. In single mode, device/service resolution deliberately treats the
world as tenant 1. Returning to it after tenant-2 data exists can collapse ownership. The runtime
`tenant_mode()` assertion now refuses `single` whenever the registry is not exactly the active
`id=1 / slug=8west` house row, so an unsafe rollback becomes an explicit outage rather than quiet
cross-tenant routing.

## 1. Permanent boundaries

- The protected portal deploy never writes `portal/config/config.php`. Keep that invariant. There is
  no config-flip helper in this slice.
- The only valid explicit mode strings are exact `single` and `pool`. A malformed explicit value
  raises `TenantModeInvalid`; a mode/registry mismatch raises `TenantModeSchemaMismatch`. Both log
  fixed markers without config, DB, tenant, or customer values.
- The CLI-only `portal/cron/tenancy_pool_preflight.php` is read-only. It accepts only
  `--stage=house-only` with an exact expected mode, or mode-independent
  `--stage=rollback-eligibility` with no `--expect-mode`. It emits bounded booleans/counts—never
  config, tokens, keys, row values, names, arbitrary SQL, or credentials.
- A destructive/cross-tenant drill runs only against the disposable T-SR snapshot. The current
  nine-defect runner refuses a non-loopback portal URL.
- No customer/business-owner account is created in Milepost. Mission Control's existing read-only
  database connection, grants, credentials, field meanings, and integration path remain unchanged.
- Authenticode rollout approval is client-by-client. Approval for one client grants nothing for
  another client and is not pool-activation approval.
- **Tenant creation is prohibited throughout Stage A.** No second tenant, client, user, enrollment
  key, device, or other non-house ownership row may be created until Stage A has an accepted receipt
  and Stage B is separately approved. This is mechanically enforced by the independent
  `tenancy.admission` gate: exact boolean `enabled=false` and an empty `approved_slug` throughout
  Stage A. Pool mode alone cannot create a tenant.

## 2. Stage-B blockers — first-client onboarding is NO-GO

### 2.1 Founder lifecycle ruling is not implemented

T-0 §10.3 rules that suspension/closure reassigns endpoints to a reserved 8 West house client while
preserving their original tenant/client provenance. T-2 created `origin_tenant_id`,
`origin_client_id`, `origin_client_name`, and `reclaimed_at` for that path. T-6 instead implemented
close-with-RESTRICT and has no reserved house-client/reclaim workflow, so no workflow writes those
provenance fields. The activation preflight now reads them only to prove no non-house reclaim history.

Before Stage B, Frankie must choose one and record it explicitly:

- implement the founder-approved house-client reclaim workflow, including the reserved client; or
- supersede that ruling with the current RESTRICT lifecycle semantics.

This runbook does not infer or silently rewrite the founder decision.

### 2.2 Per-tenant cron error isolation remains open

Several tenant loops still sit inside one outer catch, so a tenant-local persistent fault can starve
later tenants. It fails closed for isolation but is an availability defect. Fix and execute-test all
canonical tenant loops before Stage B; do not accept “the first tenant passed” as proof the second is
being serviced.

## 3. GO gates before any Stage-A config change

Every item is mandatory. Missing, stale, inferred, source-only, or workflow-label-only evidence is
NO-GO.

### 3.1 Repository, deploy, and lock identity

- [ ] Clean reviewed `main`; local/remote tips agree; exact application SHA has green `ci-gate`.
- [ ] The exact deployable SHA is installed through the protected path and execution-tested. A
      documentation-only commit after it is identified rather than treated as application drift.
- [ ] The deploy receiver containing the config-snapshot-under-lock fix is installed before any
      config release. Audit/adopt/deploy all hash config only after acquiring `MP_LOCK_FILE`.
- [ ] The exact server-side `MP_LOCK_FILE`, application root, real config path, PHP binary,
      `MP_RELOAD_CMD`, owner/group/mode, and rollback target are re-verified on the named host.
- [ ] No deploy/migration/config operation is active. Stage A will acquire that same lock and hold an
      ownership token through flip, reload, acceptance, or rollback.

### 3.2 Schema and house-only data invariants

- [ ] Execute the existing T-2 and T-6 appliers' read-only `introspect` commands. A migration `audit`
      that only validates a plan and does not connect to MySQL is not schema proof.
- [ ] Run the deployed preflight before taking the lock:

      ```text
      php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=single
      ```

      It must exit 0 with every check true: the independent tenant-admission gate is disabled;
      exactly one active `1/8west` registry row; all directly stamped ownership is house-only; no
      agent/client mismatch; no non-archived client-less agent; no non-house origin/reclaim history;
      every active enrollment key resolves through a house client to the active house tenant; no
      permanent `tenant_create` admission marker (`tenant_admission_events=0`); and the complete
      safety recheck is stable.
- [ ] Every current T-SR permanent regression passes in the freshly rebuilt disposable environment:
      `PHASE_7_TSR_DRILL_PROBES_CURRENT.sh`, the source-connection guard, and the MySQL red/green suite.
      This includes true F5 (forged push-deploy `client_id`), not the historical round-2 credential
      deletion probe that was labelled F5.
- [ ] The four accepted residual risks in T-SR §8 are acknowledged and have not materially changed.

### 3.3 House identity, service, RT, cron, and logs

- [ ] A fresh real 8 West ID house token is signature-verified and carries exact lowercase
      `8west:tenant=8west`; the matching Milepost registry row is active. Do not retain/print the
      token, signing secret, or credential material.
- [ ] House technicians resolve to exactly tenant 1. Unknown/missing/inactive/mismatched claims
      refuse. No second-tenant identity, row, client, user, key, or device exists during Stage A.
- [ ] The current RT backend passes query-aware signature checks and right/wrong-tenant presence
      asymmetry. Generic `/healthz` or connection count is not tenant-routing proof.
- [ ] Every canonical cron driver has a recent clean tick. Application/cron logs contain no
      unexplained `MP_TENANCY_*`, PHP fatal, undefined-function, starvation, or RT-signature errors
      across the agreed window.

## 4. Stage A — owner-operated house-only pool activation

This is a sequence contract, not shell copy/paste. Exact commands are written only after the host,
paths, permissions, reload command, and lock implementation are re-verified. Frankie separately
approves execution.

1. Record the named environment, deployed portal SHA, RT identity, current runtime mode, approver,
   exact lock path, and UTC start.
2. Acquire the deployment lock using the same ownership-token mechanism as `remote_apply.sh`. Do not
   proceed on a visual “no workflow running” check.
3. While holding the lock, rerun the house-only preflight:

   ```text
   php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=single
   ```

   Any changed count/check releases the lock without touching config and records NO-GO.
4. Create a recoverable, permission-preserving config backup outside the application root. Record
   its SHA-256 and mode without displaying its path secrets or content.
5. Prepare a same-directory staged config changing only exact `tenancy.mode` from `single` to `pool`.
   Syntax-check it and perform a secret-safe structural comparison proving no other key/value changed.
   In particular, `tenancy.admission.enabled` remains exact `false` and `approved_slug` remains empty.
6. Atomically replace config, preserving verified owner/group/mode. Immediately run the pinned
   `MP_RELOAD_CMD` so Apache/mod_php cannot serve a process-cached config.
7. Still holding the lock, run the deployed preflight:

   ```text
   php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=pool
   ```

   It must exit 0 and retain the exact same house-only counts.
8. Verify house login, sentinel-safe counts, foreign-id 404/empty behavior, existing house-agent
   heartbeat, matching/missing/wrong service claims, signed service write routing, RT presence, and
   every canonical cron driver. **Tenant creation remains prohibited throughout Stage A**; do not
   create a second tenant or send a remote action for proof.
9. Recheck logs/runtime mode/file permissions. Immediately before recording the Stage-A receipt,
   rerun the exact house-only pool preflight from step 7. It must still exit 0 with the same counts.
10. Without releasing the lock or allowing any intervening tenant/config/data mutation, record a
    credential-free Stage-A receipt, then release the lock. A failed check executes §5 while the same
    lock is retained.

## 5. Stage-A rollback contract (`pool` → `single`)

Rollback to `single` is legal only when the locked house-only preflight still proves:

- the independent tenant-admission gate is disabled and has never been opened;
- exactly one registry row, the active `1/8west` house anchor;
- every non-NULL tenant stamp equals 1;
- no agent/client mismatch or non-archived client-less agent;
- no agent carries non-house origin/reclaim history;
- every active key resolves to the active house tenant;
- no durable `tenant_create` admission marker exists (`tenant_admission_events=0`); and
- the complete post-snapshot safety recheck is stable.

This rollback contract belongs only to Stage A, where admission stayed disabled for the entire
window. Once an operator opens the Stage-B admission gate, a PHP worker may already have loaded that
authorization; disabling config and reloading cannot prove no in-flight request remains. From that
moment onward, `pool` → `single` is forbidden even if no new row is yet visible. Recover fail-closed
in `pool` or restore a known pool-safe application/config instead.

If that proof is unavailable or false, do not restore `single`; use the Stage-B fail-closed recovery
contract instead. The runtime mode/schema assertion is a final backstop, not permission to skip the
preflight.

Rollback sequence, while retaining or reacquiring the same lock:

1. Confirm this is still the never-opened Stage-A admission window. If the admission gate was ever
   opened, stop and use Stage-B fail-closed recovery. Then run the mode-independent
   rollback-eligibility proof while holding the lock:

   ```text
   php cron/tenancy_pool_preflight.php --stage=rollback-eligibility
   ```

   Do not pass `--expect-mode`. Abort rollback unless it exits 0 and proves the complete house-only
   invariant above.
2. Atomically restore the exact permission-preserving config backup and verify its SHA-256.
3. Run the pinned `MP_RELOAD_CMD` after restoration.
4. Run the live house-only preflight with
   `--stage=house-only --expect-mode=single`; it must exit 0.
5. Verify house login, heartbeat/polling, RT, cron, logs, config owner/group/mode, and runtime mode.
6. Record a credential-free rollback receipt, release the lock, and stop. Retry requires a new
   diagnosis and explicit approval; it is never an automatic second flip.

## 6. Stage B — first-client onboarding (blocked)

Stage B starts only after an accepted Stage-A receipt and both §2 blockers are closed. It is its own
founder-approved release:

- Frankie names one client. Its live 8 West ID token is signature-verified. In a separately locked
  config release, set `tenancy.admission.enabled` to exact boolean `true` and `approved_slug` to that
  one exact lowercase claim slug while mode remains `pool`; reload PHP, create only that registry
  row, then immediately disable/empty the gate and reload again. No wildcard or multi-client window
  exists. The tenant insert and permanent `tenant_create` marker commit in one transaction.
- The approved client's technicians, client rows, enrollment key, signed installer, service claim,
  first agent, RT presence, cron work, and sentinel-safe isolation are verified independently.
- The Authenticode evidence applies only to that named client. No fleet-wide rollout follows.
- From the moment the admission gate is opened, **never set mode to `single`**. On failure, keep `pool`,
  fail the new tenant offline/closed according to the resolved lifecycle contract, or restore a known
  pool-safe application SHA/config while preserving ownership. Do not delete, recycle, broadly
  rewrite, or relabel tenant-owned rows during diagnosis.

## 7. Accepted risks — acknowledged, not fixed

These are the T-SR §8 design debts carried into every Stage-A/Stage-B receipt:

1. Shared built-in `tool_actions`: a tenant-admin toggle affects the shared built-in row.
2. NULL-tenant script import: update semantics can report success without creating a tenant-owned
   copy; copy-on-import is the intended fix.
3. Untenanted RT SQLite cache: RT-host compromise has a larger cross-tenant blast radius.
4. One Safeharbor endpoint/secret: internal payload lineage is tenant-stamped, but receiver routing
   has no explicit tenant field.

Accepted risk is not permanent exemption. Re-evaluate before scaling beyond the first bounded client.

## 8. Receipt minimums

```text
Stage: A-HOUSE-ONLY / A-ROLLBACK / B-FIRST-CLIENT
Environment + UTC start/end:
Portal deployed SHA + RT identity:
Approval reference:
Deploy/config lock path + ownership token verified: PASS/FAIL
Pre-change runtime mode + house-only preflight: PASS/FAIL
Tenant admission disabled + never previously opened (Stage A/rollback): PASS/FAIL/N-A
Config backup SHA-256 + exact mode (no content/path secrets):
Config-only structural diff: PASS/FAIL
PHP reload after change/restoration: PASS/FAIL
Post-change runtime mode + house-only preflight: PASS/FAIL
Final locked house-only pool preflight immediately before Stage-A receipt: PASS/FAIL/N-A
Mode-independent rollback eligibility (`--stage=rollback-eligibility`, no expect-mode): PASS/FAIL/N-A
House-only counts: tenant/foreign owners/lineage/client-less/reclaim/key/admission-marker + stable recheck:
House login/service/RT/cron/log acceptance: PASS/FAIL
First client identity/agent/isolation (Stage B only): PASS/FAIL/N-A
Lifecycle ruling + cron-isolation blockers closed (Stage B only): PASS/FAIL/N-A
Accepted-risk acknowledgement: PASS/FAIL
Verdict: GO / ROLLED BACK / NO-GO
```

## 9. Explicitly outside this slice

- accessing production or changing its config;
- deploying this branch or installing server-side tooling;
- creating a real second tenant, user, client, enrollment key, or device;
- choosing the reclaim-versus-RESTRICT founder policy;
- fixing per-tenant cron starvation or the four accepted architectural risks;
- billing, entitlements, subscription/payment work;
- installing an agent on a client endpoint;
- changing Mission Control's read-only integration; or
- claiming green CI, a deployed SHA, this runbook, or a generic login/health response means pool is live.
