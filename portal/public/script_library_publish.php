<?php
/** Publish one exact, approved tenant script version from a single-use server-side review binding. */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/script_community_store.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
require_once __DIR__ . '/../lib/script_community_review_token.php';

const MP_SCRIPT_LIBRARY_PUBLISH_BODY_MAX_BYTES = 512;

/** CLI-only seam for hermetic persistent-session proof; web requests always use the native close. */
function mp_script_library_publish_session_write_close(): bool
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_PUBLISH_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_PUBLISH_HERMETIC_TEST === true
        && is_callable($GLOBALS['__MP_SCRIPT_LIBRARY_PUBLISH_SESSION_WRITE_CLOSE'] ?? null)) {
        return (bool)($GLOBALS['__MP_SCRIPT_LIBRARY_PUBLISH_SESSION_WRITE_CLOSE'])();
    }
    return session_write_close();
}

/** Read at most one byte beyond the fixed form bound so oversized requests are detectable. */
function mp_script_library_publish_raw_body(): ?string
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_PUBLISH_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_PUBLISH_HERMETIC_TEST === true) {
        $raw = $GLOBALS['__MP_CLI_INPUT'] ?? null;
        return is_string($raw) ? $raw : null;
    }
    $raw = file_get_contents('php://input', false, null, 0, MP_SCRIPT_LIBRARY_PUBLISH_BODY_MAX_BYTES + 1);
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
        'method' => [405, 'Publish request refused', 'Use the reviewed publish button from the script library.'],
        'invalid' => [400, 'Publish request refused', 'The publish request is invalid. Reload and review the script.'],
        'disabled' => [503, 'Community publishing is off', 'Tenant-to-tenant publishing is not enabled on this Milepost server.'],
        'authority' => [403, 'Publish request refused', 'An active tenant administrator is required.'],
        'review' => [409, 'Review required', 'Reload and review the current approved script before trying again.'],
        'unavailable' => [409, 'Script not published', 'The reviewed script changed or is no longer eligible to share.'],
        'storage' => [503, 'Publishing temporarily unavailable', 'The reviewed script could not be published. Try again after reloading it.'],
        'published' => [200, 'Script published', 'This exact approved version is now available for other tenants to review and save privately.'],
        'already_published' => [200, 'Script already published', 'This exact approved version was already available to other tenants.'],
    ];
    [$status, $title, $message] = $responses[$kind] ?? $responses['storage'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code($status);
    layout_header('Script Library publish', $user, false, true);
    ?>
    <?php mp_page_head($title, [
        'crumbs' => [['Scripts and fixes', 'automation.php'], ['Fix library', 'automation.php?tab=library'], ['Shared by you', 'script_library.php?view=mine']],
        'summary' => $message,
    ]); ?>
    <?php if ($kind === 'published' || $kind === 'already_published'): ?>
      <section class="card"><p>Publishing did not run the script or change any schedule, automation, device job, or approval.</p></section>
    <?php endif; ?>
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
$rawBody = mp_script_library_publish_raw_body();
if (!is_string($rawQuery) || $rawQuery !== '' || $_GET !== [] || $_FILES !== []
    || !is_string($contentType) || $contentType !== 'application/x-www-form-urlencoded'
    || $rawBody === null || strlen($rawBody) > MP_SCRIPT_LIBRARY_PUBLISH_BODY_MAX_BYTES) {
    $respond('invalid');
}

$request = mp_script_library_publish_request($_POST, $rawBody);
if (empty($request['ok'])) $respond('invalid');
csrf_check();

if (!mp_script_library_publish_enabled(cfg('script_community', null))) $respond('disabled');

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
    'publish',
    time()
);

// Persist the one-time token burn before opening the post-auth database handle or mutating storage.
$burnSaved = mp_script_library_publish_session_write_close();
if (!$burnSaved || session_status() === PHP_SESSION_ACTIVE) $respond('storage');
if (empty($consumed['ok']) || !is_array($consumed['binding'] ?? null)) $respond('review');

$binding = $consumed['binding'];
if (!mp_community_review_token_exact_keys(
        $binding,
        ['tenant_id', 'uid', 'action', 'source_script_id', 'source_fingerprint']
    )
    || ($binding['tenant_id'] ?? null) !== $tenantId
    || ($binding['uid'] ?? null) !== $actorId
    || ($binding['action'] ?? null) !== 'publish'
    || mp_community_review_token_normalize_evidence('publish', [
        'source_script_id' => $binding['source_script_id'] ?? null,
        'source_fingerprint' => $binding['source_fingerprint'] ?? null,
    ]) === null) {
    $respond('storage');
}

try {
    $pdo = db();
    $result = mp_community_publish(
        $pdo,
        (int)$binding['source_script_id'],
        (int)$binding['uid'],
        (string)$binding['source_fingerprint']
    );
} catch (Throwable $e) {
    $result = ['ok' => false, 'reason' => 'storage_unavailable'];
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

$reason = is_array($result) ? (string)($result['reason'] ?? '') : '';
if (!empty($result['ok']) && in_array($reason, ['published', 'already_published'], true)) $respond($reason);
if (in_array($reason, ['actor_not_admin', 'tenant_inactive', 'tenant_mismatch'], true)) $respond('authority');
if (in_array($reason, [
    'source_missing', 'stale_source', 'source_withdrawn', 'source_not_owned', 'invalid_source',
    'not_human_authored', 'source_has_provenance', 'unsupported_runtime', 'invalid_risk',
    'invalid_name', 'invalid_description', 'invalid_body', 'not_approved',
], true)) $respond('unavailable');
$respond('storage');
