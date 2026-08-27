<?php
/**
 * Logbook export channel — the read-only half of Milepost that Logbook may see.
 *
 * Logbook documents what 8 West manages; Milepost observes it. Rather than let Logbook read this
 * database (which its own CLAUDE.md §5.3 forbids, correctly — a foreign key into another product's
 * schema is a deployment coupling nobody can undo later), Milepost hands over a bounded projection
 * through this channel.
 *
 * ## Its own credential, deliberately
 *
 * `svc_auth.php` authenticates exactly ONE principal: the real-time backend, via `service_secret`.
 * Logbook is a second consumer with a different blast radius — it reads a customer list, it never
 * writes telemetry — so it gets its own `logbook_export` config block, the same shape
 * `tenant_provisioning` established for the 8 West ID channel. Two consequences worth stating: a
 * leak of one secret does not surrender the other, and the audit log can name which system called.
 *
 * ## Read-only means read-only
 *
 * Nothing here writes to a domain table. The single INSERT is the replay nonce, which is shared with
 * every other service channel so there is one nonce store rather than two that can disagree.
 *
 * ## It depends on the tenancy seam without including it
 *
 * `tenant_prepare()` lives in `lib/tenancy.php`, which the endpoint requires and this file does not —
 * the same arrangement `lib/inventory.php` already uses. Keeping the `require` out of here is what
 * lets the test suite exercise every projection and every refusal against an in-memory SQLite
 * fixture, with no `config.php`, no MySQL and no bootstrap. The test supplies a minimal seam of its
 * own, exactly as `inventory_test.php` does.
 *
 * ## The tenant comes from the credential
 *
 * `logbook_export.tenant_id` decides which local Milepost rows are visible. The separate protected
 * `logbook_export.suite_tenant_id` is the permanent 8 West ID tenant identity echoed to Logbook so
 * it can bind the response to the signed-in MSP without trusting a mutable slug. A `tenant_id` in a
 * request body is a hard refusal rather than an ignored field. `lib/tenancy.php` already makes this
 * argument for the real-time channel: a tenant field in a request is an assertion by trusted
 * infrastructure, not proof. Here the credential is the only honest scope source.
 *
 * ## Projection is an allowlist
 *
 * `mp_logbook_export_agent_row()` names the fields that leave. It does not filter a row by removing
 * the dangerous ones, because a filter is only correct until somebody adds a column. Anything not
 * named simply never travels — `rustdesk_pass`, `auth_token_hash`, enrollment key values, the
 * logged-in user. Logbook has nowhere to put a secret (its vault is gated), so a channel that could
 * fetch one would be a leak with no destination.
 */
declare(strict_types=1);

/** A caller sent something this channel will not accept. Always answered generically. */
class LogbookExportInvalid extends RuntimeException {}

/** The channel is configured but its infrastructure failed. Distinct so a 503 is not a 401. */
class LogbookExportUnavailable extends RuntimeException {}

const MP_LOGBOOK_EXPORT_PATH = '/api/svc/logbook_export.php';
const MP_LOGBOOK_EXPORT_SCHEMA_VERSION = 2;
const MP_LOGBOOK_EXPORT_MAX_BODY = 4096;
const MP_LOGBOOK_EXPORT_MAX_LIMIT = 500;
const MP_LOGBOOK_EXPORT_KINDS = ['clients', 'agents', 'lan_nodes'];

/**
 * Is the export channel explicitly and safely open? PURE.
 *
 * Default-closed: absent config, a truthy-but-not-true `enabled`, the placeholder secret, a missing
 * tenant, or an unbounded replay window all mean closed. Returns null for closed so every caller
 * has to handle it, rather than a false that reads like a successful check.
 */
function mp_logbook_export_config(mixed $value): ?array
{
    if (!is_array($value) || ($value['enabled'] ?? null) !== true) return null;

    $secret = $value['secret'] ?? null;
    $window = $value['replay_window'] ?? 300;
    $tenant = $value['tenant_id'] ?? null;
    $suiteTenant = $value['suite_tenant_id'] ?? null;

    if (!is_string($secret) || preg_match('/^[0-9a-fA-F]{64}$/', $secret) !== 1) return null;
    if ($secret === str_repeat('0', 64)) return null;
    if (!is_int($window) || $window < 30 || $window > 900) return null;
    if (!is_int($tenant) || $tenant < 1) return null;
    if (!is_int($suiteTenant) || $suiteTenant < 1) return null;

    return [
        'secret' => $secret,
        'replay_window' => $window,
        'tenant_id' => $tenant,
        'suite_tenant_id' => $suiteTenant,
    ];
}

