<?php
declare(strict_types=1);

// The recording PDO tests provide their own tenant functions and have no application configuration.
$approvalDir = sys_get_temp_dir().'/mp-job-approval-'.bin2hex(random_bytes(8));
mkdir($approvalDir, 0700);
register_shutdown_function(static function () use ($approvalDir): void {
    foreach (['automation_approval.php','bootstrap.php'] as $name) unlink($approvalDir.'/'.$name);
    rmdir($approvalDir);
});
file_put_contents($approvalDir.'/bootstrap.php', '<?php');
copy(__DIR__.'/../../lib/automation_approval.php', $approvalDir.'/automation_approval.php');
require_once $approvalDir.'/automation_approval.php';
