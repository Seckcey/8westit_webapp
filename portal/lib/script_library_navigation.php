<?php
declare(strict_types=1);

/** Presentation only: keep each source on its existing authorization/controller boundary. */
function mp_script_library_source_nav(string $source): void
{
    $sources = [
        'yours' => ['Yours', 'automation.php#sec-scripts'],
        'built-in' => ['Built in', 'script_catalog.php'],
        'community' => ['Shared by others', 'script_library.php?view=community'],
        'mine' => ['Shared by you', 'script_library.php?view=mine'],
    ];
    ?>
    <nav class="seg" aria-label="Script library source" style="display:flex;flex-wrap:wrap;gap:4px;margin:12px 0">
      <?php foreach ($sources as $key => [$label, $href]): ?>
        <a class="seg-btn<?= $source === $key ? ' is-on' : '' ?>" href="<?= e($href) ?>"<?= $source === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php
}
