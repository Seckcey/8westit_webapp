# 6.1b b4 piece 1 — F3 server-side never-auto-resolve — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Enforce D4's "a ransomware-canary alert never closes without a human" in portal code (unreachable from policy), with duplicate suppression so an in-flight latched sample after an operator resolve cannot mint a phantom alert — plus the missing regression net over the alert state machine.

**Architecture:** A code-level predicate `alert_human_resolve_only($mk)` in `portal/lib/alerts.php` keyed on `metric_key` (never on rule fields, which a policy doc can replace — the b3 F3 root cause). Three touch points: the cleared branch of `alerts_apply()` never auto-resolves such metrics; the breaching branch refuses to open a duplicate while `alert_state` still shows the latched breach; `alert_manual_resolve()` deliberately does NOT reset `alert_state` for such metrics (the latch memory that makes duplicate suppression work) and gains a portable SQL form + injectable PDO so the new hermetic suite can drive it. New DB-free hermetic suite `portal/tests/alert_state_machine_test.php` (SQLite in-memory behind a one-substitution PDO subclass), a new repo guard, CI wiring, and one deliberate pin move in the 6.1b closed-world allowlist.

**Tech Stack:** PHP 8.3 (portal), SQLite via pdo_sqlite (test only), node:test repo guards, GitHub Actions CI.

## Global Constraints

- Server-side only: NO agent change, NO schema/migration, NO config change, NO switch flip (F1/F4/F2 are piece 2).
- The ruled default rules must not move a byte: `'rw_canary_tripped' => ['op' => 'gte', 'critical' => 1, 'for_min' => 0]`, `'rw_write_velocity' => ['op' => 'gte', 'critical' => 200, 'for_min' => 2]` (pinned verbatim by `tests/repo/phase6_1b_rw_canary.test.js` and `portal/tests/rw_canary_test.php` — both must stay green UNMODIFIED except the one named allowlist addition).
- Velocity's auto-resolve asymmetry is CORRECT and must keep working (b3 verified it); only `rw_canary_tripped` becomes human-resolve-only.
- Guard pins that must survive untouched: `alert_resolve()` / `alert_insert()` signatures, the `alert_enqueue($pdo, … alert_dependency_reason($pdo, …));` call-site count, `alert_canary_trip_open()` signature (phase2_3/phase6_1b guards).
- Non-canary metrics: byte-identical behavior (hysteresis, escalation, manual-resolve state reset all unchanged).
- Repo guard suite must be run with the glob: `node --test "tests/repo/*.test.js"`.
- Commit per task; push only at the end; PR description MUST name the closed-world allowlist addition (pin-move doctrine).

---

### Task 1: Hermetic state-machine harness + regression net (current behavior)

**Files:**
- Create: `portal/tests/alert_state_machine_test.php`

**Interfaces:**
- Consumes: `alerts_evaluate(PDO, int, array, string)`, `alerts_apply(...)`, `alert_manual_resolve(int)`, `alert_canary_trip_open(PDO, int)` from the COPIED `lib/alerts.php`.
- Produces: the fixture pattern (SQLite `MpTestPdo`, schema, `check()`) that Task 2 extends with F3 sections.

- [ ] **Step 1: Write the suite skeleton with section A (current engine behavior) only.**

Copy the private-tree fixture pattern from `portal/tests/rw_canary_test.php` verbatim (tmp root, `mp-p61bf3-` prefix, rmtree guard, unreachable-DB config, `check()`). Copy `bootstrap.php`, `policy.php`, `alerts.php` into the fixture. Then add the SQLite layer:

