<?php
/** Check approved Milepost staff labels against the source used by the portal. */
declare(strict_types=1);
require_once __DIR__.'/../lib/help_catalog.php';
require_once __DIR__.'/../lib/westy_alert_guides.php';
require_once __DIR__.'/../lib/repair_recipes.php';

function help_drift_errors(array $index, string $source): array
{
    $errors = [];
    foreach ($index['articles'] as $article) {
        if ($article['app'] !== 'milepost') continue;
        foreach ($article['ui_labels'] as $label) {
            if (!str_contains($source, $label)) $errors[] = $article['id'].': missing label "'.$label.'"';
        }
    }
    return $errors;
}

function help_fix_drift_pending(array $binding, array $staffIndex): array
{
    return array_values(array_diff(array_keys($binding),array_column($staffIndex['articles'],'id')));
}

function help_fix_drift_errors(array $binding, array $staffIndex, array $registry, bool $requireArticles): array
{
    $articles = array_column($staffIndex['articles'],null,'id');
    $errors = [];
    foreach ($binding as $id=>$guide) {
        $article = $articles[$id] ?? null;
        $text = $article ? implode("\n",[$article['title'],$article['summary'],help_catalog_body_text($article['body'])]) : '';
        if (!$article && $requireArticles) $errors[] = "$id: missing staff article";
        foreach ($guide['fixes'] as $key=>$label) {
            if (!isset($registry[$key])) {
                $errors[] = "$id: unknown fix $key";
            } elseif (!array_filter((array)$registry[$key],static fn(string $title): bool => str_contains($title,$label))) {
                $errors[] = "$id: $key title no longer contains \"$label\"";
            }
            if ($article && !str_contains($text,$label)) $errors[] = "$id: $key missing article label \"$label\"";
        }
        preg_match_all('/\b(?:fix|maint|sec|diag|undo)_[a-z0-9_]+\b/', $text, $keys);
        foreach (array_diff(array_unique($keys[0]),array_keys($guide['fixes'])) as $key) $errors[] = "$id: unlisted fix $key";
    }
    return $errors;
}

$root = dirname(__DIR__);
$paths = [];
foreach (['public' => 'php', 'lib' => 'php', 'resources/views' => null] as $dir => $extension) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->isFile() && ($extension === null || $file->getExtension() === $extension)) $paths[] = $file->getPathname();
    }
}
foreach (new GlobIterator($root.'/public/assets/js/*.js') as $file) $paths[] = $file->getPathname();
$source = '';
foreach ($paths as $path) {
    $bytes = file_get_contents($path);
    if ($bytes === false) throw new RuntimeException('Cannot read drift source '.$path);
    $source .= $bytes."\n";
}

$fixture = ['articles' => [
    ['app' => 'milepost', 'id' => 'mp-drift-fixture', 'ui_labels' => ['My preferences', 'Synthetic missing Help label', 'mY pREFERENCES']],
    ['app' => 'safeharbor', 'id' => 'desk-drift-fixture', 'ui_labels' => ['Synthetic desk label']],
]];
if (help_drift_errors($fixture, $source) !== [
    'mp-drift-fixture: missing label "Synthetic missing Help label"',
    'mp-drift-fixture: missing label "mY pREFERENCES"',
]) throw new RuntimeException('The drift self-test must distinguish present, absent, case-changed and desk labels.');
echo "Drift self-test passed for present, missing and case-changed Milepost labels and a desk label.\n";

$staff = help_catalog_index('staff');
$binding = ['mp-alert-fixture'=>['families'=>['example'],'fixes'=>['fix_example'=>'Example recovery']]];
$article = ['id'=>'mp-alert-fixture','title'=>'Example','summary'=>'A reviewed fix.',
    'body'=>['format'=>'text','text'=>'Example recovery (fix_example)']];
$index = ['articles'=>[$article]];
$registry = ['fix_example'=>['Different title','Example recovery on a workstation']];
$expect = static function (array $idx,array $recipes,bool $required,array $expected) use ($binding): void {
    $actual = help_fix_drift_errors($binding,$idx,$recipes,$required);
    if ($actual !== $expected) throw new RuntimeException('Fix drift self-test: '.json_encode([$actual,$expected]));
};
$expect($index,$registry,true,[]);
$expect($index,[],true,['mp-alert-fixture: unknown fix fix_example']);
$expect($index,['fix_example'=>['Changed title']],true,['mp-alert-fixture: fix_example title no longer contains "Example recovery"']);
$expect(['articles'=>[array_replace($article,['body'=>['format'=>'text','text'=>'fix_example']])]],$registry,true,
    ['mp-alert-fixture: fix_example missing article label "Example recovery"']);
$expect(['articles'=>[array_replace($article,['summary'=>'Try undo_other'])]],$registry,true,['mp-alert-fixture: unlisted fix undo_other']);
$expect(['articles'=>[]],$registry,true,['mp-alert-fixture: missing staff article']);
$expect(['articles'=>[]],$registry,false,[]);
if (help_fix_drift_pending($binding,['articles'=>[]]) !== ['mp-alert-fixture'] || help_fix_drift_pending($binding,$index) !== []) {
    throw new RuntimeException('Wrong pending alert guide IDs');
}
$errors = help_drift_errors($staff, $source);
$registry = [];
foreach (westy_repair_recipes() as $recipe) $registry[$recipe['catalog_key']][] = $recipe['title'];
$renamed = $registry;
if (isset($renamed['fix_restart_wsearch'])) {
    $renamed['fix_restart_wsearch_revised'] = $renamed['fix_restart_wsearch'];
    unset($renamed['fix_restart_wsearch']);
    if (!in_array('mp-alert-service-stopped: unknown fix fix_restart_wsearch',
        help_fix_drift_errors(WESTY_ALERT_GUIDES,$staff,$renamed,WESTY_ALERT_GUIDES_REQUIRE_ARTICLES),true)) {
        throw new RuntimeException('A renamed Windows Search recipe must identify its guide and its missing key');
    }
}
$errors = array_merge($errors,help_fix_drift_errors(WESTY_ALERT_GUIDES,$staff,$registry,WESTY_ALERT_GUIDES_REQUIRE_ARTICLES));
if (!WESTY_ALERT_GUIDES_REQUIRE_ARTICLES) {
    foreach (help_fix_drift_pending(WESTY_ALERT_GUIDES,$staff) as $id) echo "Pending staff guide: $id\n";
}
$covered = array_merge(...array_values(array_column(WESTY_ALERT_GUIDES,'fixes')));
foreach (array_diff_key($registry,$covered) as $key=>$_) echo "Notice: no alert guide lists $key\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors)."\n");
    exit(1);
}
$count = count(array_filter($staff['articles'], static fn(array $row): bool => $row['app'] === 'milepost'));
echo "v{$staff['version']}: $count Milepost staff articles. Help drift checks passed\n";
