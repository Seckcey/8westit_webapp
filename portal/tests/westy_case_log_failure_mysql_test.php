<?php
/** All existing queue/can-work/repair contracts must pass with every S5 insert failing. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('CI')!=='true' || !in_array(getenv('MILEPOST_TEST_DB_HOST'),['127.0.0.1','localhost'],true)) exit(2);
define('WESTY_CASE_LOG_FAILURE_TEST',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
check((int)$p->query('SELECT @s5_insert_attempts')->fetchColumn()>0,'M11 the real queue suite reached the injected S5 insert failure');
