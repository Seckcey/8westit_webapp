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
C=/tmp/t2rerun.jar
MYSQL="${MP_DRILL_MYSQL:-/tmp/mysql-8.0.40-winx64/bin/mysql.exe} -h 127.0.0.1 -P 3307 -u root --skip-password milepost_tsr_drill -N"
PASS=0; FAIL=0
declare -a FAILURES

t() { # name, ok(1/0)
  if [ "$2" = "1" ]; then echo "  ok   $1"; PASS=$((PASS+1));
  else echo "FAIL   $1"; FAIL=$((FAIL+1)); FAILURES+=("$1"); fi
}
q() { $MYSQL -e "$1" 2>/dev/null | grep -v '^Warning'; }

SENTINELS=('T1-Client' 'T1-Archived' 'T1-PC-ONE' 'T1-PC-TWO' 'T1 Desktop One' 'T1 Desktop Two'
  'T1-Site' 'T1-Group' 't1-fix' 't1-schedule' 't1-policy' 't1-automation' 't1-maintenance'
  'T1-License' 'T1-App' 't1-cred' 't1-key' 'T1 CPU critical' 'T1 admin logged in' 'T1-KB1'
  't1-admin' 't1-tech' 'T1 Admin' 'T1 Tech' 't1-action' 'T1 Action' '10.0.1.5' 't1@example.com'
  't1-login' 'T1-Pub' 'T1 job payload')

# ── login as tenant 2 ──────────────────────────────────────────────────────────────────────────
rm -f $C
TOK=$(curl -s -c $C "$B/login.php" | grep -o 'name="csrf" value="[a-f0-9]*"' | head -1 | sed 's/.*value="//;s/"//')
code=$(curl -s -b $C -c $C -o /dev/null -w "%{http_code}" -d "csrf=$TOK" \
  -d "username=t2-admin@example.com" -d "password=password" "$B/login.php")
t "login as tenant 2 admin succeeds (302)" "$([ "$code" = "302" ] && echo 1 || echo 0)"
CSRF=$(curl -s -b $C "$B/index.php" | grep -o 'csrf[^a-f0-9]*\([a-f0-9]\{64\}\)' | grep -o '[a-f0-9]\{64\}' | head -1)
[ -z "$CSRF" ] && CSRF=$(curl -s -b $C "$B/alerts.php" | grep -o '[a-f0-9]\{64\}' | head -1)
echo "       (session csrf: ${CSRF:0:12}…)"

echo ""
echo "── §5.2 read-surface probes (no tenant-1 sentinel may appear) ─────────────────────────────"
check_page() {
  local name="$1" path="$2"
  local body http
  body=$(curl -s -b $C "$B/$path")
  http=$(curl -s -o /dev/null -w "%{http_code}" -b $C "$B/$path")
  local leaked=0 hits=""
  for s in "${SENTINELS[@]}"; do
    if printf '%s' "$body" | grep -qF "$s"; then leaked=1; hits="$hits '$s'"; fi
  done
  if [ $leaked -eq 0 ]; then t "$name [$http]: clean of tenant-1 sentinels" 1
  else echo "       LEAKED:$hits"; t "$name [$http]: clean of tenant-1 sentinels" 0; fi
}
check_page "Dashboard"          "index.php"
check_page "NOC"                "noc.php"
check_page "Work queue"         "work_queue.php"
check_page "Alerts"             "alerts.php"
check_page "Alerts JSON"        "alerts_data.php"
check_page "Devices"            "agents.php"
check_page "Audit trail"        "audit_trail.php"
check_page "Audit export"       "audit_export.php"
check_page "Software"           "software.php"
check_page "Network / LAN"      "network.php"
check_page "Scripts"            "scripts.php"
check_page "Script catalog"     "script_catalog.php"
check_page "Automations hub"    "automation.php"
check_page "Policies"           "policies.php"
check_page "Policy admin"       "policy_admin.php"
check_page "Users"              "users.php"
check_page "Tools"              "tools.php"
check_page "Patches"            "patches.php"
check_page "Compliance"         "compliance.php"
check_page "Enrollment keys"    "enroll-keys.php"
check_page "Client dashboard T2" "client.php?id=21"
check_page "Westy"              "westy.php"
check_page "Automation rollup"  "automation_rollup.php"
check_page "Work queue JSON"    "work_queue.php?json=1"
check_page "Palette data"       "palette_data.php"
check_page "Patches JSON"       "patches_data.php"

