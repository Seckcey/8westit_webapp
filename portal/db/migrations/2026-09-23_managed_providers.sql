SET NAMES utf8mb4;
SET time_zone = '+00:00';
-- Explicit provider ownership; root coordinator renews a bounded eligibility lease.
CREATE TABLE IF NOT EXISTS suite_managed_providers (
  tenant_id INT UNSIGNED NOT NULL,
  issuer_tenant_id INT UNSIGNED NOT NULL,
  provider_slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  owner_user_id INT UNSIGNED NOT NULL,
  owner_subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  lease_until DATETIME NOT NULL,
  PRIMARY KEY (tenant_id),
  UNIQUE KEY uq_suite_managed_provider_issuer (issuer_tenant_id),
  UNIQUE KEY uq_suite_managed_provider_slug (provider_slug),
  CONSTRAINT fk_suite_managed_provider_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_suite_managed_provider_owner FOREIGN KEY (owner_user_id) REFERENCES users(id),
  CONSTRAINT ck_suite_managed_provider_external CHECK (
    provider_slug REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'
    AND provider_slug NOT IN ('8west','internal') AND issuer_tenant_id > 0
    AND owner_subject REGEXP '^t[1-9][0-9]*u[1-9][0-9]*$'
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
DELIMITER $$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_immutable
BEFORE UPDATE ON suite_managed_providers FOR EACH ROW
BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.issuer_tenant_id <=> OLD.issuer_tenant_id)
    OR NOT (NEW.provider_slug <=> OLD.provider_slug) OR NOT (NEW.owner_user_id <=> OLD.owner_user_id)
    OR NOT (NEW.owner_subject <=> OLD.owner_subject) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'provider ownership is immutable';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_no_delete
BEFORE DELETE ON suite_managed_providers FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'provider ownership cannot be deleted'$$
DELIMITER ;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_insert_guard
BEFORE INSERT ON suite_managed_providers FOR EACH ROW
BEGIN
  IF NEW.lease_until>UTC_TIMESTAMP()+INTERVAL 300 SECOND OR NOT EXISTS (
    SELECT 1 FROM tenants t JOIN users u ON u.tenant_id=t.id
     WHERE t.id=NEW.tenant_id AND BINARY t.slug=BINARY NEW.provider_slug
       AND u.id=NEW.owner_user_id AND u.is_active=1 AND u.role IN ('admin')
       AND BINARY u.suite_subject=BINARY NEW.owner_subject AND t.status='active'
  ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='provider ownership or lease invalid'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_lease_guard
BEFORE UPDATE ON suite_managed_providers FOR EACH ROW
BEGIN
  IF NEW.lease_until>UTC_TIMESTAMP()+INTERVAL 300 SECOND THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='provider lease exceeds authorization window';
  END IF;
END$$
DELIMITER ;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS trg_mci_provider_migration_block
BEFORE INSERT ON managed_customer_identity_outbox FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='provider migration incomplete'$$
DROP TRIGGER IF EXISTS trg_mci_outbox_insert_guard$$
CREATE TRIGGER trg_mci_outbox_insert_guard
BEFORE INSERT ON managed_customer_identity_outbox
FOR EACH ROW
BEGIN
  DECLARE binding_slug VARCHAR(63);
  DECLARE binding_report VARCHAR(190);
  DECLARE binding_invite VARCHAR(190);
  DECLARE binding_role VARCHAR(32);
  DECLARE previous_version INT UNSIGNED;
  DECLARE payload_display_name TEXT;
  DECLARE payload_occurred_at VARCHAR(32);
  DECLARE payload_occurred_datetime DATETIME;
  IF JSON_VALID(NEW.payload_json) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity payload is not valid JSON';
  END IF;
  SET binding_slug = (
    SELECT identity_tenant_slug FROM managed_customer_identity_bindings
     WHERE tenant_id = NEW.tenant_id AND suite_customer_id = NEW.suite_customer_id
  );
  SET binding_report = (
    SELECT weekly_report_email FROM managed_customer_identity_bindings
     WHERE tenant_id = NEW.tenant_id AND suite_customer_id = NEW.suite_customer_id
  );
  SET binding_invite = (
    SELECT owner_invite_email FROM managed_customer_identity_bindings
     WHERE tenant_id = NEW.tenant_id AND suite_customer_id = NEW.suite_customer_id
  );
  SET binding_role = (
    SELECT owner_role FROM managed_customer_identity_bindings
     WHERE tenant_id = NEW.tenant_id AND suite_customer_id = NEW.suite_customer_id
  );
  IF JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$')) <> 'OBJECT'
    OR JSON_LENGTH(NEW.payload_json) <> 12
    OR JSON_CONTAINS_PATH(
      NEW.payload_json,
      'all',
      '$.schema_version',
      '$.provider_tenant_slug',
      '$.customer_id',
      '$.source_version',
      '$.display_name',
      '$.status',
      '$.identity_tenant_slug',
      '$.weekly_report_email',
      '$.owner_invite_email',
      '$.owner_role',
      '$.event_id',
      '$.occurred_at'
    ) <> 1
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.schema_version')) <> 'INTEGER'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.provider_tenant_slug')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.customer_id')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.source_version')) <> 'INTEGER'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.display_name')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.status')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.identity_tenant_slug')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.weekly_report_email')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.owner_invite_email')) NOT IN ('NULL', 'STRING')
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.owner_role')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.event_id')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.occurred_at')) <> 'STRING'
    OR JSON_EXTRACT(NEW.payload_json, '$.schema_version') <> 2
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.provider_tenant_slug')) <=>
        (SELECT slug FROM tenants WHERE id=NEW.tenant_id))
    OR (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.provider_tenant_slug')) <> '8west' AND NOT EXISTS (
        SELECT 1 FROM suite_managed_providers p JOIN tenants t ON t.id=p.tenant_id
        JOIN users u ON u.tenant_id=p.tenant_id AND u.id=p.owner_user_id
        WHERE p.tenant_id=NEW.tenant_id AND p.provider_slug=t.slug AND t.status='active'
          AND u.is_active=1 AND u.role='admin' AND BINARY u.suite_subject=BINARY p.owner_subject
          AND p.lease_until>UTC_TIMESTAMP()
    ))
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.customer_id')) <=> NEW.suite_customer_id)
    OR NOT (JSON_EXTRACT(NEW.payload_json, '$.source_version') <=> NEW.source_version)
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.status')) <=> NEW.status)
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.event_id')) <=> NEW.event_id)
    OR JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.owner_role')) <> 'client_owner'
    OR binding_slug IS NULL
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.identity_tenant_slug')) <=> binding_slug)
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.weekly_report_email')) <=> binding_report)
    OR NOT (
      (binding_invite IS NULL
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.owner_invite_email')) = 'NULL')
      OR (binding_invite IS NOT NULL
        AND JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.owner_invite_email')) <=> binding_invite)
    )
    OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.owner_role')) <=> binding_role) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity payload conflicts with binding';
  END IF;
  SET payload_display_name = JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.display_name'));
  IF payload_display_name = ''
    OR NOT (TRIM(payload_display_name) <=> payload_display_name)
    OR CHAR_LENGTH(payload_display_name) > 128
    OR payload_display_name REGEXP '[[:cntrl:]]' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity display name is invalid';
  END IF;
  SET payload_occurred_at = JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.occurred_at'));
  IF payload_occurred_at NOT REGEXP '^[1-9][0-9]{3}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])T([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]Z$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity occurred at is invalid';
  END IF;
  IF CAST(SUBSTRING(payload_occurred_at, 9, 2) AS UNSIGNED)
      > DAY(LAST_DAY(CONCAT(SUBSTRING(payload_occurred_at, 1, 7), '-01'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity occurred at is invalid';
  END IF;
  SET payload_occurred_datetime = STR_TO_DATE(payload_occurred_at, '%Y-%m-%dT%H:%i:%sZ');
  IF payload_occurred_datetime IS NULL
    OR DATE_FORMAT(payload_occurred_datetime, '%Y-%m-%dT%H:%i:%sZ') <> payload_occurred_at
    OR payload_occurred_datetime > UTC_TIMESTAMP() + INTERVAL 300 SECOND THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity occurred at is invalid';
  END IF;
  SET previous_version = (
    SELECT MAX(source_version) FROM managed_customer_identity_outbox
     WHERE tenant_id = NEW.tenant_id AND suite_customer_id = NEW.suite_customer_id
  );
  IF (previous_version IS NULL AND (NEW.source_version <> 1 OR NEW.status <> 'active'))
    OR (previous_version IS NOT NULL AND NEW.source_version <> previous_version + 1) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity source version is not next';
  END IF;
END$$
DROP TRIGGER trg_mci_provider_migration_block$$
DELIMITER ;
