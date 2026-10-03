<?php
// Merge this separate block into protected config.php during the reviewed rollout.
// Use a new secret shared only with Safeharbor's portal_devices service client.
return ['customer_portal' => [
    'enabled' => false,
    'secret' => '',
    'provider_slugs' => ['8west'],
]];
