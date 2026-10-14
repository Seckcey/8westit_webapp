SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Apply only through the reviewed protected migration. Retain on source rollback. */
/* Additive Milepost SBE employee attribution (joint v2 SBE). One immutable row beside ONE existing
   customer_benefit_owner_requests row keeps the actual requesting owner or administrator (actor) and
   the ID-verified selected employee (beneficiary) apart, with their separate current versions, the
   device and selection provenance and the employee request key. The owner request, its payload,
   role and keys are unchanged. No role, grant, job, Gateway call, key or feature activation. */
CREATE TABLE IF NOT EXISTS customer_benefit_employee_attributions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  attribution_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  owner_request_id BIGINT UNSIGNED NOT NULL,
  owner_request_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_subject VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_role ENUM('client_owner','client_admin') NOT NULL,
  actor_member_version VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  beneficiary_subject VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  beneficiary_member_version VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_version VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  computer ENUM('new_computer','same_computer') NOT NULL,
  device_reference_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  same_as_device_reference_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  employee_reference_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference_expires_at DATETIME NOT NULL,
  selection_issued_at DATETIME NOT NULL,
  selection_expires_at DATETIME NOT NULL,
  attribution_revision BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cbea_attribution (attribution_id),
  UNIQUE KEY uq_cbea_owner_request (tenant_id, owner_request_id),
  UNIQUE KEY uq_cbea_request (tenant_id, client_id, request_hash),
  KEY ix_cbea_beneficiary (tenant_id, customer_id, beneficiary_subject),
  CONSTRAINT fk_cbea_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbea_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbea_owner_request FOREIGN KEY (owner_request_id) REFERENCES customer_benefit_owner_requests(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cbea_scope CHECK (attribution_revision = 1 AND selection_issued_at < selection_expires_at
    AND selection_expires_at <= reference_expires_at AND created_at < selection_expires_at
    AND (computer = 'same_computer') = (same_as_device_reference_sha256 IS NOT NULL)),
  CONSTRAINT ck_cbea_refs CHECK (attribution_id REGEXP '^[a-f0-9]{32}$' AND owner_request_reference REGEXP '^[a-f0-9]{32}$'
    AND request_hash REGEXP '^[a-f0-9]{64}$' AND device_reference_sha256 REGEXP '^[a-f0-9]{64}$'
    AND employee_reference_sha256 REGEXP '^[a-f0-9]{64}$'
    AND (same_as_device_reference_sha256 IS NULL OR same_as_device_reference_sha256 REGEXP '^[a-f0-9]{64}$')),
  CONSTRAINT ck_cbea_subjects CHECK (actor_subject REGEXP '^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$'
    AND beneficiary_subject REGEXP '^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$'
    AND identity_tenant REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'),
  CONSTRAINT ck_cbea_versions CHECK (actor_member_version REGEXP '^[1-9][0-9]{0,19}$'
    AND beneficiary_member_version REGEXP '^[1-9][0-9]{0,19}$' AND tenant_version REGEXP '^[1-9][0-9]{0,19}$'
    AND actor_session_version = CONCAT(actor_member_version, '.', tenant_version))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER cbea_owner_request_equal BEFORE INSERT ON customer_benefit_employee_attributions FOR EACH ROW
BEGIN
  IF SUBSTRING_INDEX(NEW.beneficiary_subject, 'u', 1) <> SUBSTRING_INDEX(NEW.actor_subject, 'u', 1)
    OR NOT EXISTS (SELECT 1 FROM customer_benefit_owner_requests r WHERE r.id = NEW.owner_request_id
      AND r.tenant_id = NEW.tenant_id AND r.client_id = NEW.client_id AND r.customer_id = NEW.customer_id
      AND r.agent_id = NEW.agent_id AND r.identity_tenant = NEW.identity_tenant AND r.member_subject = NEW.actor_subject
      AND r.member_session_version = NEW.actor_session_version AND r.member_role = NEW.actor_role
      AND r.computer = NEW.computer AND r.reference = NEW.owner_request_reference AND r.request_hash = NEW.request_hash
      AND r.superseded_at IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An employee attribution must equal its current owner request';
  END IF;
END$$
CREATE TRIGGER cbea_immutable BEFORE UPDATE ON customer_benefit_employee_attributions FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Employee attributions are immutable'$$
CREATE TRIGGER cbea_retained BEFORE DELETE ON customer_benefit_employee_attributions FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Employee attributions are retained'$$
DELIMITER ;
