# Phase 1F.2 — Policy & Group Authoring (write surface over the 1F.1 core)

**Scope:** the authoring half of original capability 1.2. Phase 1F.1 delivered the shared
inheritance core (pure resolver, documented semantics, provenance, preview, tests); until this
sprint the agent-operational policy keys had **no writer at all** and groups could not be managed
from the product. This sprint adds exactly that write surface — nothing else. **No schema change**
(every table already exists), no migration, nothing applied to production, nothing activated.

## What it adds

1. **`portal/lib/policy_admin.php`** — write-side helpers, kept apart from the pure core:
   - `policy_validate_doc()` — a strict **allowlist** validator (pure, hermetically tested):
     `metrics_interval_s` (int 15–3600), `allow_remote` (bool), `allowed_tools` / `deny`
     (lists of `[a-z0-9_.-]{1,64}` names, deduped), `auto_approve_tiers` (`read`/`mutate` only),
     `max_blast_radius` (int 1–100). Unknown keys — **including `thresholds` and
     `patch_settings`, which keep their dedicated writers** (Alerts / Updates pages) — are
     refused whole, never silently dropped.
   - `policy_agents_for_scope()` / `policy_refresh_scope_etags()` — recompute + persist
     `agents.policy_etag` for every device a mutation touches, so the realtime backend and
     polling agents learn about the change (the etag is the change signal).

2. **`portal/public/policies.php`** — admin-only authoring page (nav: **Policies**), three
   sections:
   - **Groups** — create (client-scoped, optional site), rename, delete (members detach via the
     existing `SET NULL` FK; group-scoped assignments are removed; every member's etag refreshes),
     and per-computer membership (the select offers **only groups of the computer's own client**,
     and the server independently refuses a cross-client group).
   - **Policy documents** — create/update/delete `policies` rows through the validator.
   - **Assignments** — bind a policy to global/client/site/group/device with a priority
     (int-clamped 0–10000); enable/disable (absolute-value toggle, refresh-safe) and remove.
     Scope existence is verified server-side against the scope's real table.
   - Every mutation: CSRF-checked before the action is read, audited (ids only — no doc bodies
     in audit details), PRG-redirected, and followed by a scoped etag refresh.
   - The one inline script is display glue (scope-picker sync); it makes no network calls.

## What it deliberately does NOT do

- **No activation semantics — and no enforcement of the operational keys yet.** Assignments set
  policy VALUES that the resolver computes and the effective-policy preview shows. As of this
  sprint the agent-operational keys (`deny`, `allow_remote`, `allowed_tools`,
  `auto_approve_tiers`, `max_blast_radius`) are **not consumed by any agent, real-time, or job
  path** — they are resolved and inspectable, and enforcement lands with the tools/automation
  phases. The only effective-policy keys that change behavior today are `thresholds` (alerting)
  and `patch_settings` (patch rings), and those are **not authorable here** — their dedicated
  pages own them. Nothing here executes, schedules, or enables automation; all master switches
  are untouched. (Related pre-existing gap, flagged for a later cleanup: `realtime/PROTOCOL.md`
  describes the backend refetching `agent_policy.php` on a `policy_etag` change, but the backend
  captures the etag at hello and has no refetch call yet — the write path here correctly persists
  the etag regardless, so it is ready when that consumer is built.)
- **No `thresholds`/`patch_settings` authoring** — their dedicated pages own them.
- **No nested-group resolution** (`device_groups.parent_id` stays a schema affordance; the
  resolver still resolves a single group rung — a founder design decision remains open).
- **No Mission Control impact** — writes touch `device_groups`, `policies`,
  `policy_assignments`, and `agents.group_id` values only; no schema change, no field-meaning
  change (assigning devices to groups is exactly what those nullable FKs exist for).

## Verification

- `portal/tests/policy_admin_test.php` — 25 hermetic, DB-free validator checks.
- `tests/repo/phase1f2_policy_authoring.test.js` — CI-fail-closed guard: live admin gates +
  CSRF-before-action, PRG/audit/etag-refresh on every mutation, validator routing (server-only
  keys unauthorable), server-side client-match + scope-existence pins, script-slice network ban,
  nav placement.
- Full repository guard suite + PHP lint + hosted CI (authoritative).

## Capability 1.2 after this sprint

Hierarchy schema + generic resolver + semantics + tests + read-only preview (1F.1) **and** the
authoring surface (1F.2) are delivered. 1.2 is marked **PARTIAL pending founder acceptance**:
the remaining items are founder visual acceptance of the authoring flow, the `parent_id`
nested-group design decision, and later-phase reuse (2.2 escalation/windows, 4.2 automation
scopes) which lands with those phases.
