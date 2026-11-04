/* Additive only. Apply before the hardware producer/resolver. No recipient or pilot seed.
   Roll back source only; retain contacts, decisions, findings and immutable delivery history. */
SET NAMES utf8mb4;
SET time_zone='+00:00';
CREATE TABLE westy_device_cleanup_stops (
 tenant_id INT UNSIGNED NOT NULL, agent_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
 customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 agent_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 stopped TINYINT UNSIGNED NOT NULL, revision INT UNSIGNED NOT NULL,
 reason VARCHAR(1000) NOT NULL, authority_ref VARCHAR(255) NOT NULL,
 updated_by INT UNSIGNED NOT NULL, updated_at DATETIME NOT NULL,
 PRIMARY KEY(tenant_id,agent_id),
 CONSTRAINT ck_wcs_stop CHECK(stopped IN(0,1) AND revision>0),
 CONSTRAINT fk_wcs_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_wcs_agent FOREIGN KEY(agent_id) REFERENCES agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE westy_device_contacts (
 tenant_id INT UNSIGNED NOT NULL,
 agent_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 agent_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 email VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
 updated_by INT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY(tenant_id,agent_id), UNIQUE KEY uq_whc_reference(reference),
 CONSTRAINT ck_whc_revision CHECK(revision>0),
 CONSTRAINT fk_whc_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_whc_agent FOREIGN KEY(agent_id) REFERENCES agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE westy_hardware_issues (
 issue_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 workflow_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 constraint_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 decision_revision INT UNSIGNED NOT NULL,
 decision_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 decision_basis VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 decision_reason VARCHAR(1000) NOT NULL,
 decision_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 decided_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY(issue_key), UNIQUE KEY uq_whi_workflow(tenant_id,workflow_id,constraint_code),
 CONSTRAINT ck_whi_revision CHECK(decision_revision>0),
 CONSTRAINT ck_whi_constraint CHECK(constraint_code IN ('storage_capacity','memory_capacity','hardware_failure','unsupported_hardware')),
 CONSTRAINT ck_whi_choice CHECK(decision_code IN ('component_upgrade','replace_computer')),
 CONSTRAINT ck_whi_basis CHECK(decision_basis IN ('owner_preserve_data','technician_assessment','predictive_failure','native_x64_requirement','post_repair_capacity')),
 CONSTRAINT fk_whi_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE westy_hardware_findings (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 finding_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 workflow_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 issue_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 decision_revision INT UNSIGNED NOT NULL,
 device_binding_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 source_job_id INT UNSIGNED NOT NULL,
 evidence_json MEDIUMTEXT NOT NULL,
 pending_payload MEDIUMTEXT NOT NULL,
 receipt_json MEDIUMTEXT NULL,
 delivery_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'prepared',
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt_at DATETIME NULL,
 last_error VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 status_pending TINYINT UNSIGNED NOT NULL DEFAULT 0,
 status_attempts INT UNSIGNED NOT NULL DEFAULT 0,
 next_status_at DATETIME NULL,
 last_status_at DATETIME NULL,
 current_status_json MEDIUMTEXT NULL,
 created_at DATETIME NOT NULL,
 PRIMARY KEY(finding_key),
 UNIQUE KEY uq_whf_order(id),
 UNIQUE KEY uq_whf_evidence(tenant_id,issue_key,decision_revision,evidence_sha256),
 KEY ix_whf_delivery(tenant_id,delivery_state,next_attempt_at),
 CONSTRAINT ck_whf_delivery CHECK(delivery_state IN ('prepared','pending','accepted','needs_operator')),
 CONSTRAINT fk_whf_issue FOREIGN KEY(issue_key) REFERENCES westy_hardware_issues(issue_key),
 CONSTRAINT fk_whf_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE westy_hardware_deliveries (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 finding_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 sequence_number INT UNSIGNED NOT NULL,
 event_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 payload MEDIUMTEXT NOT NULL,
 request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
 response_json MEDIUMTEXT NULL,
 last_error VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 finished_at DATETIME NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_whd_event(event_key),
 UNIQUE KEY uq_whd_sequence(tenant_id,finding_key,sequence_number),
 CONSTRAINT ck_whd_state CHECK(state IN ('pending','refused','accepted')),
 CONSTRAINT fk_whd_finding FOREIGN KEY(finding_key) REFERENCES westy_hardware_findings(finding_key),
 CONSTRAINT fk_whd_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER //
CREATE TRIGGER westy_hardware_finding_immutable BEFORE UPDATE ON westy_hardware_findings FOR EACH ROW
BEGIN
 IF NOT(OLD.id<=>NEW.id) OR NOT(OLD.finding_key<=>NEW.finding_key) OR NOT(OLD.tenant_id<=>NEW.tenant_id)
 OR NOT(OLD.workflow_id<=>NEW.workflow_id) OR NOT(OLD.issue_key<=>NEW.issue_key)
 OR NOT(OLD.decision_revision<=>NEW.decision_revision) OR NOT(OLD.device_binding_key<=>NEW.device_binding_key)
 OR NOT(OLD.evidence_sha256<=>NEW.evidence_sha256) OR NOT(OLD.source_job_id<=>NEW.source_job_id)
 OR NOT(BINARY OLD.evidence_json<=>BINARY NEW.evidence_json) OR NOT(OLD.created_at<=>NEW.created_at)
 OR (OLD.delivery_state<>'prepared' AND NOT(BINARY OLD.pending_payload<=>BINARY NEW.pending_payload))
 OR (OLD.receipt_json IS NOT NULL AND NOT(BINARY OLD.receipt_json<=>BINARY NEW.receipt_json))
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable hardware finding'; END IF;
END//
CREATE TRIGGER westy_hardware_finding_retained BEFORE DELETE ON westy_hardware_findings FOR EACH ROW
BEGIN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='retained hardware finding';
END//
CREATE TRIGGER westy_hardware_delivery_immutable BEFORE UPDATE ON westy_hardware_deliveries FOR EACH ROW
BEGIN
 IF NOT(OLD.id<=>NEW.id) OR NOT(OLD.tenant_id<=>NEW.tenant_id) OR NOT(OLD.finding_key<=>NEW.finding_key)
 OR NOT(OLD.sequence_number<=>NEW.sequence_number) OR NOT(OLD.event_key<=>NEW.event_key)
 OR NOT(BINARY OLD.payload<=>BINARY NEW.payload) OR NOT(OLD.request_sha256<=>NEW.request_sha256)
 OR NOT(OLD.created_at<=>NEW.created_at)
 OR (OLD.response_json IS NOT NULL AND NOT(BINARY OLD.response_json<=>BINARY NEW.response_json))
 OR (OLD.state IN ('refused','accepted') AND OLD.state<>NEW.state)
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='immutable hardware delivery'; END IF;
END//
CREATE TRIGGER westy_hardware_delivery_retained BEFORE DELETE ON westy_hardware_deliveries FOR EACH ROW
BEGIN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='retained hardware delivery';
END//
DELIMITER ;
