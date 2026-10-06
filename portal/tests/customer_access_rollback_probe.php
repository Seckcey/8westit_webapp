<?php
/** Child process: exercise the pinned prior release without rewriting its code. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES')exit(2);
require $argv[1].'/lib/bootstrap.php';
require $argv[1].'/lib/customer_portal.php';
$key=db()->query('SELECT * FROM enrollment_keys WHERE id='.(int)$argv[2])->fetch(PDO::FETCH_ASSOC);
$scope=json_decode($argv[3],true,16,JSON_THROW_ON_ERROR);$accepts=false;
try{mp_cp_request(json_encode(['action'=>'devices','scope'=>$scope,'input'=>['after'=>0]]));$accepts=true;}catch(CustomerPortalRefused){}
echo json_encode(['enrollment'=>mp_cp_enrollment_guard(db(),$key,time()),'scope'=>$accepts],JSON_THROW_ON_ERROR);
