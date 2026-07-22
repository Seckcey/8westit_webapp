# Phase 2.3 slice 3 — Dependency-Aware Notification Suppression (DEFAULT-OFF)

**Status: implemented in code, 2026-07-19. DEFAULT-OFF — no `alert_dependency` policy key exists
anywhere until an admin authors one on the Policies page, and authoring one is an explicit,
audited admin action. Nothing is activated by this slice.**

Closes the "dependency-aware suppression" gap in original capability 2.3. When a site's
gateway/router goes down, every device behind it goes offline at once and each one pages — a
storm of notifications all describing **one** failure. This slice lets a policy name the gateway;
while that gateway is offline, the per-device notifications are **recorded as skipped instead of
sent**, and the gateway's own page — the one that explains the outage — always goes out.

## What suppression means — precisely

- **Alerts are NEVER suppressed.** Every alert still opens, escalates, and resolves exactly as
  before: the board stays truthful, MTTA/MTTR math is unchanged, automation-relevant state is
  unchanged. **Only outbound notifications** (email + webhook rows) are affected.
- **Nothing is silently dropped.** Suppressed deliveries are written to `alert_deliveries` with
  `status='skipped'` and the reason (`suppressed: dependency gateway agent#N is offline`) — an
  auditable record of every withheld notification.
- **The gateway itself always pages** (self-reference is ignored in the decision).
- **Single hop.** A gateway's own gateway is not followed — no chains, no cycles.
- **Reminders skip symmetrically** (Phase 2.2 chain): no reminder fires for a suppressed device;
  once the gateway recovers, an alert that is still open and unacked resumes reminding.
- Notifications skipped during an outage are **not retroactively sent** when the gateway
  recovers — the alerts remain visible on the board the whole time, which is the honest record.

## Authoring (`alert_dependency` policy key)

Authored on the admin Policies page (CSRF-checked, audited, strict allowlist —
`policy_validate_doc()`), inherited Client→Site→Group→Device like every policy key:

```json
{ "alert_dependency": { "gateway_device": 42 } }
```

- Strictly validated: exactly one subkey, positive integer device id; anything else refused whole.
- **Server-only:** stripped from the agent payload (`api/svc/agent_policy.php`) and excluded from
  the policy etag (`policy_agent_etag()`) in lockstep — the agent evaluates nothing from it, and
  authoring a gateway mapping never forces a fleet-wide policy refetch. Pinned in
  `tests/repo/phase1f1_policy_core.test.js` (renegotiated: the strip set is now
  `thresholds`, `patch_settings`, `alert_dependency`).

## The decision (pure, fail-closed toward DELIVERY)

`lib/alert_dependency.php` (pure) decides; `alert_dependency_suppression()` in `lib/alerts.php`
is the DB glue (per-request cached). **Every failure mode delivers normally** — a broken config
can only ever mean *too many* notifications, never *too few*:

| Condition | Result |
|---|---|
| No/malformed `alert_dependency` key | deliver |
| Gateway id = the device itself | deliver (the gateway always pages) |
| Gateway does not exist / is archived | deliver |
| Gateway has never checked in | deliver (a config mistake is not an outage) |
| Gateway in a **different client** (or either side unassigned) | deliver — cross-client isolation is enforced at resolution time, structurally, regardless of what a policy document claims |
| Gateway online | deliver |
| Any exception in the glue | deliver (`catch (Throwable)` → no suppression) |
| Same-client gateway currently offline | **suppress (record as skipped)** |

"Gateway offline" = an ACTIVE (open/acked) `offline` alert, **or** the gateway is already past its
own offline window (`alert_offline_rule()`) — so same-sweep ordering can't leak a page for a
device whose gateway went down in the same minute.

## Touch points

- `alert_enqueue()` gained an optional `$suppressReason` — the SAME rows, written `skipped` with
  the reason. Single enqueue seam preserved (the Phase 2.2 reminder-flow pins still hold).
- The five engine enqueue sites (threshold open/escalate/auto-resolve, offline open/resolve) and
  the Phase 2.3.2 baseline sweep consult `alert_dependency_reason()`; the reminder loop skips.
- `alert_insert`/`alert_resolve` deliberately carry **no** suppression parameter (guard-pinned):
  the alert lifecycle cannot be suppressed, only its notifications.

## What this slice does NOT do

- No schema change (the `skipped` status and `last_error` column already existed).
- No topology model/UI — the gateway is one policy integer; richer dependency modelling (chains,
  auto-discovery, per-service dependencies) remains open scope for capability 2.3.
- No retroactive delivery, no digest/summary notification (a possible future refinement).
- No agent involvement whatsoever.

## Evidence

- Pure lib: `portal/lib/alert_dependency.php`; hermetic suite
  `portal/tests/alert_dependency_test.php` (22 checks, run by the repo guard in CI).
- Guard: `tests/repo/phase2_3_dependency_suppression.test.js` (fail-toward-delivery pin, skipped-
  row recording, seam placement, authorable-but-server-only lockstep).
- Policy plumbing: `portal/lib/policy_admin.php` (validator case + authorable key),
  `portal/lib/policy.php` + `portal/public/api/svc/agent_policy.php` (server-only strips),
  `portal/tests/policy_admin_test.php` (10 new B4 checks).
