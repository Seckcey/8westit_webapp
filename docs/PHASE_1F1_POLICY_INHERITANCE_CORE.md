# Phase 1F.1 — Policy Hierarchy and Inheritance Core

**Scope:** original roadmap capability 1.2 (Client → Site → Group → Device with generic policy
inheritance). This sprint completes the **shared inheritance core** — the one mechanism later reused by
monitoring, patching, automation, security, and broader-device coverage. It changes **no production
behavior**, applies **no migration**, activates **nothing**, and leaves capability 1.2 honestly
**PARTIAL** (what remains is listed at the end).

## What existed before this sprint (verified, not rebuilt)

- **Schema — complete for the hierarchy, since `2026-06-30_phase1_realtime.sql`:** `sites`
  (client-scoped, `fk_sites_client`), `device_groups` (client- and optionally site-scoped, self-nesting
  `parent_id` without FK), `agents.client_id/site_id/group_id` (nullable FKs) + `agents.policy_etag`,
  `policies.doc_json`, and `policy_assignments` with `scope_type ENUM('global','client','site','group',
  'device')`, `priority`, `is_enabled`. **No new migration is needed — adding one would duplicate the
  model**, which is why this sprint ships none.
- **Resolver:** `lib/policy.php` merged enabled assignments in chain order with a defaults floor,
  deny-union, per-scope priority, and an etag that excludes server-only keys. The walk was embedded in
  the DB-coupled `effective_policy_for_agent()` — correct, but untestable hermetically, not reusable,
  and its semantics were undocumented.
- **Consumers:** `api/svc/agent_policy.php` (service-signed; strips `thresholds`/`patch_settings` from
  the agent payload), `api/svc/verify_agent.php` (etag), `lib/alerts.php` (`thresholds`),
  `lib/patch.php` (`patch_settings`), the realtime backend (etag as refetch signal).
- **Writers:** only the Alerts UI (`thresholds` key) and Updates UI (`patch_settings` key). The
  agent-operational keys have **no** writer.
- **Tests:** none — the payload/etag/stripping contract was entirely unprotected.

## What Phase 1F.1 delivered

1. **One pure, reusable resolver core** in `lib/policy.php` (no DB, fully deterministic):
   - `policy_scope_chain($chain)` — ordered scopes from the device's own row; NULL slots skipped.
   - `policy_resolve($scopes, $assignmentsByScope, $defaults?)` — the merge walk, extracted verbatim.
   - `policy_resolve_with_provenance(...)` — same walk plus per-value source tracking, computed by
     diffing effective state before/after each scope so it can never disagree with the real result.
   - `policy_load_assignments()` — the single DB read, shared by the wrapper and the preview
     (returns `null` on a pre-migration DB; callers fall back to defaults, as before).
   - `effective_policy_for_agent()` is now a thin wrapper: same SQL, same fallbacks, same results,
     same etag. `alerts.php`, `patch.php`, and both `api/svc` endpoints required **zero changes**.

2. **Documented deterministic semantics** (recorded in `lib/policy.php` and enforced by tests —
   reconciled with production behavior, none changed):

   | Rule | Behavior |
   |---|---|
   | Precedence | device > group > site > client > platform defaults |
   | Missing key | **inherit** — a scope that omits a key leaves the inherited value |
   | Explicit `null` | **override-to-null** — null is a value, never "inherit" |
   | Objects (assoc) | deep-merge key-by-key (partial nested overrides work) |
   | Lists / scalars | replaced wholesale by the later scope |
   | `deny` | fail-closed set-UNION; a descendant can never remove an inherited deny |
   | Same scope, many assignments | ascending `priority` — higher number wins |
   | Missing/invalid ancestor | NULL chain slot contributes nothing; resolution continues |
   | Cross-client | structurally impossible — the scope list is built only from the device's own FK columns |
   | Fingerprint | `p-` + 10 hex of sha256 over the effective doc **minus** `thresholds`/`patch_settings`; canonicalization deliberately unchanged (changing it would rotate every stored `agents.policy_etag` and force a fleet-wide refetch) |
   | Server-only | `thresholds` + `patch_settings` never reach the agent payload and never affect the etag |

3. **Admin-only, read-only effective-policy preview** — `portal/public/policy_preview.php`:
   final effective policy per value, which scope decided it (with client/site/group names),
   inherited vs overridden, `deny` contributor list, server-only keys labeled. GET-only; no forms, no
   JS, no writes; it cannot edit, activate, execute, enqueue, or deploy anything.

4. **Tests where there were none:**
   - `portal/tests/policy_test.php` — 30 hermetic, DB-free behavioural checks covering every required
     scenario (defaults-only; client/site/group/device inheritance and overrides; device without a
     group; nested partial overrides; missing/invalid ancestors; explicit-null semantics; deny union;
     per-scope priority; fingerprint stability + server-only exclusion + **frozen canonical defaults
     etag `p-88a19cd435`** as a fleet-refetch tripwire; cross-scope isolation; provenance correctness).
   - `tests/repo/phase1f1_policy_core.test.js` — repository guard running the PHP suite in CI and
     pinning: the pure core exists and the wrapper routes through it; the agent payload strips
     server-only keys; the etag excludes them; the chain reads only the device's own row; the preview
     stays admin-only/GET-only/read-only.

## Explicitly out of scope (why 1.2 stays PARTIAL)

- **Authoring/management UI** for policies, assignments, sites, and groups (creating a group,
  assigning a policy to it, editing agent-operational keys). Only `thresholds`/`patch_settings` have
  writers today. This is deliberate: a write surface is a separate, reviewable sprint.
- **`device_groups.parent_id` nesting** — the schema allows nested groups; the resolver (before and
  after this sprint) resolves a single group rung. Defining nested-group precedence is future work.
- **Broad reuse by later phases** — capabilities 2.2 (escalation chains, maintenance-window
  inheritance) and 4.2 (automation policy scopes) should consume this core when built; they do not yet.
- **Migration application status** — nothing here needs a new migration, and this sprint neither
  applies nor verifies any migration on production (out of scope by instruction).
