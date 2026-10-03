<?php
// Merge only through a reviewed release. No customer or Microsoft tenant binding is inferred.
return [
    'customer_mobile'=>['enabled'=>false],
    'intune_management'=>[
        'bindings'=>[
            // One entry per customer-owned Microsoft tenant; duplicate tenant bindings refuse access.
            // 'customer_reference'=>[
            //     'provider_slug'=>'APPROVED_MSP_SLUG',
            //     'suite_customer_id'=>'APPROVED_IMMUTABLE_CUSTOMER_UUID',
            //     'entra_tenant_id'=>'APPROVED_MICROSOFT_TENANT_UUID',
            //     'credential_file'=>'/srv/8west/secrets/intune/APPROVED_REFERENCE.json',
            //     'enrollment_review'=>[
            //         'methods'=>['apple_account_driven_user'],
            //         'account_domain'=>'APPROVED_MANAGED_APPLE_ACCOUNT_DOMAIN',
            //         'checked_at'=>'UTC_RFC3339_AFTER_LICENSE_APNS_PROFILE_AND_DOMAIN_ACCEPTANCE',
            //         'expires_at'=>'UTC_RFC3339_NO_MORE_THAN_30_DAYS_LATER_OR_APNS_EXPIRY',
            //     ],
            // ],
        ],
    ],
];
