<?php
/**
 * Import one consciously reviewed Community publication as a private tenant script without executing it.
 *
 * The browser supplies no tenant, actor, publication, or revision authority. Those values come only
 * from the authenticated context and the single-use server-side review record created by the complete
 * Community detail page. The import-only release gate is literal-true and defaults off.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/script_community_store.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
require_once __DIR__ . '/../lib/script_community_review_token.php';

const MP_SCRIPT_LIBRARY_IMPORT_BODY_MAX_BYTES = 512;

/** CLI-only seam for the hermetic persistent-session proof; web requests always use the native close. */
function mp_script_library_session_write_close(): bool
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_IMPORT_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_IMPORT_HERMETIC_TEST === true
        && is_callable($GLOBALS['__MP_SCRIPT_LIBRARY_IMPORT_SESSION_WRITE_CLOSE'] ?? null)) {
        return (bool)($GLOBALS['__MP_SCRIPT_LIBRARY_IMPORT_SESSION_WRITE_CLOSE'])();
    }
    return session_write_close();
}

/** Read at most one byte beyond the fixed form bound so oversized requests are detectable. */
function mp_script_library_import_raw_body(): ?string
{
    if (PHP_SAPI === 'cli'
        && defined('MP_SCRIPT_LIBRARY_IMPORT_HERMETIC_TEST')
        && MP_SCRIPT_LIBRARY_IMPORT_HERMETIC_TEST === true) {
        $raw = $GLOBALS['__MP_CLI_INPUT'] ?? null;
        return is_string($raw) ? $raw : null;
    }
    $raw = file_get_contents(
        'php://input',
        false,
        null,
        0,
        MP_SCRIPT_LIBRARY_IMPORT_BODY_MAX_BYTES + 1
    );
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
        'method' => [405, 'Import request refused', 'Use the reviewed import button from the Community library.'],
        'invalid' => [400, 'Import request refused', 'The import request is invalid. Reload and review the publication.'],
        'disabled' => [503, 'Community import is off', 'Tenant-to-tenant imports are not enabled on this Milepost server.'],
        'authority' => [403, 'Import request refused', 'An active tenant administrator is required.'],
        'review' => [409, 'Review required', 'Reload and review the current publication before trying again.'],
        'unavailable' => [409, 'Publication unavailable', 'The reviewed publication changed or is no longer available.'],
        'conflict' => [409, 'Private copy not saved', 'A local script already uses this name or community identity.'],
        'upgrade' => [409, 'Upgrade confirmation required', 'A linked private copy already exists and requires a separate reviewed upgrade.'],
        'storage' => [503, 'Import temporarily unavailable', 'The private copy could not be saved. Try again after reloading the publication.'],
        'imported' => [200, 'Private copy saved', 'The publication was copied into this tenant. Import did not run it or approve it for scheduled or automatic use.'],
        'already_imported' => [200, 'Private copy already exists', 'This exact publication is already present in this tenant. Import did not run it or approve it for scheduled or automatic use.'],
    ];
    [$status, $title, $message] = $responses[$kind] ?? $responses['storage'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code($status);
    layout_header('Script Library import', $user, false, true);
    ?>
    <?php mp_page_head($title, [
        'crumbs' => [['Scripts and fixes', 'automation.php'], ['Fix library', 'automation.php?tab=library'], ['Shared by others', 'script_library.php?view=community']],
        'summary' => $message,
    ]); ?>
    <?php if ($kind === 'imported' || $kind === 'already_imported'): ?>
      <section class="card">
        <p>Administrators can still run a saved copy manually from a device after reviewing it and confirming that action. Scheduled or automatic use remains subject to the existing approval and release gates.</p>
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
$rawBody = mp_script_library_import_raw_body();
if (!is_string($rawQuery) || $rawQuery !== '' || $_GET !== [] || $_FILES !== []
    || !is_string($contentType) || $contentType !== 'application/x-www-form-urlencoded'
    || $rawBody === null || strlen($rawBody) > MP_SCRIPT_LIBRARY_IMPORT_BODY_MAX_BYTES) {
    $respond('invalid');
}

$request = mp_script_library_import_request($_POST, $rawBody);
if (empty($request['ok'])) $respond('invalid');

// The strict parsed/raw grammar runs first so array-valued CSRF input can never reach hash_equals().
csrf_check();

if (!mp_script_library_import_enabled(cfg('script_community', null))) {
    $respond('disabled');
}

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
    'import',
    time()
);

// Persist the burn before the post-auth import database handle or store mutation. A failed close refuses.
$burnSaved = mp_script_library_session_write_close();
if (!$burnSaved || session_status() === PHP_SESSION_ACTIVE) $respond('storage');
if (empty($consumed['ok']) || !is_array($consumed['binding'] ?? null)) $respond('review');

$binding = $consumed['binding'];
if (!mp_community_review_token_exact_keys(
        $binding,
        ['tenant_id', 'uid', 'action', 'publication_id', 'catalog_revision']
    )
    || ($binding['tenant_id'] ?? null) !== $tenantId
    || ($binding['uid'] ?? null) !== $actorId
    || ($binding['action'] ?? null) !== 'import'
    || mp_community_review_token_normalize_evidence('import', [
        'publication_id' => $binding['publication_id'] ?? null,
        'catalog_revision' => $binding['catalog_revision'] ?? null,
    ]) === null) {
    $respond('storage');
}
try {
    $pdo = db();
    $result = mp_community_import(
        $pdo,
        (string)$binding['publication_id'],
        (int)$binding['uid'],
        (string)$binding['catalog_revision']
    );
} catch (Throwable $e) {
    $result = ['ok' => false, 'reason' => 'storage_unavailable'];
} finally {
    // The store's live-auth recheck may reopen the session. The durable token burn already predates it.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

$reason = is_array($result) ? (string)($result['reason'] ?? '') : '';
if (!empty($result['ok']) && ($reason === 'imported' || $reason === 'already_imported')) {
    $respond($reason);
}
if (in_array($reason, ['not_visible', 'publication_missing', 'revision_mismatch', 'source_withdrawn'], true)) {
    $respond('unavailable');
}
if (in_array($reason, ['catalog_conflict', 'name_conflict'], true)) $respond('conflict');
if (in_array($reason, ['upgrade_required', 'stale_local'], true)) $respond('upgrade');
if (in_array($reason, ['actor_not_admin', 'tenant_inactive', 'tenant_mismatch'], true)) $respond('authority');
$respond('storage');
