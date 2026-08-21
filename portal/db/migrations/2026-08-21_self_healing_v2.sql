/*
  Milepost — Self-Healing v2, Slice 1: exact policy + outcome evidence storage.

  Both tables are additive and intentionally empty after migration. No automation is enabled, imported,
  approved, dispatched, or backfilled here. `automations.is_enabled` remains the only row-level activation
  state. Runtime activation and rollout are separate, explicit decisions.

  Tenancy is inherited through the existing parents: automation_v2_policies -> automations and
  automation_run_outcomes -> automation_runs -> automations/agents. Neither table duplicates tenant_id;
  all runtime access must retain the parent join and tenant predicate.

  Outcome rows contain only bounded state/evidence metadata. They never store script bodies, commands,
  job output, raw errors, payloads, secrets, or credentials.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS automation_v2_policies (
  automation_id            INT UNSIGNED      NOT NULL,
  match_rule_key           VARCHAR(80)       NOT NULL,
  match_metric_key         VARCHAR(40)       NOT NULL,
  match_instance           VARCHAR(64)       NOT NULL,
  verification_timeout_min SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  circuit_failure_limit    TINYINT UNSIGNED  NOT NULL DEFAULT 3,
  circuit_window_min       SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  tenant_hourly_cap        SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  eligible_seen_within_min SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  created_at               DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at               DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (automation_id),
  CONSTRAINT ck_autov2policy_trigger CHECK (
    CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
    AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40
    AND CHAR_LENGTH(match_instance) BETWEEN 1 AND 64
  ),
  CONSTRAINT ck_autov2policy_bounds CHECK (
    verification_timeout_min BETWEEN 1 AND 1440
    AND circuit_failure_limit BETWEEN 1 AND 20
    AND circuit_window_min BETWEEN 1 AND 1440
    AND tenant_hourly_cap BETWEEN 1 AND 1000
    AND eligible_seen_within_min BETWEEN 1 AND 1440
  ),
  CONSTRAINT ck_autov2policy_times CHECK (updated_at >= created_at),
  CONSTRAINT fk_autov2policy_automation FOREIGN KEY (automation_id)
    REFERENCES automations(id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS automation_run_outcomes (
  automation_run_id        INT UNSIGNED NOT NULL,
  outcome_state            ENUM(
                              'dispatched',
                              'job_done',
                              'verification_pending',
                              'healed',
                              'not_healed',
                              'no_fresh_evidence',
                              'failed'
                            ) NOT NULL DEFAULT 'dispatched',
  reason_code              ENUM(
                              'none',
                              'job_error',
                              'job_expired',
                              'job_missing',
                              'alert_resolved',
                              'alert_still_open',
                              'no_fresh_evidence',
                              'verification_timeout',
                              'internal_error'
                            ) NOT NULL DEFAULT 'none',
  approval_fingerprint     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  trigger_rule_key         VARCHAR(80)       NOT NULL,
  trigger_metric_key       VARCHAR(40)       NOT NULL,
  trigger_instance         VARCHAR(64)       NOT NULL,
  verification_timeout_min SMALLINT UNSIGNED NOT NULL,
  job_terminal_at          DATETIME NULL,
  verification_due_at      DATETIME NULL,
  evidence_observed_at     DATETIME NULL,
  terminal_at              DATETIME NULL,
  created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (automation_run_id),
  KEY idx_autorunoutcome_state_due (outcome_state, verification_due_at, automation_run_id),
  CONSTRAINT ck_autorunoutcome_fingerprint CHECK (
    approval_fingerprint REGEXP '^[0-9a-f]{64}$'
  ),
  CONSTRAINT ck_autorunoutcome_snapshot CHECK (
    CHAR_LENGTH(trigger_rule_key) BETWEEN 1 AND 80
    AND CHAR_LENGTH(trigger_metric_key) BETWEEN 1 AND 40
    AND CHAR_LENGTH(trigger_instance) BETWEEN 1 AND 64
    AND verification_timeout_min BETWEEN 1 AND 1440
  ),
  CONSTRAINT ck_autorunoutcome_lifecycle CHECK (
    (
      outcome_state = 'dispatched'
      AND reason_code = 'none'
      AND job_terminal_at IS NULL
      AND verification_due_at IS NULL
      AND evidence_observed_at IS NULL
      AND terminal_at IS NULL
    )
    OR (
      outcome_state = 'job_done'
      AND reason_code = 'none'
      AND job_terminal_at IS NOT NULL
      AND verification_due_at IS NULL
      AND evidence_observed_at IS NULL
      AND terminal_at IS NULL
    )
    OR (
      outcome_state = 'verification_pending'
      AND reason_code = 'none'
      AND job_terminal_at IS NOT NULL
      AND verification_due_at IS NOT NULL
      AND evidence_observed_at IS NULL
      AND terminal_at IS NULL
    )
    OR (
      outcome_state = 'healed'
      AND reason_code = 'alert_resolved'
      AND job_terminal_at IS NOT NULL
      AND verification_due_at IS NOT NULL
      AND evidence_observed_at IS NOT NULL
      AND terminal_at IS NOT NULL
    )
    OR (
      outcome_state = 'not_healed'
      AND reason_code IN ('alert_still_open','verification_timeout')
      AND job_terminal_at IS NOT NULL
      AND verification_due_at IS NOT NULL
      AND evidence_observed_at IS NOT NULL
      AND terminal_at IS NOT NULL
    )
    OR (
      outcome_state = 'no_fresh_evidence'
      AND reason_code = 'no_fresh_evidence'
      AND job_terminal_at IS NOT NULL
      AND verification_due_at IS NOT NULL
      AND evidence_observed_at IS NULL
      AND terminal_at IS NOT NULL
    )
    OR (
      outcome_state = 'failed'
      AND reason_code IN ('job_error','job_expired','job_missing','internal_error')
      AND terminal_at IS NOT NULL
      AND (
        (reason_code IN ('job_error','job_expired') AND job_terminal_at IS NOT NULL)
        OR (reason_code = 'job_missing' AND job_terminal_at IS NULL
          AND verification_due_at IS NULL AND evidence_observed_at IS NULL)
        OR reason_code = 'internal_error'
      )
    )
  ),
  CONSTRAINT ck_autorunoutcome_times CHECK (
    updated_at >= created_at
    AND (job_terminal_at IS NULL OR job_terminal_at >= created_at)
    AND (verification_due_at IS NULL OR
      (job_terminal_at IS NOT NULL AND verification_due_at > job_terminal_at))
    AND (evidence_observed_at IS NULL OR
      (job_terminal_at IS NOT NULL AND evidence_observed_at >= job_terminal_at))
    AND (terminal_at IS NULL OR terminal_at >= created_at)
    AND (terminal_at IS NULL OR job_terminal_at IS NULL OR terminal_at >= job_terminal_at)
    AND (terminal_at IS NULL OR evidence_observed_at IS NULL OR terminal_at >= evidence_observed_at)
  ),
  CONSTRAINT fk_autorunoutcome_run FOREIGN KEY (automation_run_id)
    REFERENCES automation_runs(id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
