<?php
/** Pure, bounded line comparison for the two complete script bodies on replacement review. */
declare(strict_types=1);

/**
 * Mark insertions/removals without changing either body's text. Common leading/trailing lines
 * are always matched. For a very large changed middle, mark that whole middle as changed rather
 * than allocating an unbounded LCS matrix. The view still shows every line of both bodies.
 *
 * @return array{current:array,replacement:array,grouped:bool}
 */
function mp_script_line_comparison(string $current, string $replacement): array
{
    $left = $current === '' ? [] : preg_split('/\r\n|\n|\r/', $current);
    $right = $replacement === '' ? [] : preg_split('/\r\n|\n|\r/', $replacement);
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
    $project = static function (array $lines, array $states): array {
        return array_map(static fn (string $text, string $state): array => [
            'text' => $text, 'state' => $state,
        ], $lines, $states);
    };
    return ['current' => $project($left, $leftStates),
        'replacement' => $project($right, $rightStates), 'grouped' => $grouped];
}
