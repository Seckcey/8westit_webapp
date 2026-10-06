-- Additive permission ledger. Installs no membership and changes no ID role/session.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE customer_subject_access (
  reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_subject VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  generation INT UNSIGNED NOT NULL DEFAULT 1,
  status ENUM('active','revoked') NOT NULL,
  changed_by_user_id INT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_csa_principal (tenant_id,customer_id,issuer_subject),
  KEY ix_csa_subject (issuer_subject,status),
  CONSTRAINT fk_csa_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_csa_client FOREIGN KEY (client_id) REFERENCES clients(id),
  CONSTRAINT ck_csa_generation CHECK (generation BETWEEN 1 AND 2147483647),
  CONSTRAINT ck_csa_reference CHECK (reference REGEXP '^[a-f0-9]{32}$'),
  CONSTRAINT ck_csa_subject CHECK (issuer_subject REGEXP '^t[1-9][0-9]*u[1-9][0-9]*$'),
  CONSTRAINT ck_csa_role CHECK (customer_role IN ('client_owner','client_admin','client_staff','client_viewer'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE customer_subject_access_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  generation INT UNSIGNED NOT NULL,
  snapshot_json JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_csa_event (reference,generation),
  CONSTRAINT fk_csa_event FOREIGN KEY (reference) REFERENCES customer_subject_access(reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE customer_device_operations ADD COLUMN customer_access_json JSON NULL;
ALTER TABLE customer_portal_enrollments ADD COLUMN customer_access_json JSON NULL;
ALTER TABLE customer_security_orders ADD COLUMN customer_access_json JSON NULL;

DELIMITER $$
CREATE TRIGGER cdo_customer_access_immutable BEFORE UPDATE ON customer_device_operations FOR EACH ROW
BEGIN
  IF (OLD.customer_access_json IS NOT NULL AND NOT (NEW.customer_access_json <=> OLD.customer_access_json))
    OR ((OLD.identity_tenant_slug LIKE '@access:%' OR NEW.identity_tenant_slug LIKE '@access:%')
        AND NEW.identity_tenant_slug<>OLD.identity_tenant_slug)
    OR (NEW.customer_access_json IS NOT NULL AND (JSON_TYPE(NEW.customer_access_json)<>'OBJECT'
        OR NOT (NEW.identity_tenant_slug <=> CONCAT('@access:',JSON_UNQUOTE(JSON_EXTRACT(NEW.customer_access_json,'$.access.reference')))))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer access receipt context is immutable';
  END IF;
END$$
CREATE TRIGGER cpe_customer_access_immutable BEFORE UPDATE ON customer_portal_enrollments FOR EACH ROW
BEGIN
  IF (OLD.customer_access_json IS NOT NULL AND NOT (NEW.customer_access_json <=> OLD.customer_access_json))
    OR ((OLD.identity_tenant_slug LIKE '@access:%' OR NEW.identity_tenant_slug LIKE '@access:%')
        AND NEW.identity_tenant_slug<>OLD.identity_tenant_slug)
    OR (NEW.customer_access_json IS NOT NULL AND (JSON_TYPE(NEW.customer_access_json)<>'OBJECT'
        OR NOT (NEW.identity_tenant_slug <=> CONCAT('@access:',JSON_UNQUOTE(JSON_EXTRACT(NEW.customer_access_json,'$.access.reference')))))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer access receipt context is immutable';
  END IF;
END$$
CREATE TRIGGER cso_customer_access_immutable BEFORE UPDATE ON customer_security_orders FOR EACH ROW
BEGIN
  IF (OLD.customer_access_json IS NOT NULL AND NOT (NEW.customer_access_json <=> OLD.customer_access_json))
    OR ((OLD.identity_tenant_slug LIKE '@access:%' OR NEW.identity_tenant_slug LIKE '@access:%')
        AND NEW.identity_tenant_slug<>OLD.identity_tenant_slug)
    OR (NEW.customer_access_json IS NOT NULL AND (JSON_TYPE(NEW.customer_access_json)<>'OBJECT'
        OR NOT (NEW.identity_tenant_slug <=> CONCAT('@access:',JSON_UNQUOTE(JSON_EXTRACT(NEW.customer_access_json,'$.access.reference')))))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer access receipt context is immutable';
  END IF;
END$$
CREATE TRIGGER customer_subject_access_update BEFORE UPDATE ON customer_subject_access FOR EACH ROW
BEGIN
  IF NEW.reference<>OLD.reference OR NEW.tenant_id<>OLD.tenant_id OR NEW.client_id<>OLD.client_id
    OR NEW.customer_id<>OLD.customer_id OR NEW.issuer_subject<>OLD.issuer_subject
    OR NEW.created_at<>OLD.created_at OR NEW.generation<>OLD.generation+1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer access requires a new generation; its target is immutable';
  END IF;
END$$
CREATE TRIGGER customer_subject_access_no_delete BEFORE DELETE ON customer_subject_access FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Revoke customer access; preserve its history'$$
CREATE TRIGGER customer_subject_access_insert_event AFTER INSERT ON customer_subject_access FOR EACH ROW
  INSERT INTO customer_subject_access_events(reference,tenant_id,generation,snapshot_json)
    VALUES(NEW.reference,NEW.tenant_id,NEW.generation,JSON_OBJECT('client_id',NEW.client_id,'customer_id',NEW.customer_id,
      'subject',NEW.issuer_subject,'identity_tenant_slug',NEW.identity_tenant_slug,'identity_role',NEW.identity_role,
      'customer_role',NEW.customer_role,'status',NEW.status,'actor_user_id',NEW.changed_by_user_id,'reason',NEW.reason))$$
CREATE TRIGGER customer_subject_access_update_event AFTER UPDATE ON customer_subject_access FOR EACH ROW
  INSERT INTO customer_subject_access_events(reference,tenant_id,generation,snapshot_json)
    VALUES(NEW.reference,NEW.tenant_id,NEW.generation,JSON_OBJECT('client_id',NEW.client_id,'customer_id',NEW.customer_id,
      'subject',NEW.issuer_subject,'identity_tenant_slug',NEW.identity_tenant_slug,'identity_role',NEW.identity_role,
      'customer_role',NEW.customer_role,'status',NEW.status,'actor_user_id',NEW.changed_by_user_id,'reason',NEW.reason))$$
CREATE TRIGGER customer_subject_access_events_no_update BEFORE UPDATE ON customer_subject_access_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer access events are immutable'$$
CREATE TRIGGER customer_subject_access_events_no_delete BEFORE DELETE ON customer_subject_access_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer access events are immutable'$$
DELIMITER ;
