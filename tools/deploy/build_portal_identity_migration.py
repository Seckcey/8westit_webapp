"""Generate a guarded, replayable portal-only identity producer upgrade."""
from pathlib import Path
import hashlib
import json
import re
import sys

ROOT=Path(__file__).resolve().parents[2]
MIG=ROOT/'portal/db/migrations'
source=(MIG/'2026-09-23_managed_providers.sql').read_text(encoding='utf-8')
guard=re.search(r'CREATE TRIGGER trg_mci_outbox_insert_guard\b[\s\S]+?\nEND\$\$',source).group()
def replace(old,new,count=1):
    global guard
    assert guard.count(old)==count,(old,guard.count(old))
    guard=guard.replace(old,new)
replace("OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.weekly_report_email')) <> 'STRING'",
        "OR JSON_TYPE(JSON_EXTRACT(NEW.payload_json, '$.weekly_report_email')) NOT IN ('STRING','NULL')")
replace("OR JSON_EXTRACT(NEW.payload_json, '$.schema_version') <> 2", """OR NOT (
      (JSON_EXTRACT(NEW.payload_json,'$.schema_version')=2 AND binding_report IS NOT NULL
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email'))='STRING')
      OR (JSON_EXTRACT(NEW.payload_json,'$.schema_version')=3 AND binding_report IS NULL
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email'))='NULL'
        AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.owner_invite_email'))='NULL'
        AND JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json,'$.provider_tenant_slug'))='8west')
    )""")
replace("OR NOT (JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json, '$.weekly_report_email')) <=> binding_report)", """OR NOT (
      (binding_report IS NULL AND JSON_TYPE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email'))='NULL')
      OR (binding_report IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json,'$.weekly_report_email')) <=> binding_report)
    )""")
binding_guard="""CREATE TRIGGER IF NOT EXISTS trg_mci_portal_binding_guard
BEFORE INSERT ON managed_customer_identity_bindings
FOR EACH ROW
BEGIN
  IF NEW.weekly_report_email IS NULL AND (NEW.owner_invite_email IS NOT NULL OR NOT EXISTS (
    SELECT 1 FROM tenants WHERE id=NEW.tenant_id AND BINARY slug=BINARY '8west' AND status='active'
  )) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal identity provider is not admitted'; END IF;
END$$"""
def digest(sql):
    body=sql.split('FOR EACH ROW\n',1)[1].removesuffix('$$')
    return hashlib.sha256(body.encode()).hexdigest()
metadata=json.loads((ROOT/'tools/deploy/portal_identity_schema.json').read_text(encoding='utf-8'))
assert metadata.get('before') and metadata.get('after'), 'Both reviewed metadata states are required'
legacy_guards=['trg_mci_binding_no_delete','trg_mci_binding_no_update','trg_mci_outbox_business_immutable','trg_mci_outbox_no_delete']
legacy_definer='qygiabte_8westit_admin@localhost'
legacy_names=','.join("'"+name+"'" for name in legacy_guards)
# The original production migration used the old app principal; the later
# provider insert guard used root. Preserve that exact uniform legacy group.
pre=["SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ("+legacy_names+") AND DEFINER=CURRENT_USER();",
     "IF object_count<>4 THEN SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ("+legacy_names+") AND DEFINER='"+legacy_definer+"'; IF object_count<>4 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_legacy_definer_drift'; END IF; END IF;"]
