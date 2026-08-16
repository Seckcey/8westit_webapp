/* Milepost Phase 7.3 typed SNMP network-interface rules (2026-08-16).

   This additive migration creates a directly tenant-owned policy, state, incident, and delivery
   family for exact saved-device interfaces. It deliberately does not widen the availability-only
   network_alert_* family and does not reuse endpoint alerts, whose ownership depends on agents.id.

   Activation is inert by construction. The migration creates no policy or state row; every policy
   and notification flag defaults off; runtime additionally requires the exact global SNMP rule gate.
   A schema apply or portal deployment cannot evaluate a rule, open an incident, or send a message.

   Poll-run identifiers are retained scalar attribution, not authorization joins or foreign keys.
   The fenced interface-report transaction remains the authorization and replay boundary, while
   scalar attribution does not prevent bounded run retention.

   MySQL 8 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   the protected migration mechanism, an exact target SHA, a verified backup, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_rule_policies (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  device_id             BIGINT UNSIGNED NOT NULL,
  if_index              INT UNSIGNED NOT NULL,
  rule_kind             ENUM('link_down','utilization','error_rate','discard_rate') NOT NULL,
  direction             ENUM('any','in','out') NOT NULL DEFAULT 'any',
  severity              ENUM('warning','critical') NOT NULL DEFAULT 'warning',
  threshold_value       DECIMAL(30,6) UNSIGNED NULL,
  clear_threshold_value DECIMAL(30,6) UNSIGNED NULL,
  sustain_count         SMALLINT UNSIGNED NOT NULL DEFAULT 3,
  clear_count           SMALLINT UNSIGNED NOT NULL DEFAULT 2,
  is_enabled            TINYINT(1) NOT NULL DEFAULT 0,
  notifications_enabled TINYINT(1) NOT NULL DEFAULT 0,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netrulepolicy_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netrulepolicy_exact (tenant_id, device_id, if_index, rule_kind, direction),
  UNIQUE KEY uq_netrulepolicy_owner_id (tenant_id, device_id, if_index, id),
  KEY fk_netrulepolicy_interface (tenant_id, device_id, if_index),
  CONSTRAINT ck_netrulepolicy_shape CHECK (
    if_index BETWEEN 1 AND 2147483647
    AND sustain_count BETWEEN 1 AND 12
    AND clear_count BETWEEN 1 AND 12
    AND is_enabled IN (0,1)
    AND notifications_enabled IN (0,1)
    AND (is_enabled = 1 OR notifications_enabled = 0)
    AND (
      (rule_kind = 'link_down' AND direction = 'any'
        AND threshold_value IS NULL AND clear_threshold_value IS NULL)
      OR
      (rule_kind = 'utilization' AND direction IN ('in','out','any')
        AND threshold_value > 0 AND threshold_value <= 100
        AND clear_threshold_value >= 0 AND clear_threshold_value < threshold_value)
      OR
      (rule_kind IN ('error_rate','discard_rate') AND direction IN ('in','out','any')
        AND threshold_value > 0
        AND clear_threshold_value >= 0 AND clear_threshold_value < threshold_value)
    )
  ),
  CONSTRAINT fk_netrulepolicy_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netrulepolicy_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netrulepolicy_interface FOREIGN KEY (tenant_id, device_id, if_index)
    REFERENCES network_interfaces(tenant_id, device_id, if_index) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_rule_states (
  tenant_id          INT UNSIGNED NOT NULL,
  policy_id          BIGINT UNSIGNED NOT NULL,
  device_id          BIGINT UNSIGNED NOT NULL,
  if_index           INT UNSIGNED NOT NULL,
  last_interface_run_id BIGINT UNSIGNED NOT NULL,
  condition_state    ENUM('unknown','hold','clear','breach') NOT NULL DEFAULT 'unknown',
  breach_streak      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  clear_streak       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  observed_value     DECIMAL(30,6) UNSIGNED NULL,
  last_evaluated_at  DATETIME NOT NULL,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, policy_id),
  UNIQUE KEY uq_netrulestate_owner_policy (tenant_id, device_id, if_index, policy_id),
  KEY fk_netrulestate_interface (tenant_id, device_id, if_index),
  CONSTRAINT ck_netrulestate_shape CHECK (
    if_index BETWEEN 1 AND 2147483647
    AND last_interface_run_id >= 1
    AND breach_streak <= 12
    AND clear_streak <= 12
    AND (
      (condition_state = 'unknown' AND breach_streak = 0 AND clear_streak = 0 AND observed_value IS NULL)
      OR
      (condition_state = 'hold' AND breach_streak = 0 AND clear_streak = 0 AND observed_value IS NOT NULL)
      OR
      (condition_state = 'breach' AND breach_streak >= 1 AND clear_streak = 0 AND observed_value IS NOT NULL)
      OR
      (condition_state = 'clear' AND breach_streak = 0 AND clear_streak >= 1 AND observed_value IS NOT NULL)
    )
  ),
  CONSTRAINT fk_netrulestate_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netrulestate_policy FOREIGN KEY (tenant_id, device_id, if_index, policy_id)
    REFERENCES network_rule_policies(tenant_id, device_id, if_index, id) ON DELETE CASCADE,
  CONSTRAINT fk_netrulestate_interface FOREIGN KEY (tenant_id, device_id, if_index)
    REFERENCES network_interfaces(tenant_id, device_id, if_index) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_rule_alerts (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  policy_id             BIGINT UNSIGNED NOT NULL,
  device_id             BIGINT UNSIGNED NOT NULL,
  if_index              INT UNSIGNED NOT NULL,
  rule_kind             ENUM('link_down','utilization','error_rate','discard_rate') NOT NULL,
  direction             ENUM('any','in','out') NOT NULL,
  severity              ENUM('warning','critical') NOT NULL,
  status                ENUM('open','acked','resolved') NOT NULL DEFAULT 'open',
  notification_snapshot_enabled TINYINT(1) NOT NULL DEFAULT 0,
  opened_interface_run_id BIGINT UNSIGNED NOT NULL,
  last_interface_run_id BIGINT UNSIGNED NOT NULL,
  threshold_snapshot    DECIMAL(30,6) UNSIGNED NULL,
  clear_threshold_snapshot DECIMAL(30,6) UNSIGNED NULL,
  opened_value          DECIMAL(30,6) UNSIGNED NOT NULL,
  observed_value        DECIMAL(30,6) UNSIGNED NOT NULL,
  message               VARCHAR(255) NOT NULL DEFAULT '',
  opened_at             DATETIME NOT NULL,
  last_observed_at      DATETIME NOT NULL,
  acked_at              DATETIME NULL,
  acked_by              INT UNSIGNED NULL,
  resolved_at           DATETIME NULL,
  resolution_reason     ENUM('','recovered','policy_disabled','policy_changed','retired') NOT NULL DEFAULT '',
  active_policy_id      BIGINT UNSIGNED GENERATED ALWAYS AS
    (CASE WHEN status IN ('open','acked') THEN policy_id ELSE NULL END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netrulealert_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netrulealert_active (tenant_id, active_policy_id),
  KEY idx_netrulealert_status_time (tenant_id, status, opened_at, id),
  KEY fk_netrulealert_policy (tenant_id, device_id, if_index, policy_id),
  KEY fk_netrulealert_interface (tenant_id, device_id, if_index),
  KEY fk_netrulealert_user (acked_by),
  CONSTRAINT ck_netrulealert_shape CHECK (
    if_index BETWEEN 1 AND 2147483647
    AND notification_snapshot_enabled IN (0,1)
    AND opened_interface_run_id >= 1
    AND last_interface_run_id >= opened_interface_run_id
    AND opened_value >= 0 AND observed_value >= 0
    AND (
      (rule_kind = 'link_down' AND direction = 'any'
        AND threshold_snapshot IS NULL AND clear_threshold_snapshot IS NULL)
      OR
      (rule_kind = 'utilization' AND direction IN ('in','out','any')
        AND threshold_snapshot > 0 AND threshold_snapshot <= 100
        AND clear_threshold_snapshot >= 0 AND clear_threshold_snapshot < threshold_snapshot)
      OR
      (rule_kind IN ('error_rate','discard_rate') AND direction IN ('in','out','any')
        AND threshold_snapshot > 0
        AND clear_threshold_snapshot >= 0 AND clear_threshold_snapshot < threshold_snapshot)
    )
  ),
  CONSTRAINT ck_netrulealert_lifecycle CHECK (
    (acked_by IS NULL OR acked_at IS NOT NULL)
    AND (
    (status = 'open' AND acked_at IS NULL
      AND resolved_at IS NULL AND resolution_reason = '')
    OR (status = 'acked' AND acked_at IS NOT NULL
      AND resolved_at IS NULL AND resolution_reason = '')
    OR (status = 'resolved' AND resolved_at IS NOT NULL AND resolution_reason <> '')
    )
  ),
  CONSTRAINT ck_netrulealert_times CHECK (
    last_observed_at >= opened_at
    AND (acked_at IS NULL OR acked_at >= opened_at)
    AND (resolved_at IS NULL OR resolved_at >= opened_at)
    AND (resolved_at IS NULL OR acked_at IS NULL OR resolved_at >= acked_at)
    AND (resolved_at IS NULL OR resolved_at = last_observed_at)
  ),
  CONSTRAINT fk_netrulealert_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netrulealert_policy FOREIGN KEY (tenant_id, device_id, if_index, policy_id)
    REFERENCES network_rule_policies(tenant_id, device_id, if_index, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netrulealert_interface FOREIGN KEY (tenant_id, device_id, if_index)
    REFERENCES network_interfaces(tenant_id, device_id, if_index) ON DELETE RESTRICT,
  CONSTRAINT fk_netrulealert_user FOREIGN KEY (acked_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_rule_deliveries (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  network_rule_alert_id BIGINT UNSIGNED NOT NULL,
  event                 ENUM('open','resolve') NOT NULL,
  channel               ENUM('email','webhook') NOT NULL,
  target                VARCHAR(255) NOT NULL DEFAULT '',
  status                ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  attempts              INT UNSIGNED NOT NULL DEFAULT 0,
  last_error            VARCHAR(255) NOT NULL DEFAULT '',
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  next_try_at            DATETIME NULL,
  sent_at                DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netruledelivery_event_target
    (tenant_id, network_rule_alert_id, event, channel, target),
  KEY idx_netruledelivery_pending (tenant_id, status, next_try_at, id),
  KEY fk_netruledelivery_alert (tenant_id, network_rule_alert_id),
  CONSTRAINT ck_netruledelivery_attempts CHECK (attempts <= 1000),
  CONSTRAINT ck_netruledelivery_state CHECK (
    (status = 'sent' AND sent_at IS NOT NULL)
    OR (status <> 'sent' AND sent_at IS NULL)
  ),
  CONSTRAINT fk_netruledelivery_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netruledelivery_alert FOREIGN KEY (tenant_id, network_rule_alert_id)
    REFERENCES network_rule_alerts(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
