<?php
/**
 * Wide review tables stay inside their card (automation_review.php, script_audit.php).
 *
 * A PHP test cannot measure a layout, so this checks the three things the layout depends on: each wide
 * table sits in its own scroll frame, the columns that carry names and sentences are marked, and the
 * page stylesheet holds the rules that keep them readable. The measured check is the screens gallery:
 * portal/tests/screens_gallery_overflow_check.mjs reads its manifest, and this test runs that script
 * against made-up manifests to prove it catches an overflow. No database, no network.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$count = 0;
function tables_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }
$src = static function (string $rel): string {
    $text = file_get_contents(__DIR__ . '/../' . $rel);
    if ($text === false) throw new RuntimeException("Cannot read $rel");
    return str_replace("\r\n", "\n", $text);
};

$css = $src('public/assets/css/review-tables.css');
$tables = [
    // file => [frame label => [loop variable, columns left after the flags column, text the table must hold]]
    'public/automation_review.php' => [
        'Scheduled tasks review matrix'       => ['sc', 7, ['<th class="review-col-name">Name</th>', '<td class="review-col-name"><b>']],
        'Alert-triggered fixes review matrix' => ['au', 9, ['<th class="review-col-name">Name</th>', '<td class="review-col-name"><b>']],
    ],
    'public/script_audit.php' => [
        'Script library risk posture' => ['s', 8, ['<th class="review-col-name">Name</th>', '<td class="review-col-name"><b>', '<th>Times&nbsp;run</th>', '<th class="review-col-signals">Risk&nbsp;signals</th>']],
    ],
    'public/automation_closeout.php' => [
        'Self-healing playbooks review' => ['p', 7, ['<th class="review-col-name">Playbook</th>', '<td class="review-col-name"><b>']],
    ],
];
foreach ($tables as $file => $frames) {
    $page = $src($file);
    tables_check(preg_match('/layout_header\([^\n]*\n\?>\n<link rel="stylesheet" href="assets\/css\/review-tables\.css\?v=<\?= e\(MP_ASSET_VER\) \?>-review\d+">/', $page) === 1,
        "$file links the review-tables stylesheet right after the layout header");
    foreach ($frames as $label => [$var, $cols, $needles]) {
        $open = '<div class="review-table-wrap" tabindex="0" role="region" aria-label="' . $label . '">';
        $at = strpos($page, $open);
        tables_check($at !== false && substr_count($page, $open) === 1, "$file: \"$label\" sits in exactly one scroll frame a keyboard can reach");
        $end = strpos($page, '</table>', (int)$at);
        $close = strpos($page, '</div>', (int)$end);
        tables_check($end !== false && $close !== false && trim(substr($page, $end + 8, $close - $end - 8)) === '', "$file: the frame of \"$label\" closes right after its table");
        $block = substr($page, (int)$at, $end - $at);
        tables_check(substr_count($block, '<table') === 1 && str_contains($block, '<table class="grid mini review-table">'), "$file: \"$label\" holds one table with the review-table class");
        foreach ($needles as $needle) tables_check(str_contains($block, $needle), "$file: \"$label\" keeps $needle");
        // Review flags are a full-width line under their row, never a squeezed last column.
        tables_check(!str_contains($block, 'Review flags</th>') && !str_contains($block, 'review-col-flags'), "$file: \"$label\" has no Review flags column");
        tables_check(substr_count($block, '</th>') === $cols, "$file: \"$label\" has $cols columns");
        // Every row is followed by its flags line, and a row with nothing to review says "None" instead of saying nothing.
        tables_check(str_contains($block, '<tr class="has-flags">') && !str_contains($block, "['findings'] ? ' class="), "$file: every row of \"$label\" is joined to its flags line");
        tables_check(substr_count($block, '<tr class="has-flags">') === 1 && substr_count($block, '<tr class="review-flags-row">') === 1, "$file: \"$label\" has one flags line per row");
        tables_check(str_contains($block, "<tr class=\"review-flags-row\"><td colspan=\"$cols\">\n          <?php if (!$" . $var . "['findings']): ?><div class=\"review-flags-none\"><?= e('Review flags: None') ?></div><?php endif; ?>\n"),
            "$file: the flags line of \"$label\" spans all $cols columns and says None when there are no flags");
        tables_check(str_contains($block, '<?php foreach ($' . $var . '[\'findings\'] as $f): ?><div><span class="tag tag-st-acked"><?= e(\'Review\') ?></span> <?= e($f) ?></div>'), "$file: every flag of \"$label\" is still printed, escaped");
    }
    // The other tables on the page are untouched, and nothing was added to the page but the frames.
    tables_check(substr_count($page, 'review-table-wrap') === count($frames), "$file has no stray frame");
    tables_check(!str_contains($page, 'style="overflow') && !str_contains($page, 'innerHTML'), "$file uses the stylesheet, not inline overflow styles");
}

// The rules the layout depends on. Each one is here because removing it brings the overflow back.
foreach ([
    '.review-table-wrap{position:relative;max-width:100%;overflow-x:auto;'           => 'the frame scrolls sideways by itself, so the page never has to',
    '.review-table-wrap>.grid.review-table{display:table;width:100%;'                => 'the table fills its frame at every width',
    '.review-table .tag{white-space:nowrap;'                                         => 'a short status tag stays on one line',
    'container-type:inline-size;container-name:reviewframe;'                         => 'the frame measures its own width',
    '@container reviewframe (max-width:900px){'                                      => 'in a narrow frame a tag may wrap again, so the table scrolls less',
    '.review-table .review-col-signals .tag{white-space:normal;width:max-content;max-width:32ch}'
                                                                                     => 'a risk signal stays on one line unless it is longer than 32 digit widths',
    '.review-table.grid.mini .review-col-name{min-width:120px;overflow-wrap:break-word}' => 'a name keeps whole words',
    '.review-table.grid.mini .review-col-text{min-width:110px;overflow-wrap:break-word}' => 'a rule key or scope keeps whole words: svc_running:Spooler is never cut in two',
    '.review-table.grid.mini tr.review-flags-row>td{padding-top:0;'                => 'the flags line is joined to the row above it',
    '.review-table.grid.mini tr.has-flags>td{border-bottom:0}'                     => 'no rule between a row and its flags line',
    '.review-table .review-flags-none{color:var(--ink-3)}'                          => 'a row with no flags says so quietly',
    '.review-table-wrap:focus-visible{outline:2px solid var(--mp-focus)'             => 'the frame shows keyboard focus',
] as $rule => $why) {
    tables_check(str_contains($css, $rule), "review-tables.css: $why");
}
tables_check(preg_match('/overflow-wrap:anywhere[^}]*}\s*[^{]*\.review-table\.grid\.mini th,|\.review-table\.grid\.mini th,\.review-table\.grid\.mini td\{[^}]*overflow-wrap:break-word/', $css) === 1,
    'review-tables.css: ordinary cells wrap at word boundaries only, so short columns never break one letter per line');
tables_check(preg_match('/#[0-9a-fA-F]{3,8}\b/', (string)preg_replace('~/\*.*?\*/~s', '', $css)) === 0, 'review-tables.css takes every colour from a token');

