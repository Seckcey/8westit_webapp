<?php
/**
 * JSON, read-only: has the first computer of this setup link checked in?
 *
 * Step 3 of Add a computer asks this every 10 seconds while "Keep checking for me" is on, so the page
 * never has to reload itself. It answers one yes-or-no question and nothing else:
 *
 *   GET setup_status.php?link=<row number>   →   {"checked_in": true|false}
 *
 * Who may ask about which link is exactly who may open deploy.php?resume=<row number>:
 *   - an administrator: a live, unexpired link of their own workspace (mp_computer_setup_find());
 *   - anyone else: only the one link they made in this session, for as long as deploy.php lets them
 *     use it (mp_computer_setup_own_link()).
 * Every other case is one and the same 404: another workspace's link, a switched-off or expired link,
 * a number that is no link, and a technician asking about a link that is not theirs. Nothing about a
 * link is ever returned: no key, no token, no address, no name, not even its client.
 *
 * It reads; it writes nothing, creates nothing and does not extend the session's note of the link.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // the scoping seam
require_once __DIR__ . '/../lib/managed_customer.php';
require_once __DIR__ . '/../lib/computer_setup.php';
require_once __DIR__ . '/../lib/enrollment_evidence.php';
enforce_https();
$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') json_err('Method not allowed', 405);

$tenantId = tenant_require();
$keyId = mp_computer_setup_id($_GET['link'] ?? null) ?? 0;
$ownLinkId = mp_computer_setup_own_link($_SESSION['mp_deploy_own'] ?? null, (int)($user['id'] ?? 0), $tenantId, time());
// Nothing below needs the session: let go of it so this check never holds up another tab.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

// Decided before the link is looked up, as on deploy.php: a technician learns nothing about any link
// but their own, not even whether it exists.
if (!mp_computer_setup_may_open(($user['role'] ?? '') === 'admin', $keyId, $ownLinkId)) json_err('Not found', 404);
$link = mp_computer_setup_find(db(), $tenantId, $keyId);
if ($link === null) json_err('Not found', 404);

header('Cache-Control: no-store');
json_out(['checked_in' => mp_enrollment_first_check_in(db(), $tenantId, (int)$link['client_id'], $keyId, time())]);
