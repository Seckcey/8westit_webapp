<?php
/** CLI assertions shared by the Network page contracts. Only fixed case names reach diagnostics. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
ini_set('zend.exception_ignore_args', '1');

final class LanPageAssertion extends RuntimeException {}

function p3_check(bool $condition, string $fact): void
{
    if (!$condition) throw new LanPageAssertion($fact);
}

function p3_diagnostic(Throwable $error): string
{
    if ($error instanceof LanPageAssertion) return $error->getMessage();
    if ($error instanceof LogicException && $error->getMessage() === 'not implemented') return 'not implemented';
    return $error instanceof PDOException ? 'MySQL ' . ($error->errorInfo[1] ?? $error->getCode()) : get_class($error);
}

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL Network page fixture: ' . p3_diagnostic($error) . "\n");
    exit(1);
});

function p3_case(string $name, callable $test): void
{
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        $GLOBALS['p3_failed'] = true;
        fwrite(STDERR, "FAIL $name: " . p3_diagnostic($error) . "\n");
    }
}
