<?php
/** Exercise the real Help route and catalog with synthetic sessions and verified local indexes. */
declare(strict_types=1);
require_once __DIR__.'/../lib/help_page.php';

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

$checks = 0;
function help_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    $checks++;
}

function help_test_row(string $id, string $app, array $audiences, int $order, array $changes = []): array
{
    return $changes + [
        'id' => $id, 'app' => $app, 'audience' => $audiences, 'order' => $order, 'legacy_guide' => false,
        'title' => 'Guide '.$id, 'summary' => 'Summary for '.$id.'.', 'anchor' => 'anchor-'.$id,
        'keywords' => ['private-keyword-marker'], 'ui_labels' => ['private-ui-marker'], 'related' => [],
        'audience_label' => 'private-audience-marker', 'application' => null,
        'approval' => ['approved_by' => 'opus-5.5', 'verdict' => 'drafted_by gpt-6.2-astra'],
        'last_verified' => ['date' => '2026-11-23', 'commit' => '123abcd'],
        'body' => ['format' => 'text', 'text' => 'Read **Help** for `details`.'],
    ];
}

function help_test_install(string $root, string $name, array $articles): void
{
    $file = $name.'-index.json';
    $version = '1.0.0';
    $index = ['format' => '8west-help-index-v1', 'index' => $name, 'version' => $version, 'articles' => $articles];
    $bytes = json_encode($index, JSON_THROW_ON_ERROR)."\n";
    $manifest = ['format' => '8west-help-manifest-v1', 'index' => $name, 'version' => $version,
        'files' => [$file => ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)]],
        'hash_format' => 'SHA-256 of the exact LF file bytes'];
    file_put_contents($root.'/'.$name.'/'.$file, $bytes);
    file_put_contents($root.'/'.$name.'/help-manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)."\n");
    help_catalog_use_dir($root);
}

