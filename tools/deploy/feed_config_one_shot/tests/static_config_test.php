<?php

declare(strict_types=1);

namespace EightWest\MilepostFeedConfigOneShot;

use RuntimeException;
use Throwable;

require dirname(__DIR__) . '/StaticConfig.php';

/** @var list<string> $passes */
$passes = [];
/** @var list<string> $failures */
$failures = [];
$testCount = 0;

function check(bool $condition, string $reason = 'assertion_failed'): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function runTest(string $name, callable $test): void
{
    global $passes, $failures, $testCount;
    $testCount++;
    try {
        $test();
        $passes[] = 'PASS ' . $name;
    } catch (Throwable $error) {
        $reason = preg_match('/^[a-z0-9_]+$/D', $error->getMessage()) === 1
            ? $error->getMessage()
            : 'unexpected_failure';
        $failures[] = 'FAIL ' . $name . ' ' . $reason;
    }
}

function expectRepairFailure(
    string $expectedReason,
    callable $operation,
    string $secret,
): void {
    try {
        $operation();
    } catch (RepairFailure $error) {
        check($error->getMessage() === $expectedReason, 'wrong_failure_reason');
        $safeProjection = json_encode([
            'class' => $error::class,
            'message' => $error->getMessage(),
            'status' => $error->status,
            'trace' => $error->getTraceAsString(),
        ], JSON_THROW_ON_ERROR);
        check(!str_contains($safeProjection, $secret), 'secret_appeared_in_error');
        return;
    }
    throw new RuntimeException('expected_repair_failure_not_thrown');
}

$syntheticSecret = implode('', ['synthetic-feed-', 'secret-', str_repeat('A', 48)]);
$secretLiteral = var_export($syntheticSecret, true);
$idBytes = "<?php\nreturn [\n"
    . "    'suite' => [\n"
    . "        'sso_secret' => {$secretLiteral},\n"
    . "    ],\n"
    . "    'id_unrelated' => 'preserved',\n"
    . "];\n";

runTest('missing key produces exact one-field LF patch and closed result', function () use (
    $idBytes,
    $syntheticSecret,
    $secretLiteral,
): void {
    $before = "<?php\nreturn [\n"
        . "    'suite_sso' => [\n"
        . "        'issuer' => 'https://id.example.invalid',\n"
        . "        'token_algorithms' => ['RS256'],\n"
        . "    ],\n"
        . "    'other' => \"unchanged\",\n"
        . "];\n";
    $expected = "<?php\nreturn [\n"
        . "    'suite_sso' => [\n"
        . "        'issuer' => 'https://id.example.invalid',\n"
        . "        'token_algorithms' => ['RS256'],\n"
        . "        'authorization_feed_secret' => {$secretLiteral},\n"
        . "    ],\n"
        . "    'other' => \"unchanged\",\n"
        . "];\n";

    $result = StaticConfig::planAuthorizationFeedSecret($idBytes, $before);

    check(array_keys($result) === [
        'before_sha256',
        'after_sha256',
        'patch_kind',
        'after_bytes',
    ], 'result_shape_not_closed');
    check($result['patch_kind'] === 'insert_missing_key', 'patch_kind_wrong');
    check($result['before_sha256'] === hash('sha256', $before), 'before_hash_wrong');
    check($result['after_sha256'] === hash('sha256', $expected), 'after_hash_wrong');
    check(hash_equals($expected, $result['after_bytes']), 'after_bytes_wrong');
    check(substr_count($result['after_bytes'], $syntheticSecret) === 1, 'secret_field_count_wrong');
    check(!array_key_exists('secret', $result), 'secret_returned_separately');
});

runTest('missing key preserves CRLF and every unrelated byte', function () use (
    $idBytes,
    $secretLiteral,
): void {
    $before = "<?php\r\nreturn [\r\n"
        . "\t'suite_sso' => [\r\n"
        . "\t\t'token_algorithms' => ['RS256'],\r\n"
        . "\t],\r\n"
        . "\t'untouched' => 'yes',\r\n"
        . "];\r\n";
    $inserted = "\t\t'authorization_feed_secret' => {$secretLiteral},\r\n";

    $result = StaticConfig::planAuthorizationFeedSecret($idBytes, $before);

    check($result['patch_kind'] === 'insert_missing_key', 'crlf_patch_kind_wrong');
    check(preg_match('/(?<!\r)\n/', $result['after_bytes']) === 0, 'crlf_changed');
    check(str_replace($inserted, '', $result['after_bytes']) === $before, 'unrelated_bytes_changed');
});

