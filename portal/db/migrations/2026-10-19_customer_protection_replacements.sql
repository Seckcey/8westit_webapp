SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Apply only through the reviewed protected migration. Retain on source rollback. */
/* Additive Milepost original-unit replacement relationships (T04 P6). One immutable row binds an
   ORIGINAL benefit intent (its unit's allocation, protection resource and original request key, and
   the OLD physical binding, alias revision, agent and job) to the selected NEW intent of the same
   unit, with the actual tenant admin/tech requester, the reviewed package and the confirmation
   receipt. It is a reviewed staff request, never removal, installation or license proof. Its
   history is written by trigger. No Gateway call, key, provider effect or feature activation. */
CREATE TABLE IF NOT EXISTS customer_protection_replacements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  replacement_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  tenant_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_subject VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  replacement_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  original_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  original_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  original_allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  original_protection_resource_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  old_physical_binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  old_physical_binding_revision BIGINT UNSIGNED NOT NULL,
  old_device_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  old_agent_id INT UNSIGNED NOT NULL,
  old_deployment_id BIGINT UNSIGNED NOT NULL,
  new_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  new_physical_binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  new_physical_binding_revision BIGINT UNSIGNED NOT NULL,
  new_device_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  new_agent_id INT UNSIGNED NOT NULL,
  company_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mapping_revision BIGINT UNSIGNED NOT NULL,
  package_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  package_facts_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  confirmation_receipt_ref VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  requester_role ENUM('admin','tech') NOT NULL,
  scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  relationship_revision BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cpr_replacement (replacement_id),
  UNIQUE KEY uq_cpr_request_key (tenant_id, replacement_request_key),
  UNIQUE KEY uq_cpr_original (tenant_id, original_intent_id),
  UNIQUE KEY uq_cpr_new (tenant_id, new_intent_id),
  KEY ix_cpr_lookup (tenant_id, original_request_key, new_device_identity_sha256),
  CONSTRAINT fk_cpr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpr_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpr_original FOREIGN KEY (original_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpr_new FOREIGN KEY (new_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpr_old_binding FOREIGN KEY (old_physical_binding_id) REFERENCES customer_physical_bindings(binding_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpr_new_binding FOREIGN KEY (new_physical_binding_id) REFERENCES customer_physical_bindings(binding_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpr_old_deployment FOREIGN KEY (old_deployment_id) REFERENCES bitdefender_deployments(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cpr_scope CHECK (tenant_key = '8west' AND mapping_revision = 1 AND relationship_revision = 1
    AND original_intent_id <> new_intent_id AND old_physical_binding_id <> new_physical_binding_id
    AND old_device_identity_sha256 <> new_device_identity_sha256),
  CONSTRAINT ck_cpr_refs CHECK (replacement_id REGEXP '^[a-f0-9]{32}$' AND replacement_request_key REGEXP '^[a-f0-9]{32}$'
    AND original_intent_id REGEXP '^[a-f0-9]{32}$' AND original_request_key REGEXP '^[a-f0-9]{32}$'
    AND original_allocation_id REGEXP '^[a-f0-9]{32}$' AND original_protection_resource_id REGEXP '^[a-f0-9]{32}$'
    AND new_intent_id REGEXP '^[a-f0-9]{32}$' AND old_device_identity_sha256 REGEXP '^[a-f0-9]{64}$'
    AND new_device_identity_sha256 REGEXP '^[a-f0-9]{64}$' AND company_ref REGEXP '^cmp_[a-f0-9]{32}$'
    AND package_ref REGEXP '^pkg_[a-f0-9]{32}$' AND package_facts_hash REGEXP '^[a-f0-9]{64}$'
    AND confirmation_receipt_ref REGEXP '^bdc-[a-f0-9]{32}$' AND scope_sha256 REGEXP '^[a-f0-9]{64}$'),
  CONSTRAINT ck_cpr_member CHECK (member_subject REGEXP '^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$'
    AND identity_tenant REGEXP '^[a-z0-9][a-z0-9-]{1,62}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_protection_replacement_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  replacement_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  relationship_revision BIGINT UNSIGNED NOT NULL,
  snapshot_json JSON NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cpre_revision (replacement_id, relationship_revision),
  CONSTRAINT fk_cpre_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpre_replacement FOREIGN KEY (replacement_id) REFERENCES customer_protection_replacements(replacement_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER cpr_immutable BEFORE UPDATE ON customer_protection_replacements FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original-unit replacement relationships are immutable'$$
CREATE TRIGGER cpr_retained BEFORE DELETE ON customer_protection_replacements FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original-unit replacement relationships are retained'$$
CREATE TRIGGER cpr_insert_event AFTER INSERT ON customer_protection_replacements FOR EACH ROW
  INSERT INTO customer_protection_replacement_events (tenant_id, replacement_id, relationship_revision, snapshot_json, created_at)
    VALUES (NEW.tenant_id, NEW.replacement_id, NEW.relationship_revision, JSON_OBJECT('original_intent_id', NEW.original_intent_id,
      'new_intent_id', NEW.new_intent_id, 'original_allocation_id', NEW.original_allocation_id, 'requested_by', NEW.requested_by), NEW.created_at)$$
CREATE TRIGGER cpre_append_only BEFORE UPDATE ON customer_protection_replacement_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original-unit replacement history is append-only'$$
CREATE TRIGGER cpre_retained BEFORE DELETE ON customer_protection_replacement_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original-unit replacement history is retained'$$
DELIMITER ;
