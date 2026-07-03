/*
  Milepost — Phase 4 (Automation & Self-Healing), increment 4: AI-Assisted Scripting
  (Automation Assistant v1). Adds AI / provenance / review metadata to the existing `scripts`
  library so a generated or analyzed script can be saved with its type, risk level, and a
  future-ready review status. NO new tables — generate/analyze/save events use the existing
  audit_log, and the per-user rate limit also reads audit_log.

  Dated 2026-07-04 on purpose: the filename must sort AFTER 2026-07-03_phase4_scripts*.sql
  (the CREATE TABLE these ALTERs depend on) in a from-scratch import. On the live DB the
  scripts table already exists, so this migration is imported on its own.

  MySQL 8.0.46 / Percona compatible: plain ALTER ADD COLUMN (no MariaDB-only IF NOT EXISTS).

  HOW TO RUN: cPanel > phpMyAdmin > select the DB (qygiabte_8westit_webapp) > Import > this file > Go.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE scripts
  ADD COLUMN platform         VARCHAR(40)                                  NOT NULL DEFAULT 'powershell' AFTER language,
  ADD COLUMN risk_level       ENUM('low','medium','high')                  NULL                          AFTER platform,
  ADD COLUMN generated_by_ai  TINYINT(1)                                   NOT NULL DEFAULT 0            AFTER risk_level,
  ADD COLUMN ai_review_status ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none'      AFTER generated_by_ai,
  ADD COLUMN review_required  TINYINT(1)                                   NOT NULL DEFAULT 0            AFTER ai_review_status;

/* Backfill: existing hand-authored scripts get platform = their runnable language (powershell/cmd). */
UPDATE scripts SET platform = language;
