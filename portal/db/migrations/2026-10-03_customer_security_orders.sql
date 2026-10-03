-- Apply only through the reviewed protected migration. Retain on source rollback.
-- Commercial signatures and private installer URLs have no storage column.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS customer_security_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_subject VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  commercial_root_id BIGINT UNSIGNED NULL,
  predecessor_id BIGINT UNSIGNED NULL,
  superseded_by_id BIGINT UNSIGNED NULL,
  plan_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  plan_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  plan_json JSON NULL,
  quote_json JSON NULL,
  approval_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  commercial_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  commercial_receipt_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  gateway_stage VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
  gateway_json JSON NULL,
  gateway_clock CHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL,
  error_code VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  accepted_at DATETIME NULL,
  commercial_owner_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin GENERATED ALWAYS AS (
    CASE WHEN commercial_root_id IS NULL THEN commercial_reference ELSE NULL END
  ) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cso_reference (reference),
  UNIQUE KEY uq_cso_request (tenant_id,client_id,request_hash),
  UNIQUE KEY uq_cso_commercial (tenant_id,commercial_owner_reference),
  KEY ix_cso_device (tenant_id,client_id,agent_id,id),
  CONSTRAINT fk_cso_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cso_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cso_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cso_root FOREIGN KEY (commercial_root_id) REFERENCES customer_security_orders(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cso_predecessor FOREIGN KEY (predecessor_id) REFERENCES customer_security_orders(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cso_successor FOREIGN KEY (superseded_by_id) REFERENCES customer_security_orders(id) ON DELETE RESTRICT,
  CONSTRAINT ck_cso_lineage CHECK ((commercial_root_id IS NULL AND predecessor_id IS NULL) OR (commercial_root_id IS NOT NULL AND predecessor_id IS NOT NULL)),
  CONSTRAINT ck_cso_role CHECK (issuer_role IN (_ascii'client_owner',_ascii'client_admin')),
  CONSTRAINT ck_cso_state CHECK (state IN (_ascii'planning',_ascii'review',_ascii'accepting',_ascii'accepted',_ascii'needs_review')),
  CONSTRAINT ck_cso_expiry CHECK (expires_at>created_at AND TIMESTAMPDIFF(SECOND,created_at,expires_at)<=600),
  CONSTRAINT ck_cso_accepted CHECK (state<>_ascii'accepted' OR (commercial_reference IS NOT NULL AND commercial_receipt_hash IS NOT NULL AND accepted_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_security_installations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  job_id INT UNSIGNED NULL,
  package_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  package_facts_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ticket_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  outcome VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  installer_exit_code INT NULL,
  reboot_pending TINYINT(1) NOT NULL DEFAULT 0,
  endpoint_ref VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  provider_observed_at DATETIME NULL,
  protection_state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'unknown',
  mdr_state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'unknown',
  claimed_at DATETIME NULL,
  link_delivered_at DATETIME NULL,
  result_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  active_agent_id INT UNSIGNED GENERATED ALWAYS AS (
    CASE WHEN state IN ('installed','refused') THEN NULL ELSE agent_id END
  ) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_csi_order (tenant_id,order_id),
  UNIQUE KEY uq_csi_job (job_id),
  UNIQUE KEY uq_csi_active_agent (tenant_id,active_agent_id),
  KEY ix_csi_agent (tenant_id,agent_id,id),
  CONSTRAINT fk_csi_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_csi_order FOREIGN KEY (order_id) REFERENCES customer_security_orders(id) ON DELETE RESTRICT,
  CONSTRAINT fk_csi_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_csi_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT,
  CONSTRAINT ck_csi_state CHECK (state IN (_ascii'queued',_ascii'claimed',_ascii'link_delivered',_ascii'downloading',_ascii'verified',_ascii'installing',_ascii'awaiting_verification',_ascii'installed',_ascii'unknown',_ascii'refused')),
  CONSTRAINT ck_csi_refused CHECK (state<>_ascii'refused' OR link_delivered_at IS NULL),
  CONSTRAINT ck_csi_reboot CHECK (reboot_pending IN (0,1)),
  CONSTRAINT ck_csi_protection CHECK (protection_state IN (_ascii'current',_ascii'attention',_ascii'unknown')),
  CONSTRAINT ck_csi_mdr CHECK (mdr_state IN (_ascii'active',_ascii'inactive',_ascii'enrolling',_ascii'disabling',_ascii'unknown'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_security_agent_locks (
  tenant_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (tenant_id,agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS cso_guard_customer_install_insert BEFORE INSERT ON customer_security_installations FOR EACH ROW
BEGIN
  DECLARE locked_agent INT UNSIGNED;
  INSERT INTO customer_security_agent_locks (tenant_id,agent_id) VALUES (NEW.tenant_id,NEW.agent_id)
    ON DUPLICATE KEY UPDATE agent_id=agent_id;
  SELECT agent_id INTO locked_agent FROM customer_security_agent_locks
    WHERE tenant_id=NEW.tenant_id AND agent_id=NEW.agent_id FOR UPDATE;
  IF NEW.state<>'queued' OR NEW.job_id IS NOT NULL OR NEW.claimed_at IS NOT NULL OR NEW.link_delivered_at IS NOT NULL
    OR NOT EXISTS (SELECT 1 FROM customer_security_orders WHERE id=NEW.order_id AND tenant_id=NEW.tenant_id
      AND agent_id=NEW.agent_id AND state='accepted' AND superseded_by_id IS NULL)
    OR EXISTS (SELECT 1 FROM bitdefender_deployments WHERE tenant_id=NEW.tenant_id AND agent_id=NEW.agent_id
      AND (state NOT IN ('succeeded','failed','canceled') OR (link_delivered_at IS NOT NULL AND installer_exit_code IS NULL))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Prior installation requires review';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS cso_guard_customer_job_insert BEFORE INSERT ON jobs FOR EACH ROW
BEGIN
  DECLARE current_tenant INT UNSIGNED;
  DECLARE locked_agent INT UNSIGNED;
  IF NEW.job_type IN ('powershell','cmd','bitdefender_install') THEN
    SELECT tenant_id INTO current_tenant FROM agents WHERE id=NEW.agent_id;
    INSERT INTO customer_security_agent_locks (tenant_id,agent_id) VALUES (current_tenant,NEW.agent_id)
      ON DUPLICATE KEY UPDATE agent_id=agent_id;
    SELECT agent_id INTO locked_agent FROM customer_security_agent_locks
      WHERE tenant_id=current_tenant AND agent_id=NEW.agent_id FOR UPDATE;
  END IF;
  IF NEW.job_type IN ('powershell','cmd','bitdefender_install') AND EXISTS (
      SELECT 1 FROM customer_security_installations WHERE agent_id=NEW.agent_id AND state NOT IN ('installed','refused')) THEN
    IF NEW.job_type<>'bitdefender_install' OR NEW.created_by IS NOT NULL OR JSON_VALID(NEW.payload)<>1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer installation reserves device execution';
    ELSEIF JSON_LENGTH(NEW.payload)<>3 OR NOT EXISTS (SELECT 1 FROM customer_security_installations WHERE agent_id=NEW.agent_id AND state='queued'
      AND job_id IS NULL AND id=JSON_EXTRACT(NEW.payload,'$.deployment_id')
      AND package_ref=JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.package_ref'))
      AND ticket_hash=SHA2(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.ticket')),256)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer installation job does not match its receipt';
    END IF;
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS cso_guard_installation_facts BEFORE UPDATE ON customer_security_installations FOR EACH ROW
BEGIN
  IF NEW.tenant_id<>OLD.tenant_id OR NEW.order_id<>OLD.order_id OR NEW.agent_id<>OLD.agent_id
    OR NEW.package_ref<>OLD.package_ref OR NEW.package_facts_hash<>OLD.package_facts_hash
    OR NEW.ticket_hash<>OLD.ticket_hash OR NEW.created_at<>OLD.created_at
    OR (OLD.job_id IS NOT NULL AND NOT (NEW.job_id<=>OLD.job_id))
    OR (OLD.claimed_at IS NOT NULL AND NOT (NEW.claimed_at<=>OLD.claimed_at))
    OR (OLD.link_delivered_at IS NOT NULL AND NOT (NEW.link_delivered_at<=>OLD.link_delivered_at))
    OR (OLD.result_at IS NOT NULL AND NOT (NEW.result_at<=>OLD.result_at))
    OR (OLD.result_at IS NOT NULL AND (NEW.outcome<>OLD.outcome OR NOT (NEW.installer_exit_code<=>OLD.installer_exit_code)))
    OR (OLD.endpoint_ref IS NOT NULL AND NOT (NEW.endpoint_ref<=>OLD.endpoint_ref))
    OR (OLD.state IN ('installed','refused') AND NEW.state<>OLD.state)
    OR (OLD.state='unknown' AND NEW.state NOT IN ('unknown','installed'))
    OR (NEW.state='queued' AND OLD.state<>'queued')
    OR (NEW.state='claimed' AND OLD.state NOT IN ('queued','claimed'))
    OR (NEW.state='link_delivered' AND OLD.state NOT IN ('claimed','link_delivered'))
    OR (NEW.state='installed' AND (NEW.endpoint_ref IS NULL OR NEW.provider_observed_at IS NULL OR NEW.result_at IS NULL
      OR NEW.outcome NOT IN ('ok','already_installed','reboot_required'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer installation evidence is immutable';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS cso_guard_order_facts BEFORE UPDATE ON customer_security_orders FOR EACH ROW
BEGIN
  IF NEW.tenant_id<>OLD.tenant_id OR NEW.client_id<>OLD.client_id OR NEW.agent_id<>OLD.agent_id
    OR NEW.customer_id<>OLD.customer_id OR NEW.identity_tenant_slug<>OLD.identity_tenant_slug
    OR NEW.issuer_subject<>OLD.issuer_subject OR NEW.issuer_session_version<>OLD.issuer_session_version
    OR NEW.issuer_role<>OLD.issuer_role OR NEW.device_identity_sha256<>OLD.device_identity_sha256
    OR NEW.reference<>OLD.reference OR NEW.request_hash<>OLD.request_hash OR NEW.created_at<>OLD.created_at
    OR NOT (NEW.commercial_root_id<=>OLD.commercial_root_id) OR NOT (NEW.predecessor_id<=>OLD.predecessor_id)
    OR (OLD.superseded_by_id IS NOT NULL AND NOT (NEW.superseded_by_id<=>OLD.superseded_by_id))
    OR (NEW.superseded_by_id IS NOT NULL AND OLD.superseded_by_id IS NULL AND NOT EXISTS (
      SELECT 1 FROM customer_security_orders successor WHERE successor.id=NEW.superseded_by_id
        AND successor.predecessor_id=OLD.id AND successor.tenant_id=OLD.tenant_id AND successor.client_id=OLD.client_id
        AND successor.agent_id=OLD.agent_id AND successor.customer_id=OLD.customer_id
        AND successor.device_identity_sha256=OLD.device_identity_sha256
        AND successor.commercial_root_id=COALESCE(OLD.commercial_root_id,OLD.id)))
    OR NEW.expires_at>OLD.expires_at
    OR (OLD.plan_json IS NOT NULL AND (NOT (NEW.plan_json<=>OLD.plan_json) OR NOT (NEW.plan_reference<=>OLD.plan_reference) OR NOT (NEW.plan_hash<=>OLD.plan_hash)))
    OR (OLD.quote_json IS NOT NULL AND (NOT (NEW.quote_json<=>OLD.quote_json) OR NOT (NEW.approval_fingerprint<=>OLD.approval_fingerprint) OR NEW.expires_at<>OLD.expires_at))
    OR (OLD.commercial_reference IS NOT NULL AND (NOT (NEW.commercial_reference<=>OLD.commercial_reference) OR NOT (NEW.commercial_receipt_hash<=>OLD.commercial_receipt_hash) OR NOT (NEW.accepted_at<=>OLD.accepted_at)))
    OR (OLD.state='accepted' AND NEW.state<>'accepted') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer order approval facts are immutable';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS cso_guard_legacy_install_insert BEFORE INSERT ON bitdefender_deployments FOR EACH ROW
BEGIN
  DECLARE locked_agent INT UNSIGNED;
  INSERT INTO customer_security_agent_locks (tenant_id,agent_id) VALUES (NEW.tenant_id,NEW.agent_id)
    ON DUPLICATE KEY UPDATE agent_id=agent_id;
  SELECT agent_id INTO locked_agent FROM customer_security_agent_locks
    WHERE tenant_id=NEW.tenant_id AND agent_id=NEW.agent_id FOR UPDATE;
  IF EXISTS (SELECT 1 FROM customer_security_installations WHERE tenant_id=NEW.tenant_id AND agent_id=NEW.agent_id
      AND state NOT IN ('installed','refused')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer installation outcome requires review';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS cso_guard_legacy_install_update BEFORE UPDATE ON bitdefender_deployments FOR EACH ROW
BEGIN
  DECLARE locked_agent INT UNSIGNED;
  INSERT INTO customer_security_agent_locks (tenant_id,agent_id) VALUES (NEW.tenant_id,NEW.agent_id)
    ON DUPLICATE KEY UPDATE agent_id=agent_id;
  SELECT agent_id INTO locked_agent FROM customer_security_agent_locks
    WHERE tenant_id=NEW.tenant_id AND agent_id=NEW.agent_id FOR UPDATE;
  IF NEW.state NOT IN ('succeeded','failed','canceled','unknown') AND EXISTS (
      SELECT 1 FROM customer_security_installations WHERE tenant_id=NEW.tenant_id AND agent_id=NEW.agent_id
      AND state NOT IN ('installed','refused')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer installation outcome requires review';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS cso_guard_customer_job_update BEFORE UPDATE ON jobs FOR EACH ROW
BEGIN
  IF EXISTS (SELECT 1 FROM customer_security_installations WHERE job_id=OLD.id AND agent_id=OLD.agent_id) THEN
    IF NOT (NEW.agent_id<=>OLD.agent_id) OR NOT (NEW.job_type<=>OLD.job_type) OR NEW.created_by IS NOT NULL
      OR NOT (BINARY NEW.payload<=>BINARY OLD.payload) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer installation job facts are immutable';
    END IF;
    IF NEW.output IS NOT NULL THEN
      SET NEW.output='Customer installation result is recorded in its protected receipt.';
    END IF;
  END IF;
END$$
DELIMITER ;
