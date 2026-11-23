<?php
/** Check approved Milepost staff labels against the source used by the portal. */
declare(strict_types=1);
require_once __DIR__.'/../lib/help_catalog.php';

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
$errors = help_drift_errors($staff, $source);
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors)."\n");
    exit(1);
}
$count = count(array_filter($staff['articles'], static fn(array $row): bool => $row['app'] === 'milepost'));
echo "v{$staff['version']}: $count Milepost staff articles. Help drift checks passed\n";
