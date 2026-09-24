# Customer enrollment evidence, monitoring inputs and repair coverage

Status: implementation and isolated verification; not deployed or activated.

This slice belongs entirely to Milepost. An MSP is a tenant; its clients are
customers; each customer's computers are endpoints. Existing enrolled computers
remain the starting point. This does not create an MSP signup workflow.

## Coordination and release order

The implementation started from `a779c8e` in the isolated branch
`codex/milepost-customer-operations-20260924`. The primary checkout's deleted
probe test and untracked research were left untouched and excluded from this PR.
Windows refuses restoration of that existing probe test, so the editing worktree
excludes only `portal/tests/westy_probe_policy_test.php` through sparse checkout.
The file remains in Git and the complete Linux test archives.

The active device-agent task owns the native agent expansion, shared capability,
job, telemetry and agent pages, protected migrations and release tooling. Its
integrated release `951983db7d392d3f54dc587b6553aa9da2adfd56` is now deployed and
audited. This branch has been rebased on it, with the enrollment, monitoring,
repair and browser checks rerun successfully against that shared code. Its
documentation closeout merged as `c1f66d2` (PR #534), and this branch has also
been rebased on that record. The native task released its merge/deploy hold;
production remains at `951983d` until this slice's protected release succeeds.
The active suite assessment task is working in Coastmark only and reported no
Milepost overlap. No changes to other repositories are included here.

## Delivered behavior

### Enrollment evidence

`api/enroll.php` records a non-secret enrollment receipt in the existing audit
ledger, in the same transaction as the agent identity, key-use count and enrollment
audit. It contains key-row and customer IDs, never a key, token, installer URL or
credential. A different customer's setup key cannot reattach an already assigned
computer, including within the same MSP. Moving a computer remains an explicit
operator operation and is subject to the existing native-history restrictions.

The Add a computer page lists up to 50 current receipts for that exact setup link.
It rechecks current tenant/customer ownership and excludes archived devices and
superseded enrollment generations. Enrollment initializes `last_seen_at`, so that
initial timestamp is deliberately insufficient: a later heartbeat is required.
Fresh post-enrollment inventory is separately required for Connected and reporting.
Overdue contact and missing inventory have distinct states and next steps.

These are retained audit receipts, not a new permanent installation ledger. Old
installations without receipts remain visible in the customer computer list;
their link of origin is not guessed. Receipt visibility follows audit retention.
Downloads and installation failures before first contact still have only the local
installer result log. Remote access and protection readiness remain separate.
The Mac/Linux installer descriptions reflect the released native operations and
explain the first local upgrade and separate scope, local policy and permissions.

### Customer monitoring

An administrator can open Customer monitoring setup from a customer's computer
page. The form authors customer-level Windows service lists, CPU/memory/disk
warning and critical thresholds, and antivirus posture monitoring into the
existing policy tables. It uses the existing create/assignment writers, policy
resolver and endpoint etag refresh. No new telemetry transport or database
migration is needed.

Saving rechecks the active tenant, active administrator and customer under the
tenant lock. A revision digest prevents stale form overwrites. A policy that was
disabled or reassigned in Policies cannot be silently enabled or edited as if it
were still customer-only. Only form-owned fields change; unrelated settings and
exact-instance threshold overrides survive. Blank thresholds inherit; an explicit
empty service list watches no services at this customer level.

The coverage table shows current check-in, inventory and alert-evaluation times,
including missing/stale states, plus effective per-device service lists using the
same inheritance resolver. A recent alert evaluation does not prove every watched
service is healthy. Site/group/device policies and exact-instance thresholds can
override customer-level inputs; the page says so explicitly.

Existing scoped network-credential/target tests, maintenance windows, notification
delivery and advanced gateway dependencies are linked as remaining setup steps.
This slice does not collect new cross-app consent, alter contact propagation,
switch on network discovery, or configure customer credentials automatically.

### Repair coverage

Westy's deterministic recipe selection now understands:

| Symptom | Catalog recipe | Evidence cadence |
|---|---|---|
| `svc_running:Spooler` | `fix_restart_spooler` | At most 120 seconds between readings |
| `disk_pct:C:` | `maint_clear_temp` | At most 120 seconds between readings |
| `disk_free_gb:C:` | `maint_clear_temp` | At most 120 seconds between readings |
| Defender signature age | `sec_defender_update_sigs` | At most 31 minutes between readings, accommodating a 15-minute sensor |

The existing execution lease, current script/automation approvals, exact catalog
revision, tenant/customer/device scope, sponsor permissions, maintenance windows,
cooldowns, caps, takeover and claim-time revocation checks remain authoritative.
There is still one attempt per case and no automatic retry. The Spooler restart
restriction of 07:00–19:00 Pacific remains unchanged.

New recipes additionally require literal true flags under
`westy_repairs.recipes.maint_clear_temp` and
`westy_repairs.recipes.sec_defender_update_sigs`. Missing flags mean off. This code
does not write those flags, expand the existing pilot allowlists, import scripts,
create/enable automations, or record approval decisions.

Repair observation is tied to the original alert and execution generation, not
just any reading from the same computer. Success requires a successful recorded
job, the v2 healed outcome, a resolved original alert, fresh continuous readings
for the full catalog verification window, and no active same-rule alert. Missing,
impossible, stale and contradictory readings cannot certify recovery. Numeric
readings must clear the original incident threshold even if the monitoring policy
was subsequently relaxed. Defender age must also be at most seven days.
Recurrence is retained without granting another repair attempt.

The cleanup catalog body is intentionally narrower: only ordinary files older
than 24 hours directly inside `C:\Windows\Temp`, with literal paths and reparse
checks. It skips nested directories and all user profiles. Defender now requires
an active Defender service and propagates update errors. These changed catalog
revisions require explicit reimport and fresh exact approval; older imported
copies do not silently acquire permission under the new recipe contract.

Ticket resolution retains the existing Safeharbor evidence shape. No Safeharbor,
Coastmark, billing, customer messaging or other repository changes were made.

## Verification

All database records, jobs, devices and repair outcomes below were synthetic;
none of these tests dispatched a repair to a real customer computer.

- 47 setup/receipt checks: current generation, customer ownership, archived/foreign
  exclusion, wrong-customer refusal, fresh heartbeat/inventory and stale states.
- 15 actual enrollment endpoint checks against MySQL using real bootstrap, identity
  locks and audit writes: new/existing/unassigned devices, same-MSP wrong-customer
  refusal, foreign-MSP refusal and receipt-failure rollback of credentials/key uses.
- 15 pure monitoring checks and 15 real MySQL writer/isolation checks.
- 37 recipe/evidence checks and 115 real MySQL repair checks, including dispatch,
  opt-out before claim and verified closure for all three newly supported symptoms.
  The repair fixture imports the real alert-table definitions and sends new recipe
  samples through the production alert evaluator.
- Existing policy (46), catalog (114), two-tenant database and self-healing runtime
  (20) regression suites.
- Executed Windows cleanup fixture: old literal-name file removed; new files,
  nested files and junction targets retained; linked cleanup root refused.
  The same fixture also passed under Windows PowerShell, the agent's shell.

CI now runs the pure checks in its PHP job, the enrollment/monitoring database
checks alongside the existing repair suite, and the browser fixture in its pinned
Playwright job. The Windows job executes the actual catalog cleanup body without
requiring PHP on the Windows runner. Catalog edits select that Windows proof even
when no agent source changes. Existing PR/native-test scheduling is preserved.

Browser QA used Playwright because the Browser plugin/skill is not available.
The real `customer_monitoring.php` and `deploy.php` pages, real policy helpers and
actual assets ran with fixture authentication and SQLite at
`http://127.0.0.1:18984` inside an isolated Coastline container. Viewports were
1440×1000 and 390×1000. Page identity, meaningful content, no PHP/runtime errors,
save/persistence, validation error, refresh, foreign-customer 404 and technician
403 checks passed. A phone-width overflow was corrected with a bounded table
scroll area. Screenshots are saved outside the repository.

Commands:

```text
php portal/tests/computer_setup_test.php
php portal/tests/enrollment_customer_mysql_test.php
php portal/tests/customer_monitoring_test.php
php portal/tests/customer_monitoring_mysql_test.php
php portal/tests/repair_recipes_test.php
php portal/tests/repair_execution_mysql_test.php
pwsh -NoProfile -File portal/tests/system_temp_recipe_test.ps1
node portal/tests/customer_operations_browser_test.mjs
```

MySQL tests require the existing `MILEPOST_TEST_DB_*` isolated-database environment
and explicit `MILEPOST_TEST_DB_ALLOW_DROP=YES`. Container tests used only
`mp-customer-d2ed-*`, `/home/seckcey/milepost-customer-d2ed`, loopback port 43324,
and subnet `10.204.228.0/28`. Do not reuse another task's container or database.
Use `git -c core.autocrlf=false archive` when preparing the Linux test copy so
protected migration hashes match repository bytes.

## Remaining release and operational checks

1. Require green PR and exact-main CI on the coordinated head.
2. Finish release review and the coordinated Milepost portal release.
3. For broader repair activation, review/import the changed scripts, approve exact
   script/automation versions and select the named customer/device/symptom scope.
   Actual customer inputs and new repair activation are not inferred from code approval.
4. Verify the signed-in operator experience and real endpoint evidence. A synthetic
   healed result is not live customer repair acceptance.