```php
if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR, "pdo_sqlite is required for this suite\n"); exit(2); }

/** SQLite stand-in: translates the ONE MySQL-ism alerts.php uses (alert_state upsert). */
final class MpTestPdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = [])
    {
        $sql = preg_replace(
            '/ON DUPLICATE KEY UPDATE\s.*$/s',
            'ON CONFLICT(agent_id, rule_key) DO UPDATE SET breach_level=excluded.breach_level, '
            . 'breach_since=excluded.breach_since, clear_since=excluded.clear_since, '
            . 'last_val=excluded.last_val, last_eval_at=excluded.last_eval_at',
            $sql);
        return parent::prepare($sql, $options);
    }
}
$pdo = new MpTestPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE agents (id INTEGER PRIMARY KEY, hostname TEXT, display_name TEXT,
            client_id INT, is_archived INT DEFAULT 0, last_seen_at TEXT)");
$pdo->exec("CREATE TABLE alerts (id INTEGER PRIMARY KEY AUTOINCREMENT, agent_id INT, rule_key TEXT,
            metric_key TEXT, instance TEXT, severity TEXT, status TEXT, compare_op TEXT,
            threshold REAL, trigger_value REAL, last_val REAL, message TEXT,
            opened_at TEXT, acked_at TEXT, acked_by INT, resolved_at TEXT)");
$pdo->exec("CREATE TABLE alert_state (agent_id INT, rule_key TEXT, breach_level TEXT,
            breach_since TEXT, clear_since TEXT, last_val REAL, last_eval_at TEXT,
            PRIMARY KEY (agent_id, rule_key))");
$pdo->exec("CREATE TABLE alert_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT, alert_id INT,
            event TEXT, channel TEXT, target TEXT, status TEXT, last_error TEXT, next_try_at TEXT)");
$pdo->exec("INSERT INTO agents (id, hostname) VALUES (1, 'TEST-PC')");

function mp_t(string $base, int $plusMin): string { return gmdate('Y-m-d H:i:s', strtotime($base . ' UTC') + $plusMin * 60); }
function mp_alert_row(PDO $pdo, int $agentId, string $ruleKey): ?array {
    $st = $pdo->prepare('SELECT * FROM alerts WHERE agent_id=? AND rule_key=? ORDER BY id DESC LIMIT 1');
    $st->execute([$agentId, $ruleKey]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
function mp_alert_count(PDO $pdo, int $agentId, string $ruleKey): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM alerts WHERE agent_id=? AND rule_key=?');
    $st->execute([$agentId, $ruleKey]);
    return (int)$st->fetchColumn();
}
```

Note: `maintenance_active_for_agent()` / `alert_thresholds_for_agent()` / `alert_dependency_reason()` all hit the global `db()` (unreachable in the fixture), throw internally, and fall back to no-maintenance / built-in defaults / no-suppression — exactly what this suite wants. Do not stub them.

Section A checks (`$T0 = '2026-08-05 12:00:00'`):

```php
/* A1: a momentary CPU spike never alerts (for_min 10 not yet sustained). */
alerts_evaluate($pdo, 1, [['cpu', '', 99]], $T0);
check(mp_alert_count($pdo, 1, 'cpu') === 0, 'A1 spike below sustain window opens nothing');

/* A2: the same breach sustained past for_min opens ONE critical alert. */
alerts_evaluate($pdo, 1, [['cpu', '', 99]], mp_t($T0, 10));
$a = mp_alert_row($pdo, 1, 'cpu');
check($a !== null && $a['status'] === 'open' && $a['severity'] === 'critical',
      'A2 sustained breach opens a critical alert');

/* A3: hysteresis — a good value inside clear_min does NOT resolve; past it, auto-resolve. */
alerts_evaluate($pdo, 1, [['cpu', '', 50]], mp_t($T0, 11));
check(mp_alert_row($pdo, 1, 'cpu')['status'] === 'open', 'A3a good value inside the clear window holds');
alerts_evaluate($pdo, 1, [['cpu', '', 50]], mp_t($T0, 22));
check(mp_alert_row($pdo, 1, 'cpu')['status'] === 'resolved', 'A3b past the clear window auto-resolves');
check(mp_alert_count($pdo, 1, 'cpu') === 1, 'A3c one episode = one row (no duplicate)');

/* A4: warning escalates the SAME alert to critical (mem: warning 90 / critical 97, for_min 10). */
alerts_evaluate($pdo, 1, [['mem', '', 92]], $T0);
alerts_evaluate($pdo, 1, [['mem', '', 92]], mp_t($T0, 10));
check(mp_alert_row($pdo, 1, 'mem')['severity'] === 'warning', 'A4a sustained 92% opens warning');
alerts_evaluate($pdo, 1, [['mem', '', 98]], mp_t($T0, 11));
$m = mp_alert_row($pdo, 1, 'mem');
check($m['severity'] === 'critical' && mp_alert_count($pdo, 1, 'mem') === 1,
      'A4b worsening escalates in place — never a second row');

/* A5: velocity keeps its ruled asymmetry — opens after 2 min sustained, auto-resolves after quiet. */
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 36106]], $T0);
check(mp_alert_count($pdo, 1, 'rw_write_velocity:C:') === 0, 'A5a velocity needs 2 sustained minutes');
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 36106]], mp_t($T0, 2));
check(mp_alert_row($pdo, 1, 'rw_write_velocity:C:')['status'] === 'open', 'A5b sustained storm opens critical');
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 3]], mp_t($T0, 3));
alerts_evaluate($pdo, 1, [['rw_write_velocity', 'C:', 3]], mp_t($T0, 6));
check(mp_alert_row($pdo, 1, 'rw_write_velocity:C:')['status'] === 'resolved',
      'A5c velocity AUTO-resolves after the quiet window — the correct asymmetry (b3 verified)');
```