/** Read a bounded request body from a stream. */
function mp_logbook_export_read_body(mixed $stream): string
{
    if (!is_resource($stream)) throw new LogbookExportInvalid('invalid request');
    $raw = stream_get_contents($stream, MP_LOGBOOK_EXPORT_MAX_BODY + 1);
    if (!is_string($raw) || strlen($raw) > MP_LOGBOOK_EXPORT_MAX_BODY) {
        throw new LogbookExportInvalid('invalid request');
    }
    return $raw;
}

/**
 * Parse the request contract: which kind, from where, how many. PURE.
 *
 * Unknown keys refuse rather than being ignored. That is stricter than it needs to be for `limit`
 * and friends, and exactly right for `tenant_id`: a caller that sends one has misunderstood which
 * side decides, and answering it with a silently-ignored field would let that misunderstanding live
 * until it mattered.
 *
 * There is no `since` filter. A sync must see the whole list to notice that something upstream has
 * *stopped* being reported, and a delta feed cannot express a disappearance.
 */
function mp_logbook_export_request(string $rawBody): array
{
    if ($rawBody === '' || strlen($rawBody) > MP_LOGBOOK_EXPORT_MAX_BODY) {
        throw new LogbookExportInvalid('invalid request');
    }

    try {
        $in = json_decode($rawBody, true, 4, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new LogbookExportInvalid('invalid request');
    }
    if (!is_array($in) || array_is_list($in)) throw new LogbookExportInvalid('invalid request');

    foreach (array_keys($in) as $key) {
        if (!in_array($key, ['schema_version', 'kind', 'cursor', 'limit'], true)) throw new LogbookExportInvalid('invalid request');
    }

    if (($in['schema_version'] ?? null) !== MP_LOGBOOK_EXPORT_SCHEMA_VERSION) {
        throw new LogbookExportInvalid('invalid request');
    }

    $kind = $in['kind'] ?? null;
    if (!is_string($kind) || !in_array($kind, MP_LOGBOOK_EXPORT_KINDS, true)) {
        throw new LogbookExportInvalid('invalid request');
    }

    $cursor = $in['cursor'] ?? 0;
    if (!is_int($cursor) || $cursor < 0) throw new LogbookExportInvalid('invalid request');

    $limit = $in['limit'] ?? 200;
    if (!is_int($limit) || $limit < 1) throw new LogbookExportInvalid('invalid request');
    if ($limit > MP_LOGBOOK_EXPORT_MAX_LIMIT) $limit = MP_LOGBOOK_EXPORT_MAX_LIMIT;

    return [
        'schema_version' => MP_LOGBOOK_EXPORT_SCHEMA_VERSION,
        'kind' => $kind,
        'cursor' => $cursor,
        'limit' => $limit,
    ];
}

/**
 * Authenticate one export request and consume its nonce.
 *
 * Same base as every other service channel — `METHOD \n SIGNED_PATH \n TS \n NONCE \n sha256(body)` —
 * so one signing implementation serves all of them, with a different secret and a different header
 * per consumer. The static header is checked as well as the signature: some hosts strip
 * Authorization-style headers, and a stolen static header alone must not be enough.
 *
 * False means "refused", generically. An infrastructure failure raises instead, so an outage is
 * never reported to a caller as a bad credential.
 */
function mp_logbook_export_authenticate(
    PDO $pdo,
    array $server,
    string $rawBody,
    int $now,
    array $config
): bool {
    $safe = mp_logbook_export_config($config);
    if ($safe === null) return false;

    $method = (string) ($server['REQUEST_METHOD'] ?? '');
    $uri = (string) ($server['REQUEST_URI'] ?? '');
    $sent = (string) ($server['HTTP_X_MILEPOST_LOGBOOK'] ?? '');
    $ts = (string) ($server['HTTP_X_MILEPOST_TIMESTAMP'] ?? '');
    $nonce = (string) ($server['HTTP_X_MILEPOST_NONCE'] ?? '');
    $sign = (string) ($server['HTTP_X_MILEPOST_SIGN'] ?? '');

    if ($method !== 'POST' || $uri !== MP_LOGBOOK_EXPORT_PATH) return false;
    if (!hash_equals($safe['secret'], $sent)) return false;
    if (preg_match('/^[0-9]{1,10}$/', $ts) !== 1) return false;
    if (abs($now - (int) $ts) > $safe['replay_window']) return false;
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $nonce) !== 1) {
        return false;
    }
    if (preg_match('/^[0-9a-f]{64}$/', $sign) !== 1) return false;

    $base = $method . "\n" . $uri . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $rawBody);
    if (!hash_equals(hash_hmac('sha256', $base, $safe['secret']), $sign)) return false;

    // Last, so a request refused above consumes no nonce and cannot be used to burn one.
    try {
        $st = $pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)');
        if (!$st instanceof PDOStatement || $st->execute([$nonce]) !== true) {
            throw new LogbookExportUnavailable('nonce store failed');
        }
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') return false;   // seen already: a replay
        throw new LogbookExportUnavailable('nonce store unavailable');
    }

    return true;
}

