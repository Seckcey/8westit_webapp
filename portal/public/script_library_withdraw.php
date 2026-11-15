<?php
/** Withdraw one owned Community publication using an exact single-use review binding. */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/script_community_store.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
require_once __DIR__ . '/../lib/script_community_review_token.php';

const MP_SCRIPT_LIBRARY_WITHDRAW_BODY_MAX_BYTES = 640;

/** CLI-only seam for hermetic persistent-session proof; web requests always use the native close. */
function mp_script_library_withdraw_session_write_close(): bool
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_WITHDRAW_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_WITHDRAW_HERMETIC_TEST === true
        && is_callable($GLOBALS['__MP_SCRIPT_LIBRARY_WITHDRAW_SESSION_WRITE_CLOSE'] ?? null)) {
        return (bool)($GLOBALS['__MP_SCRIPT_LIBRARY_WITHDRAW_SESSION_WRITE_CLOSE'])();
    }
    return session_write_close();
}

/** Read at most one byte beyond the fixed form bound so oversized requests are detectable. */
function mp_script_library_withdraw_raw_body(): ?string
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_WITHDRAW_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_WITHDRAW_HERMETIC_TEST === true) {
        $raw = $GLOBALS['__MP_CLI_INPUT'] ?? null;
        return is_string($raw) ? $raw : null;
    }
    $raw = file_get_contents('php://input', false, null, 0, MP_SCRIPT_LIBRARY_WITHDRAW_BODY_MAX_BYTES + 1);
    return is_string($raw) ? $raw : null;
}

enforce_https();
$user = require_admin();

security_headers();
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
    . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'none'; "
    . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'");

$respond = static function (string $kind) use ($user): void {
    $responses = [
        'method' => [405, 'Withdrawal request refused', 'Use the withdrawal button from My Publications.'],
        'invalid' => [400, 'Withdrawal request refused', 'The withdrawal request is invalid. Reload and review the publication.'],
        'authority' => [403, 'Withdrawal request refused', 'An active administrator for the publishing tenant is required.'],
        'review' => [409, 'Review required', 'Reload and review the current publication before trying again.'],
        'unavailable' => [409, 'Publication unavailable', 'The reviewed publication changed or is not owned by this tenant.'],
        'storage' => [503, 'Withdrawal temporarily unavailable', 'The publication could not be withdrawn. Try again after reloading it.'],
        'withdrawn' => [200, 'Publication withdrawn', 'Other tenants can no longer discover or import this publication. Existing private copies were not changed.'],
        'already_withdrawn' => [200, 'Publication already withdrawn', 'This publication was already removed from Community discovery. Existing private copies were not changed.'],
    ];
    [$status, $title, $message] = $responses[$kind] ?? $responses['storage'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code($status);
    layout_header('Script Library withdrawal', $user, false, true);
    ?>
    <?php mp_page_head($title, [
        'crumbs' => [['Scripts and fixes', 'automation.php'], ['Fix library', 'automation.php?tab=library'], ['Shared by you', 'script_library.php?view=mine']],
        'summary' => $message,
    ]); ?>
    <?php
    layout_footer(true);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $respond('method');
}

$rawQuery = $_SERVER['QUERY_STRING'] ?? '';
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$rawBody = mp_script_library_withdraw_raw_body();
if (!is_string($rawQuery) || $rawQuery !== '' || $_GET !== [] || $_FILES !== []
    || !is_string($contentType) || $contentType !== 'application/x-www-form-urlencoded'
    || $rawBody === null || strlen($rawBody) > MP_SCRIPT_LIBRARY_WITHDRAW_BODY_MAX_BYTES) {
    $respond('invalid');
}

$request = mp_script_library_withdraw_request($_POST, $rawBody);
if (empty($request['ok'])) $respond('invalid');
csrf_check();
$withdrawalReason = mp_script_library_withdraw_reason((string)$request['reason_code']);
if ($withdrawalReason === null) $respond('invalid');

try {
    $tenantId = tenant_require();
} catch (Throwable $e) {
    $respond('authority');
}
$actorId = mp_community_positive_id($user['id'] ?? null);
if ($actorId === null) $respond('authority');

$consumed = mp_community_review_token_consume(
    $_SESSION,
    (string)$request['review_token'],
    $tenantId,
    $actorId,
    'withdraw',
    time()
);

// Persist the one-time token burn before opening the post-auth database handle or mutating storage.
$burnSaved = mp_script_library_withdraw_session_write_close();
if (!$burnSaved || session_status() === PHP_SESSION_ACTIVE) $respond('storage');
if (empty($consumed['ok']) || !is_array($consumed['binding'] ?? null)) $respond('review');

$binding = $consumed['binding'];
if (!mp_community_review_token_exact_keys(
        $binding,
        ['tenant_id', 'uid', 'action', 'publication_id', 'catalog_revision']
    )
    || ($binding['tenant_id'] ?? null) !== $tenantId
    || ($binding['uid'] ?? null) !== $actorId
    || ($binding['action'] ?? null) !== 'withdraw'
    || mp_community_review_token_normalize_evidence('withdraw', [
        'publication_id' => $binding['publication_id'] ?? null,
        'catalog_revision' => $binding['catalog_revision'] ?? null,
    ]) === null) {
    $respond('storage');
}

try {
    $pdo = db();
    $result = mp_community_withdraw(
        $pdo,
        (string)$binding['publication_id'],
        (int)$binding['uid'],
        (string)$binding['catalog_revision'],
        $withdrawalReason
    );
} catch (Throwable $e) {
    $result = ['ok' => false, 'reason' => 'storage_unavailable'];
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

$reason = is_array($result) ? (string)($result['reason'] ?? '') : '';
if (!empty($result['ok']) && in_array($reason, ['withdrawn', 'already_withdrawn'], true)) $respond($reason);
if (in_array($reason, ['actor_not_admin', 'tenant_inactive', 'tenant_mismatch'], true)) $respond('authority');
if (in_array($reason, ['not_visible', 'revision_mismatch'], true)) $respond('unavailable');
$respond('storage');
