<?php
/**
 * Home's first-run steps (resources/views/home_first_steps.php): what an administrator and a technician
 * see before the workspace has a computer. Renders the real view with e(); no database.
 * Also checks that index.php shows the steps only in the first-run case and keeps the pinned strings.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$failed = 0; $passed = 0;
function steps_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}
function steps_render(bool $canAddClient, bool $hasClient): string {
    $inviteUrl = 'https://id.example.test/users.php';
    ob_start();
    require dirname(__DIR__) . '/resources/views/home_first_steps.php';
    return (string)ob_get_clean();
}
/** The <li> for step $n (1-based). */
function steps_item(string $html, int $n): string {
    preg_match_all('#<li\b.*?</li>#s', $html, $m);
    return $m[0][$n - 1] ?? '';
}

// Administrator, no client yet.
$h = steps_render(true, false);
$one = steps_item($h, 1); $two = steps_item($h, 2); $three = steps_item($h, 3);
steps_check('three steps in order', substr_count($h, '<li') === 3
    && strpos($h, 'Add a client') < strpos($h, 'Connect its first computer')
    && strpos($h, 'Connect its first computer') < strpos($h, 'Invite your team'));
steps_check('admin, no client: step 1 is current with the Add client button',
    str_contains($one, 'class="is-now"') && str_contains($one, 'class="btn-primary btn-sm" href="clients.php?add=1">Add client</a>'));
steps_check('admin, no client: step 1 explains what a client is', str_contains($one, 'A client is a business you support.'));
steps_check('admin, no client: step 2 offers Add computer as a secondary button',
    str_contains($two, 'class="btn-ghost btn-sm" href="deploy.php">Add computer</a>') && !str_contains($two, 'is-now'));
steps_check('admin: step 3 is optional with the invite link',
    str_contains($three, '<span class="tag">Optional</span>')
    && str_contains($three, 'href="https://id.example.test/users.php"') && str_contains($three, '>Invite a teammate</a>'));
steps_check('exactly one primary button', substr_count($h, 'btn-primary') === 1);

// Administrator with a client and no computer.
$h = steps_render(true, true);
$one = steps_item($h, 1); $two = steps_item($h, 2);
steps_check('admin with a client: step 1 is done, with no button',
    str_contains($one, 'class="is-done"') && str_contains($one, '✓') && str_contains($one, '<span class="sr-only">Done: </span>')
    && !str_contains($one, 'href='));
steps_check('admin with a client: step 2 is current and its button is primary',
    str_contains($two, 'class="is-now"') && str_contains($two, 'class="btn-primary btn-sm" href="deploy.php">Add computer</a>'));
steps_check('step 2 never shows as done', !str_contains($two, 'is-done'));
steps_check('exactly one primary button once a client exists', substr_count($h, 'btn-primary') === 1);

// Technician, no client.
$h = steps_render(false, false);
$one = steps_item($h, 1); $three = steps_item($h, 3);
steps_check('technician: step 1 asks for an administrator and has no button',
    str_contains($one, 'Ask an administrator to add the client first.') && !str_contains($one, 'href='));
steps_check('technician: step 3 has no invite button', !str_contains($three, 'href=') && str_contains($three, 'Each person signs in with their own 8 West ID account.'));
steps_check('technician: no Add client link anywhere', !str_contains($h, 'clients.php'));
steps_check('every interpolated URL is escaped', !str_contains(steps_render(true, false), '<?='));

// index.php wires the view only for the first-run case and keeps what other tests read.
$index = (string)file_get_contents(dirname(__DIR__) . '/public/index.php');
steps_check('index.php shows the steps only when there is no computer yet',
    preg_match("#if \(\\\$showFirstComputer\): \?>.*?home_first_steps\.php.*?<\?php else: \?>#s", $index) === 1);
steps_check('index.php keeps the first-run title', str_contains($index, 'Let’s connect your first computer.'));
foreach (['Start here', 'Continue setup', 'Your clients'] as $pinned) steps_check("index.php keeps '$pinned'", str_contains($index, $pinned));
$clients = substr($index, (int)strpos($index, '<section class="home-clients"'));
$clients = substr($clients, 0, (int)strpos($clients, '</section>'));
steps_check('the Your clients section gains nothing new', !str_contains($clients, 'home_first_steps') && !str_contains($clients, 'Invite'));

echo $failed === 0 ? "HOME FIRST STEPS TESTS: $passed passed, 0 failed\n" : "HOME FIRST STEPS TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