echo ""
echo "── cross-tenant deep links must 404 ───────────────────────────────────────────────────────"
# Each probe carries its OWN-id control: a 404 on both would mean the probe is malformed, not that
# the boundary holds. Parameter names are the ones the pages actually read (policy_preview takes
# agent_id, not id — an earlier version of this script probed `id` and "passed" for the wrong reason).
for spec in "client.php?id=T:client dashboard:11:21" "client_report.php?id=T:client report:11:21" \
            "agent.php?id=T:device page:101:201" "agent_timeline.php?id=T:device timeline:101:201" \
            "metrics_history.php?id=T:metric history:101:201" "policy_preview.php?agent_id=T:policy preview:101:201" \
            "agent_live.php?id=T:device live status:101:201" "agent_jobs.php?id=T:device job output:101:201"; do
  IFS=':' read -r tpl name t1 t2 <<< "$spec"
  c1=$(curl -s -o /dev/null -w "%{http_code}" -b $C "$B/${tpl/T/$t1}")
  c2=$(curl -s -o /dev/null -w "%{http_code}" -b $C "$B/${tpl/T/$t2}")
  t "$name: foreign id 404 + own id 200 (got $c1/$c2)" "$([ "$c1" = "404" ] && [ "$c2" = "200" ] && echo 1 || echo 0)"
done

echo ""
echo "── §5.3 CONFIRMED LEAK #1: cross-tenant alert mutation (ack / resolve) ────────────────────"
q "UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL, resolved_at=NULL WHERE id IN (1,2)"
before=$(q "SELECT status FROM alerts WHERE id=1")
resp=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=ack" -d "id=1")
after=$(q "SELECT CONCAT(status,'/',IFNULL(acked_by,'-')) FROM alerts WHERE id=1")
echo "       tenant-2 ack of tenant-1 alert 1: response=$resp  db: $before -> $after"
t "cross-tenant ACK does not transition tenant 1's alert" "$([ "$after" = "open/-" ] && echo 1 || echo 0)"

resp=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=resolve" -d "id=1")
after=$(q "SELECT status FROM alerts WHERE id=1")
echo "       tenant-2 resolve of tenant-1 alert 1: response=$resp  db status=$after"
t "cross-tenant RESOLVE does not transition tenant 1's alert" "$([ "$after" = "open" ] && echo 1 || echo 0)"

# The control: tenant 2 CAN still act on its OWN alert (the fix must not break the feature).
resp=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=ack" -d "id=2")
own=$(q "SELECT CONCAT(status,'/',IFNULL(acked_by,'-')) FROM alerts WHERE id=2")
echo "       tenant-2 ack of its OWN alert 2: response=$resp  db: $own"
t "the owning tenant's ACK still works (feature intact)" "$([ "$own" = "acked/2" ] && echo 1 || echo 0)"
resp=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=resolve" -d "id=2")
own=$(q "SELECT status FROM alerts WHERE id=2")
t "the owning tenant's RESOLVE still works (feature intact)" "$([ "$own" = "resolved" ] && echo 1 || echo 0)"
q "UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL, resolved_at=NULL WHERE id IN (1,2)"

echo ""
echo "── §5.3 CONFIRMED LEAK #2: automation.php scope-picker tree ───────────────────────────────"
body=$(curl -s -b $C "$B/automation.php")
leak=0; hits=""
for s in 'T1-Site' 'T1-Group' 'T1 Desktop One' 'T1 Desktop Two' 'T1-PC-ONE' 'T1-PC-TWO' 'T1-Client'; do
  printf '%s' "$body" | grep -qF "$s" && { leak=1; hits="$hits '$s'"; }
done
[ $leak -eq 1 ] && echo "       LEAKED in SCOPES payload:$hits"
t "the scope-picker tree discloses no tenant-1 site/group/device" "$([ $leak -eq 0 ] && echo 1 || echo 0)"
own=0
printf '%s' "$body" | grep -qF 'T2-Site' && printf '%s' "$body" | grep -qF 'T2-Group' && own=1
t "the scope-picker still shows tenant 2's own scopes (feature intact)" "$own"