End with the standard pass/fail summary line: `ALERT STATE MACHINE TESTS PASSED/FAILED ($pass pass, $fail fail)` and exit code.

- [ ] **Step 2: Run it — section A must PASS against the UNCHANGED engine.**

Run: `php portal/tests/alert_state_machine_test.php`
Expected: PASS (this is the regression net; if any A-check fails, the harness — not the engine — is wrong; fix the harness).

- [ ] **Step 3: Commit.**

```bash
git add portal/tests/alert_state_machine_test.php
git commit -m "test: hermetic alert state-machine regression net (6.1b b4 pre-F3)"
```

### Task 2: F3 — failing tests, then the alerts.php fix

**Files:**
- Modify: `portal/tests/alert_state_machine_test.php` (append sections B/C)
- Modify: `portal/lib/alerts.php` (`alerts_apply` both branches, new `alert_human_resolve_only()`, `alert_manual_resolve()`)

**Interfaces:**
- Produces: `alert_human_resolve_only(string $mk): bool` (Task 3 guard pins it); `alert_manual_resolve(int $alertId, ?PDO $pdo = null): bool` (signature gains an optional injectable PDO — existing caller `alerts_action.php:29` is unaffected).

- [ ] **Step 1: Append the F3 test sections (agent id 2; `$T0` reused).**

```php
$pdo->exec("INSERT INTO agents (id, hostname) VALUES (2, 'CANARY-PC')");

/* B1: a canary trip is critical the moment a 1 arrives (zero-sustain — unchanged). */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], $T0);
$c = mp_alert_row($pdo, 2, 'rw_canary_tripped:C:');
check($c !== null && $c['status'] === 'open' && $c['severity'] === 'critical', 'B1 trip opens critical instantly');
check(alert_canary_trip_open($pdo, 2) === true, 'B2 trip_open rides true while the alert is open');

/* B3 — THE F3 CORE: a 0 sample must NEVER auto-resolve a canary alert, however long it persists. */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 0]], mp_t($T0, 1));
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'open', 'B3a a clean sample never closes it');
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 0]], mp_t($T0, 120));
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'open', 'B3b two hours clean STILL never closes it');

/* B4: a policy-authored rule cannot reopen the door (predicate is keyed on metric, not rule fields). */
$hostile = ['op' => 'gte', 'warning' => null, 'critical' => 1.0, 'for_min' => 0, 'clear_min' => 0];
alerts_apply($pdo, 2, 'rw_canary_tripped:C:', 'rw_canary_tripped', 'C:', 0.0, $hostile, mp_t($T0, 121),
             null, mp_alert_row($pdo, 2, 'rw_canary_tripped:C:'));
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'open',
      'B4 an authored clear_min=0 rule STILL cannot auto-resolve (code predicate, policy-unreachable)');

/* B5: the human path works, and releases trip_open. */
$c = mp_alert_row($pdo, 2, 'rw_canary_tripped:C:');
/* re-assert the latch first, as the real agent does (it is still reporting 1 at resolve time) */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], mp_t($T0, 122));
check(alert_manual_resolve((int)$c['id'], $pdo) === true, 'B5a operator resolve transitions the alert');
check(mp_alert_row($pdo, 2, 'rw_canary_tripped:C:')['status'] === 'resolved', 'B5b resolved for real');
check(alert_canary_trip_open($pdo, 2) === false, 'B5c trip_open releases — the agent may re-plant');

/* B6 — DUPLICATE SUPPRESSION: an in-flight latched 1 right after the resolve mints NOTHING. */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], mp_t($T0, 123));
check(mp_alert_count($pdo, 2, 'rw_canary_tripped:C:') === 1,
      'B6a the in-flight latched 1 after a resolve is the SAME episode — no phantom duplicate');
check(alert_canary_trip_open($pdo, 2) === false, 'B6b so the latch handshake still releases (no ping-pong)');

/* B7: after the agent re-plants and reports 0, a NEW 1 is a NEW incident. */
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 0]], mp_t($T0, 125));
alerts_evaluate($pdo, 2, [['rw_canary_tripped', 'C:', 1]], mp_t($T0, 180));
$c2 = mp_alert_row($pdo, 2, 'rw_canary_tripped:C:');
check($c2['status'] === 'open' && mp_alert_count($pdo, 2, 'rw_canary_tripped:C:') === 2,
      'B7 a 0 (re-plant confirmed) then a fresh 1 opens a NEW alert — detection is not dulled');

/* C1: non-canary manual resolve still resets state (fresh-episode timer — unchanged semantics). */
alerts_evaluate($pdo, 1, [['cpu', '', 99]], mp_t($T0, 100));
alerts_evaluate($pdo, 1, [['cpu', '', 99]], mp_t($T0, 110));
$cpu = mp_alert_row($pdo, 1, 'cpu');
check($cpu['status'] === 'open', 'C1a second cpu episode open');
check(alert_manual_resolve((int)$cpu['id'], $pdo) === true, 'C1b manual resolve works');
$st = $pdo->prepare("SELECT breach_level FROM alert_state WHERE agent_id=1 AND rule_key='cpu'");
$st->execute();
check($st->fetchColumn() === 'none', 'C1c non-canary state resets — a still-breaching value starts a fresh for_min');
```

