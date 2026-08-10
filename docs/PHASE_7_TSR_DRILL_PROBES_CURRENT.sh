#!/bin/bash
# Phase 7 / T-SR — CURRENT permanent nine-regression runner.
#
# The ROUND1/ROUND2 files are immutable historical evidence of what ran on 2026-08-10. Round 2's
# section labelled F5 actually exercised credential deletion, not the historical F5 push-deploy
# posted-client defect. This living runner invokes the historical round-1 probes for R1-01/R1-02,
# then executes correctly numbered F1-F7 probes with feature-intact controls.
#
# THROWAWAY LOCAL DRILL ONLY. It mutates the disposable seed database and refuses a non-loopback URL.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
B="${MP_DRILL_BASE:-http://127.0.0.1:8090}"
if [[ ! "$B" =~ ^http://(127\.0\.0\.1|localhost):([1-9][0-9]{0,4})$ ]]; then
  echo "REFUSING: MP_DRILL_BASE must be exactly http://127.0.0.1:PORT or http://localhost:PORT" >&2
  exit 2
fi
B_PORT="${BASH_REMATCH[2]}"
if (( 10#$B_PORT > 65535 )); then
  echo "REFUSING: MP_DRILL_BASE port must be between 1 and 65535" >&2
  exit 2
fi
MYSQL_BIN="${MP_DRILL_MYSQL:-/tmp/mysql-8.0.40-winx64/bin/mysql.exe}"
[[ -x "$MYSQL_BIN" ]] || { echo "REFUSING: mysql client is not executable: $MYSQL_BIN" >&2; exit 2; }

C=/tmp/mp-tsr-current-t2.jar
C1=/tmp/mp-tsr-current-t1.jar
PASS=0; FAIL=0; declare -a FAILURES
t() { if [[ "$2" == "1" ]]; then echo "  ok   $1"; PASS=$((PASS+1)); else echo "FAIL   $1"; FAIL=$((FAIL+1)); FAILURES+=("$1"); fi; }
q() { "$MYSQL_BIN" -h 127.0.0.1 -P 3307 -u root --skip-password milepost_tsr_drill --batch --skip-column-names -e "$1"; }

reset_current_fixtures() {
  q "DELETE pa FROM policy_assignments pa JOIN policies p ON p.id=pa.policy_id WHERE p.name LIKE 'drill-%'"
  q "DELETE FROM policies WHERE name LIKE 'drill-%'"
  q "DELETE FROM lan_deploy_creds WHERE label LIKE 'drill-%'"
  q "DELETE FROM device_groups WHERE id=99 AND client_id=21 AND name='drill-own-group'"
  q "DELETE FROM enrollment_keys WHERE id=99 AND client_id IS NULL AND label='orphan-drill-current'"
  q "UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL, resolved_at=NULL WHERE id IN (1,2)"
  q "UPDATE agents SET policy_etag=NULL WHERE id IN (101,201)"
  q "UPDATE agents SET display_name='T2 Desktop One', client_id=21 WHERE id=201"
  rm -f "$C" "$C1"
}
cleanup_current_fixtures() { set +e; reset_current_fixtures >/dev/null 2>&1; return 0; }
trap cleanup_current_fixtures EXIT
reset_current_fixtures

need_count() {
  local label="$1" expected="$2" sql="$3" observed
  observed=$(q "$sql")
  [[ "$observed" == "$expected" ]] || {
    echo "ABORT: fixture preflight '$label' expected $expected, observed ${observed:-<empty>}" >&2
    exit 2
  }
}
need_count "exact two-tenant registry" 2 "SELECT COUNT(*) FROM tenants"
need_count "active house and drill registry anchors" 2 "SELECT COUNT(*) FROM tenants WHERE (id=1 AND slug='8west' AND status='active') OR (id=2 AND slug='drillmsp' AND status='active')"
need_count "client lineage and sentinels" 2 "SELECT COUNT(*) FROM clients WHERE (id=11 AND tenant_id=1 AND name='T1-Client') OR (id=21 AND tenant_id=2 AND name='T2-Client')"
need_count "agent lineage and sentinels" 2 "SELECT COUNT(*) FROM agents WHERE (id=101 AND tenant_id=1 AND client_id=11 AND site_id=1 AND group_id=1 AND hostname='T1-PC-ONE' AND display_name='T1 Desktop One') OR (id=201 AND tenant_id=2 AND client_id=21 AND site_id=2 AND group_id=2 AND hostname='T2-PC-ONE' AND display_name='T2 Desktop One')"
need_count "site lineage and sentinels" 2 "SELECT COUNT(*) FROM sites WHERE (id=1 AND client_id=11 AND name='T1-Site') OR (id=2 AND client_id=21 AND name='T2-Site')"
need_count "group lineage and sentinels" 2 "SELECT COUNT(*) FROM device_groups WHERE (id=1 AND client_id=11 AND name='T1-Group') OR (id=2 AND client_id=21 AND name='T2-Group')"
need_count "admin login fixtures" 2 "SELECT COUNT(*) FROM users WHERE (id=1 AND tenant_id=1 AND email='t1-admin@example.com' AND role='admin' AND is_active=1) OR (id=2 AND tenant_id=2 AND email='t2-admin@example.com' AND role='admin' AND is_active=1)"
need_count "alert lineage" 2 "SELECT COUNT(*) FROM alerts a JOIN agents g ON g.id=a.agent_id WHERE (a.id=1 AND g.id=101 AND g.tenant_id=1) OR (a.id=2 AND g.id=201 AND g.tenant_id=2)"

# Bind the loopback portal to the exact disposable seed before invoking the historical MUTATING
# runner. A loopback reverse proxy or a portal using some other database must stop here.
TOK=$(curl -fsS -c "$C" "$B/login.php" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
[[ ${#TOK} -eq 64 ]] || { echo "ABORT: disposable portal login token is missing" >&2; exit 2; }
loginCode=$(curl -sS -b "$C" -c "$C" -o /dev/null -w '%{http_code}' -d "csrf=$TOK" \
  -d "username=t2-admin@example.com" -d "password=password" "$B/login.php")
[[ "$loginCode" == "302" ]] || { echo "ABORT: disposable tenant-2 login expected 302, got $loginCode" >&2; exit 2; }
CSRF=$(curl -fsS -b "$C" "$B/policies.php" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
[[ ${#CSRF} -eq 64 ]] || { echo "ABORT: tenant-2 session CSRF is missing" >&2; exit 2; }
portalSeed=$(curl -fsS -b "$C" "$B/automation.php")
for sentinel in 'T2-Client' 'T2-Site' 'T2-Group' 'T2 Desktop One'; do
  grep -qF "$sentinel" <<<"$portalSeed" || {
    echo "ABORT: loopback portal is not bound to the disposable tenant-2 seed ($sentinel missing)" >&2
    exit 2
  }
done
for sentinel in 'T1-Client' 'T1-Site' 'T1-Group' 'T1 Desktop One'; do
  if grep -qF "$sentinel" <<<"$portalSeed"; then
    echo "ABORT: loopback portal seed binding leaked a tenant-1 sentinel ($sentinel)" >&2
    exit 2
  fi
done

# R1-01 + R1-02: run the immutable historical whole-portal probes only after their exact seed rows
# have been proven present through both MySQL and the authenticated portal.
MP_DRILL_BASE="$B" MP_DRILL_MYSQL="$MYSQL_BIN" bash "$HERE/PHASE_7_TSR_DRILL_PROBES_ROUND1.sh"

q "INSERT INTO enrollment_keys (id, client_id, label, key_value, is_active, bundle_rustdesk) VALUES (99, NULL, 'orphan-drill-current', REPEAT('9',64), 1, 1)"

echo ""
echo "── T-SR-R2-F1: global policy fan-out ─────────────────────────────────────────────────────"
curl -fsS -b "$C" -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=policy_save" \
  -d "name=drill-global-policy" -d 'doc_json={"metrics_interval_s":60}'
pid=$(q "SELECT id FROM policies WHERE name='drill-global-policy' AND tenant_id=2")
curl -fsS -b "$C" -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=assign_add" \
  -d "policy_id=$pid" -d "scope_type=global" -d "priority=10"
t1etag=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=1 AND policy_etag IS NOT NULL")
t2etag=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=2 AND policy_etag IS NOT NULL")
t "foreign fleet is not restamped" "$([[ "$t1etag" == "0" ]] && echo 1 || echo 0)"
t "own fleet is restamped (feature intact)" "$([[ "$t2etag" -ge 1 ]] && echo 1 || echo 0)"

echo ""
echo "── T-SR-R2-F2: group delete ──────────────────────────────────────────────────────────────"
before=$(q "SELECT COUNT(*) FROM device_groups WHERE id=1")
q "UPDATE agents SET policy_etag=NULL"
curl -fsS -b "$C" -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=group_delete" -d "id=1"
after=$(q "SELECT COUNT(*) FROM device_groups WHERE id=1")
t1touch=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=1 AND policy_etag IS NOT NULL")
t "foreign group survives and its agents are untouched" "$([[ "$before" == "1" && "$after" == "1" && "$t1touch" == "0" ]] && echo 1 || echo 0)"
q "INSERT INTO device_groups (id,client_id,name) VALUES (99,21,'drill-own-group')"
curl -fsS -b "$C" -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=group_delete" -d "id=99"
ownGone=$(q "SELECT COUNT(*) FROM device_groups WHERE id=99")
t "owned disposable group deletes (feature intact)" "$([[ "$ownGone" == "0" ]] && echo 1 || echo 0)"

echo ""
echo "── T-SR-R2-F3: alert-rule scope ownership ────────────────────────────────────────────────"
for spec in "client:11" "site:1" "group:1" "device:101"; do
  st="${spec%%:*}"; sid="${spec##*:}"
  resp=$(curl -sS -b "$C" -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=rule_save" \
    -d "scope_type=$st" -d "scope_id=$sid" -d "name=drill-rule-foreign" \
    -d 'thresholds={"cpu":{"critical":90}}' -w $'\n%{http_code}')
  status="${resp##*$'\n'}"; body="${resp%$'\n'*}"
  t "foreign $st scope is a 404 without disclosure" "$([[ "$status" == "404" ]] && printf '%s' "$body" | grep -qi 'scope target not found' && echo 1 || echo 0)"
done
for spec in "client:21" "site:2" "group:2" "device:201"; do
  st="${spec%%:*}"; sid="${spec##*:}"
  ownResp=$(curl -fsS -b "$C" -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=rule_save" \
    -d "scope_type=$st" -d "scope_id=$sid" -d "name=drill-rule-own-$st" \
    -d 'thresholds={"cpu":{"critical":90}}')
  ownRule=$(q "SELECT COUNT(*) FROM policies WHERE tenant_id=2 AND name='drill-rule-own-$st'")
  t "owned $st alert-rule scope saves (feature intact)" "$([[ "$ownRule" == "1" ]] && printf '%s' "$ownResp" | grep -q '"ok":true' && echo 1 || echo 0)"
done

echo ""
echo "── T-SR-R2-F4: deploy credential create ──────────────────────────────────────────────────"
curl -fsS -b "$C" -o /dev/null -X POST "$B/network.php" -d "csrf=$CSRF" -d "action=cred_add" \
  -d "client_id=11" -d "label=drill-foreign" -d "username=evil" -d "password=drill-only"
foreignCred=$(q "SELECT COUNT(*) FROM lan_deploy_creds WHERE client_id=11 AND label='drill-foreign'")
t "credential is not planted under a foreign client" "$([[ "$foreignCred" == "0" ]] && echo 1 || echo 0)"
curl -fsS -b "$C" -o /dev/null -X POST "$B/network.php" -d "csrf=$CSRF" -d "action=cred_add" \
  -d "client_id=21" -d "label=drill-own" -d "username=ok" -d "password=drill-only"
ownCred=$(q "SELECT COUNT(*) FROM lan_deploy_creds WHERE client_id=21 AND label='drill-own'")
t "owned client accepts a credential (feature intact)" "$([[ "$ownCred" == "1" ]] && echo 1 || echo 0)"

echo ""
echo "── T-SR-R2-F5: push-deploy posted client ─────────────────────────────────────────────────"
jobsBefore=$(q "SELECT COUNT(*) FROM jobs")
foreignBody=$(curl -fsS -L -b "$C" "$B/network.php" -d "csrf=$CSRF" -d "action=deploy" -d "client_id=11" -d "s24=bad")
if printf '%s' "$foreignBody" | grep -q 'Push-deploy is disabled'; then
  echo "ABORT: enable lan_deploy only in this throwaway drill portal; F5 cannot be exercised while gated off" >&2
  exit 2
fi
ownBody=$(curl -fsS -L -b "$C" "$B/network.php" -d "csrf=$CSRF" -d "action=deploy" -d "client_id=21" -d "s24=bad")
jobsAfter=$(q "SELECT COUNT(*) FROM jobs")
t "foreign client stops at the ownership gate" "$(printf '%s' "$foreignBody" | grep -q 'Pick a valid client' && echo 1 || echo 0)"
t "owned client advances to subnet validation (feature intact)" "$(printf '%s' "$ownBody" | grep -q 'Bad network' && echo 1 || echo 0)"
t "the malformed controls queue no job" "$([[ "$jobsBefore" == "$jobsAfter" ]] && echo 1 || echo 0)"

echo ""
echo "── T-SR-R2-F6: device/client reassignment ────────────────────────────────────────────────"
beforeClient=$(q "SELECT client_id FROM agents WHERE id=201")
curl -fsS -b "$C" -o /dev/null -X POST "$B/agent.php?id=201" -d "csrf=$CSRF" -d "action=update_agent" \
  -d "display_name=T2 Desktop One" -d "client_id=11"
afterClient=$(q "SELECT client_id FROM agents WHERE id=201")
mismatch=$(q "SELECT COUNT(*) FROM agents a JOIN clients c ON c.id=a.client_id WHERE a.tenant_id<>c.tenant_id")
t "foreign reassignment is refused and lineage stays consistent" "$([[ "$beforeClient" == "$afterClient" && "$mismatch" == "0" ]] && echo 1 || echo 0)"
curl -fsS -b "$C" -o /dev/null -X POST "$B/agent.php?id=201" -d "csrf=$CSRF" -d "action=update_agent" \
  -d "display_name=drill-own-edit" -d "client_id=21"
ownName=$(q "SELECT display_name FROM agents WHERE id=201")
t "owned same-client edit succeeds (feature intact)" "$([[ "$ownName" == "drill-own-edit" ]] && echo 1 || echo 0)"

echo ""
echo "── T-SR-R2-F7: orphan enrollment-key disclosure ─────────────────────────────────────────"
orphan=$(q "SELECT key_value FROM enrollment_keys WHERE id=99 AND client_id IS NULL AND label='orphan-drill-current'")
[[ -n "$orphan" ]] || { echo "ABORT: synthetic orphan fixture is missing; F7 would be vacuous" >&2; exit 2; }
for page in enroll-keys.php deploy.php; do
  body=$(curl -fsS -b "$C" "$B/$page")
  t "tenant 2 cannot see orphan secret on $page" "$(printf '%s' "$body" | grep -qF "$orphan" && echo 0 || echo 1)"
done
TOK1=$(curl -fsS -c "$C1" "$B/login.php" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -fsS -b "$C1" -c "$C1" -o /dev/null -d "csrf=$TOK1" -d "username=t1-admin@example.com" -d "password=password" "$B/login.php"
houseBody=$(curl -fsS -b "$C1" "$B/enroll-keys.php")
t "house tenant can still see the orphan for containment" "$(printf '%s' "$houseBody" | grep -qF "$orphan" && echo 1 || echo 0)"
CSRF1=$(printf '%s' "$houseBody" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
[[ ${#CSRF1} -eq 64 ]] || { echo "ABORT: house CSRF missing; containment control would be vacuous" >&2; exit 2; }
curl -fsS -b "$C1" -o /dev/null -X POST "$B/enroll-keys.php" -d "csrf=$CSRF1" -d "action=toggle" -d "id=99" -d "is_active=0"
orphanActive=$(q "SELECT is_active FROM enrollment_keys WHERE id=99")
t "house tenant can deactivate the orphan (containment intact)" "$([[ "$orphanActive" == "0" ]] && echo 1 || echo 0)"

echo ""
echo "$PASS current round-2 probes passed, $FAIL failed (round-1 runner also passed)"
if [[ $FAIL -gt 0 ]]; then printf '  - %s\n' "${FAILURES[@]}"; exit 1; fi
exit 0
