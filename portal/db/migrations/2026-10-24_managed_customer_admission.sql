/*
  Durable admitted-business provenance for both managed-customer channels. Existing rows stay NULL
  (unadmitted) and immutable; nothing is backfilled. Requires the managed-providers and portal-only
  identity migrations. Apply under the Milepost release/write freeze with BOTH outbound dispatchers
  stopped: the install blocks refuse writes, not outbound reads or HTTP sends.
  Accepted starting states: the exact completed 2026-10-03 state, an interrupted run of this file
  (every install block present and exact), or this file's exact completed state. Anything else
  refuses unchanged. A failure keeps the install blocks; re-run this file to converge.
  Both insert guards also hold the A60 wires: an SH2 (v1 channel) or ID4/ID5 (ID channel) body
  carries `admission` equal to its stored marker, and an SH1 or ID2/ID3 body never carries one.
*/
SET NAMES utf8mb4;
SET @admission_previous_group_concat := @@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len=1048576;
DELIMITER $$
DROP PROCEDURE IF EXISTS mp_admission_state$$
CREATE PROCEDURE mp_admission_state(OUT changed_out INT, OUT pending_out INT, OUT blocks_out INT)
BEGIN
DECLARE fingerprint CHAR(64);
DECLARE object_count INT;
DECLARE present_count INT;
DECLARE original_count INT;
DECLARE completed_count INT;
DECLARE legacy_owner INT DEFAULT 0;
DECLARE v1_column INT DEFAULT 0;
DECLARE identity_column INT DEFAULT 0;
DECLARE v1_guards INT DEFAULT 0;
DECLARE identity_guards INT DEFAULT 0;
SET changed_out=0;
SET pending_out=0;
SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_mci_binding_no_delete','trg_mci_binding_no_update','trg_mci_outbox_no_delete') AND DEFINER=CURRENT_USER();
IF object_count<>3 THEN SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_mci_binding_no_delete','trg_mci_binding_no_update','trg_mci_outbox_no_delete') AND DEFINER='qygiabte_8westit_admin@localhost'; IF object_count<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_legacy_definer_drift'; END IF; SET legacy_owner=1; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND ((legacy_owner=0 AND DEFINER=CURRENT_USER()) OR (legacy_owner=1 AND DEFINER='qygiabte_8westit_admin@localhost')) AND ((TRIGGER_NAME='trg_mci_binding_no_delete' AND EVENT_OBJECT_TABLE='managed_customer_identity_bindings' AND EVENT_MANIPULATION='DELETE' AND SHA2(ACTION_STATEMENT,256)='4aaa954a9b655f5294d9971d999bbe4b4d29b28ed07dbf366e40eea554482cfd') OR (TRIGGER_NAME='trg_mci_binding_no_update' AND EVENT_OBJECT_TABLE='managed_customer_identity_bindings' AND EVENT_MANIPULATION='UPDATE' AND SHA2(ACTION_STATEMENT,256)='4aaa954a9b655f5294d9971d999bbe4b4d29b28ed07dbf366e40eea554482cfd') OR (TRIGGER_NAME='trg_mci_outbox_no_delete' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='DELETE' AND SHA2(ACTION_STATEMENT,256)='93f2d394f8e7adc5b4068a8ae5474c77dd6b06f5be25fa15fadad472f36d7337'));
IF object_count<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION) ORDER BY ORDINAL_POSITION SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_outbox';
IF fingerprint='345a577938a7d06368c48b42e69471db72e861659b4c713c331fc09d547220e7' THEN SET pending_out=pending_out+1; ELSEIF fingerprint='9608d59f49ded8b48163d97f760ae6c5a29543e5e800570693892fcc56b7d68a' THEN SET changed_out=changed_out+1; SET v1_column=1; ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_columns_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION) ORDER BY ORDINAL_POSITION SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_outbox';
IF fingerprint='a1b9727ba53b440749ca872e047f2aa71138d740d464a470c642d0f430424acc' THEN SET pending_out=pending_out+1; ELSEIF fingerprint='d2977d69b6d9ed4540d10099d5bbf116d36e87008f8755fc4ace2fc7c97921eb' THEN SET changed_out=changed_out+1; SET identity_column=1; ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_columns_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION) ORDER BY ORDINAL_POSITION SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_bindings';
IF fingerprint<>'8d13cbb44267d3ec347eee679a1efd5cb2038c5ab3442066511e29b093356cf5' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_columns_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,NULLABLE,INDEX_TYPE,EXPRESSION,IS_VISIBLE) ORDER BY INDEX_NAME,SEQ_IN_INDEX SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_outbox';
IF fingerprint<>'3cee4afe0a500de870e23cdd24bf545731e9d2d7abb73807c5476fc266c36e2a' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_indexes_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,NULLABLE,INDEX_TYPE,EXPRESSION,IS_VISIBLE) ORDER BY INDEX_NAME,SEQ_IN_INDEX SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_outbox';
IF fingerprint<>'00d8ab7f5ffe8fe4185d42d37413e6955d4f3f3bff790f832213750d8c6a0123' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_indexes_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,NULLABLE,INDEX_TYPE,EXPRESSION,IS_VISIBLE) ORDER BY INDEX_NAME,SEQ_IN_INDEX SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_bindings';
IF fingerprint<>'4103ccc73590f720eb189724ff74fabb8f9750f5c167989b6ac8825f80076f9b' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_indexes_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,POSITION_IN_UNIQUE_CONSTRAINT,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME) ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_outbox' AND REFERENCED_TABLE_NAME IS NOT NULL;
IF fingerprint<>'15d7f64e13e4d7a19752424a3a7248006aab4e338d8c33b81e1c2256bb0a3e78' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_foreign_keys_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,POSITION_IN_UNIQUE_CONSTRAINT,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME) ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_outbox' AND REFERENCED_TABLE_NAME IS NOT NULL;
IF fingerprint<>'4dfc8e37351fcbac1e587adc26525bd28d96da120b814843c3af6a3d858cd7f2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_foreign_keys_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,POSITION_IN_UNIQUE_CONSTRAINT,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME) ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_bindings' AND REFERENCED_TABLE_NAME IS NOT NULL;
IF fingerprint<>'ae858b12c53fc20ce6548dd01139b323e5102a37d7391daaa7f91a7acf4ba365' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_foreign_keys_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,UNIQUE_CONSTRAINT_NAME,MATCH_OPTION,UPDATE_RULE,DELETE_RULE,REFERENCED_TABLE_NAME) ORDER BY CONSTRAINT_NAME SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_outbox';
IF fingerprint<>'b5724b9a364274da7e047bc63fd30beca35a01a934039d04296ea404bea3c09b' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_foreign_key_rules_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,UNIQUE_CONSTRAINT_NAME,MATCH_OPTION,UPDATE_RULE,DELETE_RULE,REFERENCED_TABLE_NAME) ORDER BY CONSTRAINT_NAME SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_outbox';
IF fingerprint<>'6aeff470fb23113b52f3285c1e0281ea3a4c64a1ad1cbc774dd5f62add0498ab' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_foreign_key_rules_drift'; END IF;
SELECT SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,UNIQUE_CONSTRAINT_NAME,MATCH_OPTION,UPDATE_RULE,DELETE_RULE,REFERENCED_TABLE_NAME) ORDER BY CONSTRAINT_NAME SEPARATOR '|'),''),256) INTO fingerprint FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_bindings';
IF fingerprint<>'424a3bd4e90a4538960263e0686a777609e15eec592206e5ed82d0091a0f6725' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_foreign_key_rules_drift'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('managed_customer_outbox','managed_customer_identity_outbox','managed_customer_identity_bindings') AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_bin' AND ROW_FORMAT='Dynamic' AND CREATE_OPTIONS='';
IF object_count<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_storage_drift'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('managed_customer_outbox','managed_customer_identity_outbox','managed_customer_identity_bindings') AND REFERENCED_TABLE_SCHEMA IS NOT NULL AND REFERENCED_TABLE_SCHEMA<>DATABASE();
IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_cross_schema_fk'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='managed_customer_outbox' AND t.ENFORCED='YES' AND ((c.CONSTRAINT_NAME='chk_managed_customer_attempts' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='0c90aeeeee1ecfb0c2006b0549f0c9814bce440a97a300663d29aaa7097bd788') OR (c.CONSTRAINT_NAME='chk_managed_customer_source_version' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='c343b3d760d88902959853fbbde28dab05597dcb36dd632c736b09b42f7444c2'));
IF object_count<>2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_check_drift'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_outbox' AND CONSTRAINT_TYPE='CHECK';
IF object_count<>2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_check_inventory'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='managed_customer_identity_outbox' AND t.ENFORCED='YES' AND ((c.CONSTRAINT_NAME='chk_mci_outbox_attempts' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='0c90aeeeee1ecfb0c2006b0549f0c9814bce440a97a300663d29aaa7097bd788') OR (c.CONSTRAINT_NAME='chk_mci_outbox_customer_uuid' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='dc0c320540f7144204f08f68035cd24b5e57c9838339b0cedf3d26a015a9c622') OR (c.CONSTRAINT_NAME='chk_mci_outbox_delivery_terminal' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='658da81fd574655647cda5d6b44035ac37a1e9b04d80e4cc061b1fab49a113c0') OR (c.CONSTRAINT_NAME='chk_mci_outbox_error_code' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='1598842c9877031811ac157e99848bbaa8eba2179b6245311f9a4ccbcd348d94') OR (c.CONSTRAINT_NAME='chk_mci_outbox_event_uuid' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='76499e567acd998104ff13ba96d1622dc8998c141a1476e94bff749d0df48c5a') OR (c.CONSTRAINT_NAME='chk_mci_outbox_http_status' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='c8fd1873e6e6103f6eeeece5e824c564200f7e39e724001ea93c33762c845eb4') OR (c.CONSTRAINT_NAME='chk_mci_outbox_payload' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='7369fa3c79b6c64f887b8619d31ae0517eafffc8469f709c8223d3a771200093') OR (c.CONSTRAINT_NAME='chk_mci_outbox_version' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='c343b3d760d88902959853fbbde28dab05597dcb36dd632c736b09b42f7444c2'));
IF object_count<>8 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_check_drift'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_outbox' AND CONSTRAINT_TYPE='CHECK';
IF object_count<>8 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_check_inventory'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='managed_customer_identity_bindings' AND t.ENFORCED='YES' AND ((c.CONSTRAINT_NAME='chk_mci_binding_customer_uuid' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='dc0c320540f7144204f08f68035cd24b5e57c9838339b0cedf3d26a015a9c622') OR (c.CONSTRAINT_NAME='chk_mci_binding_invite_email' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='e0b19a3dd9f44d48db302373461f831b6dbf22e45ec4f4538307fb7f0e933f75') OR (c.CONSTRAINT_NAME='chk_mci_binding_owner_role' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='a78bc771bc0d4c5d781d7035bdc95c5a1180ffd825b4fc397f5914e544f4d029') OR (c.CONSTRAINT_NAME='chk_mci_binding_report_email' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='ed87432c621de35f5a39c764f6dfbc9df46b17326d4c233e835a7c84cbc2fe42') OR (c.CONSTRAINT_NAME='chk_mci_binding_slug' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)='3b21c9da8bbe93cadee594530caa0205df64e7f465d210f81c8a952f62e2e213'));
IF object_count<>5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_check_drift'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_bindings' AND CONSTRAINT_TYPE='CHECK';
IF object_count<>5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_check_inventory'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='managed_customer_outbox' AND TRIGGER_NAME NOT IN ('trg_mc_outbox_admission_insert_guard','trg_mc_outbox_admission_immutable','trg_mc_admission_install_block_v1_insert','trg_mc_admission_install_block_v1_update');
IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_unexpected_guard'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND TRIGGER_NAME NOT IN ('trg_mci_outbox_business_immutable','trg_mci_outbox_insert_guard','trg_mci_outbox_no_delete','trg_mci_admission_install_block_insert','trg_mci_admission_install_block_update');
IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_unexpected_guard'; END IF;
SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='managed_customer_identity_bindings' AND TRIGGER_NAME NOT IN ('trg_mci_binding_no_delete','trg_mci_binding_no_update','trg_mci_portal_binding_guard','trg_mci_admission_install_block_binding');
IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_unexpected_guard'; END IF;
SELECT COUNT(*) INTO present_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mc_outbox_admission_insert_guard';
SELECT COUNT(*) INTO completed_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mc_outbox_admission_insert_guard' AND EVENT_OBJECT_TABLE='managed_customer_outbox' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='adde943a6aa56f9b55efdfa156e8b5f5996bcd428ee7b66105e080d5b8e8b7b0';
IF present_count<>completed_count THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_drift'; END IF;
IF completed_count=1 THEN SET changed_out=changed_out+1; SET v1_guards=v1_guards+1; ELSE SET pending_out=pending_out+1; END IF;
SELECT COUNT(*) INTO present_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mc_outbox_admission_immutable';
SELECT COUNT(*) INTO completed_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mc_outbox_admission_immutable' AND EVENT_OBJECT_TABLE='managed_customer_outbox' AND EVENT_MANIPULATION='UPDATE' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='0fe17a63c09142a88e42a63674b85ecf7bc4a445f03fca2a34e038f28238033a';
IF present_count<>completed_count THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_drift'; END IF;
IF completed_count=1 THEN SET changed_out=changed_out+1; SET v1_guards=v1_guards+1; ELSE SET pending_out=pending_out+1; END IF;
SELECT COUNT(*) INTO present_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_insert_guard';
SELECT COUNT(*) INTO original_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_insert_guard' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='00005d75c86a44c19d14035520f66f5e7cdafdcfaba95a15efd74945282cb002';
SELECT COUNT(*) INTO completed_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_insert_guard' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='37ce502be475b51586d8fc6b6bc7b1e610a7462872dc43b6692e06511612b977';
IF present_count<>original_count+completed_count THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_drift'; END IF;
IF original_count=0 THEN SET changed_out=changed_out+1; END IF;
IF completed_count=0 THEN SET pending_out=pending_out+1; ELSE SET identity_guards=identity_guards+1; END IF;
SELECT COUNT(*) INTO present_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_business_immutable';
SELECT COUNT(*) INTO original_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_business_immutable' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='UPDATE' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND ((legacy_owner=0 AND DEFINER=CURRENT_USER()) OR (legacy_owner=1 AND DEFINER='qygiabte_8westit_admin@localhost')) AND SHA2(ACTION_STATEMENT,256)='fc2078c323abd784eddf9e33d2435111f3ad916091dfd8d04e7f532a4581375d';
SELECT COUNT(*) INTO completed_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_business_immutable' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='UPDATE' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='9d581cc95a8a1d2e49acd6c7c2f72ee19a0bea144dcfcd6b29608e3fd23d56a7';
IF present_count<>original_count+completed_count THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_drift'; END IF;
IF original_count=0 THEN SET changed_out=changed_out+1; END IF;
IF completed_count=0 THEN SET pending_out=pending_out+1; ELSE SET identity_guards=identity_guards+1; END IF;
SELECT COUNT(*) INTO present_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_portal_binding_guard';
SELECT COUNT(*) INTO original_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_portal_binding_guard' AND EVENT_OBJECT_TABLE='managed_customer_identity_bindings' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='353c30722632aa4762f71a302601e68b59be21a830a704808350ad89bafc1d83';
SELECT COUNT(*) INTO completed_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_portal_binding_guard' AND EVENT_OBJECT_TABLE='managed_customer_identity_bindings' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='a80120f4c703aec1ff275c80b093728224e9eed546d2422f1321997660a0ca4e';
IF present_count<>original_count+completed_count THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_drift'; END IF;
IF original_count=0 THEN SET changed_out=changed_out+1; END IF;
IF completed_count=0 THEN SET pending_out=pending_out+1; END IF;
IF (v1_guards>0 AND v1_column=0) OR (identity_guards>0 AND (identity_column=0 OR v1_column=0)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_guard_order'; END IF;
SELECT COUNT(*) INTO present_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('trg_mc_admission_install_block_v1_insert','trg_mc_admission_install_block_v1_update','trg_mci_admission_install_block_insert','trg_mci_admission_install_block_update','trg_mci_admission_install_block_binding');
SELECT COUNT(*) INTO blocks_out FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='bb22040f3770a20617cb3ec0f8bdd0eb32d0c2497319a0053eed15feca7120bd' AND ((TRIGGER_NAME='trg_mc_admission_install_block_v1_insert' AND EVENT_OBJECT_TABLE='managed_customer_outbox' AND EVENT_MANIPULATION='INSERT') OR (TRIGGER_NAME='trg_mc_admission_install_block_v1_update' AND EVENT_OBJECT_TABLE='managed_customer_outbox' AND EVENT_MANIPULATION='UPDATE') OR (TRIGGER_NAME='trg_mci_admission_install_block_insert' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='INSERT') OR (TRIGGER_NAME='trg_mci_admission_install_block_update' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='UPDATE') OR (TRIGGER_NAME='trg_mci_admission_install_block_binding' AND EVENT_OBJECT_TABLE='managed_customer_identity_bindings' AND EVENT_MANIPULATION='INSERT'));
IF present_count<>blocks_out THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_block_drift'; END IF;
IF changed_out>0 AND pending_out>0 AND blocks_out<>5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_unguarded_state'; END IF;
END$$
DROP PROCEDURE IF EXISTS mp_admission_guarded$$
CREATE PROCEDURE mp_admission_guarded()
BEGIN
DECLARE changed_count INT;
DECLARE pending_count INT;
DECLARE block_count INT;
CALL mp_admission_state(changed_count, pending_count, block_count);
IF block_count<>5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_blocks_missing'; END IF;
END$$
DROP PROCEDURE IF EXISTS mp_admission_v1_column$$
CREATE PROCEDURE mp_admission_v1_column()
BEGIN
CALL mp_admission_guarded();
IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_outbox' AND COLUMN_NAME='admission') THEN
  ALTER TABLE managed_customer_outbox ADD COLUMN admission ENUM('created','restored') NULL DEFAULT NULL;
END IF;
END$$
DROP PROCEDURE IF EXISTS mp_admission_identity_column$$
CREATE PROCEDURE mp_admission_identity_column()
BEGIN
CALL mp_admission_guarded();
IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='managed_customer_identity_outbox' AND COLUMN_NAME='admission') THEN
  ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission ENUM('created','restored') NULL DEFAULT NULL;
