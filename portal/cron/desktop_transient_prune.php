<?php
/** Run every minute using the app user. No screenshot/typed-payload backups. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../lib/bootstrap.php';
require_once __DIR__.'/../lib/desktop_transient.php';
try{desktop_transient_prune();}catch(Throwable){fwrite(STDERR,"desktop transient cleanup unavailable\n");exit(1);}
