<?php
/** Pure, bounded line comparison for the two complete script bodies on replacement review. */
declare(strict_types=1);

/**
 * Mark insertions/removals without changing either body's text. Common leading/trailing lines
 * are always matched. For a very large changed middle, mark that whole middle as changed rather
 * than allocating an unbounded LCS matrix. The view still shows every line of both bodies.
 *
 * @return array{current:array,replacement:array,current_states:array,replacement_states:array,grouped:bool,mode:string,line_endings_only:bool}
 */
function mp_script_line_comparison(string $current, string $replacement): array
{
    $empty = ['current' => [], 'replacement' => [], 'current_states' => [],
        'replacement_states' => [], 'grouped' => false, 'mode' => 'lines', 'line_endings_only' => false];
    if (preg_match('//u', $current) !== 1 || preg_match('//u', $replacement) !== 1) {
        return array_replace($empty, ['mode' => 'invalid_utf8']);
    }
    $normalizedLeft = str_replace(["\r\n", "\r"], "\n", $current);
    $normalizedRight = str_replace(["\r\n", "\r"], "\n", $replacement);
    $lineEndingsOnly = $current !== $replacement && $normalizedLeft === $normalizedRight;
    // Count before splitting: hostile newline-heavy bodies must never allocate a per-line structure.
    if (substr_count($normalizedLeft, "\n") >= 5000 || substr_count($normalizedRight, "\n") >= 5000) {
        return array_replace($empty, ['mode' => 'plain', 'line_endings_only' => $lineEndingsOnly]);
    }
    $left = $current === '' ? [] : explode("\n", $normalizedLeft);
    $right = $replacement === '' ? [] : explode("\n", $normalizedRight);
    $leftCount = count($left);
    $rightCount = count($right);
    $leftStates = array_fill(0, $leftCount, 'removed');
    $rightStates = array_fill(0, $rightCount, 'added');
    $start = 0;
    while ($start < min($leftCount, $rightCount) && $left[$start] === $right[$start]) {
        $leftStates[$start] = $rightStates[$start] = 'same';
        $start++;
    }
    $leftEnd = $leftCount;
    $rightEnd = $rightCount;
    while ($leftEnd > $start && $rightEnd > $start && $left[$leftEnd - 1] === $right[$rightEnd - 1]) {
        $leftStates[--$leftEnd] = $rightStates[--$rightEnd] = 'same';
    }
    $rows = $leftEnd - $start;
    $cols = $rightEnd - $start;
    $grouped = $rows * $cols > 160000;
    if (!$grouped && $rows > 0 && $cols > 0) {
        $lcs = array_fill(0, $rows + 1, array_fill(0, $cols + 1, 0));
        for ($i = $rows - 1; $i >= 0; $i--) {
            for ($j = $cols - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $left[$start + $i] === $right[$start + $j]
                    ? 1 + $lcs[$i + 1][$j + 1]
                    : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $i = $j = 0;
        while ($i < $rows && $j < $cols) {
            if ($left[$start + $i] === $right[$start + $j]) {
                $leftStates[$start + $i++] = $rightStates[$start + $j++] = 'same';
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }
    }
    return ['current' => $left, 'replacement' => $right,
        'current_states' => $leftStates, 'replacement_states' => $rightStates,
        'grouped' => $grouped, 'mode' => 'lines', 'line_endings_only' => $lineEndingsOnly];
}
