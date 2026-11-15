<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/script_library_navigation.php';
require_once __DIR__ . '/page_head_standin.php';
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
eval(tabs_source());   // the real row of tabs (lib/render.php)
// "Yours" opens Scripts and fixes on its Fix library part by the address alone, so it works without JavaScript
$links = ['yours'=>'automation.php?tab=library#sec-scripts','built-in'=>'script_catalog.php','community'=>'script_library.php?view=community','mine'=>'script_library.php?view=mine'];
foreach ($links as $source=>$href) {
    ob_start(); mp_script_library_source_nav($source); $html=ob_get_clean();
    if (substr_count($html,'aria-current="page"') !== 1 || substr_count($html,'<a ') !== 4
        || !str_contains($html,'href="'.$href.'" aria-current="page"')) {
        fwrite(STDERR,"Wrong source navigation: $source\n"); exit(1);
    }
    foreach ($links as $target) { if (!str_contains($html,'href="'.$target.'"')) exit(1); }
}
ob_start(); mp_script_library_source_nav('<script>alert(1)</script>'); $html=ob_get_clean();
if (str_contains($html,'<script>') || str_contains($html,'aria-current')) exit(1);
ob_start(); mp_script_library_source_nav('built-in'); $html=ob_get_clean();
// one shared row of tabs, named for what it is, and no key a page script could take for one of its own parts
if (!str_starts_with($html,'<nav class="seg mp-tabs" aria-label="Fix library sources">') || str_contains($html,'data-tab=') || str_contains($html,'style=')) exit(1);
echo "6 source navigation cases passed\n";
