<?php
/** Share S5's isolated bootstrap, signed log helpers and temporary-directory cleanup. */
declare(strict_types=1);
$s5ExtraFiles=['ai_supervisor.php','client_autonomy.php','westy_autonomy.php','westy_probe_policy.php','westy_adaptive.php',
    'westy_sponsor.php','endpoint_terminal_policy.php','mailer.php','isolation.php'];
require __DIR__.'/westy_case_log_fixture.php';
require_once $s5Root.'/lib/ai_supervisor.php';
