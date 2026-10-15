SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Additive Milepost benefit-protection records (T04 P6): the customer owner's protection requests,
   permanent physical bindings, enrollment aliases, untrusted inventory observations and the retained
   selected-install intent.
   No job, provider ID, private link, credential or feature activation. Rows are retained on code
   rollback. Production application requires separate protected migration approval. */
CREATE TABLE IF NOT EXISTS customer_benefit_owner_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  identity_tenant VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_subject VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_role ENUM('client_owner','client_admin') NOT NULL,
  computer ENUM('new_computer','same_computer') NOT NULL,
  same_as_binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  candidates_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL,
  superseded_at DATETIME NULL,
  current_agent_id INT UNSIGNED GENERATED ALWAYS AS (IF(superseded_at IS NULL, agent_id, NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cbor_reference (tenant_id, reference),
  UNIQUE KEY uq_cbor_request (tenant_id, client_id, request_hash),
  UNIQUE KEY uq_cbor_current (tenant_id, current_agent_id),
  KEY ix_cbor_agent (tenant_id, agent_id),
  CONSTRAINT fk_cbor_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbor_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cbor_member CHECK (member_subject REGEXP '^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$'
    AND identity_tenant REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'
    AND member_session_version REGEXP '^[1-9][0-9]{0,19}[.][1-9][0-9]{0,19}$'),
  CONSTRAINT ck_cbor_refs CHECK (reference REGEXP '^[a-f0-9]{32}$' AND request_hash REGEXP '^[a-f0-9]{64}$'
    AND candidates_sha256 REGEXP '^[a-f0-9]{64}$'),
  CONSTRAINT ck_cbor_computer CHECK ((computer = 'same_computer') = (same_as_binding_id IS NOT NULL)
    AND (same_as_binding_id IS NULL OR same_as_binding_id REGEXP '^[a-f0-9]{32}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_physical_bindings (
  binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  binding_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_kind ENUM('owner_declared_new_computer') NOT NULL,
  owner_request_id BIGINT UNSIGNED NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  created_by_role ENUM('admin','tech') NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (binding_id),
  UNIQUE KEY uq_cpb_sha (binding_sha256),
  KEY ix_cpb_customer (tenant_id, customer_id),
  CONSTRAINT fk_cpb_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpb_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpb_request FOREIGN KEY (owner_request_id) REFERENCES customer_benefit_owner_requests(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cpb_id CHECK (binding_id REGEXP '^[a-f0-9]{32}$' AND binding_id <> '00000000000000000000000000000000'),
  CONSTRAINT ck_cpb_namespace CHECK (binding_sha256 = SHA2(CONCAT('milepost-physical-binding-v1', CHAR(10 USING ascii), binding_id), 256))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_physical_binding_aliases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  agent_uid_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_kind ENUM('owner_declared_new_computer','owner_declared_same_computer') NOT NULL,
  owner_request_id BIGINT UNSIGNED NOT NULL,
  attested_by_user_id INT UNSIGNED NOT NULL,
  attested_by_role ENUM('admin','tech') NOT NULL,
  supersedes_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  superseded_at DATETIME NULL,
  current_binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin
    GENERATED ALWAYS AS (IF(superseded_at IS NULL, binding_id, NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cpba_agent (tenant_id, agent_id),
  UNIQUE KEY uq_cpba_current (current_binding_id),
  UNIQUE KEY uq_cpba_supersedes (supersedes_id),
  KEY ix_cpba_binding (tenant_id, binding_id),
  CONSTRAINT fk_cpba_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpba_binding FOREIGN KEY (binding_id) REFERENCES customer_physical_bindings(binding_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpba_request FOREIGN KEY (owner_request_id) REFERENCES customer_benefit_owner_requests(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpba_supersedes FOREIGN KEY (supersedes_id) REFERENCES customer_physical_binding_aliases(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cpba_uid CHECK (agent_uid_sha256 REGEXP '^[a-f0-9]{64}$'),
  CONSTRAINT ck_cpba_evidence CHECK ((evidence_kind = 'owner_declared_new_computer') = (supersedes_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_physical_observations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  inventory_updated_at DATETIME NULL,
  manufacturer VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  model VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  serial VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  serial_class ENUM('usable','missing','placeholder','virtual','unusable') NOT NULL,
  recorded_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_cpo_binding (tenant_id, binding_id, id),
  KEY ix_cpo_lookup (tenant_id, customer_id, serial_class, serial),
  CONSTRAINT fk_cpo_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpo_binding FOREIGN KEY (binding_id) REFERENCES customer_physical_bindings(binding_id) ON DELETE RESTRICT,
  CONSTRAINT ck_cpo_text CHECK (manufacturer REGEXP '^[ -~]{0,64}$' AND model REGEXP '^[ -~]{0,64}$' AND serial REGEXP '^[ -~]{0,64}$'),
  CONSTRAINT ck_cpo_class CHECK ((serial_class IN ('missing','unusable')) = (serial = ''))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_benefit_protection_intents (
  intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  tenant_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_subject VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  allocation_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  physical_binding_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  physical_binding_revision BIGINT UNSIGNED NOT NULL,
  device_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  requester_role ENUM('admin','tech') NOT NULL,
  company_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mapping_revision BIGINT UNSIGNED NOT NULL,
  package_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  package_facts_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  package_facts JSON NOT NULL,
  review_expires_at DATETIME NOT NULL,
  confirmation_receipt_ref VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  correlation_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  owner_request_id BIGINT UNSIGNED NOT NULL,
  allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  protection_resource_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  deployment_id BIGINT UNSIGNED NULL,
  job_id INT UNSIGNED NULL,
  disposition ENUM('recorded','job_created','start_closed') NOT NULL,
  gateway_outcome ENUM('pending','started','active','shared','unknown','refused','conflict') NOT NULL,
  intent_revision BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (intent_id),
  UNIQUE KEY uq_cbpi_key (tenant_id, allocation_request_key),
  UNIQUE KEY uq_cbpi_receipt (tenant_id, confirmation_receipt_ref),
  UNIQUE KEY uq_cbpi_deployment (tenant_id, deployment_id),
  KEY ix_cbpi_customer (tenant_id, customer_id),
  KEY ix_cbpi_binding (tenant_id, physical_binding_id),
  CONSTRAINT fk_cbpi_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbpi_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbpi_binding FOREIGN KEY (physical_binding_id) REFERENCES customer_physical_bindings(binding_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbpi_alias FOREIGN KEY (physical_binding_revision) REFERENCES customer_physical_binding_aliases(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbpi_deployment FOREIGN KEY (deployment_id) REFERENCES bitdefender_deployments(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cbpi_owner_request FOREIGN KEY (owner_request_id) REFERENCES customer_benefit_owner_requests(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cbpi_scope CHECK (tenant_key = '8west' AND mapping_revision = 1 AND intent_revision >= 1),
  CONSTRAINT ck_cbpi_refs CHECK (intent_id REGEXP '^[a-f0-9]{32}$' AND allocation_request_key REGEXP '^[a-f0-9]{32}$'
    AND request_sha256 REGEXP '^[a-f0-9]{64}$' AND device_identity_sha256 REGEXP '^[a-f0-9]{64}$'
    AND company_ref REGEXP '^cmp_[a-f0-9]{32}$' AND package_ref REGEXP '^pkg_[a-f0-9]{32}$'
    AND package_facts_hash REGEXP '^[a-f0-9]{64}$' AND confirmation_receipt_ref REGEXP '^bdc-[a-f0-9]{32}$'
    AND (allocation_id IS NULL OR allocation_id REGEXP '^[a-f0-9]{32}$')
    AND (protection_resource_id IS NULL OR protection_resource_id REGEXP '^[a-f0-9]{32}$')),
  CONSTRAINT ck_cbpi_member CHECK (member_subject REGEXP '^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$'
    AND identity_tenant REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'),
  CONSTRAINT ck_cbpi_job CHECK ((disposition = 'job_created') = (deployment_id IS NOT NULL AND job_id IS NOT NULL)
    AND (disposition <> 'job_created' OR (allocation_id IS NOT NULL AND protection_resource_id IS NOT NULL)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_benefit_protection_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  intent_revision BIGINT UNSIGNED NOT NULL,
  snapshot_json JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cbpe_revision (intent_id, intent_revision),
  CONSTRAINT fk_cbpe_intent FOREIGN KEY (intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER cpb_immutable BEFORE UPDATE ON customer_physical_bindings FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Physical bindings are permanent'$$
CREATE TRIGGER cpb_retained BEFORE DELETE ON customer_physical_bindings FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Physical bindings are retained'$$
CREATE TRIGGER cpba_supersede_only BEFORE UPDATE ON customer_physical_binding_aliases FOR EACH ROW
BEGIN
  IF NEW.id <> OLD.id OR NEW.tenant_id <> OLD.tenant_id OR NEW.binding_id <> OLD.binding_id OR NEW.agent_id <> OLD.agent_id
    OR NEW.agent_uid_sha256 <> OLD.agent_uid_sha256 OR NEW.evidence_kind <> OLD.evidence_kind
    OR NEW.owner_request_id <> OLD.owner_request_id
    OR NOT (NEW.attested_by_user_id <=> OLD.attested_by_user_id) OR NEW.attested_by_role <> OLD.attested_by_role
    OR NOT (NEW.supersedes_id <=> OLD.supersedes_id) OR NEW.created_at <> OLD.created_at
    OR OLD.superseded_at IS NOT NULL OR NEW.superseded_at IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An enrollment alias can only be superseded once';
  END IF;
END$$
CREATE TRIGGER cpba_retained BEFORE DELETE ON customer_physical_binding_aliases FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enrollment aliases are retained'$$
CREATE TRIGGER cpo_append_only BEFORE UPDATE ON customer_physical_observations FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Inventory observations are append-only'$$
CREATE TRIGGER cpo_retained BEFORE DELETE ON customer_physical_observations FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Inventory observations are retained'$$
CREATE TRIGGER cbpi_facts_immutable BEFORE UPDATE ON customer_benefit_protection_intents FOR EACH ROW
BEGIN
  IF NEW.intent_id <> OLD.intent_id OR NEW.tenant_id <> OLD.tenant_id OR NEW.tenant_key <> OLD.tenant_key
    OR NEW.client_id <> OLD.client_id OR NEW.customer_id <> OLD.customer_id OR NEW.identity_tenant <> OLD.identity_tenant
    OR NEW.member_subject <> OLD.member_subject OR NEW.allocation_request_key <> OLD.allocation_request_key
    OR NEW.request_sha256 <> OLD.request_sha256 OR NEW.physical_binding_id <> OLD.physical_binding_id
    OR NEW.physical_binding_revision <> OLD.physical_binding_revision OR NEW.device_identity_sha256 <> OLD.device_identity_sha256
    OR NEW.agent_id <> OLD.agent_id OR NEW.requested_by <> OLD.requested_by OR NEW.requester_role <> OLD.requester_role
    OR NEW.company_ref <> OLD.company_ref OR NEW.mapping_revision <> OLD.mapping_revision OR NEW.package_ref <> OLD.package_ref
    OR NEW.package_facts_hash <> OLD.package_facts_hash OR NOT (NEW.package_facts <=> OLD.package_facts)
    OR NEW.review_expires_at <> OLD.review_expires_at OR NEW.confirmation_receipt_ref <> OLD.confirmation_receipt_ref
    OR NEW.correlation_id <> OLD.correlation_id OR NEW.created_at <> OLD.created_at
    OR NEW.owner_request_id <> OLD.owner_request_id
    OR NEW.intent_revision <> OLD.intent_revision + 1
    OR (OLD.allocation_id IS NOT NULL AND NOT (NEW.allocation_id <=> OLD.allocation_id))
    OR (OLD.protection_resource_id IS NOT NULL AND NOT (NEW.protection_resource_id <=> OLD.protection_resource_id))
    OR (OLD.deployment_id IS NOT NULL AND NOT (NEW.deployment_id <=> OLD.deployment_id))
    OR (OLD.job_id IS NOT NULL AND NOT (NEW.job_id <=> OLD.job_id))
    OR (OLD.disposition <> 'recorded' AND NEW.disposition <> OLD.disposition) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Benefit intent facts are immutable; only its outcome advances';
  END IF;
END$$
CREATE TRIGGER cbpi_retained BEFORE DELETE ON customer_benefit_protection_intents FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Benefit intents are retained'$$
CREATE TRIGGER cbpi_insert_event AFTER INSERT ON customer_benefit_protection_intents FOR EACH ROW
  INSERT INTO customer_benefit_protection_events (tenant_id, intent_id, intent_revision, snapshot_json)
    VALUES (NEW.tenant_id, NEW.intent_id, NEW.intent_revision, JSON_OBJECT('disposition', NEW.disposition,
      'gateway_outcome', NEW.gateway_outcome, 'allocation_id', NEW.allocation_id, 'deployment_id', NEW.deployment_id))$$
CREATE TRIGGER cbpi_update_event AFTER UPDATE ON customer_benefit_protection_intents FOR EACH ROW
  INSERT INTO customer_benefit_protection_events (tenant_id, intent_id, intent_revision, snapshot_json)
    VALUES (NEW.tenant_id, NEW.intent_id, NEW.intent_revision, JSON_OBJECT('disposition', NEW.disposition,
      'gateway_outcome', NEW.gateway_outcome, 'allocation_id', NEW.allocation_id, 'deployment_id', NEW.deployment_id))$$
CREATE TRIGGER cbpe_append_only BEFORE UPDATE ON customer_benefit_protection_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Benefit intent history is append-only'$$
CREATE TRIGGER cbpe_retained BEFORE DELETE ON customer_benefit_protection_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Benefit intent history is retained'$$
CREATE TRIGGER cbor_supersede_only BEFORE UPDATE ON customer_benefit_owner_requests FOR EACH ROW
BEGIN
  IF NEW.id <> OLD.id OR NEW.tenant_id <> OLD.tenant_id OR NEW.client_id <> OLD.client_id OR NEW.customer_id <> OLD.customer_id
    OR NEW.agent_id <> OLD.agent_id OR NEW.identity_tenant <> OLD.identity_tenant OR NEW.member_subject <> OLD.member_subject
    OR NEW.member_session_version <> OLD.member_session_version OR NEW.member_role <> OLD.member_role OR NEW.computer <> OLD.computer
    OR NOT (NEW.same_as_binding_id <=> OLD.same_as_binding_id) OR NEW.candidates_sha256 <> OLD.candidates_sha256
    OR NEW.reference <> OLD.reference OR NEW.request_hash <> OLD.request_hash OR NEW.created_at <> OLD.created_at
    OR OLD.superseded_at IS NOT NULL OR NEW.superseded_at IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An owner protection request can only be superseded once';
  END IF;
END$$
CREATE TRIGGER cbor_retained BEFORE DELETE ON customer_benefit_owner_requests FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owner protection requests are retained'$$
DELIMITER ;
