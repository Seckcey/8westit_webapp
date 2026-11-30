<?php
/** client_autonomy.php reaches westy_policy_read() only through westy_autonomy_tenant_limits(), so that function
 *  must load it itself. The 2026-11-29 release removed the indirect load and every Autonomy page failed. No database needed. */
declare(strict_types=1);

$lib = dirname(__DIR__) . '/lib';
$src = (string)file_get_contents($lib . '/westy_autonomy.php');
if (!preg_match('/function westy_autonomy_tenant_limits\(.*?\n\}/s', $src, $m)) throw new RuntimeException('FAIL westy_autonomy_tenant_limits() not found');
$body = $m[0];
$load = strpos($body, "require_once __DIR__.'/westy_capability_policy.php'");
$call = strpos($body, 'westy_policy_read(');
if ($load === false || $call === false || $load > $call) {
    throw new RuntimeException('FAIL westy_autonomy_tenant_limits() must load westy_capability_policy.php before it calls westy_policy_read()');
}
if (!preg_match('/^function westy_policy_read\(/m', (string)file_get_contents($lib . '/westy_capability_policy.php'))) {
    throw new RuntimeException('FAIL westy_policy_read() is no longer defined in westy_capability_policy.php');
}
echo "PASS westy_autonomy_tenant_limits() loads westy_policy_read()\n";
