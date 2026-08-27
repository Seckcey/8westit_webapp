<?php
/** Supported one-shot managed-customer lifecycle operator. CLI only; no scheduled use. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

try {
    require_once __DIR__ . '/../lib/managed_customer_operator.php';
    $run = mp_managed_customer_operator_run($argv);
    $output = mp_managed_customer_operator_output($run['payload']);
    fwrite($run['exit_code'] === 0 ? STDOUT : STDERR, $output);
    exit($run['exit_code']);
} catch (Throwable $e) {
    fwrite(STDERR, '{"ok":false,"error":"internal_error"}' . "\n");
    exit(1);
}
