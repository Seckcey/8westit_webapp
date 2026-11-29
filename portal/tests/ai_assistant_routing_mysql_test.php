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
$routingMigration = mp_test_migration('2026-11-29_assistant_approval_routing.sql');
foreach (['fresh', 'upgrade'] as $path) {
    $schema = $prefix . '_' . $path;
    $routingPdo->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    try {
        $routingPdo->exec("USE $schema");
        mp_test_execute_sql_file($routingPdo, __DIR__ . '/../db/schema.sql');
        mp_test_execute_sql_file($routingPdo, mp_test_migration('2026-07-15_phase4a4_automation_approval_decisions.sql'));
        mp_test_execute_sql_file($routingPdo, mp_test_migration('2026-07-27_phase4a8_assistant_approval.sql'));
        // The tenant column, index and FK from the Phase 7 T-2 migration complete the current parent.
        $routingPdo->exec('ALTER TABLE automation_approval_decisions
            ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id,
            ADD KEY idx_automation_approval_decisions_tenant (tenant_id),
            ADD CONSTRAINT fk_automation_approval_decisions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT');
        if ($path === 'upgrade') {
            $routingPdo->exec('ALTER TABLE audit_log ADD COLUMN tenant_id INT UNSIGNED NULL DEFAULT NULL AFTER id,
                ADD KEY idx_audit_tenant_created (tenant_id, created_at)');
            $routingPdo->exec("INSERT INTO tenants (id,slug,name,status) VALUES
                (21,'routing-a','Routing A','active'),(22,'routing-b','Routing B','active')");
            $routingPdo->exec("INSERT INTO automation_approval_decisions (tenant_id,subject_type,subject_id,fingerprint,decision)
                VALUES (22,'assistant',1,REPEAT('a',64),'approved')");
        }
        mp_test_execute_sql_file($routingPdo, $routingMigration);
        if ($path === 'fresh') {
            $ddl = $routingPdo->query('SHOW CREATE TABLE assistant_approval_routing')->fetch(PDO::FETCH_NUM)[1];
            mp_test_execute_sql_file($routingPdo, $routingMigration);
            if ($routingPdo->query('SHOW CREATE TABLE assistant_approval_routing')->fetch(PDO::FETCH_NUM)[1] !== $ddl
                || !str_contains($ddl, 'fk_assistant_approval_routing_decision_id') || !str_contains($ddl, 'fk_assistant_approval_routing_tenant_id')) {
                throw new RuntimeException('Fresh Assistant routing foreign keys or migration replay failed.');
            }
            $reserved = $routingPdo->query("SELECT WORD FROM information_schema.KEYWORDS WHERE RESERVED=1 AND WORD IN
                ('ASSISTANT_APPROVAL_ROUTING','DECISION_ID','TENANT_ID','ROUTING_JSON','CREATED_AT',
                 'IDX_ASSISTANT_APPROVAL_ROUTING_TENANT_ID','FK_ASSISTANT_APPROVAL_ROUTING_DECISION_ID','FK_ASSISTANT_APPROVAL_ROUTING_TENANT_ID')");
            if ($reserved->fetchColumn() !== false) throw new RuntimeException('Reserved Assistant routing identifier.');
        } else {
            $historical = $routingPdo->query("SELECT d.decision, r.decision_id FROM automation_approval_decisions d
                LEFT JOIN assistant_approval_routing r ON r.decision_id=d.id AND r.tenant_id=d.tenant_id
                WHERE d.tenant_id=22 AND d.subject_type='assistant' AND d.subject_id=1")->fetch(PDO::FETCH_ASSOC);
            if (($historical['decision'] ?? null) !== 'approved' || $historical['decision_id'] !== null) {
                throw new RuntimeException('Routing migration must preserve the existing approval without backfilling it.');
            }
            require __DIR__ . '/ai_assistant_routing_test.php';
            if ($routingPdo->query('SHOW CREATE TABLE assistant_approval_routing')->fetch(PDO::FETCH_NUM)[1] !== $ddl) {
                throw new RuntimeException('Upgraded routing table differs from the fresh schema.');
            }
        }
    } finally {
        $routingPdo->exec("DROP DATABASE $schema");
    }
}
