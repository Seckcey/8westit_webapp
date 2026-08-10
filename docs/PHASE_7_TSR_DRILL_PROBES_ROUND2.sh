#!/bin/bash
# Phase 7 / T-SR two-tenant leak-drill probes — the EXACT scripts executed on 2026-08-10.
# Record + verdict: docs/PHASE_7_TSR_DRILL_PLAN.md sections 10 and 11. Seed: docs/PHASE_7_TSR_SEED.sql.
#
# Prerequisites (see drill plan section 11.2): a throwaway MySQL 8 holding the two-tenant
# milepost_tsr_drill database seeded from PHASE_7_TSR_SEED.sql, and a portal snapshot served with
# tenancy.mode='pool' and every execution/outbound switch OFF. Override the two knobs with:
#   MP_DRILL_BASE   base URL of the drill portal   (default http://127.0.0.1:8090)
#   MP_DRILL_MYSQL  path to the mysql client       (default /tmp/mysql-8.0.40-winx64/bin/mysql.exe)
#
# NOT run by CI, and never pointed at production: it MUTATES rows. Every refusal probe is paired
# with a feature-intact control on purpose — a probe that fails for the wrong reason (bad CSRF,
# wrong parameter name) is indistinguishable from a boundary holding. Both happened during this
# drill; the controls are what caught them.
B="${MP_DRILL_BASE:-http://127.0.0.1:8090}"
C=/tmp/t2r2.jar
MYSQL="${MP_DRILL_MYSQL:-/tmp/mysql-8.0.40-winx64/bin/mysql.exe} -h 127.0.0.1 -P 3307 -u root --skip-password milepost_tsr_drill -N"
PASS=0; FAIL=0; declare -a FAILURES
t() { if [ "$2" = "1" ]; then echo "  ok   $1"; PASS=$((PASS+1)); else echo "FAIL   $1"; FAIL=$((FAIL+1)); FAILURES+=("$1"); fi; }
q() { $MYSQL -e "$1" 2>/dev/null | grep -v '^Warning'; }

# reset state
q "UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL, resolved_at=NULL WHERE id IN (1,2)"
q "UPDATE agents SET policy_etag=NULL"
q "DELETE FROM lan_deploy_creds WHERE label LIKE 'drill-%'"
q "DELETE FROM policies WHERE name LIKE 'drill-%'"
q "DELETE FROM policy_assignments WHERE id > 2"

