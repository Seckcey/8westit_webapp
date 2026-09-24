<?php
/**
 * POST /api/svc/logbook_export.php
 *
 * Dedicated, default-off, READ-ONLY Milepost -> Logbook export channel.
 *
 * Logbook documents the estate; Milepost observes it. This hands Logbook a bounded projection of
 * clients, agents and detected LAN nodes so it can fill itself in instead of being typed in by hand.
 *
 * Three properties this file is responsible for, beyond what `lib/logbook_export.php` proves:
 *
 *   1. It is closed until somebody opens it. No config block, no channel — 503, before any parsing.
 *   2. It answers generically. A wrong secret, a stale clock, a replayed nonce and a tampered body
 *      are one 401 with one word, because a caller that has failed authentication is not entitled to
 *      know which check it failed.
 *   3. It writes nothing except its replay nonce and one audit row. The projection is an allowlist
 *      in the library, so a column added to `agents` next year does not silently start travelling.
 *
 * Local query scope is `logbook_export.tenant_id`; the permanent cross-app identity returned to
 * Logbook is protected `logbook_export.suite_tenant_id`. A tenant field in the request body is
 * refused outright rather than ignored — see the library header for why that is not merely pedantic.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../lib/bootstrap.php';
require_once __DIR__ . '/../../../lib/logbook_export.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('method_not_allowed', 405);

require_once __DIR__.'/../../../lib/suite_logbook_registration.php';
try {
    $configured = mp_suite_logbook_registration(db(), (string)($_SERVER['HTTP_X_MILEPOST_LOGBOOK'] ?? ''))
        ?? cfg('logbook_export', null);
} catch (Throwable) { json_err('unauthorized', 401); }
$safe = mp_logbook_export_config($configured);
if ($safe === null) json_err('unavailable', 503);

try {
    $input = fopen('php://input', 'rb');
    $rawBody = mp_logbook_export_read_body($input);
    if (is_resource($input)) fclose($input);
} catch (LogbookExportInvalid $e) {
    if (isset($input) && is_resource($input)) fclose($input);
    json_err('invalid_request', 400);
}

try {
    if (!mp_logbook_export_authenticate(db(), $_SERVER, $rawBody, time(), (array) $configured)) {
        json_err('unauthorized', 401);
    }
} catch (LogbookExportUnavailable $e) {
    json_err('unavailable', 503);
}

try {
    $request = mp_logbook_export_request($rawBody);
    $page = mp_logbook_export_fetch(db(), $safe['tenant_id'], $request);
    if (isset($configured['customer_ids'])) {
        // Keep the upstream cursor, including pages containing only held clients.
        $page['items'] = array_values(array_filter($page['items'], static fn(array $row): bool =>
            in_array($row['customer_id'] ?? null, $configured['customer_ids'], true)));
    }
} catch (LogbookExportInvalid $e) {
    json_err('invalid_request', 400);
} catch (Throwable $e) {
    json_err('unavailable', 503);
}

// One audit row per request, naming the kind and the size but never the rows. A read of the customer
// list is worth a record; a copy of it in the audit trail is a second place the same data lives.
try {
    tenant_scope($safe['tenant_id'], static function () use ($request, $page): void {
        audit(null, null, 'logbook_export', sprintf(
            'kind=%s cursor=%d returned=%d',
            $request['kind'],
            $request['cursor'],
            count($page['items']),
        ));
    });
} catch (Throwable $e) {
    // Best effort. A failed audit row must not fail a read that already succeeded, and the nonce
    // for this request is already consumed, so the caller cannot retry it identically anyway.
}

try {
    json_out(mp_logbook_export_response($page, $request, $safe['suite_tenant_id']));
} catch (LogbookExportUnavailable $e) {
    json_err('unavailable', 503);
}
