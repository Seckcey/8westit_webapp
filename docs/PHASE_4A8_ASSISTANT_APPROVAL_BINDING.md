# Phase 4A.8 — Assistant Activation Bound to the Version-Bound Approval Gate

**Status: released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27,
deploy `20260728T015051Z`); the migration WAS applied to production through the protected migration
mechanism (receipt `20260728T015047Z`, verification `ok`); activates nothing and approves nothing —
`automation_approval_decisions` has zero rows. Phase 4A remains incomplete.** This slice binds the AI
Automation Assistant — the generate/analyze scripting helper — to the same version-bound approval gate the
Phase 4A.4 system applies to scripts, schedules, and automations.

## 1. The singleton approval subject

The assistant is a singleton feature with no database row, so its approval subject is
`('assistant', subject_id = 1)` — a fixed sentinel, never a row reference. The migration
`portal/db/migrations/2026-07-27_phase4a8_assistant_approval.sql` widens the `subject_type` ENUM of the
existing append-only decision table to admit `'assistant'`. All Phase 4A.4 semantics are unchanged:
decisions stay append-only, the newest decision whose fingerprint equals the subject's EXACT current
canonical fingerprint wins, and only `approved` for the current fingerprint satisfies the prerequisite.

**The migration installs the mechanism ONLY** — it inserts no approval and modifies no existing row, so
nothing became approved, enabled, or execution-capable by applying it.

## 2. The fingerprint binds the non-secret material revision

`ai_assistant_material()` / `ai_assistant_fingerprint()` (`portal/lib/ai.php`) fingerprint ONLY the
non-secret material revision: the resolved provider, the resolved model, a SHA-256 **hash** of the system
prompt, and the ordered script-type catalog keys. An API key, endpoint, or any other secret **never** enters
the fingerprint, the decision record, the review summary, or any output — the canon whitelists fields, so
injected secrets are ignored and **rotating a key never invalidates an approval**. A material configuration
change (different provider/model, an edited prompt, a changed type catalog) makes a prior approval stale
automatically.

## 3. The activation gate (fail closed)

`ai_assistant_gate()` permits use ONLY when the current fingerprint's approval state is exactly
`approved`; unreviewed, rejected, stale, malformed, and storage-unavailable all fail closed with a safe
English message (never a fingerprint, key, config value, or DB detail). `ai.enabled` remains a **separate
operational switch**: the assistant is usable iff `ai.enabled` AND current-fingerprint approval, and
generated scripts stay separately approval-bound downstream.

- **Endpoint binding** (`portal/public/assistant_action.php`): the gate runs BEFORE validation, rate-limit,
  and audit — an unapproved assistant never invokes the provider, consumes budget, or writes an
  `ai_generate`/`ai_analyze` audit row (refused with 403). The `save` action stores already-produced text and
  never invokes AI, so it is not an assistant activation.
- **Approvals page** (`portal/public/automation_approvals.php`): the assistant appears as a fourth approval
  subject with the SAME token/badge/history/decision UI — plain "Are you sure?" popup confirmation (founder
  decision 2026-07-29 — typed phrases removed everywhere), server-recomputed fingerprint, append-only
  recording through the
  Phase 4A.4 layer. While approval storage is absent or pre-4A.8, assistant decisions cannot be recorded and
  the gate refuses use (unreviewed / storage-unavailable is never `approved`).

## 4. Production application record

Applied 2026-07-28T01:50:47Z via the protected migration mechanism (`phase4a8_assistant_enum`, pinned to
release `8a5a4fab…`): a full database backup was taken first (`milepost-dbbackup-20260728T015047Z-….sql`,
SHA-256 recorded on the receipt), the applied artifact's executable-section SHA-256
(`fa771691e56782a312253644a43df6c385d4cb39067902559fddb0365ae3a119`) matches the repository-pinned value in
`tests/repo/deploy_migration.test.js`, and post-application verification reported `ok`. The pre-4A.8 table
itself was installed earlier (see the 4A.4 row). Decision rows after application: **0** — no approval has
been granted.

## 5. Verification

`portal/tests/phase4a8_assistant_approval_test.php` — fully hermetic: fingerprint canon (secrets in the
material provably never perturb the fingerprint), the pure gate across every bucket, and decision resolution
proven with injected data; the DB-backed state/review/record paths proven fail-closed against an unreachable
fixture DB. **43/43 checks pass** (re-verified against the deployed release with PHP 8.3.6 CLI on the
production host, 2026-07-27).

## 6. Files

`portal/lib/ai.php` (Phase 4A.8 section), `portal/lib/automation_approval.php` (`'assistant'` subject kind),
`portal/public/automation_approvals.php` (assistant subject UI), `portal/public/assistant_action.php`
(endpoint gate), `portal/public/automation_assistant.php` (gate-state display),
`portal/db/migrations/2026-07-27_phase4a8_assistant_approval.sql` (new; applied),
`tools/deploy/apply_phase4a8_migration.php` + `tools/deploy/migration_lib.sh` (protected application path),
`portal/tests/phase4a8_assistant_approval_test.php` (new),
`docs/PHASE_4A8_ASSISTANT_APPROVAL_BINDING.md` (this document); `docs/MILEPOST_PRODUCT_ROADMAP.md` (status
entry). No engine change; no switch flipped; no Mission Control change.
