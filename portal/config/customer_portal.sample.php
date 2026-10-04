<?php
// Merge this separate block into protected config.php during the reviewed rollout.
// Use a new secret shared only with Safeharbor's portal_devices service client.
return ['customer_portal' => [
    'enabled' => false,
    // Requires the operations migration, repair_execution.enabled and the reconciliation cron.
    'diagnostics_enabled' => false,
    // Requires 2026-10-04 workspace constraint migration and matching Safeharbor source.
    'workspace_enabled' => false,
    'temp_cleanup_enabled' => false,
    'secret' => '',
    'provider_slugs' => ['8west'],
    // One global rollout switch; current registered MSP/customer authority is rechecked on every use.
    'managed_providers_enabled' => false,
]];
