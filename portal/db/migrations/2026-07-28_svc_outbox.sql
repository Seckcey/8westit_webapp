/*
  Milepost — Phase 8.1 (Path B): service-to-service alert emission outbox.

  Companion to Safeharbor Sprint 8.1.1 (docs/sprint-8.1-svc-alert-intake.md in
  Seckcey/8_west_helpdesk). Detection paths (threshold engine, offline sweep,
  baseline sweep) ENQUEUE one frozen payload row per genuine alert lifecycle
  transition (opened/resolved); cron/svc_dispatch.php does the signed POST.
  No synchronous HTTP ever touches the metrics hot path.

  HOW TO RUN: cPanel > phpMyAdmin > select the DB (qygiabte_8westit_webapp) >
  Import tab > upload this file > Go. Block comments are used throughout, so
  this ALSO runs correctly pasted into the SQL tab (lost line breaks cannot
  swallow a following statement).

  ADDITIVE and backward compatible: one brand-new table; existing rows, tables,
  and code paths are untouched. Emission stays dark until config.php
  `svc.enabled` is true, so importing this migration alone changes nothing.

  NO foreign key to alerts BY DESIGN: an outbox row must survive alert-row
  deletion (retention/ack flows) and must never block the detection hot path
  on a lock. alert_id is data, not a constraint. Payloads are frozen JSON at
  enqueue time, so later alert edits never rewrite history in flight.
*/
CREATE TABLE IF NOT EXISTS svc_outbox (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  alert_id        BIGINT UNSIGNED NOT NULL,          /* alerts.id at enqueue time (no FK — see header) */
  event           ENUM('opened','resolved') NOT NULL,
  payload_json    MEDIUMTEXT    NOT NULL,            /* frozen Safeharbor wire payload */
  attempts        INT UNSIGNED  NOT NULL DEFAULT 0,
  max_attempts    INT UNSIGNED  NOT NULL DEFAULT 10, /* attempts exhausted = dead-letter (cron logs it) */
  last_error      VARCHAR(255)  NOT NULL DEFAULT '',
  next_attempt_at DATETIME      NOT NULL,
  delivered_at    DATETIME      NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  /* the dispatcher drain: WHERE delivered_at IS NULL AND next_attempt_at <= now AND attempts < max_attempts */
  KEY ix_svc_outbox_due (delivered_at, next_attempt_at),
  KEY ix_svc_outbox_alert (alert_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
