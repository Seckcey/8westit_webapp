<?php
declare(strict_types=1);
require_once __DIR__ . '/westy_admin_actions_fixture.php';

/** Use the real gate, catalog, audit, tenant seam and staff identity with a synthetic request. */
function standing_test_application(PDO $pdo): string
{
    $GLOBALS['wa_pdo'] = $pdo;
    $root = wa_application();
    foreach (['script_catalog_pins', 'automation_standing', 'script_run_controls', 'script_run_lifecycle'] as $lib) {
        if (!copy(dirname(__DIR__) . "/lib/$lib.php", "$root/lib/$lib.php")) throw new RuntimeException('Fixture copy failed');
    }
    require_once "$root/lib/automation.php";
    require_once "$root/lib/automation_approval.php";
    require_once "$root/lib/ai_staff.php";
    $GLOBALS['wa_user'] = ['id' => 1, 'role' => 'admin', 'tenant_id' => 1];
    $GLOBALS['CONFIG'] = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf' => 'synthetic-form'];
    return $root;
}

function standing_test_script(array $entry): array
{
    return [
        'id' => 7, 'tenant_id' => 1, 'version' => 1, 'catalog_key' => $entry['key'],
        'catalog_revision' => mp_catalog_revision($entry), 'catalog_imported_at' => '2026-11-19 12:00:00',
        'name' => $entry['name'], 'description' => $entry['description'], 'language' => $entry['language'],
        'platform' => $entry['language'], 'body' => $entry['body'], 'risk_level' => $entry['risk_level'],
        'review_required' => (int)in_array($entry['risk_level'], ['medium', 'high'], true),
        'generated_by_ai' => 0, 'ai_review_status' => 'none',
    ];
}
