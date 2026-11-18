<?php
/** DB-free contract tests for the Sprint 2.2 client dashboard boundary. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../lib/client_dashboard.php';

$pass = 0;
$fail = 0;
function check(bool $condition, string $name): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo "  ok  $name\n";
    } else {
        $fail++;
        echo "FAIL  $name\n";
    }
}

/** Minimal PDO doubles: deterministic prepared-query proof without a DB driver or credentials. */
final class ClientDashboardFakeStatement extends PDOStatement
{
    /** @var array<int,array<string,mixed>> */
    private array $rows;
    /** @var array<int,mixed> */
    public array $boundParameters = [];

    /** @param array<int,array<string,mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function execute(?array $params = null): bool
    {
        $this->boundParameters = $params ?? [];
        return true;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        return array_shift($this->rows) ?: false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

final class ClientDashboardFakePdo extends PDO
{
    /** @var array<int,array<int,array<string,mixed>>> */
    private array $resultSets;
    /** @var array<int,string> */
    public array $queries = [];
    /** @var array<int,ClientDashboardFakeStatement> */
    public array $statements = [];

    /** @param array<int,array<int,array<string,mixed>>> $resultSets */
    public function __construct(array $resultSets)
    {
        $this->resultSets = $resultSets;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $statement = new ClientDashboardFakeStatement(array_shift($this->resultSets) ?? []);
        $this->queries[] = $query;
        $this->statements[] = $statement;
        return $statement;
    }
}

/* Pure-template seams used only by this DB-free CLI test. */

/**
 * Tenancy-seam double. In the portal, lib/auth.php loads the real lib/tenancy.php before it loads
 * lib/client_dashboard.php, so client_dashboard_find_client() calls the real tenant_prepare() and a
 * request with no tenant in scope is REFUSED before the driver is touched. This suite is deliberately
 * DB-free and bootstrap-free — requiring tenancy.php here would pull bootstrap.php in behind it,
 * which exits 'Configuration missing' wherever config.php is absent (i.e. CI) — so it supplies the
 * one seam function this file calls. The source assertion further down is what proves the real call
 * site still routes through the seam; this double only keeps the DB-free contract exercisable.
 */
function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement
{
    return $pdo->prepare($sql);
}

/**
 * The second half of that double (T-7, 2026-08-10). The call site now BINDS the tenant as well as
 * routing through the seam — `... AND tenant_id = ?` with tenant_require() supplying the value — so
 * a double for tenant_prepare() alone leaves the file fataling on an undefined tenant_require().
 * Returns the one tenant that exists (tenancy.php's MP_SINGLE_TENANT_ID, inlined because loading
 * tenancy.php is exactly what the header above rules out). The source assertions further down pin
 * the real SQL and the real bind, which is what pays back the proof these doubles remove.
 */
function tenant_require(): int
{
    return 1;
}

