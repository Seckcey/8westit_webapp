<?php
/**
 * LAN sender, enrollment-key and target-node reads stay inside one tenant (MySQL).
 *
 *   MILEPOST_TEST_DB_HOST=… MILEPOST_TEST_DB_USER=… MILEPOST_TEST_DB_PASS=… \
 *   MILEPOST_TEST_DB_NAME=milepost_…test… MILEPOST_TEST_DB_ALLOW_DROP=YES php portal/tests/lan_tenant_scope_mysql_test.php
 *
 * Two tenants each have a CLIENT-LESS agent on the same /24. Before the fix, `client_id <=> NULL`
 * matched both, so one MSP's wake packet or network install could be sent by another MSP's computer,
 * and the deploy page read enrollment keys and nodes with no tenant filter. Runs on a uniquely named
 * synthetic database that is dropped at exit; it copies the real libraries into a private temp tree.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$host = (string)getenv('MILEPOST_TEST_DB_HOST'); $user = (string)getenv('MILEPOST_TEST_DB_USER');
$pass = (string)getenv('MILEPOST_TEST_DB_PASS'); $base = (string)getenv('MILEPOST_TEST_DB_NAME');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
if (!$host || !$user || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', $base) !== 1) {
    fwrite(STDERR, "REFUSING: needs a milepost_*test* database name and MILEPOST_TEST_DB_ALLOW_DROP=YES\n");
    exit(2);
}
$schema = $base . '_lanscope_' . bin2hex(random_bytes(3));
if (strlen($schema) > 64) exit(2);

/* Private copy of the libraries (lan.php loads bootstrap.php, which reads config at include time). */
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false) exit(2);
$PREFIX = 'mp-lanscope-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $PREFIX . bin2hex(random_bytes(9));
register_shutdown_function(static function () use ($root, $tmpParent, $PREFIX): void {
    $real = realpath($root);
    if ($real === false || strpos(str_replace('\\', '/', $real), str_replace('\\', '/', $tmpParent) . '/') !== 0
        || strncmp(basename($real), $PREFIX, strlen($PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p) {
        if ($p->isDir() && !is_link($p->getPathname())) @rmdir($p->getPathname());
        else @unlink($p->getPathname());
    }
    @rmdir($real);
});
if (!@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) exit(2);
$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'capabilities.php', 'lan.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) exit(2);
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
}
require_once $root . '/portal/lib/tenancy.php';
require_once $root . '/portal/lib/lan.php';

/** Every computer in this fixture is online (render.php's real check is not under test here). */
function agent_is_online(array $a): bool { return true; }

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false];
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $options);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
register_shutdown_function(static function () use ($admin, $schema): void {
    if (preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*_lanscope_[a-f0-9]{6}\z/D', $schema) !== 1) return;
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
});
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4", $user, $pass, $options);

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; } else { $FAIL++; echo "FAIL  $name\n"; }
}

