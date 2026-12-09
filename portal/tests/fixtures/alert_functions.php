<?php
/** Load real alert functions into fixtures that supply their own bootstrap and page readers. */
declare(strict_types=1);

function alert_test_functions(array $names): string
{
    $source = file_get_contents(__DIR__ . '/../../lib/alerts.php');
    $functions = '';
    foreach ($names as $name) {
        if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}/ms', $source, $match)) {
            throw new RuntimeException("Missing alert function: $name");
        }
        $functions .= $match[0] . "\n";
    }
    return $functions;
}

/** Use a real human-only metric from the engine's threshold catalog. */
function alert_test_human_metric(): string
{
    foreach (array_keys(alert_default_thresholds()) as $key) {
        if (alert_human_resolve_only($key)) return $key;
    }
    throw new RuntimeException('The alert fixture requires a human-only metric');
}
