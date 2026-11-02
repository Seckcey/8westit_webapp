<?php
declare(strict_types=1);
/**
 * Milepost — staff notice for customer protection requests.
 *
 * A customer owner or administrator (mp_cbp_owner_request) or the employee version (mp_cbea_request)
 * records a request that waits for staff to review and install. This sends ONE plain-text email per
 * new request, after its commit, to the single address in the optional setting
 * customer_protection.request_notify_email. No address (or an invalid one) means no email.
 *
 * The message names the client and the computer, the statement and a link to the staff review. It
 * never carries the request reference, request key hash, member subject or session version, the
 * customer or identity-tenant IDs, or any configured secret. A failed lookup or send is logged and
 * returns false; it never throws, so it can never fail or undo the customer's request.
 *
 * mp_cbrn_open_requests() and mp_cbrn_render_open() are the staff list of requests still waiting:
 * current (not superseded) requests on live computers with no recorded install intent yet.
 */
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/mailer.php';

const MP_CBRN_KINDS = ['owner' => 'Owner or administrator request', 'employee' => 'Employee request (for a selected employee)'];

/** The one configured staff address, or null: unset, blank, invalid or more than one address sends nothing. */
function mp_cbrn_recipient(): ?string
{
    $value = ((array)cfg('customer_protection', []))['request_notify_email'] ?? null;
    if (!is_string($value)) return null;
    $value = trim($value);
    if ($value === '' || strlen($value) > 254 || preg_match('/[\x00-\x20\x7f,;<>"]/', $value) === 1) return null;
    return filter_var($value, FILTER_VALIDATE_EMAIL) === false ? null : $value;
}

/** Printable single-line text for a subject or body field. */
function mp_cbrn_text(mixed $value): string
{
    $text = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$value));
    return mb_substr($text, 0, 128) ?: 'Unnamed';
}

/** The computer's display name, else its hostname. */
function mp_cbrn_computer_name(array $row): string
{
    return mp_cbrn_text(trim((string)($row['display_name'] ?? '')) !== '' ? $row['display_name'] : ($row['hostname'] ?? ''));
}

function mp_cbrn_review_path(int $clientId, int $agentId): string
{
    return 'bitdefender.php?tab=computers&client_id=' . $clientId . '&agent_id=' . $agentId . '#client-installation';
}

/** @return array{0:string,1:string} subject and body */
function mp_cbrn_message(array $row, string $kind): array
{
    $client = mp_cbrn_text($row['client_name'] ?? '');
    $computer = mp_cbrn_computer_name($row);
    $base = rtrim((string)cfg('base_url', ''), '/');
    $prefix = preg_match('#^https://[^/\s]+$#D', $base) === 1 ? $base . '/' : '';
    $at = strtotime((string)$row['created_at'] . ' UTC');
    $body = "A customer asked for included protection on one of their computers. It is waiting for staff to review and install it in Milepost.\n\n"
        . 'Client: ' . $client . "\n"
        . 'Computer: ' . $computer . "\n"
        . 'Request: ' . MP_CBRN_KINDS[$kind] . "\n"
        . 'Statement: ' . ($row['computer'] === 'same_computer' ? 'the same computer as an earlier record' : 'a new computer') . "\n"
        . 'Requested: ' . ($at === false ? 'unknown' : gmdate('Y-m-d H:i', $at) . ' UTC') . "\n\n"
        . 'Review this computer: ' . $prefix . mp_cbrn_review_path((int)$row['client_id'], (int)$row['agent_id']) . "\n"
        . 'All waiting requests: ' . $prefix . 'bitdefender.php?tab=deployments&client_id=0' . "\n\n"
        . "Sign in to Milepost to act on it. This email carries no customer credentials.\n";
    return ['Protection request waiting: ' . $client . ' / ' . $computer, $body];
}

/**
 * Email staff about one newly committed request. Call only after the commit and only for a new
 * request (never a replay). Never throws.
 *
 * @param 'owner'|'employee' $kind
 * @param ?callable(array,string,string,?string&):bool $send test seam; defaults to mailer_send
 */
