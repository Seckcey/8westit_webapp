<?php
/** The plain-SQL loader splits files the way the mysql client does. No database needed. */
declare(strict_types=1);
require __DIR__ . '/sql_file.php';

$pass = 0;
function sql_file_check(bool $ok, string $name): void
{
    global $pass;
    if (!$ok) throw new RuntimeException('FAIL ' . $name);
    $pass++;
    echo "PASS $name\n";
}
function sql_file_refused(string $sql): bool
{
    try {
        mp_test_sql_statements($sql);
        return false;
    } catch (RuntimeException) {
        return true;
    }
}

$sql = <<<'SQL'
-- leading comment; with a semicolon
SET NAMES utf8mb4;
/* block comment; also with one */
INSERT INTO t VALUES ('a;b', "c;d", `e;f`, 'it''s', 'back\'slash;');
SELECT 1 --not-a-comment
;
# hash comment;
DELIMITER $$
CREATE TRIGGER t_guard BEFORE INSERT ON t FOR EACH ROW
BEGIN
  IF NEW.x < 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no; negatives'; END IF;
END$$
DELIMITER ;
/*!40101 SET @x = 1 */;
-- trailing comment only
SQL;
$statements = mp_test_sql_statements($sql);
sql_file_check(count($statements) === 5, 'five statements, comment-only pieces dropped');
sql_file_check($statements[0] === "-- leading comment; with a semicolon\nSET NAMES utf8mb4", 'line comments do not split');
sql_file_check(str_ends_with($statements[1], "'back\\'slash;')"), 'quotes, backticks, doubled and escaped quotes do not split');
sql_file_check($statements[2] === "SELECT 1 --not-a-comment", 'double dash without a space is not a comment');
sql_file_check(str_starts_with($statements[3], 'CREATE TRIGGER t_guard') && str_ends_with($statements[3], 'END IF;' . "\nEND"),
    'DELIMITER keeps a trigger body in one statement');
sql_file_check($statements[4] === "/*!40101 SET @x = 1 */", 'a versioned comment is kept as SQL');
sql_file_check(mp_test_sql_statements("SELECT 1;\r\nSELECT 2;\r\n") === ['SELECT 1', 'SELECT 2'], 'CRLF files split the same way');
sql_file_check(sql_file_refused('SELECT 1'), 'an unterminated statement is refused');
sql_file_check(sql_file_refused("SELECT 1\nDELIMITER $$\n"), 'changing the delimiter with SQL still open is refused');
sql_file_check(sql_file_refused("SELECT 'open;\n"), 'an unterminated quote is refused');
sql_file_check(sql_file_refused("/* open;\n"), 'an unterminated comment is refused');
foreach (array_merge([__DIR__ . '/../db/schema.sql'], glob(__DIR__ . '/../db/migrations/*.sql') ?: []) as $file) {
    $count = count(mp_test_sql_statements((string)file_get_contents($file)));
    if ($count < 1) throw new RuntimeException('FAIL no statements in ' . basename($file));
}
sql_file_check(true, 'every shipped SQL file parses without an open quote, comment or statement');
echo "$pass SQL loader checks passed\n";
