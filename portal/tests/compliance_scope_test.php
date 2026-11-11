<?php
/**
 * A compliance pack counts sign-in and account events for the viewer's workspace only. CLI only and
 * HERMETIC.
 *
 *   php portal/tests/compliance_scope_test.php
 *
 * The real lib/compliance.php against a small SQLite audit log that holds two workspaces. These audit
 * rows belong to no client, so they were counted with no workspace at all: every workspace's sign-ins,
 * refused sign-ins and account changes showed in one workspace's pack, and made its "authentication
 * events" signal true even when it had none of its own. This proves the count, the signal and both
 * pages now stay inside one workspace.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/compliance.php';

$failed = 0; $passed = 0;
function scope_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$now = time();
$recent = gmdate('Y-m-d H:i:s', $now - 3600);
$old = gmdate('Y-m-d H:i:s', $now - 86400 * 400);
$since = $now - 86400 * 30;
$from = gmdate('Y-m-d H:i:s', $since);
// Workspace 7 is the viewer's and has had a quiet month. Workspace 8 is somebody else's and has not.
$pdo->exec("
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT, created_at TEXT);
INSERT INTO audit_log (tenant_id, user_id, agent_id, action, detail, created_at) VALUES
    (7, 3, NULL, 'login', 'sso', '$recent'),
    (7, 3, NULL, 'login', 'sso', '$recent'),
    (7, 3, NULL, 'user_delete', 'user_id=5 removed', '$recent'),
    (7, 3, NULL, 'login', 'long ago', '$old'),
    (7, 3, 100, 'remote_open', 'about one of our computers: belongs to a client, not counted here', '$recent'),
    (7, 3, NULL, 'job_create', 'not a sign-in or account action', '$recent'),
    (8, 9, NULL, 'login', 'theirs', '$recent'),
    (8, 9, NULL, 'login', 'theirs', '$recent'),
    (8, 9, NULL, 'login', 'theirs', '$recent'),
    (8, 9, NULL, 'sso_deny', 'reason=user_inactive sub=t8u44', '$recent'),
    (8, 9, NULL, 'password_reset', 'theirs', '$recent'),
    (8, 9, NULL, 'user_add', 'theirs', '$recent'),
    (NULL, NULL, NULL, 'login', 'failed, belongs to no workspace', '$recent');
");
$byAction = static function (array $rows): array {
    $out = [];
    foreach ($rows as $r) $out[(string)$r['action']] = (int)$r['c'];
    ksort($out);
    return $out;
};

scope_check('our pack counts our own sign-in and account events', $byAction(compliance_auth_action_counts($pdo, 7, $from)) === ['login' => 2, 'user_delete' => 1]);
scope_check('and theirs counts theirs', $byAction(compliance_auth_action_counts($pdo, 8, $from)) === ['login' => 3, 'password_reset' => 1, 'sso_deny' => 1, 'user_add' => 1]);
scope_check('nothing of theirs is in ours: no refused sign-in, no password reset, no added person',
    array_intersect(array_keys($byAction(compliance_auth_action_counts($pdo, 7, $from))), ['sso_deny', 'password_reset', 'user_add']) === []);
scope_check('a workspace with no events of its own counts none', compliance_auth_action_counts($pdo, 99, $from) === []);
scope_check('no workspace means nothing, never everything', compliance_auth_action_counts($pdo, 0, $from) === [] && compliance_auth_action_counts($pdo, -1, $from) === []);
scope_check('events that belong to no workspace are in nobody\'s pack',
    array_sum($byAction(compliance_auth_action_counts($pdo, 7, $from))) + array_sum($byAction(compliance_auth_action_counts($pdo, 8, $from))) === 9);
scope_check('the window still applies', $byAction(compliance_auth_action_counts($pdo, 7, gmdate('Y-m-d H:i:s', $now - 86400 * 500)))['login'] === 3);

// The signal the pack and its CSV are built from.
$pdo->exec("DELETE FROM audit_log WHERE tenant_id = 7 AND agent_id IS NULL");   // our workspace now has no such event at all
$ours = compliance_gather_signals($pdo, 10, [], $since, 7);
$theirs = compliance_gather_signals($pdo, 10, [], $since, 8);
scope_check('with no event of our own the signal is absent, although the other workspace has plenty', !isset($ours['auth_events']));
scope_check('their signal is present', ($theirs['auth_events'] ?? false) === true);
scope_check('called without a workspace the signal is absent', !isset(compliance_gather_signals($pdo, 10, [], $since)['auth_events']));

// Both pages pass the viewer's workspace, and neither counts audit rows on its own.
$lib = (string)file_get_contents(dirname(__DIR__) . '/lib/compliance.php');
foreach (['compliance_pack.php', 'compliance_export.php'] as $page) {
    $source = (string)file_get_contents(dirname(__DIR__) . '/public/' . $page);
    scope_check("$page hands the gatherer the viewer's workspace",
        str_contains($source, '$signals = compliance_gather_signals(db(), $clientId, $agents, $now - $days * 86400, tenant_require());'));
    scope_check("$page has no read of the audit log of its own", preg_match('/FROM\s+audit_log/i', $source) === 0);
}
scope_check('compliance_pack.php takes its per-action counts from the same read',
    str_contains((string)file_get_contents(dirname(__DIR__) . '/public/compliance_pack.php'), '$authCounts = compliance_auth_action_counts(db(), tenant_require(), $fromUtc);'));
// Every read of the audit log in the library is tied either to a workspace or to the client's own computers.
preg_match_all('/FROM audit_log\s+WHERE\s+([^"]+)"/', $lib, $reads);
scope_check('the library reads the audit log twice, and never without a workspace or a client\'s computers',
    count($reads[1]) === 2 && count(array_filter($reads[1], static fn(string $where): bool => str_starts_with(trim($where), 'tenant_id = ?') || str_starts_with(trim($where), 'agent_id IN'))) === 2);

echo $failed === 0 ? "COMPLIANCE SCOPE TESTS: $passed passed, 0 failed\n" : "COMPLIANCE SCOPE TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
