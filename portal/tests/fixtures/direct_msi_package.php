<?php
/** Loaded after the isolated copy of windows_package.php. Existing S4 functions take precedence. */
declare(strict_types=1);
s5_event('package include');
if (!function_exists('mp_wp2_load')) {
    function mp_wp2_load(string $appRoot, array $deliveryCfg): ?array {
        s5_event('load');
        if ($appRoot !== APP_ROOT || ($deliveryCfg['core_catalog_sha256'] ?? null) !== str_repeat('a', 64)
            || s5_publication() === 'load-error') throw new Error('Synthetic catalog error');
        return ['fixture'=>true];
    }
}
if (!function_exists('mp_wp2_open_core')) {
    function mp_wp2_open_core(string $appRoot, array $catalog): array {
        s5_event('open');
        if ($appRoot !== APP_ROOT || $catalog !== ['fixture'=>true] || s5_publication() === 'open-error') {
            throw new RuntimeException('Synthetic open error');
        }
        $handle = tmpfile();
        if (s5_publication() === 'disconnect') ftruncate($handle, 32 * 1024 * 1024);
        else fwrite($handle, "core\0fixture\r\n");
        $bytes = fstat($handle)['size'];
        rewind($handle);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $handle);
        rewind($handle);
        register_shutdown_function(static fn() => s5_event(is_resource($handle) ? 'handle still open' : 'handle closed'));
        return ['handle'=>$handle,'bytes'=>$bytes,'sha256'=>hash_final($hash),'filename'=>'decoy.msi'];
    }
}
