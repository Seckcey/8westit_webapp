<?php
/** Test tooling only: PHP tokens, never eval, and a statement-level reviewed manifest. */
declare(strict_types=1);

function sr_scan_tokens(string $source): array
{
    $out = []; $line = 1; $raw = token_get_all($source);
    for ($i = 0; $i < count($raw); $i++) {
        $token = $raw[$i];
        $text = is_array($token) ? $token[1] : $token;
        $kind = is_array($token) ? $token[0] : 0;
        // Treat a complete string as one token. In particular a heredoc ends at
        // T_END_HEREDOC, never at the next double quote in unrelated PHP code.
        if ($kind === T_START_HEREDOC || ($kind === 0 && $text === '"')) {
            $heredoc = $kind === T_START_HEREDOC;
            $nowdoc = $heredoc && preg_match('/<<<\s*\'/', $text) === 1;
            $decoded = ''; $closed = false;
            while (isset($raw[++$i])) {
                $part = $raw[$i];
                $partText = is_array($part) ? $part[1] : $part;
                $partKind = is_array($part) ? $part[0] : 0;
                $text .= $partText;
                if (($heredoc && $partKind === T_END_HEREDOC) || (!$heredoc && $part === '"')) {
                    $closed = true; break;
                }
                $decoded .= $partKind === T_ENCAPSED_AND_WHITESPACE
                    ? ($nowdoc ? $partText : sr_scan_literal('"' . $partText . '"'))
                    : '{{' . $partText . '}}';
            }
            if (!$closed) throw new RuntimeException('Unterminated PHP string while scanning');
            $out[] = ['kind' => T_CONSTANT_ENCAPSED_STRING, 'text' => $text, 'line' => $line, 'decoded' => $decoded];
            $line += substr_count($text, "\n");
            continue;
        }
        if (!in_array($kind, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
            $out[] = ['kind' => $kind, 'text' => $text, 'line' => $line];
        }
        $line += substr_count($text, "\n");
    }
    return $out;
}

function sr_scan_literal(string $literal): string
{
    $quote = $literal[0]; $body = substr($literal, 1, -1);
    return $quote === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $body) : stripcslashes($body);
}

function sr_scan_normalize(string $sql): string
{
    return strtolower(trim((string)preg_replace('/\s+/', ' ', str_replace("\r", '', $sql))));
}

/** Decode concatenations while retaining unresolved values as explicit holes. */
function sr_scan_expression(array $tokens): string
{
    $sql = '';
    foreach ($tokens as $token) {
        if ($token['kind'] === T_CONSTANT_ENCAPSED_STRING) $sql .= $token['decoded'] ?? sr_scan_literal($token['text']);
        elseif (in_array($token['text'], ['.', '"', '(', ')'], true)) continue;
        else $sql .= '{{' . $token['text'] . '}}';
    }
    return $sql;
}

/** Parenthesis/bracket/brace match. Used for calls, function scopes and route branches. */
function sr_scan_close(array $tokens, int $start): int
{
    $pairs = ['(' => ')', '[' => ']', '{' => '}']; $stack = [];
    for ($i = $start; $i < count($tokens); $i++) {
        $text = $tokens[$i]['text'];
        if (isset($pairs[$text])) $stack[] = $pairs[$text];
        elseif ($stack && $text === end($stack)) {
            array_pop($stack); if (!$stack) return $i;
        }
    }
    throw new RuntimeException('Unbalanced source while scanning');
}

function sr_scan_args(array $tokens, int $open, int $close): array
{
    $args = []; $start = $open + 1;
    for ($i = $start; $i < $close; $i++) {
        if (in_array($tokens[$i]['text'], ['(', '[', '{'], true)) { $i = sr_scan_close($tokens, $i); continue; }
        if ($tokens[$i]['text'] === ',') { $args[] = [$start, $i]; $start = $i + 1; }
    }
    $args[] = [$start, $close];
    return $args;
}

