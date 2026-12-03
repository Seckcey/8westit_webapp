<?php
/** An isolated portal with the real S4 package reader and synthetic database, session and config. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

function s5_fixture_portal(string $root): void
{
    $source = dirname(__DIR__, 2);
    foreach (['lib','public','resources/views','locks','installers'] as $dir) {
        if (!is_dir($root.'/'.$dir) && !mkdir($root.'/'.$dir, 0700, true)) throw new RuntimeException('Fixture directory unavailable');
    }
    foreach (['public/download.php','public/deploy.php','lib/installer_delivery.php','lib/installer_funnel.php',
        'lib/windows_package.php','lib/setup_link_page.php','lib/asset_version.php','lib/agent_modules.php','lib/desktop_hold.php','lib/desktop_contract.php',
        'lib/customer_portal.php','lib/enrollment_evidence.php','lib/computer_setup.php','lib/linux_installer.php',
        'resources/views/setup_not_showing.php'] as $file) {
        if (!copy($source.'/'.$file,$root.'/'.$file)) throw new RuntimeException('Fixture source unavailable');
    }
    if (!copy($source.'/lib/desktop_transient.php', $root.'/lib/real-desktop-transient.php')) throw new RuntimeException('Missing real slot-directory helper');
    // Normalize the historical template on both sides. The .cmd renderers retain the checkout's own bytes.
    $deploy = $root.'/public/deploy.php';
    file_put_contents($deploy, str_replace("\r\n","\n",file_get_contents($deploy)));
    copy(__DIR__.'/direct_msi_portal.php',$root.'/lib/bootstrap.php');
    file_put_contents($root.'/lib/render.php', "<?php require_once __DIR__.'/bootstrap.php'; require_once __DIR__.'/asset_version.php';");
    foreach (['help_page','managed_customer','onboarding','tenancy','desktop_transient','suite_revocation',
        'suite_managed_provider','customer_access','computer_clock','customer_device_access'] as $name) {
        file_put_contents($root.'/lib/'.$name.'.php', '<?php');
    }
}

// The hosted Windows job supplies its own independently pinned real publication in this directory.
if (realpath($argv[0]) === __FILE__) {
    if ($argc !== 2 || !is_dir($argv[1]) || file_exists($argv[1].'/lib')) exit(2);
    s5_fixture_portal($argv[1]);
    require $argv[1].'/lib/bootstrap.php';
    require $argv[1].'/lib/installer_delivery.php';
    $secret = cfg('app_secret');
    echo json_encode(['share'=>id_make_share_token(id_derive_subkey($secret),71),'instruction'=>mp_et_make($secret,71),
        'fixture_key'=>s5_row(71)['key_value']], JSON_THROW_ON_ERROR);
}
