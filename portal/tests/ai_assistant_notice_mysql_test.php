<?php
/** Run the same two-tenant notice delivery, audit and deduplication cases using native MySQL prepares. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST');
if (PHP_SAPI !== 'cli' || !in_array($host, ['127.0.0.1', 'localhost'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/', (string)getenv('MILEPOST_TEST_DB_NAME'))
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "Assistant notice tests require an explicitly enabled disposable loopback MySQL database.\n");
    exit(2);
}
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$connect = static fn(): PDO => new PDO("mysql:host=$host;port=$port;charset=utf8mb4", getenv('MILEPOST_TEST_DB_USER'),
    getenv('MILEPOST_TEST_DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$noticePdo = $connect();
$schema = 'milepost_notice_test_' . bin2hex(random_bytes(6));
$noticePdo->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
try {
    $noticePdo->exec("USE `$schema`");
    $noticePdo->exec("SET time_zone = '+00:00'");
    $noticeReader = $connect();
    $noticeReader->exec("USE `$schema`");
    require __DIR__ . '/ai_assistant_notice_test.php';
} finally {
    $noticePdo->exec("DROP DATABASE `$schema`");
}
