/*
  Milepost — Phase 4A.8: Assistant Activation Bound to the Version-Bound Approval Gate.

  Widens the `subject_type` ENUM of the EXISTING append-only approval-decision table (installed by
  2026-07-15_phase4a4_automation_approval_decisions.sql) to admit ONE new subject kind: 'assistant'. The AI
  Automation Assistant is a singleton feature with no database row, so its decisions are recorded as
  ('assistant', subject_id = 1) — a fixed sentinel, never a row reference. All existing semantics are
  unchanged: decisions stay append-only, the newest decision whose fingerprint equals the subject's EXACT
  current canonical fingerprint wins, and only 'approved' for the current fingerprint satisfies the
  production-approval prerequisite. The assistant fingerprint binds the non-secret material revision
  (provider, resolved model, system prompt, script-type catalog keys) — never an API key, endpoint, or any
  other secret — so a material configuration change makes a prior assistant approval stale automatically.

  This migration installs the mechanism ONLY. It INSERTS NO APPROVAL and MODIFIES NO EXISTING ROW (an ENUM
  widen rewrites no decision values), so nothing — script, schedule, automation, or the assistant — becomes
  approved, enabled, or execution-capable by applying it. The `ai.enabled` switch remains a separate
  operational control; turning the assistant on remains ai.enabled AND current-fingerprint approval, and
  generated scripts stay separately approval-bound downstream. Phase 4A stays incomplete.

  MySQL 8.0.46 / Percona compatible: a plain ALTER TABLE ... MODIFY COLUMN (no MariaDB-only syntax). This
  statement fails harmlessly if the Phase 4A.4 table is absent, and the runtime fails closed either way:
  while the table is absent or still has the pre-4A.8 ENUM, assistant decisions cannot be recorded and the
  assistant gate refuses use (unreviewed / storage-unavailable are never 'approved').

  APPLICATION BOUNDARY — Phase 4A.8 adds this migration artifact to the repository but does NOT apply it.
  This file does not authorize or define a production execution procedure. Applying it is a separate
  Mary + Frankie product, architecture, database-safety, and release decision, and any future application
  must go through a separately approved, protected, and auditable migration mechanism. No hosting control
  panel, browser database console, interactive shell, direct database session, manually pasted SQL, or
  other ad hoc procedure is authorized here. While this change is unapplied, assistant approval storage
  remains unavailable/incompatible and the Phase 4A.8 runtime fails closed.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE automation_approval_decisions
  MODIFY COLUMN subject_type ENUM('script','schedule','automation','assistant') NOT NULL;
