/*
  Milepost — Phase 4A.4: Version-Bound Automation Approval Gate.

  Adds ONE new, APPEND-ONLY approval-decision table. Every approve/reject is a NEW row; there is no
  UPDATE or DELETE path. The newest valid decision whose `fingerprint` equals the subject's EXACT current
  canonical fingerprint wins. Decisions recorded for an older fingerprint remain historical evidence but
  NEVER authorize the current revision (a material edit changes the fingerprint, so a prior approval goes
  stale automatically). Only a decision of 'approved' for the current fingerprint satisfies the
  production-approval prerequisite; everything else fails closed.

  This migration installs the mechanism ONLY. It INSERTS NO APPROVAL and MODIFIES NO EXISTING ROW, so no
  schedule, automation, or script becomes approved, enabled, or execution-capable by applying it. Turning
  anything on remains a separate, master-gated, approval-gated action; Phase 4A stays incomplete.

  The raw script body is NEVER stored here — only a SHA-256 fingerprint that binds it. `note` is a bounded
  operator note and must never carry a script body, command payload, secret, or other sensitive material.

  subject_id is intentionally heterogeneous (a scripts / script_schedules / automations id, keyed by
  subject_type) and therefore carries NO foreign key. A DELETE of the referenced subject leaves its
  decisions as harmless append-only history that can never authorize a now-absent subject.

  MySQL 8.0.46 / Percona compatible: CREATE TABLE IF NOT EXISTS; no MariaDB-only ADD COLUMN IF NOT EXISTS.
  The users foreign key is uniquely named (fk_aad_decided_by) per the repo's per-database FK-name rule.

  APPLICATION BOUNDARY — Phase 4A.4 adds this migration artifact to the repository but does NOT apply it.
  This file does not authorize or define a production execution procedure. Applying it is a separate
  Mary + Frankie product, architecture, database-safety, and release decision, and any future application
  must go through a separately approved, protected, and auditable migration mechanism. No hosting control
  panel, browser database console, interactive shell, direct database session, manually pasted SQL, or
  other ad hoc procedure is authorized here. While this table is absent, approval storage remains
  unavailable and the Phase 4A.4 runtime fails closed.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS automation_approval_decisions (
  id           BIGINT UNSIGNED                       NOT NULL AUTO_INCREMENT,
  subject_type ENUM('script','schedule','automation') NOT NULL,
  subject_id   INT UNSIGNED                          NOT NULL,
  fingerprint  CHAR(64)                              NOT NULL,   -- lowercase SHA-256 of the exact current material revision
  decision     ENUM('approved','rejected')           NOT NULL,
  note         VARCHAR(500)                          NOT NULL DEFAULT '',  -- bounded operator note; NEVER a script body/payload/secret
  decided_by   INT UNSIGNED                          NULL,       -- users.id of the deciding admin (nullable; SET NULL if the user is removed)
  decided_at   DATETIME                              NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- UTC (db() pins the session to +00:00)
  PRIMARY KEY (id),
  /* newest decision for the EXACT current fingerprint: WHERE subject_type=? AND subject_id=? AND fingerprint=? ORDER BY id DESC LIMIT 1 */
  KEY idx_aad_subject_fp (subject_type, subject_id, fingerprint, id),
  /* full append-only decision history for a subject: WHERE subject_type=? AND subject_id=? ORDER BY id DESC */
  KEY idx_aad_subject_hist (subject_type, subject_id, id),
  CONSTRAINT fk_aad_decided_by FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