post=[]
for table,facts in metadata['before']['tables'].items():
    for kind in ['columns','indexes','foreign_keys','foreign_key_rules','storage']:
        spec=facts[kind]; hashes=[spec['value']['sha256']]
        if 'after' in metadata: hashes.append(metadata['after']['tables'][table][kind]['value']['sha256'])
        query=spec['query'].replace('COUNT(*) AS count,','').replace(' AS sha256 FROM',' INTO fingerprint FROM')
        pre += [query+';',"IF fingerprint NOT IN ("+','.join("'"+h+"'" for h in sorted(set(hashes)))+") THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_"+kind+"_drift'; END IF;"]
        if 'after' in metadata:
            post += [query+';',"IF fingerprint<>'"+hashes[-1]+"' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_postflight_shape'; END IF;"]
    for c in facts['checks']:
        name=c['CONSTRAINT_NAME'];hashes=[c['ascii_literal_sha256']]
        if 'after' in metadata: hashes += [x['ascii_literal_sha256'] for x in metadata['after']['tables'][table]['checks'] if x['CONSTRAINT_NAME']==name]
        where=" FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='"+table+"' AND c.CONSTRAINT_NAME='"+name+"' AND t.ENFORCED='YES' AND SHA2(REPLACE(REPLACE(c.CHECK_CLAUSE,'_ascii','_utf8mb4'),'_latin1','_utf8mb4'),256)"
        pre += ["SELECT COUNT(*) INTO object_count"+where+" IN ("+','.join("'"+h+"'" for h in sorted(set(hashes)))+");","IF object_count<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_check_drift'; END IF;"]
        if 'after' in metadata: post += ["SELECT COUNT(*) INTO object_count"+where+"='"+hashes[-1]+"';","IF object_count<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_postflight_check'; END IF;"]
    for t in facts['triggers']:
        hashes=[t['sha256']]
        if t['TRIGGER_NAME']=='trg_mci_outbox_insert_guard': hashes.append(digest(guard))
        refusal="object_count<>1"
        if t['TRIGGER_NAME']=='trg_mci_outbox_insert_guard':
            block_hash=hashlib.sha256("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal identity migration incomplete'".encode()).hexdigest()
            refusal+=" AND NOT (object_count=0 AND NOT EXISTS (SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_outbox_insert_guard') AND EXISTS (SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_portal_install_block_outbox' AND EVENT_OBJECT_TABLE='managed_customer_identity_outbox' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND DEFINER=CURRENT_USER() AND SHA2(ACTION_STATEMENT,256)='"+block_hash+"'))"
        definer="(DEFINER=CURRENT_USER() OR DEFINER='"+legacy_definer+"')" if t['TRIGGER_NAME'] in legacy_guards else 'DEFINER=CURRENT_USER()'
        pre += ["SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='"+table+"' AND TRIGGER_NAME='"+t['TRIGGER_NAME']+"' AND EVENT_MANIPULATION='"+t['EVENT_MANIPULATION']+"' AND ACTION_TIMING='BEFORE' AND ACTION_ORIENTATION='ROW' AND "+definer+" AND SHA2(ACTION_STATEMENT,256) IN ("+','.join("'"+h+"'" for h in sorted(set(hashes)))+");","IF "+refusal+" THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_guard_drift'; END IF;"]
    allowed=[t['TRIGGER_NAME'] for t in facts['triggers']]+['trg_mci_portal_install_block_'+('binding' if table.endswith('bindings') else 'outbox')]
    pre += ["SELECT COUNT(*) INTO object_count FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='"+table+"' AND REFERENCED_TABLE_SCHEMA IS NOT NULL AND REFERENCED_TABLE_SCHEMA<>DATABASE();", "IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_cross_schema_fk'; END IF;", "SELECT COUNT(*) INTO object_count FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='"+table+"' AND CONSTRAINT_TYPE='CHECK';", "IF object_count<>"+str(len(facts['checks']))+" THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_check_inventory'; END IF;"]
    if table.endswith('bindings'): allowed.append('trg_mci_portal_binding_guard')
    pre += ["SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='"+table+"' AND TRIGGER_NAME NOT IN ("+','.join("'"+n+"'" for n in allowed)+");","IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_unexpected_guard'; END IF;"]

