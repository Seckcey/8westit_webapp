<?php
// Default off. Keys are independently generated protected runtime values.
// The Coastmark receipt signer is shared only with Gateway, never with Milepost.
return ['customer_security_orders'=>[
    'enabled'=>false,
    'tenant_key'=>'8west',
    'gateway'=>['origin'=>'','key_id'=>'milepost-customer-orders','secret'=>''],
    'coastmark'=>['origin'=>'','secret'=>''],
    'physical_binding'=>['enabled'=>false,'key_id'=>'milepost-customer-physical-sidecar','secret'=>''],
]];
