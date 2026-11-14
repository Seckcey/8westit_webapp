<?php
/**
 * Milepost — the two Android enrollment result pages draw the secret-page shell. CLI only. HERMETIC
 * and DB-FREE.
 *
 *   php portal/tests/android_secret_pages_test.php
 *
 * public/api/admin/android_enrollment.php and android_reconcile.php show a one-time Android enrollment
 * token and its QR code. A page that shows a secret gets the stricter shell (layout_header()'s
 * $sensitiveResponse, as step 3 of Add a computer has it): a self-only Content-Security-Policy, no
 * Westy (so no script from westy.8westit.com), no search, and the account menu's initials instead of
 * the 8 West ID picture.
 *
 * The test reads each page's own layout_header() and layout_footer() calls out of its source and runs
 * them through the REAL shell (secret_shell_harness.php lifts it out of lib/render.php, security_headers()
 * out of bootstrap.php and the Westy bubble out of westy.php). header() is redirected to a recorder so
 * the policy the browser would get can be read. A control run with the arguments the pages used before
 * shows the harness sees every one of those things when they are there.
 */
declare(strict_types=1);

require __DIR__ . '/secret_shell_harness.php';

/* ── Control: the arguments the pages used before. The harness sees each thing when it is there. ─ */
secret_shell_control('api/admin/android_enrollment.php', "'Android enrollment',\$user,false");

/* ── The two pages as they are. ─────────────────────────────────────────────────────────────────── */
foreach (['android_enrollment.php' => 'Android enrollment', 'android_reconcile.php' => 'Android enrollment reconciliation'] as $file => $title) {
    $script = 'api/admin/' . $file;
    $source = secret_shell_read('public/' . $script);
    $headers = preg_match_all('~layout_header\(([^;]*?)\);~', $source, $h);
    $footers = preg_match_all('~layout_footer\(([^;]*?)\);~', $source, $f);
    t("$file: draws the shell once, with one header and one footer call", $headers === 1 && $footers === 1);
    if ($headers !== 1 || $footers !== 1) continue;
    t("$file: asks for the secret-page shell", $h[1][0] === "'$title',\$user,false,true" && $f[1][0] === 'true');
    secret_shell_checks($file, $script, $h[1][0], $f[1][0]);
}

secret_shell_finish();
