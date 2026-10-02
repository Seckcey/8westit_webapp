-- Additive. Empty provenance admits nobody; existing dispatch allowlists remain unchanged.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE business_customer_signups (
  signup_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  suite_customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  display_name VARCHAR(128) NOT NULL,
  verified_email VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verified_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (signup_id),
  UNIQUE KEY uq_business_signup_customer (suite_customer_id),
  UNIQUE KEY uq_business_signup_email (tenant_id,verified_email),
  CONSTRAINT fk_business_signup_binding FOREIGN KEY (tenant_id,suite_customer_id)
    REFERENCES managed_customer_identity_bindings(tenant_id,suite_customer_id) ON DELETE RESTRICT,
  CONSTRAINT ck_business_signup_id CHECK (signup_id REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
DELIMITER $$
CREATE TRIGGER business_signup_insert_guard BEFORE INSERT ON business_customer_signups FOR EACH ROW
BEGIN
  IF SUBSTRING_INDEX(SESSION_USER(),'@',1)<>'milepost_signup_worker'
    OR NEW.verified_at>UTC_TIMESTAMP()+INTERVAL 60 SECOND OR NOT EXISTS (
    SELECT 1 FROM tenants t JOIN managed_customer_identity_bindings b ON b.tenant_id=t.id
    JOIN managed_customer_identity_outbox o ON o.tenant_id=b.tenant_id AND o.suite_customer_id=b.suite_customer_id
    WHERE t.id=NEW.tenant_id AND BINARY t.slug=BINARY '8west' AND t.status='active'
      AND BINARY b.suite_customer_id=BINARY NEW.suite_customer_id
      AND BINARY b.identity_tenant_slug=BINARY CONCAT('customer-',SUBSTRING(NEW.signup_id,1,24))
      AND BINARY b.weekly_report_email=BINARY NEW.verified_email AND BINARY b.owner_invite_email=BINARY NEW.verified_email
      AND b.owner_role='client_owner' AND o.source_version=1 AND o.status='active'
      AND o.created_at>=NEW.verified_at
      AND BINARY JSON_UNQUOTE(JSON_EXTRACT(o.payload_json,'$.display_name'))=BINARY NEW.display_name
  ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='business signup provenance refused'; END IF;
END$$
CREATE TRIGGER business_signup_no_update BEFORE UPDATE ON business_customer_signups FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='business signup provenance is immutable'$$
CREATE TRIGGER business_signup_no_delete BEFORE DELETE ON business_customer_signups FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='business signup provenance is immutable'$$
DELIMITER ;
