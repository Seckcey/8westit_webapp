-- S4. Deploy the compatible code first. Do not rerun a partially applied migration.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE client_autonomy_policies (
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 level_c0 ENUM('off','propose','auto_notify','auto') NOT NULL,
 level_c1 ENUM('off','propose','auto_notify','auto') NOT NULL,
 level_c2_updates ENUM('off','propose','auto_notify','auto') NOT NULL,
 level_c2 ENUM('off','propose','auto_notify','auto') NOT NULL,
 level_c3 ENUM('off','propose','auto_notify','auto') NOT NULL,
 level_c4 ENUM('off','propose','auto_notify','auto') NOT NULL,
 revision BIGINT UNSIGNED NOT NULL,
 stopped_at DATETIME NULL, stopped_by INT UNSIGNED NULL,
 updates_paused_at DATETIME NULL, updates_paused_until DATETIME NULL, updates_paused_by INT UNSIGNED NULL,
 updates_stopped_at DATETIME NULL, updates_stopped_by INT UNSIGNED NULL,
 updated_by INT UNSIGNED NULL, reason VARCHAR(255) NOT NULL, updated_at DATETIME NOT NULL,
 PRIMARY KEY(tenant_id,client_id),
 CONSTRAINT fk_client_autonomy_policies_tenant_id FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
 CONSTRAINT fk_client_autonomy_policies_client_id FOREIGN KEY(tenant_id,client_id) REFERENCES clients(tenant_id,id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE client_autonomy_consents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
 signer_name VARCHAR(128) NOT NULL, signer_email_sha256 CHAR(64) NULL,
 classes JSON NOT NULL, document_sha256 CHAR(64) NOT NULL,
 effective_at DATETIME NOT NULL, expires_at DATETIME NULL,
 recorded_by INT UNSIGNED NOT NULL, recorded_at DATETIME NOT NULL,
 revoked_at DATETIME NULL, revoked_by INT UNSIGNED NULL,
 PRIMARY KEY(id), KEY ix_client_autonomy_consents_client(tenant_id,client_id,id),
 CONSTRAINT fk_client_autonomy_consents_tenant_id FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
 CONSTRAINT fk_client_autonomy_consents_client_id FOREIGN KEY(tenant_id,client_id) REFERENCES clients(tenant_id,id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Append enum members; existing meanings and append-only triggers are unchanged.
ALTER TABLE ai_actions MODIFY COLUMN action_class ENUM('C0','C1','C2-updates','C2','C3','C4') NOT NULL,
 ADD COLUMN effective_level ENUM('off','propose','auto_notify','auto') NULL;

-- This records the release decision, never an acceptance or an action by a person.
INSERT INTO client_autonomy_policies
 (tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,updated_by,reason,updated_at)
 SELECT c.tenant_id,c.id,'auto','auto','auto','auto','auto','auto',1,NULL,
 'Release seed: owner decision of 2026-11-18',UTC_TIMESTAMP()
 FROM clients c JOIN tenants t ON t.id=c.tenant_id
 WHERE t.id=1 AND t.slug='8west';
