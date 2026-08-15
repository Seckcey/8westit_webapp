/* Milepost Phase 7.3 SNMP network-device availability alerts (2026-08-14).

   This additive migration creates a resource family for network-device availability incidents.
   It deliberately does not reuse the endpoint `alerts` tables: those rows are owned through a
   required agents.id, while an SNMP device is independently owned by network_devices. Every row
   below therefore carries a direct tenant_id and every child foreign key preserves that lineage.

   Activation is inert by construction. The migration creates no policy row; every policy and its
   notification switch default off; runtime also requires a separate exact-boolean global gate.
   A schema apply or application deployment cannot open an incident or deliver a notification.

   MySQL 8 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   the protected migration mechanism, an exact target SHA, a verified backup, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_alert_policies (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  device_id             BIGINT UNSIGNED NOT NULL,
  is_enabled            TINYINT(1) NOT NULL DEFAULT 0,
  notifications_enabled TINYINT(1) NOT NULL DEFAULT 0,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netalertpolicy_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netalertpolicy_device (tenant_id, device_id),
  UNIQUE KEY uq_netalertpolicy_owner_id (tenant_id, device_id, id),
  CONSTRAINT ck_netalertpolicy_flags CHECK (
    is_enabled IN (0,1) AND notifications_enabled IN (0,1)
    AND (is_enabled = 1 OR notifications_enabled = 0)
  ),
  CONSTRAINT fk_netalertpolicy_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netalertpolicy_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_alerts (
  id                        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                 INT UNSIGNED NOT NULL,
  policy_id                 BIGINT UNSIGNED NOT NULL,
  device_id                 BIGINT UNSIGNED NOT NULL,
  opened_poll_run_id        BIGINT UNSIGNED NOT NULL,
  last_poll_run_id          BIGINT UNSIGNED NOT NULL,
  rule_key                  ENUM('availability') NOT NULL DEFAULT 'availability',
  severity                  ENUM('critical') NOT NULL DEFAULT 'critical',
  status                    ENUM('open','acked','resolved') NOT NULL DEFAULT 'open',
  notification_snapshot_enabled TINYINT(1) NOT NULL DEFAULT 0,
  last_failure_code         ENUM('timeout','auth_report_rejected','transport_error','protocol_error') NOT NULL,
  last_consecutive_failures INT UNSIGNED NOT NULL,
  message                   VARCHAR(255) NOT NULL DEFAULT '',
  opened_at                 DATETIME NOT NULL,
  last_observed_at          DATETIME NOT NULL,
  acked_at                  DATETIME NULL,
  acked_by                  INT UNSIGNED NULL,
  resolved_at               DATETIME NULL,
  resolution_reason         ENUM('','recovered','retired') NOT NULL DEFAULT '',
  active_rule_key           VARCHAR(32) GENERATED ALWAYS AS
    (CASE WHEN status IN ('open','acked') THEN rule_key ELSE NULL END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netalert_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netalert_active (tenant_id, device_id, active_rule_key),
  KEY idx_netalert_status_time (tenant_id, status, opened_at, id),
  KEY fk_netalert_policy (tenant_id, device_id, policy_id),
  KEY fk_netalert_device (tenant_id, device_id),
  KEY fk_netalert_user (acked_by),
  CONSTRAINT ck_netalert_failures CHECK (
    notification_snapshot_enabled IN (0,1)
    AND last_consecutive_failures BETWEEN 3 AND 65535
    AND opened_poll_run_id >= 1 AND last_poll_run_id >= opened_poll_run_id
  ),
  CONSTRAINT ck_netalert_lifecycle CHECK (
    (acked_by IS NULL OR acked_at IS NOT NULL)
    AND
    (
      (status = 'open' AND acked_at IS NULL AND acked_by IS NULL
        AND resolved_at IS NULL AND resolution_reason = '')
      OR (status = 'acked' AND acked_at IS NOT NULL
        AND resolved_at IS NULL AND resolution_reason = '')
      OR (status = 'resolved' AND resolved_at IS NOT NULL AND resolution_reason <> '')
    )
  ),
  CONSTRAINT ck_netalert_times CHECK (
    last_observed_at >= opened_at
    AND (acked_at IS NULL OR acked_at >= opened_at)
    AND (resolved_at IS NULL OR resolved_at >= opened_at)
    AND (resolved_at IS NULL OR acked_at IS NULL OR resolved_at >= acked_at)
    AND (resolved_at IS NULL OR resolved_at = last_observed_at)
  ),
  CONSTRAINT fk_netalert_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netalert_policy FOREIGN KEY (tenant_id, device_id, policy_id)
    REFERENCES network_alert_policies(tenant_id, device_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netalert_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netalert_user FOREIGN KEY (acked_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_alert_deliveries (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id        INT UNSIGNED NOT NULL,
  network_alert_id BIGINT UNSIGNED NOT NULL,
  event            ENUM('open','resolve') NOT NULL,
  channel          ENUM('email','webhook') NOT NULL,
  target           VARCHAR(255) NOT NULL DEFAULT '',
  status           ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  attempts         INT UNSIGNED NOT NULL DEFAULT 0,
  last_error       VARCHAR(255) NOT NULL DEFAULT '',
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  next_try_at      DATETIME NULL,
  sent_at          DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netalertdelivery_event_target
    (tenant_id, network_alert_id, event, channel, target),
  KEY idx_netalertdelivery_pending (tenant_id, status, next_try_at, id),
  KEY fk_netalertdelivery_alert (tenant_id, network_alert_id),
  CONSTRAINT ck_netalertdelivery_attempts CHECK (attempts <= 1000),
  CONSTRAINT ck_netalertdelivery_state CHECK (
    (status = 'sent' AND sent_at IS NOT NULL)
    OR (status <> 'sent' AND sent_at IS NULL)
  ),
  CONSTRAINT fk_netalertdelivery_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netalertdelivery_alert FOREIGN KEY (tenant_id, network_alert_id)
    REFERENCES network_alerts(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