- [ ] **Step 2: Run — B3a/B3b/B4/B6a must FAIL (auto-resolve + duplicate exist today).**

Run: `php portal/tests/alert_state_machine_test.php`
Expected: FAIL on B3a, B3b, B4, B6a (and cascades). A/B1/B2 stay green.

- [ ] **Step 3: Implement in `portal/lib/alerts.php`.**

(1) New predicate directly above `alert_canary_trip_open()`:

```php
/**
 * Phase 6.1b b4 (F3): metrics whose alerts only a HUMAN may resolve. The engine never
 * auto-resolves them — and the predicate is keyed on metric_key in CODE, so no policy-authored
 * rule can reach it (b3 proved rule fields are replaceable wholesale: alert_lookup_rule() lets a
 * doc override clear_min/for_min, and rw_canary_tripped is Westy-authorable). An authored
 * threshold can tune when these OPEN, never how they CLOSE. D4's promise, enforced server-side.
 */
function alert_human_resolve_only(string $mk): bool
{
    return $mk === 'rw_canary_tripped';
}
```

(2) `alerts_apply()` breaching branch — duplicate suppression. Replace `if (!$active) {` body's first line so it reads:

```php
        if (!$active) {
            // F3 duplicate suppression: an operator resolve deliberately does NOT reset this
            // metric's alert_state (see alert_manual_resolve), so a still-latched breach arriving
            // after the resolve shows prior state != 'none' here — the SAME episode, not a new
            // incident. Opening on it minted the b3 phantom duplicate (and, once auto-resolve is
            // closed, would ping-pong the latch handshake forever). A new episode requires an
            // observed non-breaching sample (state back to 'none') first.
            if (alert_human_resolve_only($mk) && $state && $state['breach_level'] !== 'none') return;
            $msg = alert_message($mk, $inst, $val, $thr, $rule['op']);
            ...
```

(3) `alerts_apply()` cleared branch — never auto-resolve. At the top of `if ($active) {` in the `else` (cleared) arm:

```php
        if ($active) {
            if (alert_human_resolve_only($mk)) {
                // F3: NEVER auto-resolve — record the clean value, keep the alert for a human.
                // State returns to 'none' so a later breach reads as a genuine new edge.
                alert_state_upsert($pdo, $agentId, $ruleKey, 'none', null, null, $val, $now);
                $pdo->prepare('UPDATE alerts SET last_val=? WHERE id=?')->execute([$val, (int)$active['id']]);
                return;
            }
            $clearSince = ...   // existing hysteresis path, unchanged
```

(4) `alert_manual_resolve()` — injectable PDO, latch-preserving state handling, portable SQL:

