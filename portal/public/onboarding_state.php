<?php
/** JSON: fact-derived first-endpoint progress plus per-user tutorial presentation state. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) json_err('Method not allowed', 405);

$pdo = db();
$tenantId = tenant_require();
$userId = (int)$user['id'];
$facts = mp_onboarding_snapshot($pdo, $tenantId);

if ($method === 'POST') {
    if (($user['role'] ?? '') !== 'admin') json_err('Admins only', 403);

    $mediaType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($mediaType !== 'application/x-www-form-urlencoded') json_err('Form encoding required', 415);

    $received = array_keys($_POST);
    sort($received);
    $expected = ['csrf', 'scene', 'status', 'version'];
    if ($received !== $expected) json_err('Invalid tutorial state', 400);
    if (!is_string($_POST['csrf'])) json_err('Invalid CSRF token', 403);
    csrf_check();

    $rawVersion = $_POST['version'] ?? null;
    $status = $_POST['status'] ?? null;
    $scene = $_POST['scene'] ?? null;
    if (!is_string($rawVersion) || $rawVersion !== (string)MP_ONBOARDING_TUTORIAL_VERSION
        || !is_string($status) || !is_string($scene)
        || !mp_onboarding_tutorial_request_valid(
            $facts,
            MP_ONBOARDING_TUTORIAL_VERSION,
            $status,
            $scene
        )) {
        json_err('Invalid tutorial state', 400);
    }
    if (!$facts['eligible']) json_err('Tutorial not available', 409);

    try {
        $presentation = mp_onboarding_tutorial_save(
            $pdo,
            $tenantId,
            $userId,
            MP_ONBOARDING_TUTORIAL_VERSION,
            $status,
            $scene
        );
    } catch (InvalidArgumentException $error) {
        json_err('Invalid tutorial state', 400);
    } catch (TenantLifecycleInvalid $error) {
        json_err('Tutorial not available', 409);
    } catch (Throwable $error) {
        audit($userId, null, 'onboarding_tutorial_state', 'result=failed');
        json_err('Tutorial state unavailable', 503);
    }
    if (!$presentation['persisted']) {
        audit($userId, null, 'onboarding_tutorial_state', 'result=storage_unavailable');
        json_err('Tutorial state unavailable', 503);
    }

    // All detail values come from fixed allowlists; no tenant, user, client, or device data is logged.
    audit(
        $userId,
        null,
        'onboarding_tutorial_state',
        'version=1 status=' . $status . ' scene=' . $scene
            . ' persisted=' . ($presentation['persisted'] ? '1' : '0')
    );
} else {
    $presentation = mp_onboarding_tutorial_state($pdo, $tenantId, $userId);
}

json_out(mp_onboarding_tutorial_payload($facts, $presentation));
