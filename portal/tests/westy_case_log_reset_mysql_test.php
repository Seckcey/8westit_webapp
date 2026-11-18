<?php
/** Re-run the real reset/queue/repair suite with the S5 migration, not a simulated DELETE. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('CI')!=='true' || !in_array(getenv('MILEPOST_TEST_DB_HOST'),['127.0.0.1','localhost'],true)) exit(2);
define('WESTY_CASE_LOG_RESET_TEST',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