/**
 * Read one page of one kind, scoped to the credential's tenant.
 *
 * `$tenantId` comes from `logbook_export.tenant_id` and from nowhere else. It is a parameter rather
 * than a lookup so this function has no way to obtain a different one and the tests can prove the
 * scoping by passing a tenant that owns nothing.
 *
 * `lan_nodes` carries no `tenant_id` of its own, so it is scoped through the client that owns it
 * with an inner join. That has a deliberate side effect: a node whose client was deleted
 * (`ON DELETE SET NULL`) belongs to no tenant and is therefore exported to none. Failing closed is
 * the only safe reading of "we no longer know whose this was."
 *
 * Paging is keyset, not offset — a row inserted mid-sync shifts every offset after it, and a sync
 * that silently skips a device is the failure this whole feature exists to prevent.
 *
 * @return array{items: list<array<string, mixed>>, next_cursor: int|null}
 */
function mp_logbook_export_fetch(PDO $pdo, int $tenantId, array $request): array
{
    $kind = (string) ($request['kind'] ?? '');
    if (!in_array($kind, MP_LOGBOOK_EXPORT_KINDS, true)) throw new LogbookExportInvalid('invalid request');

    $cursor = (int) ($request['cursor'] ?? 0);
    $limit = (int) ($request['limit'] ?? 200);
    if ($limit < 1 || $limit > MP_LOGBOOK_EXPORT_MAX_LIMIT) throw new LogbookExportInvalid('invalid request');

    // Two things about the shape of what follows, both required rather than stylistic.
    //
    // **The SQL is written INTO each call** rather than selected into a variable and prepared once.
    // `tests/repo/tenancy_predicates.test.js` reads these call sites statically to prove every query
    // carries its tenant predicate, and it cannot read a variable. A raw driver call with variable
    // SQL is invisible to every static guard — which is how `alerts_list()` came to join a scoped
    // table unnoticed. Three literals cost some repetition and buy a predicate a reviewer and a
    // machine can both see.
    //
    // **Anything reaching `clients` goes through the tenancy seam.** `tenant_prepare()` refuses a
    // statement whose scoped tables carry no tenant predicate, before the driver is touched, and it
    // takes the tenant explicitly — which is exactly right here, because ours comes from the
    // credential and never from an ambient session.
    //
    // The agents query also reaches `clients` to carry the canonical customer identity, so it goes
    // through the seam too. Its other tables inherit their owner, and the explicit tenant predicate
    // keeps that inheritance visible to both reviewers and the database.
    // The tenant registry itself is the trusted source used to resolve a tenant, so it is not a
    // tenant-scoped domain table. It is read directly by exact id, just like the other resolvers.
    $tenantStatement = $pdo->prepare("SELECT slug FROM tenants WHERE id = ? AND status = 'active'");
    if (!$tenantStatement instanceof PDOStatement || $tenantStatement->execute([$tenantId]) !== true) {
        throw new LogbookExportUnavailable('tenant lookup failed');
    }
    $tenantSlug = $tenantStatement->fetchColumn();
    if (!is_string($tenantSlug) || strlen($tenantSlug) > 64
        || preg_match('/^[a-z0-9][a-z0-9-]*$/', $tenantSlug) !== 1) {
        throw new LogbookExportUnavailable('tenant unavailable');
    }

    $statement = match ($kind) {
        'clients' => tenant_prepare(
            $pdo,
            'SELECT c.id, c.suite_customer_id, c.name, c.created_at,
                    (SELECT COUNT(*) FROM agents a WHERE a.client_id = c.id AND a.is_archived = 0) AS agent_count
               FROM clients c
              WHERE c.tenant_id = :tenant AND c.id > :cursor
              ORDER BY c.id LIMIT :limit',
            $tenantId
        ),
        'agents' => tenant_prepare(
            $pdo,
            'SELECT a.id, a.agent_uid, a.client_id, c.suite_customer_id AS customer_id,
                    a.site, a.hostname, a.display_name,
                    a.os_name, a.os_version, a.agent_version, a.local_ip, a.public_ip, a.last_seen_at,
                    a.is_archived, i.data_json, i.updated_at AS inventory_updated_at
               FROM agents a
               LEFT JOIN inventory i ON i.agent_id = a.id
               LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = :tenant
              WHERE a.tenant_id = :tenant AND a.id > :cursor
              ORDER BY a.id LIMIT :limit',
            $tenantId
        ),
        'lan_nodes' => tenant_prepare(
            $pdo,
            'SELECT n.id, n.client_id, c.suite_customer_id AS customer_id,
                    n.ip, n.mac, n.hostname, n.os_guess, n.open_ports,
                    n.is_online, n.is_gateway, n.matched_agent_id, n.first_seen_at, n.last_seen_at
               FROM lan_nodes n
               JOIN clients c ON c.id = n.client_id AND c.tenant_id = :tenant
              WHERE n.id > :cursor
              ORDER BY n.id LIMIT :limit',
            $tenantId
        ),
    };

    if (!$statement instanceof PDOStatement) throw new LogbookExportUnavailable('query failed');
    $statement->bindValue(':tenant', $tenantId, PDO::PARAM_INT);
    $statement->bindValue(':cursor', $cursor, PDO::PARAM_INT);
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    $items = [];
    $lastId = null;

    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $lastId = (int) $row['id'];
        $items[] = match ($kind) {
            'clients' => mp_logbook_export_client_row($row),
            'agents' => mp_logbook_export_agent_row(
                $row,
                isset($row['data_json']) ? (string) $row['data_json'] : null,
                $row['inventory_updated_at'] ?? null,
            ),
            'lan_nodes' => mp_logbook_export_lan_row($row),
        };
    }

    return [
        'tenant_slug' => $tenantSlug,
        'items' => $items,
        'next_cursor' => count($items) === $limit ? $lastId : null,
    ];
}

