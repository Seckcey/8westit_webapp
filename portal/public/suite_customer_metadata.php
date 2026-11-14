<?php
/** Original-user canonical editor and read-only metadata/intent receipt endpoint. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/suite_customer_metadata.php';
enforce_https();
security_headers();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
// Shared chrome may prepare its own policy; keep this endpoint's policy at final header send.
header_register_callback(static function (): void { header('Referrer-Policy: no-referrer'); });

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$json = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])) === 'application/json';
if ($method === 'POST' && $json) {
    $directory = false;
    try {
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($authorization) || strlen($authorization) > 16400
            || preg_match('/\ABearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\z/D', $authorization, $matches) !== 1) {
            throw new MpCustomerMetadataException('sign_in', 401);
        }
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) throw new MpCustomerMetadataException('invalid_request', 413);
        $body = file_get_contents('php://input', false, null, 0, 8193);
        if (!is_string($body)) throw new MpCustomerMetadataException('invalid_request', 400);
        $request = mp_customer_metadata_decode($body);
        if (!in_array($request['action'] ?? null, ['read', 'receipt'], true)) throw new MpCustomerMetadataException('invalid_request', 400);
        // The complete client directory is a separate read-only contract on the same endpoint.
        $directory = ($request['contract'] ?? null) === MP_CLIENT_DIRECTORY_CONTRACT;
        if ($directory) json_out(mp_client_directory_read(db(), $matches[1], $request));
        json_out(mp_customer_metadata_read(db(), $matches[1], $request));
    } catch (MpCustomerMetadataException $error) { json_out(['ok' => false, 'reason' => $error->reason], $error->status); }
    catch (Throwable) {
        error_log('[customer-metadata] read_unavailable');
        json_out(['ok' => false, 'reason' => $directory ? 'directory_unavailable' : 'projection_unavailable'], 503);
    }
}
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST'); http_response_code(405); exit;
}

// Deliberately do not call require_login/require_admin: those can provision an SSO user.
$token = $_COOKIE[(cfg('suite_sso', [])['cookie_name'] ?? 'ewid_token')] ?? '';
$error = ''; $notice = ''; $projection = null; $actor = null; $user = null;
$customerInput = $_GET['customer_id'] ?? $_POST['customer_id'] ?? '';
$customerId = is_string($customerInput) ? $customerInput : '';
try {
    if (!mp_managed_customer_uuidv4_valid($customerId)
        || ($method === 'GET' && (array_diff(array_keys($_GET), ['customer_id', 'expected_version'])
            || (isset($_GET['expected_version']) && (!is_string($_GET['expected_version'])
                || preg_match('/\A[1-9][0-9]{0,3}\z/D', $_GET['expected_version']) !== 1
                || (int)$_GET['expected_version'] > 1024))))) {
        throw new MpCustomerMetadataException('invalid_request', 400);
    }
    if (!is_string($token) || strlen($token) > 16400) throw new MpCustomerMetadataException('sign_in', 401);
    $actor = mp_customer_metadata_actor(db(), $token);
    $userQuery = tenant_prepare(db(), 'SELECT * FROM users WHERE tenant_id = ? AND id = ?', $actor['tenant_id']);
    $userQuery->execute([$actor['tenant_id'], $actor['user_id']]);
    $user = $userQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($user)) throw new MpCustomerMetadataException('sign_in', 401);
    session_start_secure();
    if ($method === 'POST') {
        csrf_token();
        csrf_check();
        foreach ($_POST as $value) if (!is_string($value)) throw new MpCustomerMetadataException('invalid_request', 400);
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'receipt') {
            $intentId = (string)($_POST['intent_id'] ?? '');
            if (!mp_managed_customer_uuidv4_valid($intentId)) throw new MpCustomerMetadataException('invalid_request', 400);
            $pendingKey = mp_customer_metadata_intent_event($actor, ['customer_id' => $customerId, 'intent_id' => $intentId]);
            $pending = $_SESSION['mp_metadata_pending'][$customerId][$pendingKey] ?? null;
            if (!is_array($pending) || ($pending['expected_subject'] ?? null) !== $actor['subject']) {
                throw new MpCustomerMetadataException('intent_unavailable', 409);
            }
            $pending['action'] = 'receipt';
            $receipt = mp_customer_metadata_read(db(), $token, $pending);
            $notice = $receipt['result'] === null
                ? 'This intent has no recorded result yet. Its outcome is unconfirmed; do not automatically repeat it.'
                : 'The original change has a saved receipt at source version '.$receipt['result']['source_version'].'. The latest details are shown below.';
            if ($receipt['result'] !== null) unset($_SESSION['mp_metadata_pending'][$customerId][$pendingKey]);
        } elseif ($action === 'mutate') {
            $version = (string)($_POST['expected_version'] ?? '');
            if (preg_match('/\A[1-9][0-9]{0,3}\z/D', $version) !== 1) throw new MpCustomerMetadataException('invalid_request', 400);
            $request = mp_customer_metadata_request([
                'contract' => MP_CUSTOMER_METADATA_CONTRACT, 'action' => 'mutate',
                'customer_id' => $customerId, 'expected_subject' => $actor['subject'],
                'intent_id' => (string)($_POST['intent_id'] ?? ''), 'expected_version' => (int)$version,
                'expected_name' => (string)($_POST['expected_name'] ?? ''), 'expected_status' => (string)($_POST['expected_status'] ?? ''),
                'name' => trim((string)($_POST['name'] ?? '')), 'status' => (string)($_POST['status'] ?? ''),
            ], 'mutate');
            if ($actor['role'] !== 'admin') throw new MpCustomerMetadataException('not_permitted', 403);
            $pendingKey = mp_customer_metadata_intent_event($actor, $request);
            $_SESSION['mp_metadata_pending'][$customerId][$pendingKey] = $request;
            // Preserve the original intent before dispatch; a lost response is recovered by READ.
            session_write_close();
            $result = mp_customer_metadata_mutate(db(), $token, $request);
            session_start_secure();
            unset($_SESSION['mp_metadata_pending'][$customerId][$pendingKey]);
            $notice = 'Shared details saved in Milepost at source version '.$result['result']['source_version'].'. Other apps receive or read this receipt separately.';
        } else throw new MpCustomerMetadataException('invalid_request', 400);
    }
    $projection = mp_customer_metadata_read(db(), $token, [
        'contract' => MP_CUSTOMER_METADATA_CONTRACT, 'action' => 'read', 'customer_id' => $customerId,
        'expected_subject' => $actor['subject'], 'read_nonce' => mp_managed_customer_uuidv4(),
    ]);
} catch (MpCustomerMetadataException $exception) {
    http_response_code($exception->status);
    $error = match ($exception->reason) {
        'sign_in', 'not_permitted' => 'Use your existing authorized Milepost account. No account or access was created.',
        'state_changed', 'intent_conflict', 'scope_changed' => 'The client or original intent changed. Check its saved receipt and reload the current details.',
        'customer_removed' => 'This client was removed from Milepost. It was not recreated.',
        default => 'Shared details are unavailable. A dispatched change may still have a saved receipt; check that original result before repeating it.',
    };
} catch (Throwable) {
    http_response_code(503); error_log('[customer-metadata] editor_unavailable');
    $error = 'The result is unavailable. Check the original saved receipt before repeating a dispatched change.';
}

session_start_secure();
$pendingItems = $actor !== null ? ($_SESSION['mp_metadata_pending'][$customerId] ?? []) : [];
$pendingItems = is_array($pendingItems) ? array_filter($pendingItems, static fn($item): bool =>
    is_array($item) && ($item['expected_subject'] ?? null) === ($actor['subject'] ?? null)) : [];
if ($user === null) {
    // Nobody is signed in to Milepost here, so there is no shell to draw: the same standalone page the
    // sign-in and password-reset screens use. Same words, same status code as before.
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Shared client details</title>
<link rel="icon" href="/assets/img/favicon.ico" sizes="any">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<link rel="stylesheet" href="/assets/css/app.css?v=<?= e(MP_ASSET_VER) ?>">
</head>
<body class="login-body">
<header class="login-hero">
  <div class="login-brand"><h1>Shared client details</h1></div>
</header>
<main class="login-card">
  <p><?= e($error) ?></p>
  <a class="btn-primary btn-lg login-sso" href="/login.php">Sign in to Milepost</a>
</main>
</body>
</html><?php exit;
}
tenant_bind($actor['tenant_id']);
$sharedChrome = false; $renderClaims = null;
try {
    [$renderClaims] = suite_jwt_verify_configured($token, cfg('suite_sso', []));
    $renderQuery = tenant_prepare(db(), 'SELECT * FROM users WHERE tenant_id = ? AND id = ?', $actor['tenant_id']);
    $renderQuery->execute([$actor['tenant_id'], $actor['user_id']]);
    $renderUser = $renderQuery->fetch(PDO::FETCH_ASSOC);
    $sharedChrome = is_array($renderUser) && is_array($renderClaims)
        && mp_customer_metadata_renderer_session_compatible($actor, $renderUser,
            auth_tenant_row($actor['tenant_id'], db()), $renderClaims, $_SESSION);
} catch (Throwable) { /* A renderer dependency cannot change the canonical action/result. */ }
if ($sharedChrome) {
    suite_sso_refresh_claims($renderClaims);
    layout_header('Shared client details', $renderUser);
} else {
    // No rail and no top bar here (the suite session cannot draw Milepost's shell), so this is a plain
    // one-column page: body.mp-plain opts out of the rail's grid, and the theme script lets it follow
    // light and dark like every other page.
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Shared client details · Milepost</title><link rel="icon" href="/assets/img/favicon.ico" sizes="any"><script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script><link rel="stylesheet" href="/assets/css/app.css?v=<?= e(MP_ASSET_VER) ?>"></head><body class="mp-plain"><main class="container" id="main-content"><?php
}
?>
<?php mp_page_head('Shared client details', $sharedChrome ? ['crumbs' => [['Clients & computers', 'clients.php']]] : []); ?>
<p>Authorized Milepost account: <?= e((string)(($user['full_name'] ?? '') ?: ($user['username'] ?? $actor['subject']))) ?>.</p>
<?php if (!$sharedChrome):
    $returnPath = '/suite_customer_metadata.php?customer_id='.rawurlencode($customerId);
    $workspaceLink = empty($_SESSION['uid']) ? '/login.php?return='.rawurlencode($returnPath) : '/index.php'; ?>