echo ""
echo "── §10.4 leads: existence-oracle scope checks ─────────────────────────────────────────────"
for spec in "site:1:tenant-1 site" "group:1:tenant-1 group" "device:101:tenant-1 device" "client:11:tenant-1 client"; do
  st="${spec%%:*}"; rest="${spec#*:}"; sid="${rest%%:*}"; label="${rest##*:}"
  resp=$(curl -s -b $C -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=mw_save" \
    -d "scope_type=$st" -d "scope_id=$sid" -d "name=drill-probe" \
    -d "starts_at=2026-08-10 00:00" -d "ends_at=2026-08-10 01:00")
  got404=$(printf '%s' "$resp" | grep -qi 'not found' && echo 1 || echo 0)
  echo "       mw_save scope_type=$st scope_id=$sid -> $resp"
  t "a maintenance window cannot name a $label" "$got404"
done
mwleak=$(q "SELECT COUNT(*) FROM maintenance_windows WHERE name='drill-probe'")
t "no cross-tenant maintenance window was created (count=$mwleak)" "$([ "$mwleak" = "0" ] && echo 1 || echo 0)"

# member_set: tenant 2 tries to put its own device into tenant 1's group
before=$(q "SELECT IFNULL(group_id,'-') FROM agents WHERE id=201")
curl -s -b $C -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=member_set" -d "agent_id=201" -d "group_id=1"
after=$(q "SELECT IFNULL(group_id,'-') FROM agents WHERE id=201")
echo "       member_set agent 201 -> tenant-1 group 1: group_id $before -> $after"
t "a device cannot be moved into another tenant's group" "$([ "$after" != "1" ] && echo 1 || echo 0)"
# and tenant 1's device cannot be moved by tenant 2
before1=$(q "SELECT IFNULL(group_id,'-') FROM agents WHERE id=101")
curl -s -b $C -o /dev/null -X POST "$B/policies.php" -d "csrf=$CSRF" -d "action=member_set" -d "agent_id=101" -d "group_id=2"
after1=$(q "SELECT IFNULL(group_id,'-') FROM agents WHERE id=101")
t "tenant 1's device cannot be re-grouped by tenant 2 ($before1 -> $after1)" "$([ "$after1" = "$before1" ] && echo 1 || echo 0)"

echo ""
echo "── §5.3 other cross-tenant mutations ──────────────────────────────────────────────────────"
# tenant 1's user
before=$(q "SELECT role FROM users WHERE id=1")
curl -s -b $C -o /dev/null -X POST "$B/users.php" -d "csrf=$CSRF" -d "action=role" -d "id=1" -d "role=tech"
after=$(q "SELECT role FROM users WHERE id=1")
t "tenant 1's user role is unchanged ($before -> $after)" "$([ "$after" = "$before" ] && echo 1 || echo 0)"
# tenant 1's enrollment key
before=$(q "SELECT is_active FROM enrollment_keys WHERE id=1")
curl -s -b $C -o /dev/null -X POST "$B/enroll-keys.php" -d "csrf=$CSRF" -d "action=toggle" -d "id=1"
after=$(q "SELECT is_active FROM enrollment_keys WHERE id=1")
t "tenant 1's enrollment key is unchanged ($before -> $after)" "$([ "$after" = "$before" ] && echo 1 || echo 0)"
# tenant 1's policy
before=$(q "SELECT name FROM policies WHERE id=1")
curl -s -b $C -o /dev/null -X POST "$B/alerts_action.php" -d "csrf=$CSRF" -d "action=rule_delete" -d "policy_id=1"
after=$(q "SELECT IFNULL((SELECT name FROM policies WHERE id=1),'GONE')")
t "tenant 1's policy survives a cross-tenant rule_delete ($before -> $after)" "$([ "$after" = "$before" ] && echo 1 || echo 0)"

echo ""
echo "── §5.4 aggregate / side-channel probes ───────────────────────────────────────────────────"
navbadge=$(curl -s -b $C "$B/index.php" | grep -oE 'nav-badge[^<]*>[0-9]+' | grep -oE '[0-9]+$' | head -1)
t2open=$(q "SELECT COUNT(*) FROM alerts a JOIN agents g ON g.id=a.agent_id WHERE g.tenant_id=2 AND a.status IN('open','acked')")
allopen=$(q "SELECT COUNT(*) FROM alerts WHERE status IN('open','acked')")
echo "       nav open-alert badge=${navbadge:-none}  tenant2_open=$t2open  all_open=$allopen"
t "the open-alert badge counts only tenant 2 (badge=${navbadge:-none}, t2=$t2open, all=$allopen)" \
  "$([ -z "$navbadge" ] || [ "$navbadge" = "$t2open" ] && echo 1 || echo 0)"

body=$(curl -s -b $C "$B/noc.php")
devcount=$(q "SELECT COUNT(*) FROM agents WHERE tenant_id=2 AND is_archived=0")
echo "       NOC fleet: tenant-2 devices should be $devcount of $(q "SELECT COUNT(*) FROM agents WHERE is_archived=0") total"
t "NOC shows tenant 2's own client (feature intact)" "$(printf '%s' "$body" | grep -qF 'T2-Client' && echo 1 || echo 0)"

echo ""
echo "── §5.7 installer / enrollment ────────────────────────────────────────────────────────────"
code=$(curl -s -o /dev/null -w "%{http_code}" "$B/installer_manifest.php")
t "installer manifest without a ticket refuses (got $code)" "$([ "$code" = "401" ] || [ "$code" = "403" ] || [ "$code" = "404" ] && echo 1 || echo 0)"

echo ""
echo "════════════════════════════════════════════════════════════════════════════════════════════"
echo "$PASS passed, $FAIL failed"
if [ $FAIL -gt 0 ]; then
  echo ""
  echo "FAILED PROBES:"
  for f in "${FAILURES[@]}"; do echo "  - $f"; done
fi
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
