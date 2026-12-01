<?php
/** Share S5's isolated bootstrap, signed log helpers and temporary-directory cleanup. */
declare(strict_types=1);
$s5ExtraFiles=['ai_supervisor.php','westy_intake_notice.php','client_autonomy.php','westy_autonomy.php','westy_probe_policy.php','westy_adaptive.php',
    'westy_sponsor.php','endpoint_terminal_policy.php','mailer.php','isolation.php','ai_supervisor_sample.php','ai.php','ai_assistant_routing.php',
    'westy_untrusted.php','westy_credentials.php','automation_approval.php','tenant_ai/tenant_ai_contract.php',
    'tenant_ai/tenant_ai_client.php','tenant_ai/tenant_ai_provider.php','tenant_ai/tenant_ai_runner.php'];
require __DIR__.'/westy_case_log_fixture.php';
require_once __DIR__.'/fixtures/ai_role_transports.php';
s15_fixture_transports($s5Root.'/lib');
require_once $s5Root.'/lib/ai_supervisor.php';