<p><a href="<?= e($workspaceLink) ?>">Open the full Milepost workspace</a> · <a href="/westy.php">Open Westy in Milepost</a></p>
<?php endif; ?>
<?php if ($error !== ''): ?><p role="alert"><?= e($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p role="status"><?= e($notice) ?></p><?php endif; ?>
<?php foreach ($pendingItems as $pending): ?>
<section class="card"><h3>Original change result</h3><p>Check the saved receipt for this change. This does not repeat the write.</p>
  <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="receipt"><input type="hidden" name="customer_id" value="<?= e($customerId) ?>"><input type="hidden" name="intent_id" value="<?= e($pending['intent_id']) ?>"><button class="btn-ghost">Check original result (version <?= (int)$pending['expected_version'] ?>)</button></form>
</section>
<?php endforeach; ?>
<?php if ($projection !== null && !$projection['client_exists']): ?>
<section class="card"><h3>Removed in Milepost</h3><p>Historical receipts are retained. This page does not recreate the client or restore access.</p>
  <p>Only the reviewed same-ID restore can bring it back, under its original shared ID and history.</p></section>
<?php elseif ($projection !== null): $current = $projection['current'];
    $lastInactive = null;
    foreach ($projection['events'] as $event) if ($event['status'] === 'inactive') $lastInactive = (int)$event['source_version']; ?>
<section class="card"><h3><?= e($current['display_name']) ?></h3><p>Current shared state: <?= e($current['status']) ?>. Source version <?= (int)$current['source_version'] ?>.</p>
  <?php if ($current['status'] === 'active' && $lastInactive !== null): ?>
  <p>Active again under the same shared ID after inactive version <?= $lastInactive ?>. Earlier receipts are unchanged; each app restores its own access through its own reviewed step.</p>
  <?php endif; ?>
  <?php if (isset($_GET['expected_version']) && (string)$_GET['expected_version'] !== (string)$current['source_version']): ?>
  <p>The source changed since the other app's snapshot. These details are read directly from Milepost.</p>
  <?php endif; ?>
  <p>Local support and accounting fields stay in their own apps. Making a client active does not bypass existing human access restoration.</p>
  <?php if ($actor['role'] === 'admin' && $current['source_version'] < 1024): ?>
  <form method="post" class="setup-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="mutate">
    <input type="hidden" name="customer_id" value="<?= e($customerId) ?>"><input type="hidden" name="intent_id" value="<?= e(mp_managed_customer_uuidv4()) ?>">
    <input type="hidden" name="expected_version" value="<?= (int)$current['source_version'] ?>"><input type="hidden" name="expected_name" value="<?= e($current['display_name']) ?>"><input type="hidden" name="expected_status" value="<?= e($current['status']) ?>">
    <label>Shared operational name<input name="name" required maxlength="128" value="<?= e($current['display_name']) ?>"></label>
    <label>Shared active state<select name="status"><option value="active" <?= $current['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $current['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></label>
    <button class="btn-primary">Save shared details</button>
  </form>
  <?php else: ?><p>Your current client-management access allows viewing these shared details here.</p><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($sharedChrome) layout_footer(); else { ?></main></body></html><?php }
