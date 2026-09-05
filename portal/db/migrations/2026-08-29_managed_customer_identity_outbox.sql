/*
  Milepost — managed-customer identity binding + destination-specific v2 outbox.

  ADDITIVE and empty by design. This migration creates no binding, event, tenant, user,
  invitation, report, billing record, endpoint action, sender, schedule, or configuration.
  The established Safeharbor v1 managed-customer path is separate and unchanged.
*/
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS managed_customer_identity_bindings (
  tenant_id                INT UNSIGNED NOT NULL,
  suite_customer_id        CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant_slug     VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  weekly_report_email      VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  owner_invite_email       VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
  owner_role               VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'client_owner',
  created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, suite_customer_id),
  UNIQUE KEY uq_mci_binding_customer (suite_customer_id),
  UNIQUE KEY uq_mci_binding_slug (identity_tenant_slug),
  CONSTRAINT fk_mci_binding_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT chk_mci_binding_customer_uuid CHECK (
    suite_customer_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
    AND suite_customer_id <> '4ebaeefa-b101-47f8-ac76-e49ab309d272'
  ),
  CONSTRAINT chk_mci_binding_slug CHECK (
    identity_tenant_slug REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'
    AND identity_tenant_slug <> '8west'
    AND identity_tenant_slug <> 'internal'
    AND identity_tenant_slug <> 'admin'
    AND identity_tenant_slug <> 'administrator'
    AND identity_tenant_slug <> 'api'
    AND identity_tenant_slug <> 'billing'
    AND identity_tenant_slug <> 'support'
    AND identity_tenant_slug <> 'help'
    AND identity_tenant_slug <> 'security'
    AND identity_tenant_slug <> 'login'
    AND identity_tenant_slug <> 'signup'
    AND identity_tenant_slug <> 'account'
    AND identity_tenant_slug <> 'accounts'
    AND identity_tenant_slug <> 'system'
    AND identity_tenant_slug <> 'root'
    AND identity_tenant_slug <> 'staff'
    AND identity_tenant_slug <> 'test'
    AND identity_tenant_slug <> 'demo'
    AND identity_tenant_slug <> 'www'
    AND identity_tenant_slug <> 'mail'
    AND identity_tenant_slug <> 'id'
    AND identity_tenant_slug <> 'sso'
    AND identity_tenant_slug <> 'auth'
  ),
  CONSTRAINT chk_mci_binding_report_email CHECK (
    weekly_report_email REGEXP '^[a-z0-9.!#$%&''*+/=?^_{}|~-]+@[a-z0-9.-]+[.][a-z0-9-]+$'
  ),
  CONSTRAINT chk_mci_binding_invite_email CHECK (
    owner_invite_email IS NULL
    OR owner_invite_email REGEXP '^[a-z0-9.!#$%&''*+/=?^_{}|~-]+@[a-z0-9.-]+[.][a-z0-9-]+$'
  ),
  CONSTRAINT chk_mci_binding_owner_role CHECK (owner_role = 'client_owner')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TRIGGER trg_mci_binding_no_update
BEFORE UPDATE ON managed_customer_identity_bindings
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity binding is immutable';

CREATE TRIGGER trg_mci_binding_no_delete
BEFORE DELETE ON managed_customer_identity_bindings
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity binding is immutable';

CREATE TABLE IF NOT EXISTS managed_customer_identity_outbox (
  id                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                INT UNSIGNED NOT NULL,
  suite_customer_id        CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_id                 CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version           INT UNSIGNED NOT NULL,
  status                   ENUM('active','inactive') NOT NULL,
  payload_json             MEDIUMTEXT NOT NULL,
  attempts                 INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts             INT UNSIGNED NOT NULL DEFAULT 10,
  error_code               VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  http_status              SMALLINT UNSIGNED NULL,
  next_attempt_at          DATETIME NOT NULL,
  delivered_at             DATETIME NULL,
  dead_lettered_at         DATETIME NULL,
  created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mci_outbox_event (event_id),
  UNIQUE KEY uq_mci_outbox_version (tenant_id, suite_customer_id, source_version),
  KEY ix_mci_outbox_due (tenant_id, delivered_at, dead_lettered_at, next_attempt_at, id),
  CONSTRAINT fk_mci_outbox_binding
    FOREIGN KEY (tenant_id, suite_customer_id)
    REFERENCES managed_customer_identity_bindings(tenant_id, suite_customer_id) ON DELETE RESTRICT,
  CONSTRAINT chk_mci_outbox_customer_uuid CHECK (
    suite_customer_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
    AND suite_customer_id <> '4ebaeefa-b101-47f8-ac76-e49ab309d272'
  ),
  CONSTRAINT chk_mci_outbox_event_uuid CHECK (
    event_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
  ),
  CONSTRAINT chk_mci_outbox_version CHECK (source_version > 0),
  CONSTRAINT chk_mci_outbox_attempts CHECK (max_attempts > 0 AND attempts <= max_attempts),
  CONSTRAINT chk_mci_outbox_http_status CHECK (
    http_status IS NULL OR (http_status >= 100 AND http_status <= 599)
  ),
  CONSTRAINT chk_mci_outbox_delivery_terminal CHECK (
    delivered_at IS NULL OR dead_lettered_at IS NULL
  ),
  CONSTRAINT chk_mci_outbox_error_code CHECK (
    error_code = '' OR error_code REGEXP '^[a-z0-9_:-]{1,64}$'
  ),
  CONSTRAINT chk_mci_outbox_payload CHECK (payload_json <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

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
    OR JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.provider_tenant_slug')) <> '8west'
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
END;

CREATE TRIGGER trg_mci_outbox_business_immutable
BEFORE UPDATE ON managed_customer_identity_outbox
FOR EACH ROW
BEGIN
  IF NOT (NEW.id <=> OLD.id)
    OR NOT (NEW.tenant_id <=> OLD.tenant_id)
    OR NOT (NEW.suite_customer_id <=> OLD.suite_customer_id)
    OR NOT (NEW.event_id <=> OLD.event_id)
    OR NOT (NEW.source_version <=> OLD.source_version)
    OR NOT (NEW.status <=> OLD.status)
    OR NOT (NEW.payload_json <=> OLD.payload_json)
    OR NOT (NEW.created_at <=> OLD.created_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity business event is immutable';
  END IF;
END;

CREATE TRIGGER trg_mci_outbox_no_delete
BEFORE DELETE ON managed_customer_identity_outbox
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity event is immutable';
