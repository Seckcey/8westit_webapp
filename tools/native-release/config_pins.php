<?php
/**
 * Change a few values inside one literal array block of a PHP config file and keep every other byte.
 *
 * The release tools used to load the live config and write it back with var_export(), which froze
 * whatever the file pulled in with require/include (for example the Westy activation file) into
 * static values. These helpers edit the file's own text instead: existing values are replaced in
 * place, missing keys are appended to the end of the block, and a missing block is appended to the
 * end of the returned array, which is the same order PHP gives when the tools set those keys.
 * The callers then load the result and compare it with what they expect.
 */
declare(strict_types=1);

function mp_config_text(array|string $token): string
{
    return is_array($token) ? $token[1] : $token;
}

function mp_config_next(array $tokens, int $i): int
{
    for ($i++, $n = count($tokens); $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $i;
    }
    return count($tokens);
}

function mp_config_previous(array $tokens, int $i): int
{
    for ($i--; $i >= 0; $i--) {
        $t = $tokens[$i];
        if (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $i;
    }
    return -1;
}

function mp_config_is_key(array $tokens, int $i, string $key): bool
{
    $t = $tokens[$i];
    if (!is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING || !in_array($t[1], ["'$key'", "\"$key\""], true)) return false;
    $arrow = mp_config_next($tokens, $i);
    return $arrow < count($tokens) && is_array($tokens[$arrow]) && $tokens[$arrow][0] === T_DOUBLE_ARROW;
}

function mp_config_literal(string|bool $value): string
{
    return is_bool($value) ? ($value ? 'true' : 'false') : var_export($value, true);
}

/** Index of the bracket that closes the one opened at $open. */
function mp_config_close(array $tokens, int $open): int
{
    $depth = 0;
    for ($i = $open, $n = count($tokens); $i < $n; $i++) {
        $text = mp_config_text($tokens[$i]);
        if ($text === '[' || $text === '(') $depth++;
        elseif ($text === ']' || $text === ')') {
            $depth--;
            if ($depth === 0) return $i;
        }
    }
    throw new RuntimeException('the config has an unclosed array');
}

/** Appends "key => value," entries after the last element of the array that opens at $open. */
function mp_config_append(array &$tokens, int $open, array $entries): void
{
    $close = mp_config_close($tokens, $open);
    $last = mp_config_previous($tokens, $close);
    $indent = isset($tokens[$open + 1]) && is_array($tokens[$open + 1]) && $tokens[$open + 1][0] === T_WHITESPACE
        ? $tokens[$open + 1][1] : ' ';
    $add = '';
    foreach ($entries as $entry) $add .= $indent . $entry . ',';
    $lastText = mp_config_text($tokens[$last]);
    $tokens[$last] = $lastText . ($last === $open || $lastText === ',' ? '' : ',') . $add;
}

/**
 * Sets $values (string or bool) inside the literal array $block of the config source.
 * Throws RuntimeException when the file is not in a shape it can edit safely.
 */
function mp_config_set_values(string $source, string $block, array $values): string
{
    $tokens = token_get_all($source);
    $n = count($tokens);
    $open = null;
    for ($i = 0; $i < $n; $i++) {
        if (!mp_config_is_key($tokens, $i, $block)) continue;
        $candidate = mp_config_next($tokens, mp_config_next($tokens, $i));
        if ($candidate >= $n || $tokens[$candidate] !== '[') {
            throw new RuntimeException("'$block' must be a literal [ ... ] array in the config; edit it by hand");
        }
        if ($open !== null) throw new RuntimeException("the config has more than one '$block' array");
        $open = $candidate;
    }

    if ($open === null) {
        // No block yet: append one to the end of the single returned array literal.
        $returns = [];
        foreach ($tokens as $i => $t) if (is_array($t) && $t[0] === T_RETURN) $returns[] = $i;
        $arr = count($returns) === 1 ? mp_config_next($tokens, $returns[0]) : $n;
        if ($arr >= $n || $tokens[$arr] !== '[') {
            throw new RuntimeException("the config has no '$block' block and no single `return [ ... ]` to add it to; add it by hand");
        }
        $lines = [];
        foreach ($values as $key => $value) $lines[] = var_export($key, true) . ' => ' . mp_config_literal($value) . ',';
        mp_config_append($tokens, $arr, [var_export($block, true) . " => [\n    " . implode("\n    ", $lines) . "\n  ]"]);
        return implode('', array_map('mp_config_text', $tokens));
    }

    $close = mp_config_close($tokens, $open);
    $found = [];
    $depth = 0;
    for ($i = $open; $i <= $close; $i++) {
        $text = mp_config_text($tokens[$i]);
        if ($text === '[' || $text === '(') { $depth++; continue; }
        if ($text === ']' || $text === ')') { $depth--; continue; }
        if ($depth !== 1) continue;
        foreach ($values as $key => $value) {
            if (!mp_config_is_key($tokens, $i, $key)) continue;
            $v = mp_config_next($tokens, mp_config_next($tokens, $i));
            $t = $tokens[$v] ?? null;
            $plain = is_array($t) && (
                (is_string($value) && $t[0] === T_CONSTANT_ENCAPSED_STRING)
                || (is_bool($value) && $t[0] === T_STRING && in_array(strtolower($t[1]), ['true', 'false'], true)));
            if (!$plain) throw new RuntimeException("$block.$key must be a plain literal in the config; edit it by hand");
            if (isset($found[$key])) throw new RuntimeException("$block.$key appears twice in the config");
            $tokens[$v] = [$t[0], mp_config_literal($value), $t[2]];
            $found[$key] = true;
        }
    }
    $missing = [];
    foreach ($values as $key => $value) {
        if (!isset($found[$key])) $missing[] = var_export($key, true) . ' => ' . mp_config_literal($value);
    }
    if ($missing) mp_config_append($tokens, $open, $missing);
    return implode('', array_map('mp_config_text', $tokens));
}

/** Writes a new private file; refuses to replace anything. */
function mp_config_write_new(string $path, string $content): void
{
    if (file_exists($path) || is_link($path)) throw new RuntimeException('staged config output already exists');
    $parent = dirname($path);
    if (!is_dir($parent) || is_link($parent)) throw new RuntimeException('staged config parent is unsafe');
    $written = @file_put_contents($path, $content, LOCK_EX);
    if ($written !== strlen($content)) {
        @unlink($path);
        throw new RuntimeException('could not write the complete staged config');
    }
    if (!@chmod($path, 0600)) {
        @unlink($path);
        throw new RuntimeException('could not make the staged config private');
    }
}