/**
 * Build the exact v2 response with the permanent suite tenant identity from protected config. PURE.
 *
 * Milepost's local tenant primary key and mutable slug are not cross-application authorization
 * identities. The caller supplies only the already-validated `logbook_export.suite_tenant_id`, so
 * the stable value cannot be selected by a request body or inferred from a display name.
 *
 * @return array{ok:true,schema_version:2,suite_tenant_id:int,tenant_slug:string,kind:string,items:list<array<string,mixed>>,next_cursor:int|null}
 */
function mp_logbook_export_response(array $page, array $request, int $suiteTenantId): array
{
    $tenantSlug = $page['tenant_slug'] ?? null;
    $kind = $request['kind'] ?? null;
    $items = $page['items'] ?? null;
    $nextCursor = $page['next_cursor'] ?? null;

    if ($suiteTenantId < 1
        || !is_string($tenantSlug)
        || strlen($tenantSlug) > 64
        || preg_match('/^[a-z0-9][a-z0-9-]*$/', $tenantSlug) !== 1
        || !is_string($kind)
        || !in_array($kind, MP_LOGBOOK_EXPORT_KINDS, true)
        || !is_array($items)
        || !array_is_list($items)
        || ($nextCursor !== null && (!is_int($nextCursor) || $nextCursor < 1))) {
        throw new LogbookExportUnavailable('invalid export response');
    }

    foreach ($items as $item) {
        if (!is_array($item) || array_is_list($item)) {
            throw new LogbookExportUnavailable('invalid export response');
        }
    }

    return [
        'ok' => true,
        'schema_version' => MP_LOGBOOK_EXPORT_SCHEMA_VERSION,
        'suite_tenant_id' => $suiteTenantId,
        'tenant_slug' => $tenantSlug,
        'kind' => $kind,
        'items' => $items,
        'next_cursor' => $nextCursor,
    ];
}

/** Canonical suite customer identity, or null for a legacy client not adopted yet. PURE. */
function mp_logbook_export_customer_id(mixed $value): ?string
{
    if (!is_string($value)) return null;
    $id = strtolower(trim($value));
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id) === 1
        ? $id
        : null;
}

/**
 * Normalize one MAC address to bare uppercase hex, or null if it is not one. PURE.
 *
 * Separators vary by collector (`:`, `-`, none), and an all-zero address is what an adapter reports
 * when it has nothing to report. Logbook matches devices on this string when no serial exists, so a
 * value that is not really an address must not arrive looking like one.
 */
function mp_logbook_export_mac(mixed $value): ?string
{
    if (!is_string($value)) return null;
    $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $value));
    if (strlen($hex) !== 12) return null;
    if ($hex === str_repeat('0', 12)) return null;
    return $hex;
}

/** One client, as the pairing page needs it. PURE. Notes stay in Milepost. */
function mp_logbook_export_client_row(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'customer_id' => mp_logbook_export_customer_id($row['suite_customer_id'] ?? null),
        'name' => (string) ($row['name'] ?? ''),
        'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
        'agent_count' => (int) ($row['agent_count'] ?? 0),
    ];
}