function mp_cbrn_notify(PDO $pdo, int $tenantId, string $reference, string $kind, ?callable $send = null): bool
{
    try {
        $to = mp_cbrn_recipient();
        if ($to === null || !isset(MP_CBRN_KINDS[$kind]) || $tenantId <= 0) return false;
        $row = tenant_query($pdo, 'SELECT r.client_id, r.agent_id, r.computer, r.created_at, c.name AS client_name, a.hostname, a.display_name
            FROM customer_benefit_owner_requests r
            JOIN clients c ON c.id = r.client_id AND c.tenant_id = ?
            JOIN agents a ON a.id = r.agent_id AND a.tenant_id = ?
            WHERE r.tenant_id = ? AND r.reference = ?', [$tenantId, $tenantId, $tenantId, $reference], $tenantId)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return false;
        [$subject, $body] = mp_cbrn_message($row, $kind);
        $err = null;
        if (($send ?? 'mailer_send')([$to], $subject, $body, $err)) return true;
        error_log('[milepost] protection request notice not sent: ' . substr((string)$err, 0, 200));
    } catch (Throwable $e) {
        error_log('[milepost] protection request notice failed: ' . get_class($e));
    }
    return false;
}

/** The request seams call this: a notice failure, or a throwing test notifier, never reaches the customer. */
function mp_cbrn_after_commit(?callable $notify, PDO $pdo, int $tenantId, string $reference, string $kind): void
{
    try {
        ($notify ?? 'mp_cbrn_notify')($pdo, $tenantId, $reference, $kind);
    } catch (Throwable) {
        // Nothing: the request is already committed and its audit row written.
    }
}

/** Waiting requests in the bound tenant (at most 101; the page shows 100), oldest first. */
function mp_cbrn_open_requests(PDO $pdo, int $clientId = 0): array
{
    $tenantId = tenant_require();
    $params = [$tenantId, $tenantId, $tenantId, $tenantId];
    if ($clientId > 0) $params[] = $clientId;
    $rows = tenant_query($pdo, 'SELECT r.client_id, r.agent_id, r.member_role, r.computer, r.created_at, c.name AS client_name, a.hostname, a.display_name
        FROM customer_benefit_owner_requests r
        JOIN clients c ON c.id = r.client_id AND c.tenant_id = ?
        JOIN agents a ON a.id = r.agent_id AND a.tenant_id = ? AND a.is_archived = 0
        WHERE r.tenant_id = ? AND r.superseded_at IS NULL
          AND NOT EXISTS (SELECT 1 FROM customer_benefit_protection_intents i WHERE i.tenant_id = ? AND i.owner_request_id = r.id)'
        . ($clientId > 0 ? ' AND r.client_id = ?' : '') . '
        ORDER BY r.created_at, r.id LIMIT 101', $params, $tenantId)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return array_map(static fn(array $r): array => ['computer_name' => mp_cbrn_computer_name($r)] + $r, $rows);
}

/** The staff table of waiting requests. Every value is escaped. */
function mp_cbrn_render_open(array $rows): void
{
    $esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<div class="bd-table-scroll"><table><thead><tr><th>Client</th><th>Computer</th><th>Requested by</th><th>Statement</th><th>Requested (UTC)</th></tr></thead><tbody>';
    foreach (array_slice($rows, 0, 100) as $row) {
        echo '<tr><td>', $esc($row['client_name']), '</td><td><a href="', $esc(mp_cbrn_review_path((int)$row['client_id'], (int)$row['agent_id'])), '">',
            $esc($row['computer_name']), '</a></td><td>', $row['member_role'] === 'client_admin' ? 'Customer administrator' : 'Customer owner', '</td><td>',
            $row['computer'] === 'same_computer' ? 'Same computer as an earlier record' : 'New computer', '</td><td>', $esc($row['created_at']), '</td></tr>';
    }
    if ($rows === []) echo '<tr><td colspan="5">No customer is waiting for a protection install.</td></tr>';
    echo '</tbody></table></div>';
}