pre += ["SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_mci_portal_binding_guard' AND (EVENT_OBJECT_TABLE<>'managed_customer_identity_bindings' OR EVENT_MANIPULATION<>'INSERT' OR ACTION_TIMING<>'BEFORE' OR DEFINER<>CURRENT_USER() OR SHA2(ACTION_STATEMENT,256)<>'"+digest(binding_guard)+"');","IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_binding_guard_drift'; END IF;"]
blockers=[]
for suffix,table in [('binding','managed_customer_identity_bindings'),('outbox','managed_customer_identity_outbox')]:
    name='trg_mci_portal_install_block_'+suffix
    body="SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal identity migration incomplete'"
    block_hash=hashlib.sha256(body.encode()).hexdigest()
    blockers.append((name,'CREATE TRIGGER IF NOT EXISTS '+name+' BEFORE INSERT ON '+table+' FOR EACH ROW '+body+'$$'))
    pre += ["SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='"+name+"' AND (EVENT_OBJECT_TABLE<>'"+table+"' OR EVENT_MANIPULATION<>'INSERT' OR ACTION_TIMING<>'BEFORE' OR DEFINER<>CURRENT_USER() OR SHA2(ACTION_STATEMENT,256)<>'"+block_hash+"');","IF object_count<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_install_block_drift'; END IF;"]
post += ["SELECT COUNT(*) INTO object_count FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ((TRIGGER_NAME='trg_mci_outbox_insert_guard' AND SHA2(ACTION_STATEMENT,256)='"+digest(guard)+"') OR (TRIGGER_NAME='trg_mci_portal_binding_guard' AND SHA2(ACTION_STATEMENT,256)='"+digest(binding_guard)+"'));","IF object_count<>2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='portal_identity_postflight_guards'; END IF;"]
output="""-- Generated by tools/deploy/build_portal_identity_migration.py. Existing rows remain immutable.
-- Requires managed-providers migration. Apply under the Milepost release/write freeze.
SET NAMES utf8mb4;
SET @portal_previous_group_concat := @@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len=1048576;
DELIMITER $$
DROP PROCEDURE IF EXISTS mp_portal_identity_preflight$$
CREATE PROCEDURE mp_portal_identity_preflight()
BEGIN
DECLARE fingerprint CHAR(64);
DECLARE object_count INT;
"""+'\n'.join(pre)+"\nEND$$\nCALL mp_portal_identity_preflight()$$\n"+'\n'.join(s for _,s in blockers)+"\nDELIMITER ;\n"
output+="""ALTER TABLE managed_customer_identity_bindings
 MODIFY weekly_report_email VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
 DROP CHECK chk_mci_binding_report_email,
 ADD CONSTRAINT chk_mci_binding_report_email CHECK (
   (weekly_report_email IS NULL AND owner_invite_email IS NULL)
   OR (weekly_report_email IS NOT NULL AND weekly_report_email REGEXP '^[a-z0-9.!#$%&''*+/=?^_{}|~-]+@[a-z0-9.-]+[.][a-z0-9-]+$')
 );
DELIMITER $$
DROP TRIGGER IF EXISTS trg_mci_outbox_insert_guard$$
"""+guard+'\n'+binding_guard+'\nCALL mp_portal_identity_preflight()$$\n'
output+='DROP PROCEDURE IF EXISTS mp_portal_identity_postflight$$\nCREATE PROCEDURE mp_portal_identity_postflight()\nBEGIN\nDECLARE fingerprint CHAR(64);\nDECLARE object_count INT;\n'+'\n'.join(post)+'\nEND$$\nCALL mp_portal_identity_postflight()$$\nDROP PROCEDURE mp_portal_identity_postflight$$\n'
output+='\n'.join('DROP TRIGGER '+n+'$$' for n,_ in blockers)+'\nDROP PROCEDURE mp_portal_identity_preflight$$\nDELIMITER ;\nSET SESSION group_concat_max_len=@portal_previous_group_concat;\n'
path=MIG/'2026-10-03_portal_only_customer_identity.sql'
if '--check' in sys.argv:
    assert path.read_text(encoding='utf-8')==output,'Generated portal migration differs'
else:
    path.write_text(output,encoding='utf-8',newline='\n');print(path)