/** Pure tenancy-policy seam double; Home's SQLite suite executes the actual policy helper. */
function mp_house_reclaim_client_name_reserved(int $tenantId, string $name): bool
{
    return $tenantId === 1 && strcasecmp($name, '8 West Reclaimed Devices') === 0;
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

// The real page head from lib/render.php (the client page prints it).
require_once __DIR__ . '/page_head_standin.php';
eval(page_head_source());

function time_ago(?string $utc): string
{
    return $utc === null ? 'never' : 'recently';
}

function render_agent_patch_state(
    ?array $patch,
    bool $patchActive,
    bool $compact = false,
    bool $showUnavailable = true
): void {
    echo '<span class="test-patch">' . ($patch !== null ? 'available' : ($patchActive ? 'no scan' : 'not available')) . '</span>';
}

function render_agent_operator_action(array $agent, bool $online): void
{
    $id = (int)($agent['id'] ?? 0);
    $launchAllowed = array_key_exists('_remote_launch_allowed', $agent)
        ? $agent['_remote_launch_allowed'] === true
        : ($online && !empty($agent['rustdesk_id']));
    if ($launchAllowed) {
        echo '<a href="remote.php?id=' . $id . '">Remote In</a>';
    } else {
        echo '<a href="agent.php?id=' . $id . '">View details</a>';
    }
}

echo "== Canonical positive client IDs ==\n";
check(client_dashboard_positive_id(1) === 1, 'positive integer accepted');
check(client_dashboard_positive_id('42') === 42, 'canonical decimal string accepted');
check(client_dashboard_positive_id(0) === null, 'zero integer rejected');
check(client_dashboard_positive_id('0') === null, 'zero string rejected');
check(client_dashboard_positive_id(-1) === null, 'negative integer rejected');
check(client_dashboard_positive_id('-1') === null, 'negative string rejected');
check(client_dashboard_positive_id('01') === null, 'leading zero rejected');
check(client_dashboard_positive_id('+1') === null, 'signed positive rejected');
check(client_dashboard_positive_id(' 1') === null, 'whitespace rejected');
check(client_dashboard_positive_id('1.0') === null, 'decimal rejected');
check(client_dashboard_positive_id('1e2') === null, 'exponent rejected');
check(client_dashboard_positive_id(['1']) === null, 'array rejected');
check(client_dashboard_positive_id('999999999999999999999999999999') === null, 'overflow rejected');

echo "== Exact route query ==\n";
check(client_dashboard_requested_id(['id' => '7'], 'id=7') === 7, 'one exact id accepted');
check(client_dashboard_requested_id(['id' => 7], null) === 7, 'parsed integer accepted when raw query is unavailable');
check(client_dashboard_requested_id([], '') === null, 'missing id rejected');
check(client_dashboard_requested_id(['id' => '7', 'filter' => 'x'], 'id=7&filter=x') === null, 'extra filter rejected');
check(client_dashboard_requested_id(['id' => '8'], 'id=7&id=8') === null, 'duplicate id rejected from raw query');
check(client_dashboard_requested_id(['id' => '7'], 'id=%37') === null, 'encoded id rejected');
check(client_dashboard_requested_id(['id' => ['7']], 'id[]=7') === null, 'array id rejected');
check(client_dashboard_requested_id(['id' => '07'], 'id=07') === null, 'noncanonical route id rejected');

echo "== Login return allow-list ==\n";
check(client_dashboard_return_path(7) === 'client.php?id=7', 'canonical return path generated');
$threw = false;
try { client_dashboard_return_path(0); } catch (InvalidArgumentException $exception) { $threw = true; }
check($threw, 'nonpositive return path cannot be generated');
check(safe_login_return_path('client.php?id=7') === 'client.php?id=7', 'approved relative return accepted');
check(network_integrations_return_path(7) === 'network_integrations.php?id=7', 'canonical network integrations return path generated');
check(safe_login_return_path('network_integrations.php?id=7') === 'network_integrations.php?id=7', 'approved network integrations return accepted');
$badReturns = [
    '', '/client.php?id=7', '//evil.example/client.php?id=7', 'https://evil.example/client.php?id=7',
    'client.php?id=07', 'client.php?id=0', 'client.php?id=-1', 'client.php?id=7&next=x',
    'client.php?id=7#x', '../client.php?id=7', 'client.php/../index.php?id=7',
    'client.php%3Fid%3D7', "client.php?id=7\r\nX-Test: bad", ['client.php?id=7'],
];
foreach ($badReturns as $index => $candidate) {
    check(safe_login_return_path($candidate) === null, 'unsafe login return rejected #' . ($index + 1));
}
check(
    client_dashboard_login_location('client.php?id=7') === 'login.php?return=client.php%3Fid%3D7',
    'authenticated route is retained through login as one encoded relative destination'
);
check(
    client_dashboard_login_location('network_integrations.php?id=7') === 'login.php?return=network_integrations.php%3Fid%3D7',
    'network integrations route is retained through login as one encoded relative destination'
);
foreach ($badReturns as $index => $candidate) {
    check(client_dashboard_login_location($candidate) === 'login.php', 'unsafe return cannot alter login location #' . ($index + 1));
}

echo "== Authentication and neutral response contract ==\n";
$routeSource = file_get_contents(__DIR__ . '/../public/client.php') ?: '';
$authSource = file_get_contents(__DIR__ . '/../lib/auth.php') ?: '';
$loginSource = file_get_contents(__DIR__ . '/../public/login.php') ?: '';
$authPosition = strpos($routeSource, '$user = require_login($returnTo);');
$lookupPosition = strpos($routeSource, 'client_dashboard_find_client(db(), $clientId)');
check(
    $authPosition !== false && $lookupPosition !== false && $authPosition < $lookupPosition,
    'operator authentication is required before any client lookup'
);
check(
    str_contains($authSource, "header('Location: ' . client_dashboard_login_location(\$returnTo))"),
    'unauthenticated redirects use only the tested login-location allow-list'
);
check(
    str_contains($loginSource, 'safe_login_return_path($returnCandidate)')
        && str_contains($loginSource, "header('Location: ' . (\$returnTo ?? 'index.php'))"),
    'login validates the destination again before redirecting'
);
ob_start();
render_client_dashboard_unavailable_content();
$unavailableHtml = (string)ob_get_clean();
check(str_contains($unavailableHtml, 'Client unavailable'), 'missing-client body is neutral');
check(str_contains($unavailableHtml, 'Back to full dashboard'), 'neutral response includes the full-dashboard return');
check(!preg_match('/client(?:\s+|%20|=|\/)[0-9]+/i', $unavailableHtml), 'neutral response discloses no requested identifier');
check(str_contains($routeSource, 'http_response_code(404)'), 'invalid and missing clients return HTTP 404');

echo "== Client isolation and archive exclusion ==\n";
$rows = [
    ['id' => 11, 'client_id' => 7, 'is_archived' => 0, 'site' => 'HQ', 'hostname' => 'A'],
    ['id' => 12, 'client_id' => 7, 'is_archived' => 0, 'site' => '', 'hostname' => '<script>x</script>'],
    ['id' => 13, 'client_id' => 8, 'is_archived' => 0, 'site' => 'Other', 'hostname' => 'LEAK'],
    ['id' => 14, 'client_id' => 7, 'is_archived' => 1, 'site' => 'HQ', 'hostname' => 'ARCHIVED'],
    ['id' => 15, 'client_id' => 7, 'site' => 'HQ', 'hostname' => 'UNKNOWN-ARCHIVE-STATE'],
    'not a row',
];
$groups = client_dashboard_group_agents($rows, 7);
check(array_keys($groups) === ['HQ', ''], 'selected client grouped by its controlled sites only');
check(count($groups['HQ']) === 1 && (int)$groups['HQ'][0]['id'] === 11, 'archived and unknown-state rows excluded');
check(count($groups['']) === 1 && (int)$groups[''][0]['id'] === 12, 'active no-site row retained');
$serialized = serialize($groups);
check(!str_contains($serialized, 'LEAK'), 'other client row cannot enter rendered grouping');
check(!str_contains($serialized, 'ARCHIVED'), 'archived row cannot enter rendered grouping');
check(client_dashboard_agent_ids($groups) === [11, 12], 'downstream status lookups receive isolated IDs only');
check(client_dashboard_agent_ids(['x' => [['id' => 11], ['id' => 11], ['id' => 0]]]) === [11], 'status IDs are positive and unique');

echo "== Parameterized minimal queries ==\n";
$clientDatabase = new ClientDashboardFakePdo([
    [['id' => 7, 'name' => 'Selected Client']],
    [],
]);
$selectedClient = client_dashboard_find_client($clientDatabase, 7);
$missingClient = client_dashboard_find_client($clientDatabase, 999);
check($selectedClient === ['id' => 7, 'name' => 'Selected Client'], 'valid client lookup returns controlled fields');
check($missingClient === null, 'unknown or deleted client lookup returns null');
check($clientDatabase->statements[0]->boundParameters === [7, 1], 'valid client ID is bound, with the tenant in the second slot');
check($clientDatabase->statements[1]->boundParameters === [999, 1], 'missing client ID is bound, with the tenant in the second slot');

$agentDatabase = new ClientDashboardFakePdo([[
    ['id' => 11, 'tenant_id' => 1, 'client_id' => 7, 'site' => 'HQ', 'hostname' => 'A', 'display_name' => 'A',
        'os_name' => 'Windows', 'agent_version' => '1.17.0', 'last_user' => 'User',
        'capabilities_json' => '["rustdesk_remote_in"]',
        'rustdesk_id' => '123', 'rustdesk_status_json' => null, 'rustdesk_credential_present' => 1,
        'last_seen_at' => '2026-07-13 12:00:00', 'heartbeat_secs' => 60, 'is_archived' => 0],
]]);
$selectedAgents = client_dashboard_find_agents($agentDatabase, 7);
check(count($selectedAgents) === 1 && (int)$selectedAgents[0]['id'] === 11, 'valid client agent lookup returns its controlled rows');
check(($selectedAgents[0]['agent_version'] ?? '') === '1.17.0',
    'client agent projection retains the version required by central remote authorization');
check($agentDatabase->statements[0]->boundParameters === [7], 'agent lookup binds the selected client ID');

$source = file_get_contents(__DIR__ . '/../lib/client_dashboard.php') ?: '';
check(str_contains($source, 'SELECT id, name FROM clients WHERE id = ? AND tenant_id = ? LIMIT 1'), 'client lookup binds the exact ID and the tenant');
// Pays back the proof the seam doubles above remove: the stubs make the runtime path pass whatever
// the call site does, so without this the suite would keep passing if someone reverted the lookup to
// a raw driver call and quietly reintroduced an unscoped read of a tenant-owned table. T-7 upgraded
// the pin from "routes through the seam" to "routes AND carries its tenant predicate" — routing
// alone filters nothing, which was the whole finding of the T-SR pre-flight.
check(str_contains($source, "tenant_prepare(\$pdo, 'SELECT id, name FROM clients WHERE id = ? AND tenant_id = ? LIMIT 1')"),
    'the tenant-scoped clients read goes through the seam AND carries its tenant predicate');
check(str_contains($source, 'WHERE client_id = ? AND is_archived = 0'), 'agent lookup binds client and excludes archived rows');
check(str_contains($source, '$statement->execute([$clientId, tenant_require()])'), 'the clients lookup binds the acting tenant, not just the id');
foreach (['auth_token_hash', 'key_value', 'public_ip', 'local_ip'] as $sensitiveColumn) {
    check(!preg_match('/SELECT[^;]*\b' . preg_quote($sensitiveColumn, '/') . '\b/is', $source),
        $sensitiveColumn . ' is absent from selected route fields');
}
check(
    str_contains($source, "CASE WHEN rustdesk_pass IS NOT NULL AND rustdesk_pass <> '' THEN 1 ELSE 0 END")
        && str_contains($source, 'AS rustdesk_credential_present')
        && !preg_match('/SELECT[^;]*(?:^|,)\s*rustdesk_pass\s*(?:,|\s+FROM)/ims', $source),
    'client rows select only a credential-presence boolean, never the stored credential value'
);
check(str_contains($source, 'agent_version'),
    'client rows select the agent version required to authorize a ready Mac');

echo "== Shared-client provider and UUID route ==\n";
$sharedUuid = '0123abcd-89ab-4def-8abc-0123456789ab';
$sharedRaw = 'provider=8west&customer_id=' . $sharedUuid;
check(client_dashboard_requested_customer(['provider' => '8west', 'customer_id' => $sharedUuid], $sharedRaw)
    === ['provider' => '8west', 'customer_id' => $sharedUuid], 'exact provider and customer UUID route accepted');
check(client_dashboard_requested_customer(['provider' => '8west', 'customer_id' => $sharedUuid], null)
    === ['provider' => '8west', 'customer_id' => $sharedUuid], 'parsed shared route accepted when raw query is unavailable');
$badSharedRoutes = [
    [['id' => '7', 'provider' => '8west', 'customer_id' => $sharedUuid], 'id=7&' . $sharedRaw],
    [['provider' => '8west', 'customer_id' => $sharedUuid], $sharedRaw . '&customer_id=' . $sharedUuid],
    [['provider' => '8west', 'customer_id' => $sharedUuid], 'provider=8west&provider=8west&customer_id=' . $sharedUuid],
    [['customer_id' => $sharedUuid, 'provider' => '8west'], 'customer_id=' . $sharedUuid . '&provider=8west'],
    [['provider' => '8west', 'customer_id' => strtoupper($sharedUuid)], 'provider=8west&customer_id=' . strtoupper($sharedUuid)],
    [['provider' => '8West', 'customer_id' => $sharedUuid], 'provider=8West&customer_id=' . $sharedUuid],
    [['provider' => '8west', 'customer_id' => $sharedUuid], 'provider=8west&customer_id=' . str_replace('-', '%2D', $sharedUuid)],
    [['provider' => ['8west'], 'customer_id' => $sharedUuid], 'provider[]=8west&customer_id=' . $sharedUuid],
    [['provider' => '8west'], 'provider=8west'],
    [['provider' => '8west', 'customer_id' => '0123abcd-89ab-1def-8abc-0123456789ab'],
        'provider=8west&customer_id=0123abcd-89ab-1def-8abc-0123456789ab'],
    [['provider' => '8west', 'customer_id' => $sharedUuid, 'filter' => 'x'], $sharedRaw . '&filter=x'],
];
foreach ($badSharedRoutes as $index => [$badQuery, $badRaw]) {
    check(client_dashboard_requested_customer($badQuery, $badRaw) === null
        && client_dashboard_requested_id($badQuery, $badRaw) === null,
        'mixed, duplicate, reordered, noncanonical or extra shared selector rejected #' . ($index + 1));
}
$customerDatabase = new ClientDashboardFakePdo([[['slug' => '8west']], [['id' => 7]]]);
check(client_dashboard_find_client_id_by_customer($customerDatabase, '8west', $sharedUuid) === 7,
    'same-tenant shared UUID resolves to the local client id');
check($customerDatabase->statements[0]->boundParameters === [1]
    && $customerDatabase->statements[1]->boundParameters === [$sharedUuid, 1],
    'the shared lookup binds the acting tenant for both the provider check and the client read');
$crossProviderDatabase = new ClientDashboardFakePdo([[['slug' => '8west']], [['id' => 7]]]);
check(client_dashboard_find_client_id_by_customer($crossProviderDatabase, 'another-msp', $sharedUuid) === null
    && count($crossProviderDatabase->statements) === 1,
    'a provider assertion other than the signed-in tenant is refused before any client lookup');
$inactiveTenantDatabase = new ClientDashboardFakePdo([[]]);
check(client_dashboard_find_client_id_by_customer($inactiveTenantDatabase, '8west', $sharedUuid) === null
    && count($inactiveTenantDatabase->statements) === 1,
    'an inactive current tenant resolves no shared client');
$absentDatabase = new ClientDashboardFakePdo([[['slug' => '8west']], []]);
check(client_dashboard_find_client_id_by_customer($absentDatabase, '8west', $sharedUuid) === null,
    'an absent, removed, or other-tenant UUID returns the neutral miss');
$ambiguousDatabase = new ClientDashboardFakePdo([[['slug' => '8west']], [['id' => 7], ['id' => 8]]]);
check(client_dashboard_find_client_id_by_customer($ambiguousDatabase, '8west', $sharedUuid) === null,
    'an ambiguous UUID match never chooses a client');
$sharedLookupPosition = strpos($routeSource, 'client_dashboard_find_client_id_by_customer(db()');
check($authPosition !== false && $sharedLookupPosition !== false && $authPosition < $sharedLookupPosition,
    'operator authentication is required before any shared-client UUID lookup');
check(str_contains($routeSource, 'client_dashboard_requested_customer($_GET, $rawQuery)')
    && str_contains($routeSource, 'if ($clientId === null) render_client_unavailable($user);')
    && str_contains($source, "tenant_prepare(\$pdo, 'SELECT id FROM clients WHERE suite_customer_id = ? AND tenant_id = ? LIMIT 2')"),
    'shared-client misses share the legacy neutral 404 and the lookup carries its tenant predicate');

echo "== Shared-client login return ==\n";
$sharedReturn = 'client.php?' . $sharedRaw;
check(client_dashboard_customer_return_path('8west', $sharedUuid) === $sharedReturn,
    'canonical shared-client return path generated from the selector only');
foreach ([['8West', $sharedUuid], ['8west', strtoupper($sharedUuid)], ['', $sharedUuid],
    [str_repeat('a', 65), $sharedUuid], ['8west', '0123abcd-89ab-1def-8abc-0123456789ab']] as $index => [$badProvider, $badCustomer]) {
    $threw = false;
    try { client_dashboard_customer_return_path($badProvider, $badCustomer); } catch (InvalidArgumentException $exception) { $threw = true; }
    check($threw, 'noncanonical shared-client return path cannot be generated #' . ($index + 1));
}
check(safe_login_return_path($sharedReturn) === $sharedReturn, 'approved shared-client return accepted');
$longProvider = str_repeat('a', 64);
check(safe_login_return_path('client.php?provider=' . $longProvider . '&customer_id=' . $sharedUuid)
    === 'client.php?provider=' . $longProvider . '&customer_id=' . $sharedUuid,
    'the longest canonical provider slug is retained through login');
$badSharedReturns = [
    '/' . $sharedReturn, '//evil.example/' . $sharedReturn, 'https://evil.example/' . $sharedReturn,
    'client.php?customer_id=' . $sharedUuid . '&provider=8west', $sharedReturn . '&id=7', 'client.php?id=7&' . $sharedRaw,
    $sharedReturn . '#x', 'client.php?provider=8west&provider=8west&customer_id=' . $sharedUuid,
    'client.php?provider=8West&customer_id=' . $sharedUuid, 'client.php?provider=8west&customer_id=' . strtoupper($sharedUuid),
    'client.php?provider=8west&customer_id=' . str_replace('-', '%2D', $sharedUuid), 'client.php%3F' . $sharedRaw,
    'client.php?provider=' . str_repeat('a', 65) . '&customer_id=' . $sharedUuid, $sharedReturn . "\r\nX-Test: bad",
    'network_integrations.php?' . $sharedRaw, '../' . $sharedReturn, 'client.php?provider=&customer_id=' . $sharedUuid,
];
foreach ($badSharedReturns as $index => $candidate) {
    check(safe_login_return_path($candidate) === null && client_dashboard_login_location($candidate) === 'login.php',
        'unsafe shared-client login return rejected #' . ($index + 1));
}
check(client_dashboard_login_location($sharedReturn) === 'login.php?return=' . rawurlencode($sharedReturn),
    'shared-client route is retained through login as one encoded relative destination');
$sharedReturnPosition = strpos($routeSource,
    "client_dashboard_customer_return_path(\$customer['provider'], \$customer['customer_id'])");
check($sharedReturnPosition !== false && $authPosition !== false && $sharedReturnPosition < $authPosition
    && $authPosition < $sharedLookupPosition,
    'the shared selector becomes the login return before authentication and is resolved only after it');
$staleProviderDatabase = new ClientDashboardFakePdo([[['slug' => 'another-msp']], [['id' => 7]]]);
check(client_dashboard_find_client_id_by_customer($staleProviderDatabase, '8west', $sharedUuid) === null
    && count($staleProviderDatabase->statements) === 1,
    'after sign-in a returned selector is re-resolved against the current tenant, so a stale provider misses');

echo "== Escaped desktop and responsive rendering ==\n";
$renderGroups = [
    '<img src=x onerror=alert(1)>' => [[
        'id' => 11,
        'display_name' => '<script>agent()</script>',
        'hostname' => 'SAFE-HOST',
        'last_user' => 'Alice & Bob',
        'os_name' => 'Windows "Enterprise"',
        'rustdesk_id' => '123456',
        '_remote_launch_allowed' => true,
        'last_seen_at' => '2026-07-13 12:00:00',
        '_online' => true,
        '_patch' => ['pending_count' => 1],
    ]],
];
ob_start();
render_client_dashboard_content(
    ['id' => 7, 'name' => '<script>Client & Co</script>'],
    $renderGroups,
    1,
    1,
    true
);
$renderedHtml = (string)ob_get_clean();
check(!str_contains($renderedHtml, '<script>'), 'client and device script markup is not rendered');
check(str_contains($renderedHtml, '&lt;script&gt;Client &amp; Co&lt;/script&gt;'), 'client name is HTML-escaped');
check(str_contains($renderedHtml, '&lt;img src=x onerror=alert(1)&gt;'), 'site name is HTML-escaped');
check(str_contains($renderedHtml, '&lt;script&gt;agent()&lt;/script&gt;'), 'agent name is HTML-escaped');
check(str_contains($renderedHtml, 'Alice &amp; Bob'), 'last user is HTML-escaped');
check(str_contains($renderedHtml, 'Windows &quot;Enterprise&quot;'), 'operating system is attribute-safe escaped text');
check(substr_count($renderedHtml, '<th>') === 7, 'desktop table exposes the seven approved controlled columns');
check(str_contains($renderedHtml, 'aria-label="Client computer summary"'), 'summary has an accessible name');
check(str_contains($renderedHtml, '<nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="clients.php">Clients &amp; computers</a></li></ol></nav>'),
    'valid view includes the accessible client-list return link, as the crumb');
check(str_contains($renderedHtml, 'href="remote.php?id=11"'), 'existing allowed Remote In action is retained');
check(!str_contains($renderedHtml, 'network_integrations.php') && !str_contains($renderedHtml, 'mp-tabs'), 'with no tabs handed over, no row and no network monitoring setup');

// The head: the name, one line of counts, and number tiles; the client's other pages are its row of tabs.
check(!str_contains($renderedHtml, 'Client dashboard') && !str_contains($renderedHtml, 'read-only operator view'), 'no eyebrow above the name and no footer sentence');
check(str_contains($renderedHtml, '<p class="page-sub">1 computer. 1 online, 0 offline.</p>'), 'one line counts the computers, with the singular');
check(preg_match('/<div class="client-tiles" role="group" aria-label="Client computer summary">\s*<div class="mp-tile mp-tile-nobar"><div class="mp-tile-label">Online<\/div><div class="mp-tile-val">1<\/div><\/div>\s*<div class="mp-tile mp-tile-nobar"><div class="mp-tile-label">Offline<\/div><div class="mp-tile-val">0<\/div><\/div>/', $renderedHtml) === 1,
    'online and offline are number tiles');
check(!str_contains($renderedHtml, 'stat-pills') && !str_contains($renderedHtml, 'pill-on'), 'the old pills are gone');
check(substr_count($renderedHtml, 'mp-tile-label">Updates waiting<') === 1, 'with updates switched on there is an Updates waiting tile');
check(!str_contains($renderedHtml, 'Manage Users for This Client'), 'without the route handing it over, the people link is not drawn');
check(!str_contains($renderedHtml, 'client-more') && !str_contains($renderedHtml, '>More<') && !str_contains($renderedHtml, 'View all clients'),
    'the old More menu is gone: its places are tabs, and the way back to every client is the crumb');
check(substr_count($renderedHtml, 'class="btn-primary"') === 1, 'one filled button on the page head');

// The row: the tabs the route offers this reader, named for the client (escaped), Computers marked, under the head.
$techTabs = mp_tab_family('client', ['role' => 'tech'], [], ['client' => 7]);
ob_start();
render_client_dashboard_content(['id' => 7, 'name' => '<script>Client & Co</script>'], $renderGroups, 1, 1, true, $techTabs);
$rowHtml = (string)ob_get_clean();
$row = substr($rowHtml, (int)strpos($rowHtml, '<nav class="seg mp-tabs"'));
$row = substr($row, 0, (int)strpos($row, '</nav>') + 6);
check($row === '<nav class="seg mp-tabs" aria-label="&lt;script&gt;Client &amp; Co&lt;/script&gt;">'
    . '<a class="seg-btn is-on" href="client.php?id=7" aria-current="page">Computers</a><a class="seg-btn" href="alerts.php?client=7">Alerts</a>'
    . '<a class="seg-btn" href="patches.php?client=7">Updates</a><a class="seg-btn" href="bitdefender.php?tab=computers&amp;client_id=7">Protection</a>'
    . '<a class="seg-btn" href="client_autonomy.php?id=7">Autonomy</a>'
    . '<a class="seg-btn" href="client_report.php?id=7">Report</a></nav>', 'a technician\'s row: computers (marked), alerts, updates, Protection and report, named for the client');
check(strpos($rowHtml, '</h1>') < strpos($rowHtml, '<nav class="seg mp-tabs"') && strpos($rowHtml, '<nav class="seg mp-tabs"') < strpos($rowHtml, 'class="client-tiles"'),
    'the row sits under the head and above the tiles');

// Updates waiting counts computers, from the same update state each row shows.
$updateGroups = ['A' => [
    ['id' => 21, 'display_name' => 'One', 'hostname' => 'ONE', '_online' => true, '_patch' => ['pending_count' => 3, 'critical_count' => 0]],
    ['id' => 22, 'display_name' => 'Two', 'hostname' => 'TWO', '_online' => true, '_patch' => ['pending_count' => 0, 'critical_count' => 2]],
    ['id' => 23, 'display_name' => 'Three', 'hostname' => 'THREE', '_online' => false, '_patch' => ['pending_count' => 0, 'critical_count' => 0]],
], 'B' => [
    ['id' => 24, 'display_name' => 'Four', 'hostname' => 'FOUR', '_online' => false, '_patch' => null],
]];
ob_start();
render_client_dashboard_content(['id' => 7, 'name' => 'Managed'], $updateGroups, 2, 4, true);
$tilesHtml = (string)ob_get_clean();
check(str_contains($tilesHtml, '<p class="page-sub">4 computers. 2 online, 2 offline.</p>'), 'the line counts online and offline');
check(str_contains($tilesHtml, 'mp-tile-label">Updates waiting</div><div class="mp-tile-val">2</div>'), 'two of four computers have updates waiting (pending or critical); none and unknown are not counted');
ob_start();
render_client_dashboard_content(['id' => 7, 'name' => 'Managed'], $updateGroups, 2, 4, false);
$noPatchHtml = (string)ob_get_clean();
check(!str_contains($noPatchHtml, 'Updates waiting') && substr_count($noPatchHtml, 'class="mp-tile ') === 2, 'with updates switched off there is no Updates waiting tile, only Online and Offline');

// The people link is drawn beside the other actions when the route hands it over.
$adminTabs = mp_tab_family('client', ['role' => 'admin'], [], ['client' => 7]);
ob_start();
render_client_dashboard_content(['id' => 7, 'name' => 'Managed'], $updateGroups, 2, 4, true, $adminTabs,
    ['people' => 'https://id.example.test/settings.php?section=people&customer_id=abc"><script>']);
$linksHtml = (string)ob_get_clean();
$actions = substr($linksHtml, (int)strpos($linksHtml, '<div class="client-dashboard-actions">'));
$actions = substr($actions, 0, (int)strpos($actions, '</div>'));
check(str_contains($actions, '>Manage Users for This Client</a>') && str_contains($actions, 'title="8 West ID checks your current access to this client. Saving owner intent does not confirm delivery or acceptance."'),
    'the people link keeps its name, and its note is on the link');
check(!str_contains($linksHtml, '"><script>') && str_contains($actions, 'customer_id=abc&quot;&gt;&lt;script&gt;'), 'the address handed over is escaped');
check(strpos($actions, 'Add computer') < strpos($actions, 'Manage Users for This Client') && !str_contains($actions, 'Monitoring'), 'Add computer first, then people; monitoring is a tab now');
check(str_contains($linksHtml, '<a class="seg-btn" href="network_integrations.php?id=7">Network</a>')
    && str_contains($linksHtml, '<a class="seg-btn" href="customer_monitoring.php?id=7">Monitoring settings</a>'),
    'an administrator\'s row has the client\'s network monitoring and its monitoring settings');
foreach ([['monitoring' => ['x'], 'people' => 7], ['monitoring' => 'customer_monitoring.php?id=7'], ['people' => null], []] as $bad) {
    ob_start();
    render_client_dashboard_content(['id' => 7, 'name' => 'Managed'], [], 0, 0, false, [], $bad);
    $badHtml = (string)ob_get_clean();
    check(!str_contains($badHtml, 'customer_monitoring.php') && !str_contains($badHtml, 'Manage Users for This Client'), 'a link that is not an address is not drawn, and a handed-over monitoring link is no button');
}
ob_start();
render_client_dashboard_content(['id' => 99, 'name' => '8 West Reclaimed Devices'], [], 0, 0, false);
$noActionsHtml = (string)ob_get_clean();
check(!str_contains($noActionsHtml, 'page-head-actions'), 'with nothing to do, the head has no empty actions box');
$clientRoute = file_get_contents(__DIR__ . '/../public/client.php') ?: '';
check(substr_count($clientRoute, "if ((\$user['role'] ?? '') === 'admin')") === 1
    && str_contains($clientRoute, "if (\$ownerStatusUrl !== null) \$adminLinks['people'] = \$ownerStatusUrl;")
    && str_contains($clientRoute, 'client_dashboard_tab_family($user, $clientId), $adminLinks);'), 'the route still gives the people link to administrators only, and hands the view the tabs for this reader');
check(!str_contains($clientRoute, "echo '<p><a class=\"btn-ghost\""), 'nothing is printed above the client\'s name');

ob_start();
render_client_dashboard_content(['id' => 7, 'name' => 'Managed'], [], 0, 0, false, $adminTabs);
$adminHtml = (string)ob_get_clean();
check(str_contains($adminHtml, '<p class="page-sub">No computers yet.</p>') && !str_contains($adminHtml, 'client-tiles')
    && str_contains($adminHtml, 'aria-label="Client computer summary"'), 'a client with no computers says so and shows no row of zeros');
check(str_contains($adminHtml, 'href="network_integrations.php?id=7"') && str_contains($adminHtml, 'aria-label="Managed"'),
    'admin client view links to the exact client-owned network monitoring page, in a row named for the client');

// What leads the client's other pages: the crumb to the client, then its row with this page's tab marked.
$GLOBALS['cfgStandIn'] = [];
function cfg(string $key, $default = null) { return $GLOBALS['cfgStandIn'][$key] ?? $default; }
$lead = client_dashboard_lead(['role' => 'admin'], ['id' => 7, 'name' => '<b>Harbor & Co</b>'], 'customer_monitoring.php?id=7');
check(str_starts_with($lead, '<div class="client-lead no-print"><nav class="mp-crumbs" aria-label="Breadcrumb"><ol><li><a href="clients.php">Clients &amp; computers</a></li>'
    . '<li><span class="mp-crumb-sep" aria-hidden="true">/</span><a href="client.php?id=7">&lt;b&gt;Harbor &amp; Co&lt;/b&gt;</a></li></ol></nav>'
    . '<nav class="seg mp-tabs" aria-label="&lt;b&gt;Harbor &amp; Co&lt;/b&gt;">') && str_ends_with($lead, '</nav></div>'),
    'the lead is the crumb to the client (escaped), then the client\'s row named for it, for the screen only');
check(str_contains($lead, '<a class="seg-btn is-on" href="customer_monitoring.php?id=7" aria-current="page">Monitoring settings</a>') && substr_count($lead, 'aria-current') === 1
    && !str_contains($lead, 'compliance_pack.php'), 'this page\'s tab is the one marked, and no compliance pack while that feature is off');
$GLOBALS['cfgStandIn'] = ['compliance' => ['enabled' => true]];
check(str_contains(client_dashboard_lead(['role' => 'admin'], ['id' => 7, 'name' => 'Harbor'], 'compliance_pack.php?id=7'),
    '<a class="seg-btn is-on" href="compliance_pack.php?id=7" aria-current="page">Compliance pack</a>'), 'while compliance is on, an administrator\'s row has the compliance pack');
check(!str_contains(client_dashboard_lead(['role' => 'tech'], ['id' => 7, 'name' => 'Harbor'], 'client_report.php?id=7'), 'compliance_pack.php'),
    'a technician\'s row never has the compliance pack');
check(client_dashboard_lead(['role' => 'tech'], ['id' => 7, 'name' => 'Harbor'], 'network_integrations.php?id=7') === ''
    && client_dashboard_lead(['role' => 'tech'], ['id' => 7, 'name' => 'Harbor'], 'compliance_pack.php?id=7') === ''
    && client_dashboard_lead(['role' => 'admin'], ['id' => 7, 'name' => 'Harbor'], 'network.php?client=7') === ''
    && client_dashboard_lead(['role' => 'admin'], ['id' => 7, 'name' => 'Harbor'], 'customer_monitoring.php?id=8') === '',
    'a row in which this page has no tab for this reader is no row: a technician on one client\'s Network list keeps the plain head');
$GLOBALS['cfgStandIn'] = [];
check(client_dashboard_lead(['role' => 'admin'], ['id' => 7, 'name' => 'Harbor'], 'compliance_pack.php?id=7') === '', 'nor is the compliance pack a tab while that feature is off');
check(client_dashboard_lead(['role' => 'admin'], ['name' => 'No id'], 'client_report.php?id=0') === ''
    && client_dashboard_lead(['role' => 'admin'], ['id' => 0, 'name' => 'Zero'], 'client_report.php?id=0') === '', 'a client with no id is no lead');

ob_start();
render_client_dashboard_content(['name' => 'Empty'], [], 0, 0, false);
$emptyHtml = (string)ob_get_clean();
check(str_contains($emptyHtml, 'No active computers are assigned to this client.'), 'valid client with no agents has a controlled empty state');
check(!str_contains($emptyHtml, '<table'), 'zero-device client renders no empty interactive table');
ob_start();
render_client_dashboard_content(['id' => 99, 'name' => '8 West Reclaimed Devices'], [], 0, 0, false);
$reservedHtml = (string)ob_get_clean();
check(!str_contains($reservedHtml, 'deploy.php?client_id=99') && str_contains($reservedHtml, 'No reclaimed computers'),
    'reserved reclaim client never offers an enrollment path in its header or empty state');
check(str_contains($source, 'mp_house_reclaim_client_name_reserved(tenant_require(),'),
    'client dashboard reuses the tenant-aware reserved-name policy');

$renderSource = file_get_contents(__DIR__ . '/../lib/render.php') ?: '';
$indexSource = file_get_contents(__DIR__ . '/../public/computers.php') ?: '';
$clientRouteSource = file_get_contents(__DIR__ . '/../public/client.php') ?: '';
$cssSource = file_get_contents(__DIR__ . '/../public/assets/css/app.css') ?: '';
check(
    str_contains($renderSource, "href=\"remote.php?id=<?= \$agentId ?>\"")
        && str_contains($renderSource, "href=\"agent.php?id=<?= \$agentId ?>\""),
    'client view reuses the existing bounded detail and Remote In destinations'
);
check(str_contains($indexSource, 'render_agent_patch_state('), 'full and client dashboards share patch-state rendering logic');
check(str_contains($indexSource, 'agent_is_online_with_presence('), 'full and client dashboards share online-state logic');
check(str_contains($renderSource, 'mp_remote_access_decision('), 'shared action renderer delegates to central remote readiness');
check(str_contains($clientRouteSource, 'mp_remote_latest_receipts(')
    && str_contains($clientRouteSource, "['_remote_receipt']"),
    'client dashboard attaches the latest tenant-scoped receipt before rendering actions');

$blockedMacGroups = ['HQ' => [[
    'id' => 12, 'display_name' => 'Mac', 'hostname' => 'MAC', 'last_user' => 'User',
    'os_name' => 'macOS', 'rustdesk_id' => 'SHOULD-NOT-AUTHORIZE', 'last_seen_at' => '2026-07-13 12:00:00',
    '_online' => true, '_remote_launch_allowed' => false, '_patch' => null,
]]];
ob_start();
render_client_dashboard_content(['id' => 7, 'name' => 'Managed'], $blockedMacGroups, 1, 1, false);
$blockedMacHtml = (string)ob_get_clean();
check(!str_contains($blockedMacHtml, 'remote.php?id=12') && str_contains($blockedMacHtml, 'agent.php?id=12'),
    'an online Mac with an ID still has no normal Remote In action when central readiness blocks it');
check(
    preg_match('/@media\s*\(max-width:780px\)\s*\{[\s\S]*?\.page-head\s*\{[^}]*flex-direction:column/i', $cssSource) === 1,
    'mobile breakpoint stacks the client heading and back link'
);
check(
    preg_match('/@media\s*\(max-width:780px\)\s*\{[\s\S]*?\.grid\s*\{[^}]*display:block[^}]*overflow-x:auto/i', $cssSource) === 1,
    'mobile breakpoint contains the device table in its own horizontal scroll area'
);
check(
    str_contains($renderSource, 'btn-ghost') && str_contains($cssSource, '.btn-ghost'),
    'back and device controls use existing responsive button styles'
);

// A waiting setup link on the client's page: only an administrator is sent back to it.
check(
    client_dashboard_waiting_setup_action(7, 60, true) === ['href' => 'deploy.php?resume=60', 'label' => 'Continue setup'],
    'an administrator continues the waiting setup link'
);
$technicianAction = client_dashboard_waiting_setup_action(7, 60, false);
check(
    $technicianAction === ['href' => 'deploy.php?client_id=7', 'label' => 'Add a computer'] && !str_contains($technicianAction['href'], 'resume'),
    'a technician is never sent to reopen a setup link: they get Add a computer for this client'
);
check(
    client_dashboard_waiting_setup_action(7, 0, true)['href'] === 'deploy.php?client_id=7',
    'with no link there is nothing to reopen for anyone'
);
check(
    substr_count($clientRouteSource, 'resume=') === 0
        && str_contains($clientRouteSource, "client_dashboard_waiting_setup_action(\$clientId, \$waitingLink, (\$user['role'] ?? '') === 'admin')"),
    'client.php builds no reopen link of its own: the role decides, in one place'
);

echo "\nAssertions: " . ($pass + $fail) . ", passed: $pass, failed: $fail\n";
if ($fail > 0) exit(1);
echo "ALL $pass ASSERTIONS PASSED\n";
