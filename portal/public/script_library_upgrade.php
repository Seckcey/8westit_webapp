<?php
/** Replace one unchanged private Community copy after a complete, single-use reviewed confirmation. */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/script_community_store.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
require_once __DIR__ . '/../lib/script_community_review_token.php';

const MP_SCRIPT_LIBRARY_UPGRADE_BODY_MAX_BYTES = 640;

/** CLI-only seam for the hermetic persistent-session proof; web requests always use the native close. */
function mp_script_library_upgrade_session_write_close(): bool
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_UPGRADE_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_UPGRADE_HERMETIC_TEST === true
        && is_callable($GLOBALS['__MP_SCRIPT_LIBRARY_UPGRADE_SESSION_WRITE_CLOSE'] ?? null)) {
        return (bool)($GLOBALS['__MP_SCRIPT_LIBRARY_UPGRADE_SESSION_WRITE_CLOSE'])();
    }
    return session_write_close();
}

/** Read at most one byte beyond the fixed form bound so oversized requests are detectable. */
function mp_script_library_upgrade_raw_body(): ?string
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_UPGRADE_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_UPGRADE_HERMETIC_TEST === true) {
        $raw = $GLOBALS['__MP_CLI_INPUT'] ?? null;
        return is_string($raw) ? $raw : null;
    }
    $raw = file_get_contents('php://input', false, null, 0, MP_SCRIPT_LIBRARY_UPGRADE_BODY_MAX_BYTES + 1);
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
        'method' => [405, 'Replacement request refused', 'Use the confirmed replacement button from the review page.'],
        'invalid' => [400, 'Replacement request refused', 'The replacement request is invalid. Reload and review both scripts.'],
        'disabled' => [503, 'Community upgrades are off', 'Confirmed private-copy upgrades are not enabled on this Milepost server.'],
        'authority' => [403, 'Replacement request refused', 'An active tenant administrator is required.'],
        'review' => [409, 'Review required', 'Reload and review both complete scripts before trying again.'],
        'unavailable' => [409, 'Replacement unavailable', 'The private copy or selected publication changed and must be reviewed again.'],
        'conflict' => [409, 'Private copy not replaced', 'Another local script now uses the replacement name.'],
        'storage' => [503, 'Replacement temporarily unavailable', 'The private copy could not be replaced. Reload and review it again.'],
        'upgraded' => [200, 'Private copy replaced', 'The reviewed publication replaced the unchanged private copy. Its version increased and every old approval is now stale. Nothing was run or enabled.'],
        'up_to_date' => [200, 'Private copy already current', 'The private copy already matches this publication. Nothing was changed, run, or enabled.'],
    ];
    [$status, $title, $message] = $responses[$kind] ?? $responses['storage'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code($status);
    layout_header('Script Library replacement', $user, false, true);
    ?>
    <?php mp_page_head($title, [
        'crumbs' => [['Scripts and fixes', 'automation.php'], ['Fix library', 'automation.php?tab=library'], ['Shared by others', 'script_library.php?view=community']],
        'summary' => $message,
    ]); ?>
    <?php if ($kind === 'upgraded'): ?>
      <section class="card">
        <p>Review and approve this new local version separately before any scheduled or automatic use. A confirmed per-device manual run remains available through the existing device workflow.</p>
        <a class="btn-sm btn-primary" href="automation_approvals.php">Open automation approvals</a>
      </section>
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
$rawBody = mp_script_library_upgrade_raw_body();
if (!is_string($rawQuery) || $rawQuery !== '' || $_GET !== [] || $_FILES !== []
    || !is_string($contentType) || $contentType !== 'application/x-www-form-urlencoded'
    || $rawBody === null || strlen($rawBody) > MP_SCRIPT_LIBRARY_UPGRADE_BODY_MAX_BYTES) {
    $respond('invalid');
}

$request = mp_script_library_upgrade_request($_POST, $rawBody);
if (empty($request['ok']) || ($request['confirmed'] ?? null) !== true) $respond('invalid');
csrf_check();
if (!mp_script_library_upgrade_enabled(cfg('script_community', null))) $respond('disabled');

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
    'upgrade',
    time()
);

// Save the one-time burn before opening the post-auth DB handle or entering the replacement transaction.
$burnSaved = mp_script_library_upgrade_session_write_close();
if (!$burnSaved || session_status() === PHP_SESSION_ACTIVE) $respond('storage');
if (empty($consumed['ok']) || !is_array($consumed['binding'] ?? null)) $respond('review');

$binding = $consumed['binding'];
if (!mp_community_review_token_exact_keys(
        $binding,
        ['tenant_id', 'uid', 'action', 'local_script_id', 'publication_id', 'local_fingerprint', 'catalog_revision']
    )
    || ($binding['tenant_id'] ?? null) !== $tenantId
    || ($binding['uid'] ?? null) !== $actorId
    || ($binding['action'] ?? null) !== 'upgrade'
    || mp_community_review_token_normalize_evidence('upgrade', [
        'local_script_id' => $binding['local_script_id'] ?? null,
        'publication_id' => $binding['publication_id'] ?? null,
        'local_fingerprint' => $binding['local_fingerprint'] ?? null,
        'catalog_revision' => $binding['catalog_revision'] ?? null,
    ]) === null) {
    $respond('storage');
}

try {
    $pdo = db();
    $result = mp_community_upgrade(
        $pdo,
        (int)$binding['local_script_id'],
        (string)$binding['publication_id'],
        (int)$binding['uid'],
        (string)$binding['local_fingerprint'],
        (string)$binding['catalog_revision'],
        true
    );
} catch (Throwable $e) {
    $result = ['ok' => false, 'reason' => 'storage_unavailable'];
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

$reason = is_array($result) ? (string)($result['reason'] ?? '') : '';
if (!empty($result['ok']) && in_array($reason, ['upgraded', 'up_to_date'], true)) $respond($reason);
if (in_array($reason, ['actor_not_admin', 'tenant_inactive', 'tenant_mismatch'], true)) $respond('authority');
if ($reason === 'name_conflict') $respond('conflict');
if (in_array($reason, [
    'not_visible', 'local_copy_missing', 'stale_local', 'revision_mismatch', 'source_withdrawn',
    'lineage_mismatch', 'not_forward', 'confirmation_required', 'version_exhausted',
], true)) $respond('unavailable');
$respond('storage');
