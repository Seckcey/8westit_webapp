<?php
declare(strict_types=1);

/**
 * Export-only spreadsheet literal handling. Never alter the stored/source value.
 * Numbers stay numbers; numeric-looking strings are still untrusted text.
 * The apostrophe is part of the CSV data. Spreadsheet save/re-import behavior
 * varies, so this is not a guarantee after another program rewrites the file.
 */
function mp_csv_export_cell(mixed $value): mixed
{
    if (!is_string($value) || $value === '') return $value;

    // Include whitespace/invisible prefixes and locale-specific full-width operators.
    $formula = preg_match('/\A[\p{Z}\p{C}\s]*[=+\-@＝＋－＠]/u', $value);
    $leadingControl = preg_match('/\A[\x00-\x20]*[\x00-\x1f\x7f]/', $value);
    if ($formula === 1 || $formula === false || $leadingControl === 1) {
        return "'" . $value;
    }
    return $value;
}

/** Keep delimiter/quote/newline escaping in PHP's CSV writer, with RFC-style quotes. */
function mp_csv_export_row($stream, array $cells): int|false
{
    return fputcsv($stream, array_map('mp_csv_export_cell', $cells), ',', '"', '');
}
