<?php
/** Check setup questions and role-specific sources against the released Help catalog, without a database. */
declare(strict_types=1);
require_once __DIR__.'/../lib/help_westy.php';
require_once __DIR__.'/../lib/screens.php';

function tenant_require(): int
{
    throw new RuntimeException('Runbooks are unavailable in this catalog test.');
}

function setup_guide_check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function setup_guide_expect_first(array $user, string $question, string $id): void
{
    $matches = mp_help_westy_matches($user, $question);
    $first = $matches[0]['id'] ?? '(none)';
    $scores = array_column($matches, 'score', 'id');
    setup_guide_check($first === $id,
        "Expected $id first for {$user['role']} asking '$question', got $first with scores ".json_encode($scores, JSON_THROW_ON_ERROR));
}

$admin = ['role' => 'admin', 'tenant_id' => 1];
$tech = ['role' => 'tech', 'tenant_id' => 1];
$questions = [
    'mp-unifi-sites' => 'how do I map UniFi sites to Milepost clients?',
    'mp-unifi-connection' => "how do I connect a client's UniFi network",
    'mp-alert-emails' => 'who gets alert emails',
    'mp-company-branding' => 'how do I add our company logo',
    'mp-snmp-setup' => 'how do I set up SNMP for a switch',
    'mp-agent-update-hold' => 'how do I hold agent updates on one computer',
    'mp-monitoring-settings' => 'how do I watch a Windows service for a client',
    'mp-audit-trail' => 'where is the audit trail',
    'mp-device-scan' => 'how do I turn on device scan for a client',
    'mp-network-map' => 'how do I rename a device on the network map',
];
foreach ($questions as $id => $question) {
    setup_guide_expect_first($admin, $question, $id);
    $techIds = array_column(mp_help_westy_matches($tech, $question), 'id');
    setup_guide_check(array_intersect($techIds, array_keys($questions)) === [],
        "A technician received an administrator setup guide for '$question'.");
}

$scanQuestion = 'how do I wake a device found by a network scan';
foreach ([$admin, $tech] as $user) {
    setup_guide_expect_first($user, $scanQuestion, 'mp-network-scan');
}

$matches = mp_help_westy_matches($admin, $questions['mp-unifi-sites']);
$block = mp_help_westy_block($matches);
foreach (['UniFi account sites', 'Verify and connect', 'Save mapping'] as $label) {
    setup_guide_check(str_contains($block, $label), "UniFi reference is missing '$label'.");
}
setup_guide_check((mp_help_westy_sources($matches)[0] ?? null) === [
    'id' => 'mp-unifi-sites',
    'title' => 'Map UniFi sites to Milepost clients',
    'href' => 'help.php#mp-unifi-sites',
    'page' => ['title' => 'UniFi account sites', 'href' => 'unifi_account.php'],
], 'The UniFi source must link to both its guide and the account sites page.');

$matches = mp_help_westy_matches($admin, $questions['mp-audit-trail']);
setup_guide_check((mp_help_westy_sources($matches)[0] ?? null) === [
    'id' => 'mp-audit-trail',
    'title' => 'Find who did what in the Audit trail',
    'href' => 'help.php#mp-audit-trail',
    'page' => ['title' => 'Audit trail', 'href' => 'audit_trail.php'],
], 'The Audit trail source must link to both its guide and the Audit trail page.');

$staff = array_column(help_catalog_index('staff')['articles'], null, 'id');
$screenFiles = array_column(mp_screens(), 'file');
foreach (MP_HELP_WESTY_PAGE_LINKS as $id => $page) {
    setup_guide_check(($staff[$id]['audience'] ?? null) === ['msp_admin'], "$id must be an administrator-only staff guide.");
    [$file, $fragment] = array_pad(explode('#', $page['href'], 2), 2, null);
    $path = __DIR__.'/../public/'.$file;
    setup_guide_check(in_array($file, $screenFiles, true) && is_file($path),
        "$id must link to a registered portal screen that exists: $file.");
    $source = file_get_contents($path);
    if ($source === false) throw new RuntimeException("Cannot read $file.");
    setup_guide_check(str_contains($source, 'require_admin()'), "$file must call require_admin() for $id.");
    if ($fragment !== null) {
        $anchor = '/\sid="'.preg_quote($fragment, '/').'"/';
        setup_guide_check(preg_match($anchor, $source) === 1, "$file must contain the #$fragment anchor for $id.");
    }
}

echo "Westy setup guide checks passed\n";
