<?php
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';

/**
 * One client filter that stays with a technician across the cross-client lists (audit D, D12): Alerts,
 * Updates, Software and Network. A technician working one client's morning picks the client once and the
 * other lists open on the same client, until they choose "Show all clients".
 *
 * The address is the source of truth: ?client=<id> chooses a client, ?client=all (or an empty value)
 * shows every client again. The last choice is remembered for this sign-in only, in the PHP session; a
 * page opened without ?client uses it and writes it back into the address, so a reload or a copied link
 * shows the same list.
 *
 * Reads only. The filter narrows what a list shows. It never decides what a write or a bulk action
 * touches: every action keeps working on exactly the ids it is sent, and no action handler reads this
 * file or the remembered value (tests/repo/client_filter.test.js).
 *
 * Tenant boundary: a client is accepted only when it is one of the acting tenant's clients, read through
 * the tenancy seam. An unknown id, another tenant's id or a remembered value from another tenant is
 * dropped and every client is shown, which reveals nothing: each list is tenant-scoped on its own.
 * Client 0 ("Unassigned" on Software and Network) is the page's own choice and is never remembered.
 */

const MP_CLIENT_FILTER_SESSION_KEY = 'mp_client_filter';

/**
 * PURE. What the filter is for this request, and what to remember.
 *
 * @param array $get        the request's query parameters ($_GET)
 * @param mixed $remembered what the session holds (['tenant' => int, 'id' => int] or anything else)
 * @param list<array{id:int|string,name:string}> $clients the acting tenant's clients
 * @return array{client: ?array{id:int,name:string}, remember: ?array{tenant:int,id:int}, from_memory: bool}
 */
function mp_client_filter_resolve(array $get, $remembered, array $clients, int $tenantId): array
{
    $byId = [];
    foreach ($clients as $c) $byId[(int)$c['id']] = ['id' => (int)$c['id'], 'name' => (string)$c['name']];
    $kept = is_array($remembered) && (int)($remembered['tenant'] ?? 0) === $tenantId && $tenantId > 0
        && isset($byId[(int)($remembered['id'] ?? 0)]) ? ['tenant' => $tenantId, 'id' => (int)$remembered['id']] : null;

    if (array_key_exists('client', $get)) {
        $raw = $get['client'];
        if (!is_string($raw)) return ['client' => null, 'remember' => null, 'from_memory' => false];
        $raw = trim($raw);
        if ($raw === '0') return ['client' => null, 'remember' => $kept, 'from_memory' => false];   // the page's own "Unassigned"
        if ($raw !== '' && ctype_digit($raw) && isset($byId[(int)$raw]) && $tenantId > 0) {
            return ['client' => $byId[(int)$raw], 'remember' => ['tenant' => $tenantId, 'id' => (int)$raw], 'from_memory' => false];
        }
        return ['client' => null, 'remember' => null, 'from_memory' => false];                    // all, empty, unknown or foreign
    }
    if ($kept !== null) return ['client' => $byId[$kept['id']], 'remember' => $kept, 'from_memory' => true];
    return ['client' => null, 'remember' => null, 'from_memory' => false];
}

/** The acting tenant's clients, for the filter and its picker. */
function mp_client_filter_clients(): array
{
    return tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
}

/**
 * The filter for this request, read from the address and the session, and remembered. For list pages
 * only (GET); action handlers never call it.
 *
 * @return array{client: ?array{id:int,name:string}, from_memory: bool, clients: list<array>}
 */
function mp_client_filter(?array $clients = null): array
{
    $clients = $clients ?? mp_client_filter_clients();
    $r = mp_client_filter_resolve($_GET, $_SESSION[MP_CLIENT_FILTER_SESSION_KEY] ?? null, $clients, tenant_require());
    // Only Milepost's own pages change what is remembered. A link from another site may show its client on
    // this one page, but it never changes, or clears, the choice the other lists open on.
    if (mp_client_filter_may_remember($_SERVER['HTTP_SEC_FETCH_SITE'] ?? null)) {
        if ($r['remember'] === null) unset($_SESSION[MP_CLIENT_FILTER_SESSION_KEY]);
        else $_SESSION[MP_CLIENT_FILTER_SESSION_KEY] = $r['remember'];
    }
    return ['client' => $r['client'], 'from_memory' => $r['from_memory'], 'clients' => $clients];
}

/**
 * PURE. Whether this request may change the remembered choice: a request from Milepost's own pages
 * (Sec-Fetch-Site: same-origin), or from a browser that does not send the header. Anything else (another
 * site, a sibling subdomain, a typed or bookmarked address) only shows the client it names.
 */
function mp_client_filter_may_remember(mixed $secFetchSite): bool
{
    if ($secFetchSite === null) return true;
    $value = strtolower(trim((string)$secFetchSite));
    return $value === '' || $value === 'same-origin';
}

/** A page address with this filter and the page's other parameters (relative, built from known parts). */
function mp_client_filter_href(string $page, ?int $clientId, array $query = []): string
{
    $page = preg_match('/^[a-z0-9_]+\.php$/', $page) === 1 ? $page : 'index.php';
    $q = array_filter($query, static fn ($v): bool => $v !== null && $v !== '');
    unset($q['client']);
    $q = ['client' => $clientId === null ? 'all' : (string)$clientId] + $q;
    return $page . '?' . http_build_query($q);
}

/**
 * The chip that says which client a list shows, with the way back to every client; or, when the list
 * shows every client, a small picker. Plain text and attributes only, escaped here.
 */
function mp_client_filter_chip(array $filter, string $page, array $query = [], bool $picker = true): string
{
    $client = $filter['client'];
    if ($client !== null) {
        $html = '<div class="client-filter" data-client-filter="' . (int)$client['id'] . '">'
            . '<span class="client-filter-chip">Client: <b>' . e($client['name']) . '</b></span>'
            . '<a class="client-filter-clear" href="' . e(mp_client_filter_href($page, null, $query)) . '">Show all clients</a>'
            . '</div>';
        // A filter taken from memory goes into the address too, so a reload or a copied link shows the same list.
        if ($filter['from_memory']) {
            $html .= '<script>try{history.replaceState(history.state,"",'
                . json_encode(mp_client_filter_href($page, (int)$client['id'], $query), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
                . ')}catch(e){}</script>';
        }
        return $html;
    }
    if (!$picker || !$filter['clients']) return '';
    $html = '<form method="get" class="client-filter client-filter-pick" action="' . e($page) . '">';
    foreach ($query as $k => $v) {
        if ($k === 'client' || $v === null || $v === '' || !is_scalar($v) || preg_match('/^[a-z_]+$/', (string)$k) !== 1) continue;
        $html .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    }
    $html .= '<label>Client <select name="client"><option value="all">All clients</option>';
    foreach ($filter['clients'] as $c) $html .= '<option value="' . (int)$c['id'] . '">' . e((string)$c['name']) . '</option>';
    return $html . '</select></label><button type="submit" class="btn-sm btn-ghost">Show</button></form>';
}
