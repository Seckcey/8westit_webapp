SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Apply only through the reviewed protected migration. Retain on source rollback. */
/* Additive Milepost conserved-unit replacement preparation (T04 A127). Immutable head revisions of one
   protection unit name its fixed ROOT (intent, original key, allocation) and its CURRENT leaf (intent and
   Gateway allocation) with at most one pending step; one immutable step is one reviewed staff proposal
   to move the unit from that leaf to a selected NEW intent; an append-only history per step records
   only the Gateway grant and commit digests it consumed. A step is a request, never removal,
   installation or license proof. No Gateway call, key, provider effect or feature activation. */
CREATE TABLE IF NOT EXISTS customer_protection_replacement_steps (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  step_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  tenant_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  member_subject VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  step_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  head_revision BIGINT UNSIGNED NOT NULL,
  protection_resource_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  root_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  root_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  root_allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  predecessor_step_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  from_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  from_allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  from_device_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  from_agent_id INT UNSIGNED NOT NULL,
  new_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  new_device_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  new_agent_id INT UNSIGNED NOT NULL,
  company_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mapping_revision BIGINT UNSIGNED NOT NULL,
  package_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  package_facts_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  review_reference VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  review_expires_at DATETIME NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  requester_role ENUM('admin','tech') NOT NULL,
  scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cprs_step (step_id),
  UNIQUE KEY uq_cprs_request_key (tenant_id, step_request_key),
  UNIQUE KEY uq_cprs_new (tenant_id, new_intent_id),
  KEY ix_cprs_resource (tenant_id, protection_resource_id, head_revision),
  CONSTRAINT fk_cprs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprs_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprs_root FOREIGN KEY (root_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprs_from FOREIGN KEY (from_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprs_new FOREIGN KEY (new_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprs_predecessor FOREIGN KEY (predecessor_step_id) REFERENCES customer_protection_replacement_steps(step_id) ON DELETE RESTRICT,
  CONSTRAINT ck_cprs_scope CHECK (tenant_key = '8west' AND mapping_revision >= 1 AND head_revision >= 1
    AND from_intent_id <> new_intent_id AND from_device_identity_sha256 <> new_device_identity_sha256 AND from_agent_id <> new_agent_id
    AND (predecessor_step_id IS NULL OR predecessor_step_id <> step_id)),
  CONSTRAINT ck_cprs_refs CHECK (step_id REGEXP '^[a-f0-9]{32}$' AND step_request_key REGEXP '^[a-f0-9]{32}$'
    AND protection_resource_id REGEXP '^[a-f0-9]{32}$' AND root_intent_id REGEXP '^[a-f0-9]{32}$' AND root_request_key REGEXP '^[a-f0-9]{32}$'
    AND root_allocation_id REGEXP '^[a-f0-9]{32}$' AND from_allocation_id REGEXP '^[a-f0-9]{32}$'
    AND from_device_identity_sha256 REGEXP '^[a-f0-9]{64}$' AND new_device_identity_sha256 REGEXP '^[a-f0-9]{64}$'
    AND company_ref REGEXP '^cmp_[a-f0-9]{32}$' AND package_ref REGEXP '^pkg_[a-f0-9]{32}$' AND package_facts_hash REGEXP '^[a-f0-9]{64}$'
    AND review_reference REGEXP '^bdc-[a-f0-9]{32}$' AND scope_sha256 REGEXP '^[a-f0-9]{64}$'),
  CONSTRAINT ck_cprs_member CHECK (member_subject REGEXP '^t[1-9][0-9]{0,9}u[1-9][0-9]{0,9}$'
    AND identity_tenant REGEXP '^[a-z0-9][a-z0-9-]{1,62}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_protection_replacement_heads (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  tenant_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  protection_resource_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  head_revision BIGINT UNSIGNED NOT NULL,
  root_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  root_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  root_allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  current_intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  current_allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  pending_step_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  completed_step_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cprh_revision (tenant_id, protection_resource_id, head_revision),
  KEY ix_cprh_root (tenant_id, root_intent_id),
  CONSTRAINT fk_cprh_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprh_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprh_root FOREIGN KEY (root_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprh_current FOREIGN KEY (current_intent_id) REFERENCES customer_benefit_protection_intents(intent_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprh_pending FOREIGN KEY (pending_step_id) REFERENCES customer_protection_replacement_steps(step_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprh_completed FOREIGN KEY (completed_step_id) REFERENCES customer_protection_replacement_steps(step_id) ON DELETE RESTRICT,
  CONSTRAINT ck_cprh_scope CHECK (tenant_key = '8west' AND head_revision >= 1
    AND (completed_step_id IS NULL OR pending_step_id IS NULL)),
  CONSTRAINT ck_cprh_refs CHECK (protection_resource_id REGEXP '^[a-f0-9]{32}$' AND root_intent_id REGEXP '^[a-f0-9]{32}$'
    AND root_request_key REGEXP '^[a-f0-9]{32}$' AND root_allocation_id REGEXP '^[a-f0-9]{32}$'
    AND current_intent_id REGEXP '^[a-f0-9]{32}$' AND current_allocation_id REGEXP '^[a-f0-9]{32}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_protection_replacement_step_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  step_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_kind ENUM('proposed','prepared','job_created','link_prepared','completed','withdrawn') NOT NULL,
  current_allocation_revision VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
  grant_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  old_evidence_revision VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
  old_evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  observed_at BIGINT UNSIGNED NULL,
  expires_at BIGINT UNSIGNED NULL,
  deployment_id BIGINT UNSIGNED NULL,
  allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  allocation_revision VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
  commit_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_cprse_step (tenant_id, step_id, id),
  CONSTRAINT fk_cprse_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprse_step FOREIGN KEY (step_id) REFERENCES customer_protection_replacement_steps(step_id) ON DELETE RESTRICT,
  CONSTRAINT fk_cprse_deployment FOREIGN KEY (deployment_id) REFERENCES bitdefender_deployments(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cprse_grant CHECK ((event_kind IN ('prepared','job_created','link_prepared')) = (grant_sha256 IS NOT NULL
    AND old_evidence_revision IS NOT NULL AND old_evidence_revision REGEXP '^[1-9][0-9]{0,19}$'
    AND old_evidence_sha256 IS NOT NULL AND old_evidence_sha256 REGEXP '^[a-f0-9]{64}$'
    AND current_allocation_revision IS NOT NULL AND current_allocation_revision REGEXP '^[1-9][0-9]{0,19}$'
    AND observed_at IS NOT NULL AND expires_at IS NOT NULL AND expires_at > observed_at AND expires_at <= observed_at + 30)),
  CONSTRAINT ck_cprse_job CHECK ((event_kind IN ('job_created','link_prepared')) = (deployment_id IS NOT NULL)),
  CONSTRAINT ck_cprse_completion CHECK ((event_kind = 'completed') = (allocation_id IS NOT NULL AND allocation_id REGEXP '^[a-f0-9]{32}$'
    AND allocation_revision IS NOT NULL AND allocation_revision REGEXP '^[1-9][0-9]{0,19}$'
    AND commit_sha256 IS NOT NULL AND commit_sha256 REGEXP '^[a-f0-9]{64}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
CREATE TRIGGER cprs_immutable BEFORE UPDATE ON customer_protection_replacement_steps FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement steps are immutable'$$
CREATE TRIGGER cprs_retained BEFORE DELETE ON customer_protection_replacement_steps FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement steps are retained'$$
CREATE TRIGGER cprh_immutable BEFORE UPDATE ON customer_protection_replacement_heads FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement head revisions are immutable'$$
CREATE TRIGGER cprh_retained BEFORE DELETE ON customer_protection_replacement_heads FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement head revisions are retained'$$
CREATE TRIGGER cprse_append_only BEFORE UPDATE ON customer_protection_replacement_step_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement step history is append-only'$$
CREATE TRIGGER cprse_retained BEFORE DELETE ON customer_protection_replacement_step_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Replacement step history is retained'$$
DELIMITER ;
