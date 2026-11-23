<?php
declare(strict_types=1);

require_once __DIR__.'/../../lib/auth.php';
require_once __DIR__.'/../../lib/help_page.php';
require_once __DIR__.'/../../lib/help_votes.php';

enforce_https();
session_start_secure();
header('Cache-Control: no-store, private');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_err('method_not_allowed', 405);
}

try {
    $user = current_user();
    if (!$user) json_err('Unauthorized', 401);
    if (mp_help_audiences($user) === []) json_err('forbidden', 403);

    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    $length = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($type !== 'application/x-www-form-urlencoded' || $_FILES !== []
        || ($length !== null && (!ctype_digit((string)$length) || (int)$length > 256))) {
        json_err('invalid_request', 400);
    }
    $stream = PHP_SAPI === 'cli' ? 'php://stdin' : 'php://input';
    $raw = file_get_contents($stream, false, null, 0, 257);
    if (!is_string($raw) || strlen($raw) > 256 || ($length !== null && strlen($raw) !== (int)$length)
        || preg_match('/%(?![0-9a-fA-F]{2})/', $raw)) json_err('invalid_request', 400);

    // PHP alone collapses duplicate form keys and normalizes some wire names.
    $pairs = explode('&', $raw);
    if (count($pairs) !== 3) json_err('invalid_request', 400);
    $form = [];
    foreach ($pairs as $pair) {
        $parts = explode('=', $pair, 2);
        if (count($parts) !== 2) json_err('invalid_request', 400);
        $form[urldecode($parts[0])] = urldecode($parts[1]);
    }
    if (!isset($form['csrf'], $form['article'], $form['helpful']) || $form !== $_POST
        || !in_array($form['helpful'], ['1', '0', ''], true)) json_err('invalid_request', 400);
    // Return the JSON refusal before the shared form guard can emit its HTML-page message.
    if (!hash_equals(csrf_token(), $form['csrf'])) json_err('invalid_csrf', 403);
    csrf_check();
    $articleId = $form['article'];
    if (strlen($articleId) > 64 || !preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $articleId)) json_err('invalid_request', 400);
    $articles = mp_help_set($user, $available);
    if (!$available) throw new HelpCatalogException();
    if (!isset($articles[$articleId])) json_err('not_found', 404);

    $pdo = db();
    if (!mp_help_votes_ready($pdo)) throw new RuntimeException('Vote table unavailable.');
    $tenantId = tenant_require();
    $userId = (int)$user['id'];
    $helpful = $form['helpful'] === '' ? null : $form['helpful'] === '1';
    $pdo->beginTransaction();
    try {
        // Keep the membership and role used to authorize this article current through the write.
        $member = tenant_query($pdo, 'SELECT role FROM users WHERE tenant_id = ? AND id = ? AND is_active = 1 FOR SHARE',
            [$tenantId, $userId], $tenantId);
        if ($member->fetchColumn() !== $user['role']) {
            $pdo->rollBack();
            json_err('forbidden', 403);
        }
        mp_help_vote_set($pdo, $tenantId, $userId, $articleId, $helpful);
        mp_help_votes_purge($pdo, $tenantId);
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    json_out(['ok' => true, 'article' => $articleId, 'helpful' => $helpful]);
} catch (Throwable $error) {
    error_log('[mp-help-vote] request_failed type='.$error::class);
    json_err('feedback_unavailable', 503);
}