/** Find all UPDATE table lists, including jobs as a joined/multi-table update alias. */
function sr_scan_jobs_alias(string $sql): ?string
{
    // Do not mistake SQL string values or comments for table names. Preserve the named slot.
    $flat = preg_replace('/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"|\/\*[\s\S]*?\*\/|--[^\n]*|\#[^\n]*/', ' ', $sql);
    $flat = str_replace('`', '', (string)$flat);
    // A CTE or earlier statement may precede UPDATE. Still require SET assignments,
    // and never join prose/table text across a statement boundary to find them.
    if (!preg_match_all('/\bUPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*([^;]*?)\bSET\b(?=\s+(?:[a-z_][a-z0-9_]*\s*\.\s*)?[a-z_][a-z0-9_]*\s*=)/i', $flat, $updates, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return null;
    if (count($updates) > 1 && preg_match('/\bjobs\b|\{\{/', $flat)) {
        throw new RuntimeException('Multiple UPDATEs in one SQL expression need individual classification');
    }
    $offset = $updates[0][0][1]; $match = array_column($updates[0], 0);
    // Table identifiers must be literal, including sprintf/vsprintf formats.
    // Do not infer a table name from separate arguments or runtime values.
    if (preg_match('/(?:^|\bJOIN\s+|[,\(]\s*)\s*%/i', $match[1])) {
        throw new RuntimeException('Formatted UPDATE table must be literal');
    }
    if (str_contains($match[1], '{{')) throw new RuntimeException('Unresolved dynamic UPDATE table');
    if (!preg_match_all('/(?:^|\bJOIN\s+|[,\(]\s*)(?:[a-z_][a-z0-9_]*\.)?jobs\b(?:\s+(?:AS\s+)?((?!(?:join|left|right|inner|outer|cross|straight_join|on|using|set)\b)[a-z_][a-z0-9_]*))?/i', trim($match[1]), $jobs, PREG_SET_ORDER)) return null;
    $set = explode(';', substr($flat, $offset + strlen($match[0])), 2)[0];
    $assignments = []; $depth = 0; $start = 0;
    for ($i = 0; $i < strlen($set); $i++) {
        if ($set[$i] === '(') $depth++;
        elseif ($set[$i] === ')') $depth--;
        elseif ($set[$i] === ',' && $depth === 0) {
            $assignments[] = substr($set, $start, $i - $start); $start = $i + 1;
        }
    }
    $assignments[] = substr($set, $start);
    // Unqualified assignments may belong to jobs. Only a SET list whose
    // assignments all explicitly address other aliases is provably read-only,
    // even when jobs is first. Commas/comparisons inside RHS functions are not assignments.
    $updated = [];
    foreach ($jobs as $job) {
        $alias = strtolower(($job[1] ?? '') !== '' ? $job[1] : 'jobs');
        foreach ($assignments as $assignment) {
            if (preg_match('/^\s*(?:' . preg_quote($alias, '/') . '\s*\.\s*)?[a-z_][a-z0-9_]*\s*=/i', $assignment)) $updated[$alias] = true;
        }
    }
    if (count($updated) > 1) throw new RuntimeException('Multiple updated jobs aliases need individual classification');
    return $updated ? array_key_first($updated) : null;
}

/** Returns every writer, with proof that its SQL expression is the reviewed builder argument. */
function sr_scan_source(string $source, string $file): array
{
    $tokens = sr_scan_tokens($source); $scopes = []; $functions = []; $builders = []; $writers = [];
    foreach ($tokens as $i => $token) {
        if ($token['kind'] === T_FUNCTION) {
            $start = $i + 1;
            while (isset($tokens[$start]) && $tokens[$start]['text'] !== '{' && $tokens[$start]['text'] !== ';') $start++;
            if (($tokens[$start]['text'] ?? '') === '{') {
                $close = sr_scan_close($tokens, $start); $functions[$i] = [$start, $close];
                if (($tokens[$i + 1]['kind'] ?? null) === T_STRING) $scopes[] = [$start, $close, $tokens[$i + 1]['text']];
            }
        }
        if ($token['kind'] === T_IF && ($tokens[$i + 1]['text'] ?? '') === '(') {
            $end = sr_scan_close($tokens, $i + 1);
            $condition = implode('', array_column(array_slice($tokens, $i + 2, $end - $i - 2), 'text'));
            if (preg_match('/^\$method===[\'"](GET|POST)[\'"]$/', $condition, $m) && ($tokens[$end + 1]['text'] ?? '') === '{') {
                $scopes[] = [$end + 1, sr_scan_close($tokens, $end + 1), 'route:' . $m[1]];
            }
        }
        if ($token['kind'] === T_STRING && $token['text'] === 'script_runs_legacy_sql'
            && !in_array($tokens[$i - 1]['kind'] ?? null, [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
            && ($tokens[$i + 1]['text'] ?? '') === '(') {
            $close = sr_scan_close($tokens, $i + 1); $args = sr_scan_args($tokens, $i + 1, $close);
            if (count($args) < 2 || count($args) > 3) throw new RuntimeException('Unclassified legacy query builder');
            $alias = 'jobs';
            if (count($args) === 3) {
                [$a, $b] = $args[2];
                if ($b !== $a + 1 || $tokens[$a]['kind'] !== T_CONSTANT_ENCAPSED_STRING) throw new RuntimeException('Dynamic legacy alias');
                $alias = $tokens[$a]['decoded'] ?? sr_scan_literal($tokens[$a]['text']);
            }
            $builders[] = [$args[1][0], $args[1][1], $alias];
        }
    }
    for ($i = 0; $i < count($tokens); $i++) {
        $token = $tokens[$i];
        if ($token['kind'] !== T_CONSTANT_ENCAPSED_STRING) continue;
        // Collect the entire adjacent concatenation, including values between literals.
        $end = $i + 1;
        while (($tokens[$end]['text'] ?? '') === '.' && isset($tokens[$end + 1])) {
            $end += 2;
            if (($tokens[$end - 1]['text'] ?? '') === '(') $end = sr_scan_close($tokens, $end - 1) + 1;
        }
        $expression = array_slice($tokens, $i, $end - $i);
        $sql = sr_scan_expression($expression);
        // A label "Update" is ordinary text; appending to a partial SQL variable
        // later in the same PHP scope is an unresolved builder, even across branches.
        if (preg_match('/^\s*UPDATE\s*$/i', $sql)
            && ($tokens[$i - 1]['text'] ?? '') === '='
            && ($tokens[$i - 2]['kind'] ?? null) === T_VARIABLE
            && ($tokens[$end]['text'] ?? '') === ';') {
            $variable = $tokens[$i - 2]['text']; $limit = count($tokens);
            foreach ($functions as [$a, $b]) if ($a < $i && $i < $b) $limit = min($limit, $b);
            for ($j = $end + 1; $j < $limit; $j++) {
                // Function locals do not share the enclosing function/file's variables.
                if (isset($functions[$j])) { $j = $functions[$j][1]; continue; }
                if ($tokens[$j]['kind'] !== T_VARIABLE || $tokens[$j]['text'] !== $variable) continue;
                if (($tokens[$j + 1]['kind'] ?? null) === T_CONCAT_EQUAL) {
                    throw new RuntimeException('Unresolved UPDATE fragment needs a reviewed query builder');
                }
                if (($tokens[$j + 1]['text'] ?? '') === '=') {
                    for ($k = $j + 2; $k < $limit && $tokens[$k]['text'] !== ';'; $k++) {
                        if ($tokens[$k]['kind'] === T_VARIABLE && $tokens[$k]['text'] === $variable) {
                            throw new RuntimeException('Unresolved UPDATE fragment needs a reviewed query builder');
                        }
                    }
                    break; // An independent replacement is no longer the partial UPDATE.
                }
            }
        }
        $alias = sr_scan_jobs_alias($sql);
        if ($alias !== null) {
            $context = 'route'; $width = PHP_INT_MAX;
            foreach ($scopes as [$a, $b, $name]) if ($a < $i && $i < $b && $b - $a < $width) { $context = $name; $width = $b - $a; }
            $guarded = false;
            foreach ($builders as [$a, $b, $guardAlias]) if ($a === $i && $b === $end && $guardAlias === $alias) $guarded = true;
            $normalized = sr_scan_normalize($sql);
            $writers[] = ['file' => $file, 'context' => $context, 'signature' => hash('sha256', $normalized),
                'sql' => $normalized, 'alias' => $alias, 'guarded' => $guarded, 'line' => $token['line']];
        }
        $i = $end - 1;
    }
    return $writers;
}

function sr_scan_repository(string $root): array
{
    $writers = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/portal', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (str_starts_with($relative, 'portal/tests/') || $file->getExtension() !== 'php') continue;
        $writers = array_merge($writers, sr_scan_source(file_get_contents($file->getPathname()), $relative));
    }
    return $writers;
}

function sr_scan_verify(array $writers, array $manifest): void
{
    $expected = [];
    foreach ($manifest as $row) $expected[$row['file'] . '|' . $row['context'] . '|' . $row['signature']] = $row;
    $seen = [];
    foreach ($writers as $writer) {
        $key = $writer['file'] . '|' . $writer['context'] . '|' . $writer['signature'];
        $row = $expected[$key] ?? null;
        if (!$row || isset($seen[$key]) || $writer['sql'] !== $row['sql'] || $writer['alias'] !== $row['alias']) {
            throw new RuntimeException('Unreviewed jobs writer: ' . $key . ':' . $writer['line']);
        }
        if (($row['handling'] ?? '') === 'canonical_linked') {
            // No file exemption: exact function + statement signature + association predicates.
            $allowed = ['portal/lib/script_run_lifecycle.php' => ['script_run_close_target', 'script_run_fold_due', 'script_run_receive'],
                'portal/lib/script_run_admission.php' => ['script_run_mark_dispatched']];
            if (!in_array($writer['context'], $allowed[$writer['file']] ?? [], true)
                || !str_contains($writer['sql'], 'id=? and agent_id=? and script_run_id=?')
                || str_contains($writer['sql'], '/*script_run_legacy*/')) {
                throw new RuntimeException('Invalid canonical linked writer: ' . $key);
            }
        } elseif (($row['handling'] ?? '') !== 'exclude' || !$writer['guarded']
            || substr_count($writer['sql'], '/*script_run_legacy*/') !== 1
            || !str_ends_with($writer['sql'], '/*script_run_legacy*/')) {
            throw new RuntimeException('Unreviewed legacy jobs writer: ' . $key);
        }
        // A suffix on OR without grouping could leave a linked branch writable.
        $where = preg_split('/\bwhere\b/i', $writer['sql'], 2)[1] ?? '';
        if (preg_match('/\bor\b/i', $where)) throw new RuntimeException('Review grouped OR handling: ' . $key);
        $seen[$key] = true;
    }
    if (count($seen) !== count($expected)) throw new RuntimeException('Writer inventory changed; review removed or moved statements');
}
