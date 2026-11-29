<?php
/** Fresh schema, idempotent upgrade and the same signed-ID approval/transaction tests with native MySQL prepares. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST');
if (PHP_SAPI !== 'cli' || !in_array($host, ['127.0.0.1', 'localhost'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/', (string)getenv('MILEPOST_TEST_DB_NAME'))
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "Assistant routing tests require an explicitly enabled disposable loopback MySQL database.\n");
    exit(2);
}
require_once __DIR__ . '/sql_file.php';
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$routingPdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", getenv('MILEPOST_TEST_DB_USER'),
    getenv('MILEPOST_TEST_DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$routingPdo->exec("SET time_zone = '+00:00'");
$prefix = 'milepost_routing_test_' . bin2hex(random_bytes(6));
foreach (['fresh', 'upgrade'] as $path) {
    $schema = $prefix . '_' . $path;
    $routingPdo->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    try {
        $routingPdo->exec("USE $schema");
        if ($path === 'fresh') {
            mp_test_execute_sql_file($routingPdo, __DIR__ . '/../db/schema.sql');
            $ddl = $routingPdo->query('SHOW CREATE TABLE assistant_approval_routing')->fetch(PDO::FETCH_NUM)[1];
            mp_test_execute_sql_file($routingPdo, __DIR__ . '/../db/migrations/2026-11-29_assistant_approval_routing.sql');
            if ($routingPdo->query('SHOW CREATE TABLE assistant_approval_routing')->fetch(PDO::FETCH_NUM)[1] !== $ddl
                || !str_contains($ddl, 'fk_assistant_approval_routing_decision_id') || !str_contains($ddl, 'fk_assistant_approval_routing_tenant_id')) {
                throw new RuntimeException('Fresh Assistant routing foreign keys or migration replay failed.');
            }
            $reserved = $routingPdo->query("SELECT WORD FROM information_schema.KEYWORDS WHERE RESERVED=1 AND WORD IN
                ('ASSISTANT_APPROVAL_ROUTING','DECISION_ID','TENANT_ID','ROUTING_JSON','CREATED_AT',
                 'IDX_ASSISTANT_APPROVAL_ROUTING_TENANT_ID','FK_ASSISTANT_APPROVAL_ROUTING_DECISION_ID','FK_ASSISTANT_APPROVAL_ROUTING_TENANT_ID')");
            if ($reserved->fetchColumn() !== false) throw new RuntimeException('Reserved Assistant routing identifier.');
        } else {
            require __DIR__ . '/ai_assistant_routing_test.php';
            if ($routingPdo->query('SHOW CREATE TABLE assistant_approval_routing')->fetch(PDO::FETCH_NUM)[1] !== $ddl) {
                throw new RuntimeException('Upgraded routing table differs from the fresh schema.');
            }
        }
    } finally {
        $routingPdo->exec("DROP DATABASE $schema");
    }
}