// Product text names roles, not people.
foreach (['public/automation_review.php', 'public/automation_closeout.php', 'public/script_audit.php', 'lib/automation_review.php', 'lib/script_audit.php'] as $file) {
    $text = $src($file);
    tables_check(!preg_match('/\b(Mary|Frankie|Frank)\b/', $text), "$file names no person");
    tables_check(stripos($text, 'separate release decision by the product owners') !== false, "$file still says activation is a separate release decision");
}

// The measured check: the gallery manifest reader catches an overflow, a missing reading and a missing screenshot.
$script = __DIR__ . '/screens_gallery_overflow_check.mjs';
$node = getenv('MP_NODE_BINARY') ?: 'node';
$probe = @proc_open([$node, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
$haveNode = is_resource($probe) && (stream_get_contents($pp[1]) !== '' ) && proc_close($probe) === 0;
if (!$haveNode) {
    if (getenv('CI')) throw new RuntimeException('node is unavailable in CI: the manifest check must not be skipped');
    echo "Review tables: node not found, manifest check skipped locally\n";
} else {
    $dir = sys_get_temp_dir() . '/mp-review-tables-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $shot = static fn (string $screen, mixed $overflow, string $viewport = '1440x900'): array =>
        ['screen' => $screen, 'role' => 'admin', 'state' => 'filled', 'viewport' => $viewport, 'theme' => 'light', 'ok' => true,
         'page_size' => $overflow === true ? '1526x2400' : '1440x2400'] + ($overflow === null ? [] : ['horizontal_overflow' => $overflow]);
    $runCheck = static function (array $shots) use ($dir, $node, $script): array {
        $file = $dir . '/manifest.json';
        file_put_contents($file, json_encode(['shots' => $shots], JSON_THROW_ON_ERROR));
        $proc = proc_open([$node, $script, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        @unlink($file);
        return [$code, $out];
    };
    [$code, $out] = $runCheck([$shot('automation_review.php', false), $shot('automation_review.php', false, '390x844'), $shot('script_audit.php', false), $shot('automation_closeout.php', false), $shot('index.php', true)]);
    tables_check($code === 0 && str_contains($out, 'No sideways overflow'), 'Manifest check passes when both screens fit (another screen overflowing is not its business): ' . $out);
    [$code, $out] = $runCheck([$shot('automation_review.php', true), $shot('script_audit.php', false), $shot('automation_closeout.php', false)]);
    tables_check($code === 1 && str_contains($out, 'automation_review.php') && str_contains($out, '1526x2400'), 'Manifest check fails when the review page is wider than its window');
    [$code, $out] = $runCheck([$shot('automation_review.php', false), $shot('script_audit.php', true, '390x844'), $shot('automation_closeout.php', false)]);
    tables_check($code === 1 && str_contains($out, 'script_audit.php') && str_contains($out, '390x844'), 'Manifest check fails at phone width too');
    [$code, $out] = $runCheck([$shot('automation_review.php', false), $shot('automation_closeout.php', false)]);
    tables_check($code === 1 && str_contains($out, 'script_audit.php: no screenshot'), 'Manifest check fails when a listed screen was never captured');
    [$code, $out] = $runCheck([$shot('automation_review.php', null), $shot('script_audit.php', false), $shot('automation_closeout.php', false)]);
    tables_check($code === 1 && str_contains($out, 'no overflow reading'), 'Manifest check fails when a screenshot has no overflow reading');
    @rmdir($dir);
}

echo "Review tables: $count checks passed\n";