```php
/**
 * Manually resolve an active alert and reset its state so a still-breaching condition starts a
 * fresh for_min timer (a new episode) rather than immediately re-opening.
 * Human-resolve-only metrics (F3) skip the state reset ON PURPOSE: the agent keeps asserting the
 * latched value until its next heartbeat sees trip_open=false, and the un-reset state is what
 * lets alerts_apply() recognize those in-flight samples as the same episode instead of minting a
 * duplicate. Their state returns to 'none' only when a genuine non-breaching sample arrives.
 * $pdo is injectable for the hermetic state-machine suite; production callers omit it.
 */
function alert_manual_resolve(int $alertId, ?PDO $pdo = null): bool
{
    $pdo = $pdo ?? db();
    $mkSt = $pdo->prepare('SELECT metric_key FROM alerts WHERE id=?');
    $mkSt->execute([$alertId]);
    $mk = $mkSt->fetchColumn();
    $st = $pdo->prepare("UPDATE alerts SET status='resolved', resolved_at=? WHERE id=? AND status IN('open','acked')");
    $st->execute([gmdate('Y-m-d H:i:s'), $alertId]);
    if ($st->rowCount() === 0) return false;
    if ($mk !== false && alert_human_resolve_only((string)$mk)) return true;
    // Correlated-subquery form of the old UPDATE..JOIN (same rows; portable to the test SQLite).
    $pdo->prepare(
        "UPDATE alert_state SET breach_level='none', breach_since=NULL, clear_since=NULL
          WHERE EXISTS (SELECT 1 FROM alerts a WHERE a.id=? AND a.agent_id=alert_state.agent_id
                        AND a.rule_key=alert_state.rule_key)"
    )->execute([$alertId]);
    return true;
}
```

- [ ] **Step 4: Run the suite — ALL checks pass. Lint both files.**

Run: `php portal/tests/alert_state_machine_test.php` → PASS; `php -l portal/lib/alerts.php` → OK.
Also re-run the sibling hermetic suite: `php portal/tests/rw_canary_test.php` → must still PASS unmodified.

- [ ] **Step 5: Commit.**

```bash
git add portal/lib/alerts.php portal/tests/alert_state_machine_test.php
git commit -m "fix: 6.1b F3 — canary alerts never auto-resolve; server-side latch + duplicate suppression"
```

### Task 3: Guard, CI wiring, allowlist pin move, docs

**Files:**
- Create: `tests/repo/phase6_1b_b4_alert_latch.test.js`
- Modify: `tests/repo/phase6_1b_rw_canary.test.js` (ALLOW set: add `portal/tests/alert_state_machine_test.php` — the ONE deliberate pin move)
- Modify: `.github/workflows/ci.yml` (run the new hermetic suite)
- Modify: `docs/PHASE_6_1B_B4_FIX_SLICE.md` (§4 status: F3 implemented, pending re-drill)

**Interfaces:**
- Consumes: `alert_human_resolve_only`, the comment/structure landed in Task 2 (static pins match on code, not comments).

- [ ] **Step 1: Write the guard** (same skeleton as `phase6_1b_rw_canary.test.js`: run-the-php-suite test with the ENOENT/IN_CI dance, plus static pins):

```js
'use strict';
/**
 * Phase 6.1b b4 (F3) — server-side never-auto-resolve for canary alerts.
 * Runs the hermetic alert state-machine suite and statically pins:
 *  - the human-resolve-only predicate exists, is keyed on metric_key in CODE, and names
 *    rw_canary_tripped (policy-unreachable by construction);
 *  - the cleared branch of alerts_apply() consults it BEFORE the hysteresis auto-resolve;
 *  - the breaching branch carries the duplicate-suppression check;
 *  - alert_manual_resolve() keeps the latch state for human-resolve-only metrics;
 *  - CI runs the suite (a guard that never executes protects nothing).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const ALERTS = readN('portal/lib/alerts.php');
const CI = readN('.github/workflows/ci.yml');

test('the hermetic alert state-machine suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/alert_state_machine_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the b4 F3 suite must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`alert state-machine suite failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /ALERT STATE MACHINE TESTS PASSED/, stdout);
});

