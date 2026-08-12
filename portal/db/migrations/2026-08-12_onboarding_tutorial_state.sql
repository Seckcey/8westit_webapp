/*
  Milepost first-endpoint tutorial: per-user presentation state.

  This table remembers only where one authenticated user left the guided overlay. Product progress
  remains fact-derived from clients, active enrollment keys, and agent check-ins in lib/onboarding.php.
  No row here can complete or bypass onboarding.
*/

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS onboarding_tutorial_state (
  tenant_id       INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  tutorial_key    VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'first_endpoint',
  tutorial_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  status          ENUM('active','paused','skipped','completed') NOT NULL DEFAULT 'active',
  last_scene      ENUM('welcome','add_client','create_deployment','connect_computer','complete')
                  NOT NULL DEFAULT 'welcome',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, user_id, tutorial_key),
  KEY idx_onboarding_tutorial_user (user_id),
  CONSTRAINT fk_onboarding_tutorial_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_onboarding_tutorial_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
