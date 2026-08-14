/* Milepost Phase 7.3 client Network Integrations & Secrets extension (2026-08-13).

   This additive migration supplies the tenant/client-owned credential-test request contract and
   append-only, secret-free lifecycle receipts used by the administrator UI. It does not enable a
   credential, scan profile, collector, discovery, polling, SNMPv1, or SNMPv2c. The one-target test
   path remains separately authorized by an explicit queued row for one exact agent and one private
   IPv4 /32.

   Stored receipts contain identifiers, fixed event/outcome vocabulary, and timestamps only. They
   never contain a password, encrypted secret, raw packet, exception message, or free-form detail.

   Prerequisite: 2026-08-13_phase7_3_snmp_foundation.sql.

   MySQL 8.0.46 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   the protected migration mechanism, verified backup, exact target SHA, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE network_credentials
  ADD COLUMN last_test_code
    ENUM('none','passed','timeout','auth_report_rejected','transport_error','protocol_error')
    NOT NULL DEFAULT 'none' AFTER last_test_status;

CREATE TABLE IF NOT EXISTS network_credential_tests (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  credential_id      INT UNSIGNED NOT NULL,
  profile_id         INT UNSIGNED NOT NULL,
  agent_id           INT UNSIGNED NOT NULL,
  target_cidr        VARCHAR(18) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_status     ENUM('queued','running','completed','cancelled') NOT NULL DEFAULT 'queued',
  result_code        ENUM('none','passed','timeout','auth_report_rejected','transport_error','protocol_error')
                     NOT NULL DEFAULT 'none',
  lease_token_hash   CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  lease_generation   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  lease_acquired_at  DATETIME NULL,
  lease_renewed_at   DATETIME NULL,
  lease_expires_at   DATETIME NULL,
  requested_by       INT UNSIGNED NULL,
  requested_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at         DATETIME NULL,
  finished_at        DATETIME NULL,
  active_agent_id    INT UNSIGNED GENERATED ALWAYS AS
    (CASE WHEN request_status IN ('queued','running') THEN agent_id ELSE NULL END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netcredtest_owner_id (tenant_id, client_id, id),
  UNIQUE KEY uq_netcredtest_one_active_agent (tenant_id, active_agent_id),
  KEY idx_netcredtest_claim (tenant_id, agent_id, request_status, requested_at),
  KEY fk_netcredtest_credential (tenant_id, client_id, credential_id),
  KEY fk_netcredtest_profile (tenant_id, client_id, profile_id),
  KEY fk_netcredtest_agent (agent_id),
  KEY fk_netcredtest_user (requested_by),
  CONSTRAINT ck_netcredtest_target CHECK (target_cidr LIKE '%/32'),
  CONSTRAINT ck_netcredtest_result CHECK (
    (request_status IN ('queued','running') AND result_code = 'none' AND finished_at IS NULL)
    OR (request_status = 'completed' AND result_code <> 'none' AND finished_at IS NOT NULL)
    OR (request_status = 'cancelled' AND result_code = 'none' AND finished_at IS NOT NULL)
  ),
  CONSTRAINT ck_netcredtest_lease CHECK (
    (lease_token_hash IS NULL AND lease_generation = 0 AND lease_acquired_at IS NULL
      AND lease_renewed_at IS NULL AND lease_expires_at IS NULL)
    OR
    (lease_token_hash IS NOT NULL AND lease_generation >= 1 AND lease_acquired_at IS NOT NULL
      AND lease_renewed_at IS NOT NULL AND lease_expires_at IS NOT NULL
      AND lease_expires_at > lease_acquired_at)
  ),
  CONSTRAINT fk_netcredtest_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredtest_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredtest_credential FOREIGN KEY (tenant_id, client_id, credential_id)
    REFERENCES network_credentials(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredtest_profile FOREIGN KEY (tenant_id, client_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredtest_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredtest_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_credential_receipts (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  credential_id      INT UNSIGNED NOT NULL,
  profile_id         INT UNSIGNED NULL,
  agent_id           INT UNSIGNED NULL,
  test_id            BIGINT UNSIGNED NULL,
  event_type         ENUM('created','rotated','disabled','bound','test_requested','test_completed','test_cancelled')
                     NOT NULL,
  target_cidr        VARCHAR(18) CHARACTER SET ascii COLLATE ascii_bin NULL,
  outcome_code       ENUM('none','passed','timeout','auth_report_rejected','transport_error','protocol_error','cancelled')
                     NOT NULL DEFAULT 'none',
  actor_user_id      INT UNSIGNED NULL,
  occurred_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_netcredreceipt_client_time (tenant_id, client_id, occurred_at, id),
  KEY fk_netcredreceipt_credential (tenant_id, client_id, credential_id),
  KEY fk_netcredreceipt_profile (tenant_id, client_id, profile_id),
  KEY fk_netcredreceipt_agent (agent_id),
  KEY fk_netcredreceipt_test (tenant_id, client_id, test_id),
  KEY fk_netcredreceipt_user (actor_user_id),
  CONSTRAINT ck_netcredreceipt_outcome CHECK (
    (event_type = 'test_completed' AND outcome_code IN
      ('passed','timeout','auth_report_rejected','transport_error','protocol_error'))
    OR (event_type = 'test_cancelled' AND outcome_code = 'cancelled')
    OR (event_type NOT IN ('test_completed','test_cancelled') AND outcome_code = 'none')
  ),
  CONSTRAINT ck_netcredreceipt_target CHECK (target_cidr IS NULL OR target_cidr LIKE '%/32'),
  CONSTRAINT fk_netcredreceipt_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredreceipt_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredreceipt_credential FOREIGN KEY (tenant_id, client_id, credential_id)
    REFERENCES network_credentials(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredreceipt_profile FOREIGN KEY (tenant_id, client_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredreceipt_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE SET NULL,
  CONSTRAINT fk_netcredreceipt_test FOREIGN KEY (tenant_id, client_id, test_id)
    REFERENCES network_credential_tests(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcredreceipt_user FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