test('the F3 predicate is code-keyed and wired into every path that could close or duplicate', () => {
  assert.match(ALERTS, /function alert_human_resolve_only\(string \$mk\): bool\n\{\n    return \$mk === 'rw_canary_tripped';\n\}/,
    'the predicate must be a code-level metric_key comparison — never a rule field');
  const cleared = ALERTS.slice(ALERTS.indexOf('// Cleared: auto-resolve only after'));
  assert.ok(cleared.indexOf('alert_human_resolve_only($mk)') >= 0
         && cleared.indexOf('alert_human_resolve_only($mk)') < cleared.indexOf('alert_resolve($pdo,'),
    'the cleared branch must consult the predicate BEFORE the hysteresis auto-resolve');
  assert.match(ALERTS, /if \(alert_human_resolve_only\(\$mk\) && \$state && \$state\['breach_level'\] !== 'none'\) return;/,
    'the breaching branch must suppress a duplicate while the prior state is still latched');
  const mr = ALERTS.slice(ALERTS.indexOf('function alert_manual_resolve('));
  assert.match(mr.slice(0, mr.indexOf('function ', 10)), /alert_human_resolve_only\(\(string\)\$mk\)\) return true;/,
    'manual resolve must keep the latch state for human-resolve-only metrics (duplicate-suppression memory)');
});

test('CI runs the suite', () => {
  assert.match(CI, /php portal\/tests\/alert_state_machine_test\.php/, 'ci.yml must run the b4 F3 hermetic suite');
});
```

- [ ] **Step 2: Add the ALLOW entry** in `tests/repo/phase6_1b_rw_canary.test.js` after the `capabilities_test.php` line:

```js
    'portal/tests/alert_state_machine_test.php',   // the b4 F3 regression net (alerting, not response wiring)
```

- [ ] **Step 3: Add the CI step** in `.github/workflows/ci.yml`, immediately after the "Run ransomware canary tests" step, same shape:

```yaml
      # Phase 6.1b b4 (F3): the alert state-machine regression net — open/escalate/hysteresis plus
      # the human-resolve-only latch (canary alerts never auto-resolve; no phantom duplicates).
      # DB-free: SQLite in-memory stands in for MySQL behind a one-substitution PDO subclass.
      - name: Run alert state-machine tests (PHP, DB-free)
        run: |
          set -euo pipefail
          php portal/tests/alert_state_machine_test.php
```

- [ ] **Step 4: Update `docs/PHASE_6_1B_B4_FIX_SLICE.md`** §4 row `F1 / F2 / F3 / F4 implementation` → split: F3 IMPLEMENTED (this PR, pending re-drill; predicate + duplicate suppression + state-machine net), F1/F2/F4 still NOT STARTED. Add one sentence under §3's F3 bullets noting the shipped shape matches the investigation's prescription.

- [ ] **Step 5: Run everything.**

Run: `node --test "tests/repo/*.test.js"` (the glob, quoted) → all pass.
Run: `php -l` on changed PHP; `php portal/tests/alert_state_machine_test.php` once more.

- [ ] **Step 6: Commit.**

```bash
git add tests/repo/phase6_1b_b4_alert_latch.test.js tests/repo/phase6_1b_rw_canary.test.js .github/workflows/ci.yml docs/PHASE_6_1B_B4_FIX_SLICE.md
git commit -m "test+ci+docs: 6.1b b4 F3 guard, CI wiring, closed-world allowlist pin move (named)"
```

### Task 4: Push + PR

- [ ] **Step 1: Push** `fix/6.1b-b4-f3-server-latch`; open a PR titled `fix: 6.1b b4 F3 — canary alerts never auto-resolve (server-side latch + duplicate suppression)`. The body MUST: name the closed-world allowlist addition (`portal/tests/alert_state_machine_test.php`) as a deliberate pin move; state that no default rule value moved; state server-only scope (no agent/schema/config change); note velocity auto-resolve is deliberately preserved. End with the Claude Code attribution line.
- [ ] **Step 2: Watch PR CI to green.** Report the run id. STOP — merge + deploy is Frank's prompt 2.

## Self-Review Notes

- Spec coverage: F3 predicate (investigation bullet 6) ✓; duplicate suppression (bullet 7) ✓; regression net (bullet 9) ✓; policy-unreachability proven by test B4 ✓; velocity asymmetry preserved (A5) ✓; heartbeat latch handshake unaffected — `alert_canary_trip_open()` untouched ✓.
- The only auto-resolve paths that can touch a canary alert: `alerts_apply` cleared branch (fixed) and the archived-device housekeeping in `alerts_sweep_offline` (correct to keep — a retired device's alerts should close; noted in the PR body).
- Guard-pin audit: `alert_enqueue(...alert_dependency_reason...)` call-site count unchanged (the cleared-branch site remains textually intact below the early return); `alert_resolve`/`alert_insert` signatures untouched; rw_canary default-rule regexes untouched.