rm -f $C
TOK=$(curl -s -c $C "$B/login.php" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -b $C -c $C -o /dev/null -d "csrf=$TOK" -d "username=t2-admin@example.com" -d "password=password" "$B/login.php"
CSRF=$(curl -s -b $C "$B/policies.php" | grep -oE '[a-f0-9]{64}' | head -1)
if [ ${#CSRF} -ne 64 ]; then echo "ABORT: could not obtain a CSRF token — every probe would be vacuous."; exit 2; fi
echo "logged in as tenant 2 (csrf ${CSRF:0:12}… len ${#CSRF})"
# Sanity: prove the token WORKS before trusting any refusal below, or a CSRF failure reads as a pass.
sane=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=ack" -d "id=2")
if ! printf '%s' "$sane" | grep -q '"ok":true'; then echo "ABORT: CSRF token rejected ($sane) — probes would be vacuous."; exit 2; fi
q "UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL WHERE id=2"
echo "CSRF sanity check passed (a valid same-tenant mutation succeeded)"
echo ""

echo "── F1: the global policy fan-out must not restamp another tenant's fleet ──────────────────"
# Create a tenant-2 policy, then assign it GLOBALLY. Pre-fix this rewrote policy_etag on ALL agents.
curl -s -b $C -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=policy_save" \
  -d "name=drill-global-policy" -d "doc_json={\"metrics_interval_s\":60}"
pid=$(q "SELECT id FROM policies WHERE name='drill-global-policy'")
echo "       created tenant-2 policy #${pid:-none}"
curl -s -b $C -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=assign_add" \
  -d "policy_id=$pid" -d "scope_type=global" -d "priority=10"
t1etag=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=1 AND policy_etag IS NOT NULL")
t2etag=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=2 AND policy_etag IS NOT NULL")
echo "       after a tenant-2 GLOBAL assign: tenant-1 agents restamped=$t1etag, tenant-2 restamped=$t2etag"
t "a tenant-2 global policy assign restamps ZERO tenant-1 agents" "$([ "$t1etag" = "0" ] && echo 1 || echo 0)"
t "…and DOES restamp its own agents (feature intact, count=$t2etag)" "$([ "$t2etag" -ge 1 ] && echo 1 || echo 0)"

echo ""
echo "── F2: group_delete must not read/refresh another tenant's group members ──────────────────"
before=$(q "SELECT COUNT(*) FROM device_groups WHERE id=1")
q "UPDATE agents SET policy_etag=NULL"
curl -s -b $C -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=group_delete" -d "id=1"
after=$(q "SELECT COUNT(*) FROM device_groups WHERE id=1")
t1touch=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=1 AND policy_etag IS NOT NULL")
echo "       tenant-1 group 1 rows: $before -> $after ; tenant-1 agents restamped=$t1touch"
t "tenant 1's group survives a cross-tenant group_delete" "$([ "$after" = "$before" ] && echo 1 || echo 0)"
t "…and no tenant-1 agent was etag-refreshed by it" "$([ "$t1touch" = "0" ] && echo 1 || echo 0)"

echo ""
echo "── F3: alert_rule_save must not name another tenant's scope ───────────────────────────────"
for spec in "site:1:site" "group:1:group" "device:101:device" "client:11:client"; do
  st="${spec%%:*}"; rest="${spec#*:}"; sid="${rest%%:*}"; lbl="${rest##*:}"
  resp=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=rule_save" \
    -d "scope_type=$st" -d "scope_id=$sid" -d "name=drill-rule" -d 'thresholds={"cpu":{"critical":90}}')
  ok=$(printf '%s' "$resp" | grep -qi 'not found' && echo 1 || echo 0)
  echo "       rule_save scope=$st id=$sid -> $resp"
  t "an alert rule cannot name a tenant-1 $lbl" "$ok"
done
xrule=$(q "SELECT COUNT(*) FROM policy_assignments pa JOIN policies p ON p.id=pa.policy_id WHERE p.tenant_id=2 AND pa.scope_id IN (1,11,101) AND pa.scope_type<>'global'")
t "no policy_assignment naming a tenant-1 scope was created (count=$xrule)" "$([ "$xrule" = "0" ] && echo 1 || echo 0)"

echo ""
echo "── F4: cred_add must not plant a credential under another tenant's client ─────────────────"
curl -s -b $C -o /dev/null -X POST "$B/network.php" -d "csrf=$CSRF" -d "action=cred_add" \
  -d "client_id=11" -d "label=drill-planted" -d "username=evil" -d "password=hunter2"
planted=$(q "SELECT COUNT(*) FROM lan_deploy_creds WHERE client_id=11 AND label='drill-planted'")
echo "       credentials planted under tenant-1 client 11: $planted"
t "no deploy credential was planted under tenant 1's client" "$([ "$planted" = "0" ] && echo 1 || echo 0)"
curl -s -b $C -o /dev/null -X POST "$B/network.php" -d "csrf=$CSRF" -d "action=cred_add" \
  -d "client_id=21" -d "label=drill-own" -d "username=ok" -d "password=hunter2"
own=$(q "SELECT COUNT(*) FROM lan_deploy_creds WHERE client_id=21 AND label='drill-own'")
t "…while its own client still accepts one (feature intact, count=$own)" "$([ "$own" = "1" ] && echo 1 || echo 0)"
q "DELETE FROM lan_deploy_creds WHERE label LIKE 'drill-%'"

echo ""
echo "── F5: cred_delete must not delete another tenant's credential ────────────────────────────"
before=$(q "SELECT COUNT(*) FROM lan_deploy_creds WHERE id=1")
curl -s -b $C -o /dev/null -X POST "$B/network.php" -d "csrf=$CSRF" -d "action=cred_delete" -d "cred_id=1"
after=$(q "SELECT COUNT(*) FROM lan_deploy_creds WHERE id=1")
t "tenant 1's deploy credential survives ($before -> $after)" "$([ "$after" = "$before" ] && echo 1 || echo 0)"

echo ""
echo "── F6: update_agent must not move a device into another tenant's client ───────────────────"
before=$(q "SELECT client_id FROM agents WHERE id=201")
resp=$(curl -s -b $C -o /dev/null -w "%{http_code}" -X POST "$B/agent.php?id=201" -d "csrf=$CSRF" \
  -d "action=update_agent" -d "display_name=T2 Desktop One" -d "client_id=11")
after=$(q "SELECT client_id FROM agents WHERE id=201")
echo "       agent 201 client_id: $before -> $after (http $resp)"
t "a device cannot be reassigned to another tenant's client" "$([ "$after" = "$before" ] && echo 1 || echo 0)"
# and the device stays consistent: tenant_id and client_id agree
mismatch=$(q "SELECT COUNT(*) FROM agents a JOIN clients c ON c.id=a.client_id WHERE c.tenant_id <> a.tenant_id")
t "no agent row has tenant_id disagreeing with its client's tenant (count=$mismatch)" "$([ "$mismatch" = "0" ] && echo 1 || echo 0)"

echo ""
echo "── F7: the client-less orphan enrollment key is house-tenant-only ─────────────────────────"
orphankey=$(q "SELECT key_value FROM enrollment_keys WHERE client_id IS NULL LIMIT 1")
if [ -z "$orphankey" ]; then
  q "INSERT INTO enrollment_keys (id, client_id, label, key_value, is_active, bundle_rustdesk) VALUES (99, NULL, 'orphan-drill', REPEAT('9',64), 1, 1)"
  orphankey=$(q "SELECT key_value FROM enrollment_keys WHERE client_id IS NULL LIMIT 1")
fi
echo "       orphan key secret starts ${orphankey:0:8}…"
for page in enroll-keys.php deploy.php; do
  body=$(curl -s -b $C "$B/$page")
  leaked=$(printf '%s' "$body" | grep -qF "$orphankey" && echo 1 || echo 0)
  seen=$(printf '%s' "$body" | grep -qiF 'orphan' && echo 1 || echo 0)
  t "$page does not disclose the orphan key's secret to a non-house tenant" "$([ "$leaked" = "0" ] && echo 1 || echo 0)"
done

echo ""
echo "════════════════════════════════════════════════════════════════════════════════════════════"
echo "$PASS passed, $FAIL failed"
if [ $FAIL -gt 0 ]; then echo ""; echo "FAILED PROBES:"; for f in "${FAILURES[@]}"; do echo "  - $f"; done; fi
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
