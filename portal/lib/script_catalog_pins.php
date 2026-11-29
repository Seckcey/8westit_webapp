<?php
declare(strict_types=1);

// Review a catalog body change and its literal SHA-256 here in the same commit.
// Imports do not depend on these pins. Only standing approval uses them.
const MP_SCRIPT_CATALOG_PINS = [
    'maint_clear_temp' => '0476e4d4d39b82d8da31a511476cc0e30e46d121638d2dbaae15089b86f9066f',
    'maint_recycle_cleanup_d' => 'eeb8b6ddccbaf5d1f4d772c5b7cfd5cbf720a55defd031a481eb275bb017815f',
    'maint_recycle_cleanup_e' => '1c4e589d170f8ea0d640e8483ae5c2f5adb8cbadcb1ef85241f1ba7528b6ed80',
    'maint_recycle_cleanup_f' => '1ccd7257244f7551f9e048773c6f9a63136d009631a41e05d8f81709b1873d28',
    'maint_recycle_cleanup_g' => '47b89b69a1b9b644cc457587a09e60495ef9b9ab56662c91a3bc863e784b582e',
    'maint_recycle_cleanup_h' => '7628202c5de498616810585df4cb564b384b8c685300fe337fe3ba6df8cb9bb8',
    'maint_memory_helper_restart' => 'd165e3817dd2daf1dcc8abb7382e6451b7769f219ea489a9e3eb24f3acdf9249',
    'maint_cpu_helper_restart' => '14592d60b3b372ff5bc0ac9071987758363b719d40767aa987311e75a8af94d5',
    'maint_flush_dns' => 'a135edcb3390ff1b8ef5a45c784e9580bdc30c28fbffc0b1d80dceec43503785',
    'maint_empty_recycle_bin' => '32d438810289a18591b362b7776799f92d9d34efddd27ffbd58a146bb7d4a1d8',
    'maint_reset_wu_cache' => 'b8ff879fda5653e2781e3bc94954f7a03110baeef24e5522f4a35a6a12e87f24',
    'maint_component_cleanup' => '1a672b94eebfac80f1b7d22e3540b1323c44a4309dd8b92f734aa39d2b84f00d',
    'maint_clear_browser_caches' => '44228e3e0147c0497248fde31470f44d4daae51d8eb7e90e0649fda37a024a9a',
    'maint_restart_wu_services' => '7f599ba307d37fb51b2fa0d54cd430db50f734922517caffdbaba01dfd39cddd',
    'maint_time_resync' => '1d82c3f0e1ca99de931aa8bd5de31df248cda9e2fea95ba7bfc35bb3bb4e8a90',
    'maint_gpupdate' => '907c02bb19bac0df0547355aeb5a23f9a145c8ddea1756d404f9a07d2c8d7a7c',
    'maint_clear_print_queue' => 'f486aa8508f05c166ab354a30b8b25071d2a8b91e2339ca3f230ebfc5ef8e991',
    'maint_milepost_disposable_staging_cleanup' => 'ffa74b12e6f70eebed20f572464790bc6ad408619d1e540ce55b12e976ff32f6',
    'diag_system_health' => '84e289601f82102c63e3663f767cbfcb692b42434b373a3d565cf6b3f59c9dbb',
    'diag_disk_space' => '483dcba6c7e38e0977bba8ec5223cb37e689c2816f7f53c92d0acc95960e7fd8',
    'diag_network' => 'f11a3d278f45e3488eecf00fc2cc9ce7cb57c32ec073dc2fa6251ea493e944ec',
    'diag_pending_reboot' => '08043a0fe83a4596bcb995dfe06c0c61008f4f0e5fb513bbbc145b0ea8c2ca2b',
    'diag_eventlog_errors' => 'e027b5d0ba1efca631eabdfd59b3203c10dc850237d21662c15d7fa5c6f6cbfe',
    'diag_disk_health' => '3e49a274a005936fd7bc5922dc5949fd9eaecec1c98eb1e934f34f8f00ba950d',
    'diag_battery_health' => '53c3d206315bf5f7dbb7b0d03c5bca235ab4d45e220226607403408bd0495ed5',
    'diag_wu_status' => '6a8843f957596c886cc4210d54a81c93d8d04d128b1971280134bb9be1e2bf5c',
    'diag_installed_software' => 'c4502e35cd87aef657faac1eb9da18c9dec6c003e8e5bb5036627493a7e80c6a',
    'diag_startup_programs' => '087ab6c460415ce191eb03366bee64d7d223dcc9d5dc8686d2c4a50b8f14ce4f',
    'diag_service_health' => '480d5bb4e395f8c3945d2968d8d1c9906cf547ced03dbb86c2327aab21298853',
    'diag_boot_history' => '3d591a19d75a82090a06ceba2468ed63b08de6b092a65785d1de1ecbb9be0519',
    'diag_component_store_checkhealth' => 'af8f7075b328957d5b6dd49f58cf8725da493ce3d9cb8ed96d553d5de388a36d',
    'diag_time_sync_status' => '5be8332a9898f5a3efdbb9b1f96e933e284e7b69e54b8e420f2bf50c678d5952',
    'diag_system_drive_cleanup_due' => '8e30da195d98e4d1b07d517a4da57d45afa1dd7996c9c0f84cb81b95e1cfb042',
    'diag_restart_overdue' => 'b83cc20e92a142ce41aebd37a63650259756ab26432dadc90169a432dbe07eb8',
    'diag_print_jobs_stuck' => '7989d21da4e8296c90a71411a6ad4a0f4aafd2e7bfcf0255c110897efa2f4730',
    'diag_print_subsystem_health' => '0a7db441dd6d9b3b188e8a85902a5e32cf19a00f24333a6d475990af6b5cf5fb',
    'diag_wu_error_history' => '6287b6b5957fb87b09208baeef53b1779dcc1a2092958073f5e303ee6d9334cc',
    'fix_restart_spooler' => '676757a67e20d523e68cf18235fa24ed6c9b43af52597dbe6566afb8edf1fa5f',
    'undo_start_spooler' => '57af4c7500de3f0af0e95ab1e51a5bd66913451f336c418bc9ac2e1e46a05698',
    'fix_restart_audiosrv' => 'e8f1aa4f78767e4052cc952f32a166769f5d7621cb58c5b629870a93d9f5437c',
    'fix_restart_wsearch' => '365170abc239fdafa17e28ed665abf1d2217351d54f141f8dfd11bf20b10435f',
    'fix_ensure_bits_running' => '91bbfbaaa8019d869a80cd668729fb3df736b6cc49aaa50c9890f88f58205e0d',
    'fix_ensure_wuauserv_running' => '34e2740b99336ab1702a459ab82be1f6783de16275731c5e52628e954bb1fcb8',
    'fix_network_reset' => 'ab12dc7087313cd90d56b8f027328e85f8a85560bc09ee84b195f6cefb2f4b22',
    'fix_sfc_scan' => '1e4cba1802923dadcc64d3cc518d78ed7d858a3df539bbd463b1a16a1cd28d2e',
    'fix_dism_restorehealth' => '25615593543e9bb951f1e236219d34db6dd423ca0efabcc520c9c504e2f4e968',
    'fix_restart_wmi' => 'dd347d712303533e99f549c23a4708e6562e3cc56bd2719d58a6298547ad398e',
    'fix_reset_bits' => 'fa581821feee10ca551ecd89888501743d98b6ce2f5723b1ec6c769022c60030',
    'fix_reset_search_index' => '3529e7f49db6373d514725c589321bf69d6e599329a3c6439f480c5cbcf3c7ff',
    'fix_rebuild_icon_cache' => '3d52e441c9ae741bed06886f3e6b7d5671a27a626e29bc11c2b8fa41935be08f',
    'fix_clear_teams_cache' => 'bc46d3049ffa3cf55b4f799cf64a336bf9a3ad809c33178f897d813f45b858fe',
    'fix_component_cleanup_low_disk' => 'd16bfc9836051a9df03f99fd729737fb19dd2482dac6a183a46b39f4d5e466c0',
    'fix_restart_overdue' => '3fdd63a22cd602faedfac974e5e502a05ecf5d3bdd3ef05af86e35d3e5f28ac7',
    'fix_restart_deferred' => '804ee1234403b79347c2925a78a7361dfe4d73031259c69f596ba988fb102d30',
    'sec_defender_status' => '82b2327de00e74ed9517cbce7e0f6113ef21f78a54bde4fce6a0badb7d5326d4',
    'sec_defender_quick_scan' => '30605f08bfbda4ddd297a8e32ed4de504ed9c94ed16e387272c4ba68a9d13df1',
    'sec_defender_update_sigs' => 'cdf9c96508d1d6875c27fed164f7305071dcdb5ddb9000dda6b05dd8bd6d5b52',
    'sec_firewall_status' => '2e59bf753ab0382745f640405a926a9b739373d3fd16bdedab759de469fa79af',
    'sec_bitlocker_status' => '53295ed39d5ec611d22032a0473324c8dbda77f332d186e8fdd86d7aaadacdfd',
    'sec_local_admins' => 'b5cb114329ebb37c82c4c8f7f39dd9ed2bc2b719b5f82f4e38b5d5f4094b2ac9',
    'sec_stale_accounts' => '2de29fb0ecec75593d97834b8fa933ff49ba9a2319b9dcfe9e3ab9cc7ffa7b23',
    'sec_usb_autorun_posture' => '9ccc07acf61fc2f497e9b14b0faa85001851be856a0e87bab6f633bbb2b70a3b',
];

function mp_catalog_pin_ok(array $entry): bool
{
    $key = $entry['key'] ?? null;
    $body = $entry['body'] ?? null;
    return is_string($key) && isset(MP_SCRIPT_CATALOG_PINS[$key]) && is_string($body) && function_exists('mp_approval_body_hash')
        && hash_equals(MP_SCRIPT_CATALOG_PINS[$key], mp_approval_body_hash($body));
}