/** The copied entry point only substitutes the DB-backed login and shell. Capture exits as well as rendered pages. */
function help_test_request(string $dir, string $role, string $method = 'GET', array $post = [], array $get = [], array $files = []): array
{
    $child = proc_open([PHP_BINARY, $dir.'/public/help.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($child)) throw new RuntimeException('Could not start the Help page fixture');
    fwrite($pipes[0], json_encode(compact('role', 'method', 'post', 'get', 'files'), JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $html = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($child) !== 0 || !preg_match('/^status=([0-9]{3})$/D', $status, $match)) {
        throw new RuntimeException('Help route failed: '.$status);
    }
    return [(int)$match[1], $html];
}

function help_dom(string $html): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
}

function help_values(DOMXPath $dom, string $path): array
{
    $values = [];
    foreach ($dom->query($path) as $node) $values[] = trim($node->textContent);
    return $values;
}

$everyone = ['viewer', 'owner_admin', 'employee'];
$staff = [
    help_test_row('desk-shared', 'safeharbor', ['technician'], 1, ['title' => 'Needle at the desk']),
    help_test_row('mp-both', 'milepost', ['msp_admin', 'technician'], 30),
    help_test_row('mp-admin-only', 'milepost', ['msp_admin'], 20, ['title' => 'Needle for approvals']),
    help_test_row('mp-first', 'milepost', ['technician'], 10, ['title' => 'Needle & "Tools" <guide>',
        'summary' => 'Read <this> & continue.', 'anchor' => 'shared', 'related' => ['mp-admin-only'],
        'body' => ['format' => 'blocks', 'blocks' => [
            ['type' => 'paragraph', 'text' => 'Open **Tools & <more>**.'],
            ['type' => 'steps', 'items' => ['Read `<label>`.', 'Choose **Next**.']],
        ]]]),
    help_test_row('mp-books', 'milepost', ['bookkeeper'], 1),
    help_test_row('other-staff', 'coastmark', ['technician', 'msp_admin'], 1),
];
$customer = [
    help_test_row('co-shared', 'companion', $everyone, 30),
    help_test_row('id-needle', 'id', ['owner_admin'], 20, ['anchor' => 'shared', 'title' => 'Needle sign-in', 'summary' => 'Needle account help.']),
    help_test_row('sh-support', 'safeharbor', ['employee', 'viewer'], 10),
    help_test_row('sh-old', 'safeharbor', $everyone, 5, ['legacy_guide' => true]),
];
$dir = sys_get_temp_dir().'/mp-help-page-'.bin2hex(random_bytes(8));
$root = $dir.'/catalog';
$tech = ['role' => 'tech'];
$admin = ['role' => 'admin'];
$valid = ['q' => '  needle  ', 'csrf' => 'test-session-token'];
$techIds = ['mp-first', 'mp-both', 'desk-shared', 'sh-support', 'id-needle', 'co-shared'];
$adminIds = ['mp-first', 'mp-admin-only', 'mp-both', 'desk-shared', 'sh-support', 'id-needle', 'co-shared'];

try {
    foreach ([$dir, $dir.'/public', $dir.'/lib', $root, $root.'/staff', $root.'/customer'] as $path) mkdir($path);
    copy(__DIR__.'/../public/help.php', $dir.'/public/help.php');
    copy(__DIR__.'/../lib/help_page.php', $dir.'/lib/help_page.php');
    copy(__DIR__.'/../lib/help_catalog.php', $dir.'/lib/help_catalog.php');
    file_put_contents($dir.'/lib/render.php', <<<'PHP'
<?php
$fixture = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$_SERVER['REQUEST_METHOD'] = $fixture['method'];
$_GET = $fixture['get'];
$_POST = $fixture['post'];
$_FILES = $fixture['files'];
http_response_code(200);
register_shutdown_function(static function (): void { fwrite(STDERR, 'status='.http_response_code()); });
require_once __DIR__.'/help_page.php';
help_catalog_use_dir(__DIR__.'/../catalog');
function enforce_https(): void {}
function require_login(string $returnTo): array {
    if ($returnTo !== 'help.php') throw new RuntimeException('Unexpected sign-in return path');
    return ['role' => $GLOBALS['fixture']['role']];
}
function csrf_token(): string { return 'test-session-token'; }
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function layout_header(string $title, array $user): void { echo '<!doctype html><meta charset="utf-8"><title>'.e($title).'</title><main>'; }
function mp_page_head(string $title, array $options): void { echo '<h1>'.e($title).'</h1><p>'.e($options['summary']).'</p>'; }
function layout_footer(): void { echo '</main>'; }
PHP);
    help_test_install($root, 'staff', $staff);
    help_test_install($root, 'customer', $customer);

    $_GET = $_POST = ['role' => 'admin'];
    help_check(mp_help_audiences($tech) === ['technician'] && mp_help_audiences($admin) === ['technician', 'msp_admin'], 'signed-in staff audiences');
    foreach ([[], ['role' => 'viewer'], ['role' => 'msp_admin']] as $other) {
        help_check(mp_help_audiences($other) === [] && mp_help_set($other) === [] && mp_help_link($other, 'id-needle') === '', 'other roles receive no guides');
    }
    $set = mp_help_set($tech);
    help_check(array_keys($set) === $techIds && array_keys(mp_help_set($admin)) === $adminIds, 'signed-in audiences, eligible apps and section/display order');
    help_check(array_column($set, 'section') === ['milepost', 'milepost', 'desk', 'customer', 'customer', 'customer']
        && array_column($set, 'href') === array_map(static fn($id) => 'help.php#'.$id, $techIds), 'each row carries its section and canonical article ID link');
    help_check(mp_help_link($tech, 'mp-admin-only') === '' && mp_help_link($admin, 'sh-old') === '' && mp_help_link($admin, 'unknown') === '', 'out-of-set links are absent');
    help_check(mp_help_link($tech, 'mp-first') === '<a class="mp-help-link" href="help.php#mp-first" aria-label="Help: Needle &amp; &quot;Tools&quot; &lt;guide&gt;" title="Help: Needle &amp; &quot;Tools&quot; &lt;guide&gt;">?</a>'
        && str_contains(mp_help_link($admin, 'mp-admin-only'), 'href="help.php#mp-admin-only"'), 'accessible links escape titles and resolve for the right person');
    foreach ([
        [['owner_admin'], 'For owners and admins'], [['employee'], 'For employees'], [['viewer'], 'For viewers'],
        [['employee', 'owner_admin'], 'For owners, admins and employees'], [['viewer', 'owner_admin'], 'For owners, admins and viewers'],
        [['viewer', 'employee'], 'For employees and viewers'], [$everyone, 'For everyone'],
    ] as [$audiences, $label]) help_check(mp_help_customer_audience($audiences) === $label, $label);

    foreach (['tech', 'admin'] as $role) {
        [$status, $html] = help_test_request($dir, $role, 'POST', $valid, ['role' => 'admin', 'q' => 'ignore-url-query']);
        $dom = help_dom($html);
        help_check($status === 200 && help_values($dom, '//title|//h1') === ['Help', 'Help']
            && str_contains($html, 'Step-by-step guides for Milepost, the Safeharbor desk and the apps your clients use.'), "$role Help heading and summary");
        $form = '//form[@method="post" and @action="help.php" and @role="search"]';
        help_check(help_values($dom, $form.'//input[@type="hidden" and @name="csrf"]/@value') === ['test-session-token']
            && help_values($dom, $form.'//label[@for="help-q"]') === ['Search help']
            && help_values($dom, $form.'//input[@id="help-q" and @name="q" and @type="search" and @maxlength="100" and @autocomplete="off"]/@value') === ['needle']
            && help_values($dom, $form.'//button[@type="submit"]') === ['Search'], "$role search form");
        $ids = help_values($dom, '//*[@id]/@id');
        help_check(count($ids) === count(array_unique($ids)) && !in_array('shared', $ids, true), "$role uses unique article IDs across indexes with a shared anchor");
        $expected = $role === 'admin' ? $adminIds : $techIds;
        $articleIds = help_values($dom, '//article/@id');
        help_check(count($articleIds) === count($expected) && !array_diff($expected, $articleIds)
            && count(help_values($dom, '//article/h2')) === count($articleIds), "$role renders every eligible article once with an h2");
        $results = '//section[@id="help-results"]';
        $hits = $role === 'admin' ? ['id-needle', 'mp-first', 'mp-admin-only', 'desk-shared'] : ['id-needle', 'mp-first', 'desk-shared'];
        help_check(help_values($dom, $results.'/h2') === ['Search results']
            && help_values($dom, $results.'//a/@href') === array_map(static fn($id) => 'help.php#'.$id, $hits), "$role search finds only eligible staff and customer guides");
        help_check($role === 'admin' || (!str_contains($html, 'mp-admin-only') && !str_contains($html, 'Needle for approvals')), 'no admin-only ID or title leaks to a technician');
        foreach (['drafted_by', 'approved_by', 'last_verified', 'opus-5.5', 'gpt-6.2-astra', 'keywords', 'private-keyword-marker',
            'private-ui-marker', 'private-audience-marker', 'mp-books', 'other-staff', 'sh-old', 'ignore-url-query'] as $hidden) {
            help_check(!str_contains($html, $hidden), "$role hides $hidden");
        }
        $toc = '//nav[@aria-label="Contents"]';
        help_check(help_values($dom, $toc.'//a') === ['Milepost', 'Safeharbor desk', 'Customer guides']
            && help_values($dom, '//section[article]/h2') === ['Milepost', 'Safeharbor desk', 'Customer guides']
            && help_values($dom, '//section/h3') === ['8 West ID', 'Safeharbor portal', 'Westy Companion'], "$role contents and section order");
        foreach (help_values($dom, $toc.'//a/@href') as $href) {
            help_check(str_starts_with($href, '#') && in_array(substr($href, 1), $ids, true), "$role contents link resolves");
        }
        help_check(help_values($dom, '//article[@id="id-needle"]/p[1]') === ['For owners and admins']
            && help_values($dom, '//article[@id="sh-support"]/p[1]') === ['For employees and viewers']
            && help_values($dom, '//article[@id="co-shared"]/p[1]') === ['For everyone'], "$role sees who each customer guide is for");
        help_check(str_contains($html, '<h2>Needle &amp; &quot;Tools&quot; &lt;guide&gt;</h2>')
            && str_contains($html, '<p>Read &lt;this&gt; &amp; continue.</p>')
            && str_contains($html, '<p>Open <strong>Tools &amp; &lt;more&gt;</strong>.</p><ol><li>Read <code>&lt;label&gt;</code>.</li><li>Choose <strong>Next</strong>.</li></ol>')
            && str_contains($html, '<p>Read <strong>Help</strong> for <code>details</code>.</p>'), "$role escapes titles, summaries, text and formatted blocks");
    }

    help_check(help_test_request($dir, 'viewer', 'POST', $valid + ['role' => 'admin'], ['role' => 'admin']) === [403, 'Unavailable'], 'non-staff receive 403 before search or shell rendering');
    help_check(help_test_request($dir, 'tech', 'PUT') === [405, 'Method not allowed'], 'only GET and POST are served');
    [, $getHtml] = help_test_request($dir, 'tech', 'GET', [], ['q' => 'Needle for approvals', 'role' => 'admin']);
    help_check(!str_contains($getHtml, 'help-results') && !str_contains($getHtml, 'mp-admin-only') && !str_contains($getHtml, 'Needle for approvals'), 'GET cannot supply search text or a role');
    foreach ([[], ['csrf' => 'test-session-token'], ['q' => 'needle'], ['csrf' => 'stale'] + $valid,
        ['q' => ['needle']] + $valid, ['csrf' => ['test-session-token']] + $valid, $valid + ['role' => 'admin']] as $bad) {
        [, $html] = help_test_request($dir, 'tech', 'POST', $bad);
        help_check(str_contains($html, 'Search could not run. Reload the page and try again.') && !str_contains($html, 'id="help-results"')
            && str_contains($html, '<article id="mp-first">') && !str_contains($html, 'mp-admin-only'), 'malformed, forged and stale searches keep the technician page');
    }
    [, $html] = help_test_request($dir, 'tech', 'POST', $valid, [], ['extra' => ['name' => 'sample.txt']]);
    help_check(str_contains($html, 'Search could not run. Reload the page and try again.'), 'extra file fields are rejected');
    [, $html] = help_test_request($dir, 'tech', 'POST', ['csrf' => 'test-session-token', 'q' => '"<unmatched>"']);
    help_check(str_contains($html, 'No guide matches that. Try different words, or ask Westy.') && str_contains($html, 'value="&quot;&lt;unmatched&gt;&quot;"'), 'escaped unmatched query with fixed results wording');
    [, $html] = help_test_request($dir, 'tech', 'POST', ['q' => str_repeat('é', 101)] + $valid);
    help_check(help_values(help_dom($html), '//input[@id="help-q"]/@value') === [str_repeat('é', 100)], 'the server limits search to 100 characters');

    foreach (['customer' => $customer, 'staff' => $staff] as $name => $rows) {
        file_put_contents($root.'/'.$name.'/'.$name.'-index.json', ' ', FILE_APPEND);
        help_catalog_use_dir($root);
        [$status, $html] = help_test_request($dir, 'admin', 'POST', $valid);
        help_check(mp_help_set($admin) === [] && mp_help_link($admin, 'mp-first') === '', "a damaged $name index suppresses the entire set");
        help_check($status === 200 && str_contains($html, '<h1>Help</h1>') && str_contains($html, 'Help is unavailable right now.')
            && !str_contains($html, '<article') && !str_contains($html, 'id="help-results"'), "a damaged $name index leaves the page available without partial results");
        help_test_install($root, $name, $rows);
    }
    help_test_install($root, 'staff', []);
    [, $html] = help_test_request($dir, 'tech');
    help_check(help_values(help_dom($html), '//article/@id') === ['id-needle', 'sh-support', 'co-shared']
        && !str_contains($html, 'Help is unavailable right now.'), 'a valid empty staff index still serves all non-legacy customer guides');
    $many = [];
    for ($i = 1; $i <= 12; $i++) $many[] = help_test_row('mp-guide-'.$i, 'milepost', ['technician'], $i, ['title' => 'Needle guide '.$i]);
    help_test_install($root, 'staff', $many);
    [, $html] = help_test_request($dir, 'tech', 'POST', $valid);
    help_check(count(help_values(help_dom($html), '//section[@id="help-results"]//a')) === 10, 'search returns at most ten guides');
    help_test_install($root, 'staff', $staff);
    foreach (['mp-first', 'mp-admin-only', 'help-q', 'help-results'] as $collision) {
        help_test_install($root, 'customer', [help_test_row($collision, 'id', $everyone, 1)]);
        help_check(mp_help_set($tech) === [], 'the combined page refuses an ambiguous ID '.$collision);
    }
} finally {
    help_catalog_use_dir(null);
    foreach (['staff', 'customer'] as $name) {
        foreach ([$name.'-index.json', 'help-manifest.json'] as $file) {
            $path = $root.'/'.$name.'/'.$file;
            if (is_file($path)) unlink($path);
        }
    }
    foreach (['public/help.php', 'lib/render.php', 'lib/help_page.php', 'lib/help_catalog.php'] as $file) {
        if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    }
    foreach ([$root.'/staff', $root.'/customer', $root, $dir.'/public', $dir.'/lib', $dir] as $path) {
        if (is_dir($path)) rmdir($path);
    }
}

echo "$checks Help page checks passed\n";
