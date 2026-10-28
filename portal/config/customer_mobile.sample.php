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
            //     'permission_review'=>[
            //         'status'=>'approved', // Set revoked when setup evidence is withdrawn or contradicted.
            //         'tenant_id'=>'APPROVED_MICROSOFT_TENANT_UUID',
            //         'client_id'=>'APPROVED_DEDICATED_APPLICATION_UUID',
            //         'application_permissions'=>['DeviceManagementManagedDevices.Read.All'],
            //         'evidence_reference'=>'APPROVED_PROTECTED_RECEIPT_ID',
            //         'checked_at'=>'UTC_RFC3339_AFTER_ADMIN_CONSENT_AND_PERMISSION_REVIEW',
            //         'review_due_at'=>'OPTIONAL_OPERATOR_REMINDER_ONLY_NOT_AUTHORIZATION_EXPIRY',
            //     ],
            //     'enrollment_review'=>[
            //         // Review only appropriate methods: apple_account_driven_user,
            //         // apple_automated_device, macos_company_portal (personal), macos_automated_device (company),
            //         // android_work_profile (personal), android_fully_managed (company).
            //         'methods'=>['apple_account_driven_user'],
            //         'account_domain'=>'APPROVED_MANAGED_APPLE_ACCOUNT_DOMAIN',
            //         'checked_at'=>'UTC_RFC3339_AFTER_LICENSE_APNS_PROFILE_AND_DOMAIN_ACCEPTANCE',
            //         'expires_at'=>'UTC_RFC3339_NO_MORE_THAN_30_DAYS_LATER_OR_APNS_EXPIRY',
            //     ],
            // ],
        ],
    ],
];
