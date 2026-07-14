<?php
/**
 * JSON (read-only): the Governed Quick Actions catalog, browser-SAFE (no payload_tmpl, no secrets).
 * Session-authed, internal-role only. When tools.enabled is off it returns an honest disabled response
 * and exposes NO catalog surface.
 *
 *   GET tools_data.php            -> actions the current role may run (enabled + role-visible)
 *   GET tools_data.php?admin=1    -> full catalog incl. disabled (ADMIN only; management view)
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/tools.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
$role = (string)($user['role'] ?? '');
if (!in_array($role, ['admin', 'tech'], true)) json_err('Forbidden', 403);   // future client roles denied

if (!tools_enabled()) json_out(['ok' => true, 'enabled' => false, 'actions' => []]);

if (!empty($_GET['admin'])) {
    if ($role !== 'admin') json_err('Admins only', 403);
    json_out(['ok' => true, 'enabled' => true, 'admin' => true, 'actions' => tools_catalog_admin()]);
}

json_out(['ok' => true, 'enabled' => true, 'actions' => tools_catalog_for_role($role)]);
