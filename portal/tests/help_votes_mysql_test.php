<?php
/** MySQL 8 only. Exercise the shipped migration, tenancy helpers and HTTP action on a disposable schema. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/sql_file.php';
require_once __DIR__.'/help_route_fixture.php';

$host = (string)getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (getenv('CI') !== 'true' || !in_array($host, ['127.0.0.1', 'localhost'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/', $base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "Help vote tests require the disposable CI MySQL database.\n");
    exit(2);
}
$schema = 'milepost_help_test_'.bin2hex(random_bytes(6));
$dir = sys_get_temp_dir().'/'.$schema;
$dsn = 'mysql:host='.$host.';port='.(int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';charset=utf8mb4';
$user = (string)getenv('MILEPOST_TEST_DB_USER');
$pass = (string)getenv('MILEPOST_TEST_DB_PASS');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO($dsn, $user, $pass, $options);
$checks = 0;
function vote_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    $checks++;
}

$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
try {
    mkdir($dir);
    $dbCode = 'const HELP_TEST_DSN = '.var_export($dsn.';dbname='.$schema, true).";\n".<<<'PHP'
function db(): PDO {
    static $pdo;
    return $pdo ??= new PDO(HELP_TEST_DSN, getenv('MILEPOST_TEST_DB_USER'), getenv('MILEPOST_TEST_DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
PHP;
    help_fixture_install($dir, __DIR__.'/../resources/help', $dbCode);
    require_once $dir.'/lib/help_votes.php';
    $pdo = db();
    $beforeMigration = new PDO(HELP_TEST_DSN, $user, $pass, $options);
    vote_check(!tenant_scope(1, fn() => mp_help_votes_ready($beforeMigration)), 'absent table before migration');
    // Use the actual parent table definitions. The users tenant column was added by the T2 migration.
    foreach (mp_test_sql_statements(file_get_contents(__DIR__.'/../db/schema.sql')) as $statement) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS (users|tenants) \(/mi', $statement)) $pdo->exec($statement);
    }
    $pdo->exec('ALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id');
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-11-26_help_article_votes.sql'));
    vote_check(!tenant_scope(1, fn() => mp_help_votes_ready($beforeMigration))
        && tenant_scope(1, fn() => mp_help_votes_ready($pdo)), 'table readiness is cached per connection for the request');
    $fks = $pdo->query("SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='help_article_votes' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
    vote_check($fks === ['fk_help_article_votes_tenant_id' => 'RESTRICT', 'fk_help_article_votes_user_id' => 'CASCADE'], 'both named delete rules');
    $columns = $pdo->query("SELECT k.COLUMN_NAME, c.COLUMN_TYPE, p.COLUMN_TYPE AS parent_type, p.TABLE_NAME AS parent_table
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=k.TABLE_SCHEMA AND c.TABLE_NAME=k.TABLE_NAME AND c.COLUMN_NAME=k.COLUMN_NAME
        JOIN information_schema.COLUMNS p ON p.TABLE_SCHEMA=k.REFERENCED_TABLE_SCHEMA AND p.TABLE_NAME=k.REFERENCED_TABLE_NAME
            AND p.COLUMN_NAME=k.REFERENCED_COLUMN_NAME
        WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME='help_article_votes' AND k.REFERENCED_COLUMN_NAME='id'
        ORDER BY k.COLUMN_NAME")->fetchAll();
    vote_check(array_column($columns, 'parent_table', 'COLUMN_NAME') === ['tenant_id' => 'tenants', 'user_id' => 'users']
        && array_column($columns, 'COLUMN_TYPE') === array_column($columns, 'parent_type'), 'both FK types match their actual parent IDs');
    vote_check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.KEYWORDS WHERE `RESERVED`=1
        AND WORD IN ('HELP_ARTICLE_VOTES','TENANT_ID','USER_ID','ARTICLE_ID','HELPFUL','CREATED_AT','UPDATED_AT','EXPIRES_AT',
            'IX_HELP_ARTICLE_VOTES_EXPIRY','FK_HELP_ARTICLE_VOTES_TENANT_ID','FK_HELP_ARTICLE_VOTES_USER_ID')")->fetchColumn() === 0,
        'all new identifiers are unreserved on this MySQL version');
    $pdo->exec("INSERT INTO tenants (id,slug,name) VALUES (1,'a','Team A'),(2,'b','Team B')");
    $pdo->exec("INSERT INTO users (id,tenant_id,username,password_hash,role) VALUES
        (11,1,'a1','','tech'),(12,1,'a2','','admin'),(13,1,'moving','','tech'),(21,2,'b1','','tech')");

    $row = $pdo->prepare('SELECT tenant_id, user_id, article_id, helpful, created_at, updated_at, expires_at,
        TIMESTAMPDIFF(SECOND, updated_at, expires_at) AS lifetime FROM help_article_votes WHERE user_id=? AND article_id=?');
    $stored = static function (int $id, string $article) use ($row): array|false {
        $row->execute([$id, $article]);
        return $row->fetch();
    };
    $pdo->exec("SET timestamp=UNIX_TIMESTAMP('2026-01-01 12:00:00')");
    mp_help_vote_set($pdo, 1, 11, 'guide', true);
    $first = $stored(11, 'guide');
    vote_check(mp_help_votes_for($pdo, 1, 11) === ['guide' => true] && $first['created_at'] === $first['updated_at']
        && (int)$first['lifetime'] === 400 * 86400, 'first vote and exact 400-day expiry');
    $pdo->exec("SET timestamp=UNIX_TIMESTAMP('2026-01-03 12:00:00')");
    mp_help_vote_set($pdo, 1, 11, 'guide', false);
    mp_help_vote_set($pdo, 1, 11, 'guide', false);
    $updated = $stored(11, 'guide');
    vote_check(mp_help_votes_for($pdo, 1, 11) === ['guide' => false] && $updated['created_at'] === $first['created_at']
        && $updated['updated_at'] === '2026-01-03 12:00:00' && $updated['expires_at'] > $first['expires_at']
        && (int)$updated['lifetime'] === 400 * 86400, 'change and same-second retry share one row and renew expiry');
    mp_help_vote_set($pdo, 1, 12, 'guide', true);
    mp_help_vote_set($pdo, 2, 21, 'guide', true);
    vote_check(mp_help_votes_for($pdo, 2, 11) === [] && mp_help_votes_for($pdo, 2, 21) === ['guide' => true]
        && mp_help_votes_for($pdo, 1, 12) === ['guide' => true], 'same article has independent personal and tenant votes');

    $foreignSave = static function (int $userId, string $article) use ($pdo): void {
        try {
            mp_help_vote_set($pdo, 2, $userId, $article, true);
            throw new LogicException('Acknowledged a foreign vote');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Vote could not be saved.') throw $error;
        }
    };
    $foreignSave(11, 'guide');
    $foreignSave(11, 'new-guide');
    mp_help_vote_set($pdo, 2, 11, 'guide', null);
    vote_check($stored(11, 'guide') === $updated && $stored(11, 'new-guide') === false,
        'a foreign user ID cannot insert, refresh, change or clear the owner’s row');
    mp_help_vote_set($pdo, 1, 13, 'old-team', false);
    $priorTeam = $stored(13, 'old-team');
    $pdo->exec('UPDATE users SET tenant_id=2 WHERE id=13');
    $foreignSave(13, 'old-team');
    mp_help_vote_set($pdo, 2, 13, 'old-team', null);
    vote_check(mp_help_votes_for($pdo, 2, 13) === [] && $stored(13, 'old-team') === $priorTeam,
        'a reassigned user cannot overwrite the old tenant through the global primary key');
    mp_help_vote_set($pdo, 1, 11, 'guide', null);
    mp_help_vote_set($pdo, 1, 11, 'guide', null);
    vote_check($stored(11, 'guide') === false && (bool)$stored(12, 'guide')['helpful'] && (bool)$stored(21, 'guide')['helpful'],
        'clearing twice affects only the current person');

    foreach (['expired-1', 'expired-2', 'live'] as $article) mp_help_vote_set($pdo, 1, 11, $article, true);
    mp_help_vote_set($pdo, 2, 21, 'expired-b', false);
    $pdo->exec("UPDATE help_article_votes SET expires_at=UTC_TIMESTAMP() WHERE article_id LIKE 'expired-%'");
    vote_check(mp_help_votes_for($pdo, 1, 11) === ['live' => true] && mp_help_votes_for($pdo, 2, 21) === ['guide' => true],
        'expired votes disappear from reads before a purge');
    vote_check(mp_help_votes_purge($pdo, 1, 1) === 1 && mp_help_votes_purge($pdo, 1) === 1 && mp_help_votes_purge($pdo, 1) === 0
        && $stored(11, 'live') !== false && $stored(21, 'expired-b') !== false, 'purging respects the limit, expiry and tenant');
    mp_help_vote_set($pdo, 1, 11, 'second-live', false);
    $pdo->exec('DELETE FROM users WHERE id=11');
    vote_check(mp_help_votes_for($pdo, 1, 11) === [] && $stored(11, 'second-live') === false
        && $stored(11, 'live') === false && $stored(12, 'guide') !== false && $stored(21, 'guide') !== false,
        'deleting a person cascades to all and only their votes');
    $pdo->exec('SET timestamp=0');

    $submit = static function (string $article, string $helpful) use ($dir): array {
        $raw = http_build_query(['csrf' => 'test-session-token', 'article' => $article, 'helpful' => $helpful]);
        [$status, $body, $log] = help_fixture_request($dir, 'api/help_vote.php', ['role' => 'admin', 'userId' => 12], $raw);
        return [$status, json_decode($body, true, 16, JSON_THROW_ON_ERROR), $log];
    };
    vote_check($submit('absent-from-catalog', '1') === [404, ['ok' => false, 'error' => 'not_found'], '']
        && $stored(12, 'absent-from-catalog') === false, 'actual endpoint rejects an article outside the signed-in help set');
    $pdo->exec("UPDATE help_article_votes SET expires_at=UTC_TIMESTAMP() WHERE user_id=12 AND article_id='guide'");
    $article = 'id-passkey-add';
    $pdo->exec("UPDATE users SET role='tech' WHERE id=12");
    vote_check($submit($article, '1') === [403, ['ok' => false, 'error' => 'forbidden'], ''] && $stored(12, $article) === false
        && $stored(12, 'guide') !== false, 'a role change before the write refuses both the vote and purge');
    $pdo->exec("UPDATE users SET role='admin' WHERE id=12");
    foreach (['1', '0', ''] as $wire) {
        $value = $wire === '' ? null : $wire === '1';
        vote_check($submit($article, $wire) === [200, ['ok' => true, 'article' => $article, 'helpful' => $value], '']
            && (mp_help_votes_for($pdo, 1, 12)[$article] ?? null) === $value && ($stored(12, $article) === false) === ($value === null),
            'actual endpoint persists and returns the requested state');
    }
    vote_check($stored(12, 'guide') === false && $stored(21, 'expired-b') !== false,
        'successful votes purge only expired rows belonging to the voting tenant');

    mp_help_vote_set($pdo, 1, 12, 'purge-failure', true);
    $pdo->exec("UPDATE help_article_votes SET expires_at=UTC_TIMESTAMP() WHERE user_id=12 AND article_id='purge-failure'");
    $pdo->exec("CREATE TRIGGER fail_help_purge BEFORE DELETE ON help_article_votes FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic purge failure'");
    vote_check($submit($article, '1') === [503, ['ok' => false, 'error' => 'feedback_unavailable'], '[mp-help-vote] request_failed type=PDOException']
        && $stored(12, $article) === false && $stored(12, 'purge-failure') !== false,
        'a failed purge rolls back the vote and returns a private, retryable failure');
} finally {
    help_fixture_cleanup($dir);
    if (is_dir($dir)) rmdir($dir);
    $admin->exec("DROP DATABASE `$schema`");
}
echo "$checks Help vote MySQL checks passed\n";
