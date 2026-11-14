<?php
/**
 * The real page head for page tests that stand in for lib/render.php.
 *
 * page_head_source() returns the source of mp_crumbs() and mp_page_head() exactly as lib/render.php
 * defines them. A test appends it to its stand-in render.php (or evaluates it where render.php cannot
 * load), so the page under test prints the head it prints in production, not a copy that could drift.
 * The stand-in must define e().
 */
declare(strict_types=1);

function page_head_source(): string
{
    $src = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/render.php'));
    $out = '';
    foreach (['mp_crumbs', 'mp_page_head'] as $name) {
        $at = strpos($src, "function $name(");
        if ($at === false) {
            throw new RuntimeException("render.php no longer defines $name()");
        }
        $open = strpos($src, '{', $at);
        $depth = 0;
        for ($i = $open, $n = strlen($src); $i < $n; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}' && --$depth === 0) {
                break;
            }
        }
        $out .= substr($src, $at, $i - $at + 1) . "\n";
    }
    return $out;
}