runTest('empty single-quoted key is replaced in place', function () use (
    $idBytes,
    $secretLiteral,
): void {
    $before = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256'], "
        . "'authorization_feed_secret' => ''], 'x' => 7];";
    $expected = str_replace(
        "'authorization_feed_secret' => ''",
        "'authorization_feed_secret' => {$secretLiteral}",
        $before
    );

    $result = StaticConfig::planAuthorizationFeedSecret($idBytes, $before);

    check($result['patch_kind'] === 'replace_empty_literal', 'single_empty_patch_kind_wrong');
    check(hash_equals($expected, $result['after_bytes']), 'single_empty_patch_wrong');
});

runTest('empty double-quoted key is replaced in place', function () use (
    $idBytes,
    $secretLiteral,
): void {
    $before = '<?php return ["suite_sso" => ["token_algorithms" => ["RS256"], '
        . '"authorization_feed_secret" => ""]];';
    $expected = str_replace(
        '"authorization_feed_secret" => ""',
        '"authorization_feed_secret" => ' . $secretLiteral,
        $before
    );

    $result = StaticConfig::planAuthorizationFeedSecret($idBytes, $before);

    check($result['patch_kind'] === 'replace_empty_literal', 'double_empty_patch_kind_wrong');
    check(hash_equals($expected, $result['after_bytes']), 'double_empty_patch_wrong');
});

runTest('duplicate authorization key is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256'], "
        . "'authorization_feed_secret' => '', 'authorization_feed_secret' => '']];";
    expectRepairFailure(
        'config_duplicate_literal_key_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('duplicate suite_sso key is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256']], "
        . "'suite_sso' => ['token_algorithms' => ['RS256']]];";
    expectRepairFailure(
        'config_duplicate_literal_key_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('dynamic authorization key is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256'], "
        . "('authorization_' . 'feed_secret') => '']];";
    expectRepairFailure(
        'config_dynamic_key_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('executable target expression is refused without execution', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $marker = sys_get_temp_dir() . '/milepost-one-shot-must-not-exist-' . bin2hex(random_bytes(8));
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256']], "
        . "'unrelated' => file_put_contents(" . var_export($marker, true) . ", "
        . var_export($syntheticSecret, true) . ")];";
    expectRepairFailure(
        'config_executable_expression_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
    check(!file_exists($marker), 'target_expression_executed');
});

runTest('executable ID expression is refused without execution', function () use (
    $syntheticSecret,
): void {
    $marker = sys_get_temp_dir() . '/milepost-one-shot-id-must-not-exist-' . bin2hex(random_bytes(8));
    $id = "<?php return ['suite' => ['sso_secret' => file_put_contents("
        . var_export($marker, true) . ", " . var_export($syntheticSecret, true) . ")]];";
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256']]];";
    expectRepairFailure(
        'config_executable_expression_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($id, $target),
        $syntheticSecret
    );
    check(!file_exists($marker), 'id_expression_executed');
});

runTest('HS256 target is refused by the combined facade', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['HS256']]];";
    expectRepairFailure(
        'target_token_algorithms_not_rs256_only',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('mixed algorithms target is refused by the combined facade', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256', 'HS256']]];";
    expectRepairFailure(
        'target_token_algorithms_not_rs256_only',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('legacy suite_sso sso_secret is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256'], "
        . "'sso_secret' => " . var_export($syntheticSecret, true) . "]];";
    expectRepairFailure(
        'target_legacy_sso_secret_present',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('nonempty purpose-specific key is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256'], "
        . "'authorization_feed_secret' => 'already-set']];";
    expectRepairFailure(
        'target_authorization_feed_secret_not_empty',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('computed empty purpose-specific key is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256'], "
        . "'authorization_feed_secret' => getenv('EMPTY') ?: '']];";
    expectRepairFailure(
        'config_executable_expression_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

runTest('short ID source secret is refused', function () use ($syntheticSecret): void {
    $id = "<?php return ['suite' => ['sso_secret' => 'short']];";
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256']]];";
    expectRepairFailure(
        'id_secret_shape_invalid',
        fn () => StaticConfig::planAuthorizationFeedSecret($id, $target),
        $syntheticSecret
    );
});

runTest('trailing executable code is refused', function () use (
    $idBytes,
    $syntheticSecret,
): void {
    $target = "<?php return ['suite_sso' => ['token_algorithms' => ['RS256']]]; "
        . "echo " . var_export($syntheticSecret, true) . ";";
    expectRepairFailure(
        'config_trailing_code_refused',
        fn () => StaticConfig::planAuthorizationFeedSecret($idBytes, $target),
        $syntheticSecret
    );
});

$output = implode(PHP_EOL, array_merge($passes, $failures, [
    'TOTAL ' . (string) $testCount,
    'FAILED ' . (string) count($failures),
])) . PHP_EOL;

if (str_contains($output, $syntheticSecret)) {
    fwrite(STDERR, "FAIL secret appeared in test output\n");
    exit(1);
}

echo $output;
exit($failures === [] ? 0 : 1);