/**
 * One agent, projected onto the allowlist, with its inventory facts lifted out. PURE.
 *
 * Milepost has no serial column: the serial is at `system.serial` inside `inventory.data_json`, and
 * MACs are at `network[].mac` in the same blob. Flattening happens here rather than in the endpoint
 * so it is testable without a database.
 *
 * The blob is read defensively rather than through `mp_inventory_normalize()`, which throws on
 * shapes it does not recognize. That strictness is right on the way IN — a malformed upload should
 * be refused. On the way out it would let one bad historical row fail an entire export batch, so an
 * unreadable blob degrades to "no facts known" and the agent still travels.
 *
 * The identity exported is `agent_uid`, never `agents.id`. Logbook stores what it is given forever,
 * and an auto-increment key is a promise about a row in a database it does not own.
 */
function mp_logbook_export_agent_row(array $row, ?string $inventoryJson, ?string $inventoryUpdatedAt): array
{
    $system = [];
    $macs = [];

    if (is_string($inventoryJson) && $inventoryJson !== '') {
        $decoded = json_decode($inventoryJson, true);
        if (is_array($decoded)) {
            if (isset($decoded['system']) && is_array($decoded['system'])) $system = $decoded['system'];
            if (isset($decoded['network']) && is_array($decoded['network'])) {
                foreach ($decoded['network'] as $adapter) {
                    if (!is_array($adapter)) continue;
                    $mac = mp_logbook_export_mac($adapter['mac'] ?? null);
                    if ($mac !== null && !in_array($mac, $macs, true)) $macs[] = $mac;
                }
            }
        }
    }

    $text = static function (mixed $value): ?string {
        if (!is_string($value)) return null;
        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    };

    return [
        'agent_uid' => (string) ($row['agent_uid'] ?? ''),
        'client_id' => isset($row['client_id']) && $row['client_id'] !== null ? (int) $row['client_id'] : null,
        'customer_id' => mp_logbook_export_customer_id($row['customer_id'] ?? null),
        'site' => (string) ($row['site'] ?? ''),
        'hostname' => (string) ($row['hostname'] ?? ''),
        'display_name' => (string) ($row['display_name'] ?? ''),
        'os_name' => (string) ($row['os_name'] ?? ''),
        'os_version' => (string) ($row['os_version'] ?? ''),
        'agent_version' => (string) ($row['agent_version'] ?? ''),
        'local_ip' => (string) ($row['local_ip'] ?? ''),
        'public_ip' => (string) ($row['public_ip'] ?? ''),
        'last_seen_at' => isset($row['last_seen_at']) ? (string) $row['last_seen_at'] : null,
        'is_archived' => (bool) ($row['is_archived'] ?? false),
        'manufacturer' => $text($system['manufacturer'] ?? null),
        'model' => $text($system['model'] ?? null),
        'serial' => $text($system['serial'] ?? null),
        'macs' => $macs,
        'inventory_updated_at' => $inventoryUpdatedAt !== null ? (string) $inventoryUpdatedAt : null,
    ];
}

/**
 * One detected network node. PURE.
 *
 * These are things an agent *saw*, not things Milepost manages: a printer, a switch, somebody's
 * phone. Logbook never turns one into a record automatically — a person adds or ignores it — so this
 * projection exists to describe, not to identify with confidence.
 */
function mp_logbook_export_lan_row(array $row): array
{
    return [
        'client_id' => isset($row['client_id']) && $row['client_id'] !== null ? (int) $row['client_id'] : null,
        'customer_id' => mp_logbook_export_customer_id($row['customer_id'] ?? null),
        'ip' => (string) ($row['ip'] ?? ''),
        'mac' => mp_logbook_export_mac($row['mac'] ?? null) ?? '',
        'hostname' => (string) ($row['hostname'] ?? ''),
        'os_guess' => (string) ($row['os_guess'] ?? ''),
        'open_ports' => (string) ($row['open_ports'] ?? ''),
        'is_online' => (bool) ($row['is_online'] ?? false),
        'is_gateway' => (bool) ($row['is_gateway'] ?? false),
        'matched_agent_id' => isset($row['matched_agent_id']) && $row['matched_agent_id'] !== null
            ? (int) $row['matched_agent_id']
            : null,
        'first_seen_at' => isset($row['first_seen_at']) ? (string) $row['first_seen_at'] : null,
        'last_seen_at' => isset($row['last_seen_at']) ? (string) $row['last_seen_at'] : null,
    ];
}
