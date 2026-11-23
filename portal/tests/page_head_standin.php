<?php
/**
 * The real page head and tab row for page tests that stand in for lib/render.php.
 *
 * page_head_source() returns the source of mp_crumbs(), mp_page_head(), mp_tabs() and mp_tab_family()
 * exactly as lib/render.php defines them. A test appends it to its stand-in render.php (or evaluates it
 * where render.php cannot load), so the page under test prints the head and the tabs it prints in
 * production, not a copy that could drift. tabs_source() returns only the two tab functions, for a
 * stand-in that already prints a page head of its own. The stand-in must define e(); a page in the
 * Platform operations group also needs mp_settings_platform() (lib/settings_access.php).
 */
declare(strict_types=1);

/** @param list<string> $names */
function render_functions_source(array $names): string
{
    $src = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/render.php'));
    $out = '';
    foreach ($names as $name) {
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

function page_head_source(): string
{
    return render_functions_source(['mp_crumbs', 'mp_page_head', 'mp_tabs', 'mp_tab_family']);
}

/** Load the real Help helper and vendored guides in a copied page. Return its fixture path for cleanup. */
function install_page_help_fixture(string $root): string
{
    $file = 'lib/help_page.php';
    $helper = var_export(__DIR__ . '/../lib/help_page.php', true);
    if (file_put_contents($root . '/' . $file, "<?php require_once $helper;") === false) {
        throw new RuntimeException('Could not install the page Help fixture.');
    }
    return $file;
}

function tabs_source(): string
{
    return render_functions_source(['mp_tabs', 'mp_tab_family']);
}