$pdo->exec("CREATE TABLE tenants (id INT PRIMARY KEY, slug VARCHAR(64) NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE clients (id INT PRIMARY KEY, tenant_id INT NOT NULL, name VARCHAR(128) NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE agents (id INT PRIMARY KEY, tenant_id INT NOT NULL, client_id INT NULL,
    hostname VARCHAR(128) NOT NULL, os_name VARCHAR(128) NOT NULL DEFAULT 'Windows 11 Pro',
    capabilities_json TEXT NULL, last_seen_at DATETIME NULL, heartbeat_secs INT NOT NULL DEFAULT 60,
    local_ip VARCHAR(45) NOT NULL DEFAULT '', is_archived TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE lan_nodes (id INT PRIMARY KEY, client_id INT NULL, agent_id INT NOT NULL,
    ip VARCHAR(45) NOT NULL, mac VARCHAR(17) NOT NULL DEFAULT '', os_guess VARCHAR(16) NOT NULL DEFAULT '',
    is_online TINYINT NOT NULL DEFAULT 1, matched_agent_id INT NULL, last_seen_at DATETIME NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE enrollment_keys (id INT PRIMARY KEY, client_id INT NULL, label VARCHAR(128) NOT NULL DEFAULT '',
    key_value CHAR(64) NOT NULL, is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB");

$caps = '["powershell_jobs","lan_scan"]';
$pdo->exec("INSERT INTO tenants VALUES (1,'alpha'),(2,'bravo')");
$pdo->exec("INSERT INTO clients VALUES (11,1,'Alpha client'),(12,1,'Alpha second client'),(21,2,'Bravo client')");
// The case under test: tenant 2's client-less computer is returned FIRST on the same /24.
$pdo->prepare("INSERT INTO agents (id,tenant_id,client_id,hostname,capabilities_json,last_seen_at,local_ip) VALUES
    (1,2,NULL,'bravo-loose',?,UTC_TIMESTAMP(),'192.168.1.20'),
    (2,1,NULL,'alpha-loose',?,UTC_TIMESTAMP(),'192.168.1.10'),
    (3,1,11,'alpha-client',?,UTC_TIMESTAMP(),'192.168.1.11'),
    (4,2,21,'bravo-client',?,UTC_TIMESTAMP(),'192.168.1.21')")->execute([$caps, $caps, $caps, $caps]);
$pdo->exec("INSERT INTO lan_nodes (id,client_id,agent_id,ip,os_guess,is_online,mac) VALUES
    (1,11,3,'192.168.1.50','windows',1,'aa:aa:aa:aa:aa:01'),
    (2,21,4,'192.168.1.60','windows',1,'bb:bb:bb:bb:bb:01'),
    (3,12,3,'192.168.1.70','windows',1,'aa:aa:aa:aa:aa:02'),
    (4,NULL,2,'192.168.1.80','windows',1,'aa:aa:aa:aa:aa:03'),
    (5,NULL,1,'192.168.1.90','windows',1,'bb:bb:bb:bb:bb:03')");
$key = static fn(string $c): string => str_repeat($c, 64);
$pdo->prepare("INSERT INTO enrollment_keys (id,client_id,label,key_value) VALUES
    (1,11,'alpha',?),(2,21,'bravo',?),(3,NULL,'loose',?)")->execute([$key('a'), $key('b'), $key('c')]);

echo "lan tenant scope: sender, enrollment key and target node\n";

/* Sender */
t('tenant 1 client-less sender is its own computer, never tenant 2\'s',
    (lan_wol_sender_for($pdo, null, '192.168.1.99', 1)['id'] ?? null) === 2);
t('tenant 2 client-less sender is its own computer, never tenant 1\'s',
    (lan_wol_sender_for($pdo, null, '192.168.1.99', 2)['id'] ?? null) === 1);
t('a client sender stays within its client and tenant', (lan_wol_sender_for($pdo, 11, '192.168.1.99', 1)['id'] ?? null) === 3);
t('another tenant\'s client id finds no sender', lan_wol_sender_for($pdo, 21, '192.168.1.99', 1) === null);
$pdo->exec("UPDATE agents SET is_archived = 1 WHERE id = 2");
t('with its own computer gone, tenant 1 gets NO sender rather than tenant 2\'s',
    lan_wol_sender_for($pdo, null, '192.168.1.99', 1) === null);
$pdo->exec("UPDATE agents SET is_archived = 0 WHERE id = 2");

/* Enrollment key (deployment) */
t('own client\'s key is found', (int)(lan_deploy_deployment_row($pdo, 1, 11, 1)['id'] ?? 0) === 1);
t('another tenant\'s key is never found, even naming its client', lan_deploy_deployment_row($pdo, 2, 21, 1) === null);
t('another tenant\'s key is never found under an own client', lan_deploy_deployment_row($pdo, 2, 11, 1) === null);
t('a client-less key is never usable',
    lan_deploy_deployment_row($pdo, 3, 11, 1) === null && lan_deploy_deployment_row($pdo, 3, 0, 1) === null);
t('own key named under a different own client is refused', lan_deploy_deployment_row($pdo, 1, 12, 1) === null);

/* Target node */
t('own client\'s node is a target', (lan_deploy_target_node($pdo, 1, 11, 1)['ip'] ?? null) === '192.168.1.50');
t('another client\'s node of the same tenant is not a target', lan_deploy_target_node($pdo, 3, 11, 1) === null);
t('another tenant\'s node is never a target',
    lan_deploy_target_node($pdo, 2, 21, 1) === null && lan_deploy_target_node($pdo, 2, 11, 1) === null);
t('a client-less node is never a target', lan_deploy_target_node($pdo, 4, 0, 1) === null);

/* Nodes for a client-less agent (device page wake) */
$ids = static fn(array $rows): array => array_map(static fn(array $r): int => (int)$r['id'], $rows);
t('client-less node list holds only this tenant\'s nodes', $ids(lan_nodes_for_client($pdo, null, 1)) === [4]);
t('and the other tenant sees only its own', $ids(lan_nodes_for_client($pdo, null, 2)) === [5]);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