END IF;
END$$
DROP PROCEDURE IF EXISTS mp_admission_postflight$$
CREATE PROCEDURE mp_admission_postflight()
BEGIN
DECLARE changed_count INT;
DECLARE pending_count INT;
DECLARE block_count INT;
CALL mp_admission_state(changed_count, pending_count, block_count);
IF changed_count<>7 OR pending_count<>0 OR block_count<>5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed_customer_admission_postflight'; END IF;
END$$
CALL mp_admission_state(@mp_admission_changed, @mp_admission_pending, @mp_admission_blocks)$$
CREATE TRIGGER IF NOT EXISTS trg_mc_admission_install_block_v1_insert BEFORE INSERT ON managed_customer_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed customer admission migration incomplete'$$
CREATE TRIGGER IF NOT EXISTS trg_mc_admission_install_block_v1_update BEFORE UPDATE ON managed_customer_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed customer admission migration incomplete'$$
CREATE TRIGGER IF NOT EXISTS trg_mci_admission_install_block_insert BEFORE INSERT ON managed_customer_identity_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed customer admission migration incomplete'$$
CREATE TRIGGER IF NOT EXISTS trg_mci_admission_install_block_update BEFORE UPDATE ON managed_customer_identity_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed customer admission migration incomplete'$$
CREATE TRIGGER IF NOT EXISTS trg_mci_admission_install_block_binding BEFORE INSERT ON managed_customer_identity_bindings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='managed customer admission migration incomplete'$$
CALL mp_admission_guarded()$$
CALL mp_admission_v1_column()$$
CALL mp_admission_identity_column()$$
DROP TRIGGER IF EXISTS trg_mc_outbox_admission_insert_guard$$
CREATE TRIGGER trg_mc_outbox_admission_insert_guard
BEFORE INSERT ON managed_customer_outbox
FOR EACH ROW
BEGIN
  IF NEW.admission IS NOT NULL AND NOT (
    (NEW.admission = 'created' AND NEW.source_version = 1 AND NEW.status = 'active')
    OR (NEW.admission = 'restored' AND NEW.source_version >= 3 AND NEW.status = 'active'
      AND EXISTS (
        SELECT 1 FROM managed_customer_outbox prior
         WHERE prior.tenant_id = NEW.tenant_id
           AND prior.suite_customer_id = NEW.suite_customer_id
           AND prior.source_version + 1 = NEW.source_version
           AND prior.status = 'inactive'
      ))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer admission is invalid';
  END IF;
  IF COALESCE(JSON_VALID(NEW.payload_json), 0) <> 1
    OR COALESCE(JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.schema_version')), '') <> 'INTEGER'
    OR NOT (
      (JSON_EXTRACT(NEW.payload_json, '$.schema_version') = 1 AND JSON_LENGTH(NEW.payload_json) = 8
        AND JSON_CONTAINS_PATH(NEW.payload_json, 'one', '$.admission') = 0)
      OR (JSON_EXTRACT(NEW.payload_json, '$.schema_version') = 2 AND JSON_LENGTH(NEW.payload_json) = 9
        AND NEW.admission IS NOT NULL
        AND COALESCE(JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.admission')), '') = 'STRING'
        AND JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.admission')) = NEW.admission)
    ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer admission does not match its frozen body';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_mc_outbox_admission_immutable$$
CREATE TRIGGER trg_mc_outbox_admission_immutable
BEFORE UPDATE ON managed_customer_outbox
FOR EACH ROW
BEGIN
  IF NOT (NEW.admission <=> OLD.admission) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer admission is immutable';
  END IF;
END$$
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
    OR JSON_LENGTH(NEW.payload_json) <> IF(JSON_EXTRACT(NEW.payload_json, '$.schema_version') IN (4, 5), 13, 12)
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
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.weekly_report_email')) NOT IN ('STRING','NULL')
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.owner_invite_email')) NOT IN ('NULL', 'STRING')
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.owner_role')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.event_id')) <> 'STRING'
    OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.occurred_at')) <> 'STRING'
    OR NOT (
      (JSON_EXTRACT(NEW.payload_json,'$.schema_version') IN (2, 4) AND binding_report IS NOT NULL
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email'))='STRING')
      OR (JSON_EXTRACT(NEW.payload_json,'$.schema_version') IN (3, 5) AND binding_report IS NULL
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email'))='NULL'
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.owner_invite_email'))='NULL')
    )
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
    OR NOT (
      (binding_report IS NULL AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email'))='NULL')
      OR (binding_report IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email')) <=> binding_report)
    )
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
  IF NOT (NEW.admission <=> (
      SELECT v1.admission FROM managed_customer_outbox v1
       WHERE v1.tenant_id = NEW.tenant_id AND v1.suite_customer_id = NEW.suite_customer_id
         AND v1.source_version = NEW.source_version
    ))
    OR (NEW.admission IS NOT NULL AND NOT (
      EXISTS (
        SELECT 1 FROM managed_customer_outbox v1
         WHERE v1.tenant_id = NEW.tenant_id AND v1.suite_customer_id = NEW.suite_customer_id
           AND v1.source_version = NEW.source_version AND v1.event_id = NEW.event_id
           AND v1.status = NEW.status
      )
      AND ((NEW.admission = 'created' AND NEW.source_version = 1 AND NEW.status = 'active')
        OR (NEW.admission = 'restored' AND NEW.source_version >= 3 AND NEW.status = 'active'
          AND EXISTS (
            SELECT 1 FROM managed_customer_identity_outbox prior
             WHERE prior.tenant_id = NEW.tenant_id
               AND prior.suite_customer_id = NEW.suite_customer_id
               AND prior.source_version + 1 = NEW.source_version
               AND prior.status = 'inactive'
          )))
    )) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity admission is invalid';
  END IF;
  IF (JSON_EXTRACT(NEW.payload_json, '$.schema_version') IN (4, 5) AND NOT (NEW.admission IS NOT NULL
      AND COALESCE(JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.admission')), '') = 'STRING'
      AND JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.admission')) = NEW.admission))
    OR (JSON_EXTRACT(NEW.payload_json, '$.schema_version') IN (2, 3)
      AND JSON_CONTAINS_PATH(NEW.payload_json, 'one', '$.admission') = 1) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity admission does not match its frozen body';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_mci_outbox_business_immutable$$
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
    OR NOT (NEW.created_at <=> OLD.created_at)
    OR NOT (NEW.admission <=> OLD.admission) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer identity business event is immutable';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_mci_portal_binding_guard$$
CREATE TRIGGER trg_mci_portal_binding_guard
BEFORE INSERT ON managed_customer_identity_bindings
FOR EACH ROW
BEGIN
  IF NEW.weekly_report_email IS NULL AND (NEW.owner_invite_email IS NOT NULL OR NOT EXISTS (
    SELECT 1 FROM tenants t WHERE t.id=NEW.tenant_id AND t.status='active' AND (BINARY t.slug=BINARY '8west' OR EXISTS (
      SELECT 1 FROM suite_managed_providers p JOIN users u ON u.tenant_id=p.tenant_id AND u.id=p.owner_user_id
       WHERE p.tenant_id=t.id AND BINARY p.provider_slug=BINARY t.slug AND u.is_active=1 AND u.role='admin'
         AND BINARY u.suite_subject=BINARY p.owner_subject AND p.lease_until>UTC_TIMESTAMP()))
  )) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal identity provider is not admitted'; END IF;
END$$
CALL mp_admission_postflight()$$
DROP PROCEDURE mp_admission_postflight$$
DROP PROCEDURE mp_admission_identity_column$$
DROP PROCEDURE mp_admission_v1_column$$
DROP PROCEDURE mp_admission_guarded$$
DROP PROCEDURE mp_admission_state$$
DROP TRIGGER trg_mci_admission_install_block_binding$$
DROP TRIGGER trg_mci_admission_install_block_update$$
DROP TRIGGER trg_mci_admission_install_block_insert$$
DROP TRIGGER trg_mc_admission_install_block_v1_update$$
DROP TRIGGER trg_mc_admission_install_block_v1_insert$$
DELIMITER ;
SET SESSION group_concat_max_len=@admission_previous_group_concat;
