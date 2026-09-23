-- Persistent operator decisions. Detection and incident history remain intact.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE IF NOT EXISTS alert_ignores (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 scope VARCHAR(12) NOT NULL,
 agent_id INT UNSIGNED NULL,
 client_id INT UNSIGNED NULL,
 alert_id INT UNSIGNED NULL,
 rule_key VARCHAR(190) NOT NULL,
 created_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 restored_by INT UNSIGNED NULL,
 restored_at DATETIME NULL,
 PRIMARY KEY (id),
 KEY idx_alert_ignore_tenant (tenant_id, restored_at),
 KEY idx_alert_ignore_agent (tenant_id, agent_id, rule_key),
 KEY idx_alert_ignore_client (tenant_id, client_id, rule_key),
 CONSTRAINT ck_alert_ignore_scope CHECK (
   (scope='once' AND agent_id IS NOT NULL AND alert_id IS NOT NULL AND client_id IS NULL)
   OR (scope='device' AND agent_id IS NOT NULL AND alert_id IS NULL AND client_id IS NULL)
   OR (scope='client' AND client_id IS NOT NULL AND agent_id IS NULL AND alert_id IS NULL)
 )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
