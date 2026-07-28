# Phase 4A.9 — Computed Production Readiness

**Status: released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27,
deploy `20260728T015051Z`); read-only; activates nothing. Phase 4A remains incomplete.** This slice replaces
the readiness panel's hard-coded `production_ready => false` with a **truthful computed value** — while
keeping the panel's behavior byte-identical to the pre-4A.9 contract whenever no evidence is injected.

## 1. What changed

`phase4_readiness_snapshot(?array $config = null, ?array $evidence = null)` (`portal/lib/automation.php`)
gained an optional second parameter carrying **injected** approval evidence:

- `'rollup'` — the Phase 4A.7 `automation_rollup()` aggregate, and
- `'assistant_state'` — the Phase 4A.8 assistant approval state.

With `$evidence === null` the snapshot behaves EXACTLY as before — same keys, same text,
`production_ready` false — and the snapshot itself still performs **no DB query** (the caller gathers the
evidence). With evidence, `production_ready` and a `readiness_reasons` list come from the PURE
`phase4_computed_readiness()`. `portal/public/automation.php` injects the live roll-up + assistant state, so
the panel's verdict is computed from real approval coverage, not a constant.

## 2. The rule (fail closed)

`production_ready` is **true only when ALL hold**, and false otherwise — anything missing, unavailable, or
ambiguous fails closed:

1. the roll-up's `data_available` is true (approval storage reachable), and
2. across scripts, scheduled scripts, and event automations, **every** item's effective state is
   approved-current (zero unreviewed/stale/rejected/storage-unavailable/etc.), and
3. the assistant state is approved-current.

`readiness_reasons` explains the verdict in safe English — state **labels** only, never a fingerprint, body,
secret, or SQL detail. Even when ready, the panel says plainly that this is **a snapshot of approval coverage
at render time, not an ongoing guarantee**: any later edit or configuration change invalidates the affected
approval, and **production use remains a separate release decision**. The not-ready headline ("not yet
approved for production") is unchanged on purpose.

## 3. Backward compatibility

The default (null-evidence) behavior is proven **byte-identical to the pre-4A.9 contract**, so the existing
`portal/tests/phase4_readiness_test.php` keeps passing **unmodified**. Approval coverage remains one
prerequisite among several — a computed `true` never enables a schedule, an automation, or the assistant,
and never replaces the master switches, individual enablement, or the controlled-activation release gates.

## 4. Verification

`portal/tests/phase4a9_computed_readiness_test.php` — fully hermetic: the computed verdict across every
combination (full coverage, per-kind gaps, unavailable roll-up, each assistant bucket), reason-safety (no
hex fingerprint/secret/SQL/path), and the byte-identical null-evidence contract. **38/38 checks pass**
(re-verified against the deployed release with PHP 8.3.6 CLI on the production host, 2026-07-27).

## 5. Files

`portal/lib/automation.php` (`$evidence` parameter + `phase4_computed_readiness()`),
`portal/public/automation.php` (evidence injection + readiness reasons/verdict display),
`portal/tests/phase4a9_computed_readiness_test.php` (new),
`tests/repo/phase4_readiness_audit.test.js` (guard updated for the computed invariant),
`docs/PHASE_4A9_COMPUTED_READINESS.md` (this document); `docs/MILEPOST_PRODUCT_ROADMAP.md` (status entry).
No engine, migration, schema, switch, or Mission Control change.
