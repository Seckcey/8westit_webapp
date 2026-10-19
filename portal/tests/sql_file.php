<?php
/**
 * Plain-SQL loader for the database tests.
 *
 * Production applies a database change with `bash deploy/deploy.sh --migrate <file.sql>`, which hands
 * the whole file to the mysql client. These helpers run a file the same way, DELIMITER blocks
 * included, so a test builds its tables from the exact SQL that ships rather than from a second copy.
 */
declare(strict_types=1);

/**
 * Split SQL into statements the way the mysql client does: quotes, backticks and comments are
 * respected, a `DELIMITER` line changes the terminator, and a statement made only of comments is
 * dropped.
 *
 * @return list<string>
 */
function mp_test_sql_statements(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $length = strlen($sql);
    $delimiter = ';';
    $statements = [];
    $start = 0;
    $i = 0;
    $lineStart = true;
    while ($i < $length) {
        if ($lineStart && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*(?:\n|$)/i', $sql, $match, 0, $i) === 1) {
            if (mp_test_sql_has_code(substr($sql, $start, $i - $start))) {
                throw new RuntimeException('DELIMITER changed while a statement was still open');
            }
            $delimiter = $match[1];
            $i += strlen($match[0]);
            $start = $i;
            continue;
        }
        $char = $sql[$i];
        if ($char === "\n") {
            $lineStart = true;
            $i++;
            continue;
        }
        $lineStart = false;
        $skip = mp_test_sql_skip_quote_or_comment($sql, $i);
        if ($skip !== $i) {
            $i = $skip;
            continue;
        }
        if (substr($sql, $i, strlen($delimiter)) === $delimiter) {
            $statement = trim(substr($sql, $start, $i - $start));
            if (mp_test_sql_has_code($statement)) $statements[] = $statement;
            $i += strlen($delimiter);
            $start = $i;
            continue;
        }
        $i++;
    }
    if (mp_test_sql_has_code(substr($sql, $start))) throw new RuntimeException('Unterminated SQL statement');
    return $statements;
}

/** Offset just past a quoted value or comment that starts at $i, or $i itself when none does. */
function mp_test_sql_skip_quote_or_comment(string $sql, int $i): int
{
    $length = strlen($sql);
    $char = $sql[$i];
    $next = $sql[$i + 1] ?? '';
    if ($char === "'" || $char === '"' || $char === '`') {
        for ($j = $i + 1; $j < $length; $j++) {
            if ($sql[$j] === '\\' && $char !== '`') {
                $j++;
                continue;
            }
            if ($sql[$j] !== $char) continue;
            if (($sql[$j + 1] ?? '') === $char) {
                $j++;
                continue;
            }
            return $j + 1;
        }
        throw new RuntimeException('Unterminated quoted value in SQL');
    }
    if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
        $end = strpos($sql, "\n", $i);
        return $end === false ? $length : $end;
    }
    if ($char === '/' && $next === '*') {
        $end = strpos($sql, '*/', $i + 2);
        if ($end === false) throw new RuntimeException('Unterminated SQL comment');
        return $end + 2;
    }
    return $i;
}

/** True when the text holds anything besides whitespace and comments. A versioned comment counts as SQL. */
function mp_test_sql_has_code(string $sql): bool
{
    $length = strlen($sql);
    for ($i = 0; $i < $length;) {
        if (ctype_space($sql[$i])) {
            $i++;
            continue;
        }
        if ($sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*' && ($sql[$i + 2] ?? '') === '!') return true;
        $skip = mp_test_sql_skip_quote_or_comment($sql, $i);
        if ($skip === $i || in_array($sql[$i], ["'", '"', '`'], true)) return true;
        $i = $skip;
    }
    return false;
}

/** Run every statement in $sql, in order, and stop at the first error. */
function mp_test_execute_sql(PDO $pdo, string $sql): void
{
    foreach (mp_test_sql_statements($sql) as $statement) {
        $code = ltrim((string)preg_replace('/\A(?:\s+|--[^\n]*(?:\n|\z)|#[^\n]*(?:\n|\z)|\/\*(?!!)[\s\S]*?\*\/)+/', '', $statement));
        if (preg_match('/\A(?:SELECT|SHOW|WITH|CALL|VALUES|TABLE|DESCRIBE|DESC|EXPLAIN)\b/i', $code) === 1) {
            $result = $pdo->query($statement);
            if ($result === false) throw new RuntimeException('SQL statement failed: ' . json_encode($pdo->errorInfo()));
            do {
                if ($result->columnCount() > 0) $result->fetchAll();
            } while ($result->nextRowset());
            $result->closeCursor();
        } elseif ($pdo->exec($statement) === false) {
            throw new RuntimeException('SQL statement failed: ' . json_encode($pdo->errorInfo()));
        }
    }
}

/** Run one .sql file the way `deploy.sh --migrate` applies it. */
function mp_test_execute_sql_file(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if (!is_string($sql)) throw new RuntimeException('Cannot read ' . $path);
    mp_test_execute_sql($pdo, $sql);
}

/** Absolute path of a file in portal/db/migrations. */
function mp_test_migration(string $name): string
{
    $path = __DIR__ . '/../db/migrations/' . $name;
    if (!is_file($path)) throw new RuntimeException('No such migration: ' . $name);
    return $path;
}
