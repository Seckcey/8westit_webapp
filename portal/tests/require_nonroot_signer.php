<?php
/** Disposable signer fixtures create their own 0600 key under the test process identity. */
declare(strict_types=1);
if (PHP_OS_FAMILY !== 'Windows') {
    $signerTestUid = function_exists('posix_geteuid') ? posix_geteuid() : (@stat('/proc/self')['uid'] ?? null);
    if ($signerTestUid === null || $signerTestUid === 0) {
        fwrite(STDERR, "Run this signing suite as a non-root user with a detectable effective UID.\n");
        exit(2);
    }
}
