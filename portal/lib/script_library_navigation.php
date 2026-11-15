<?php
declare(strict_types=1);

/**
 * The Fix library's sources, as a row of tabs (mp_tabs()): your own scripts, the built-in ones, and the
 * ones shared by other MSPs or by you. Every tab is a plain link, so each works without JavaScript: your
 * own scripts open Scripts and fixes on its Fix library part (automation.php?tab=library).
 *
 * Presentation only: each source keeps its existing authorization and controller boundary.
 */
function mp_script_library_source_nav(string $source): void
{
    $sources = [
        'yours' => ['Yours', 'automation.php?tab=library#sec-scripts'],
        'built-in' => ['Built in', 'script_catalog.php'],
        'community' => ['Shared by others', 'script_library.php?view=community'],
        'mine' => ['Shared by you', 'script_library.php?view=mine'],
    ];
    // Plain links, marked by address: no key, so no page script mistakes them for its own parts.
    echo mp_tabs('Fix library sources', array_values($sources), $sources[$source][1] ?? '');
}
