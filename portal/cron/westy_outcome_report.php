<?php
/** Read-only, aggregate-only report for active tenants. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
require_once __DIR__.'/../lib/bootstrap.php';
require_once __DIR__.'/../lib/tenancy.php';
require_once __DIR__.'/../lib/westy_outcome_report.php';
$pdo=db();
$run=mp_run_active_tenants($pdo,static function()use($pdo):void{
    $tid=tenant_require();
    $table=westy_outcome_funnel($pdo,$tid);
    echo "Tenant $tid (90 days)\nRule family\tOutcome\tCount\n";
    foreach($table as $family=>$counts)foreach($counts as $outcome=>$count)echo "$family\t$outcome\t$count\n";
});
if ($run['failed']>0)fwrite(STDERR,'Unavailable tenant reports: '.$run['failed'].PHP_EOL);
exit($run['exit_code']);
