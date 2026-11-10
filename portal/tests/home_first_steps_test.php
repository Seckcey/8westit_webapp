<?php
/**
 * Home's first-run steps (resources/views/home_first_steps.php and mp_home_first_step_clients() in
 * lib/home.php): what an administrator and a technician see before the workspace has a computer.
 * Renders the real view with e(); no database. Also checks that index.php shows the steps only in the
 * first-run case, uses the helper, and keeps the pinned strings.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/home.php';
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$failed = 0; $passed = 0;
function steps_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}
function steps_render(bool $canAddClient, bool $hasClient, bool $clientsKnown = true,
                      string $inviteUrl = 'https://id.example.test/users.php'): string {
    ob_start();
    require dirname(__DIR__) . '/resources/views/home_first_steps.php';
    return (string)ob_get_clean();
}
/** The <li> for step $n (1-based). */
function steps_item(string $html, int $n): string {
    preg_match_all('#<li\b.*?</li>#s', $html, $m);
    return $m[0][$n - 1] ?? '';
}

// The step 1 rule, from snapshot-shaped data.
$reserved = ['id' => 1, 'name' => 'House', 'setup_allowed' => false];
$ordinary = ['id' => 2, 'name' => 'Example Dental', 'setup_allowed' => true];
$state = static fn(array $clients, bool $loaded = true): array
    => mp_home_first_step_clients(['clients' => $clients, 'sources' => ['clients' => $loaded]]);
steps_check('no client: step 1 not done', $state([]) === ['known' => true, 'has_client' => false]);
steps_check('only the reserved house row: step 1 not done', $state([$reserved]) === ['known' => true, 'has_client' => false]);
steps_check('a client that can take a computer: step 1 done', $state([$reserved, $ordinary]) === ['known' => true, 'has_client' => true]);
steps_check('client list did not load: nothing claimed, even with clients present',
    $state([$ordinary], false) === ['known' => false, 'has_client' => false]);
steps_check('missing source flag counts as not loaded', mp_home_first_step_clients(['clients' => [$ordinary]]) === ['known' => false, 'has_client' => false]);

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

// Client list did not load: step 1 claims nothing, for both roles.
foreach ([true, false] as $isAdmin) {
    $who = $isAdmin ? 'admin' : 'technician';
    $h = steps_render($isAdmin, true, false);   // has_client is ignored when the list did not load
    $one = steps_item($h, 1);
    steps_check("$who, list not loaded: no done mark, no current mark, no button",
        !str_contains($one, 'is-done') && !str_contains($one, 'is-now') && !str_contains($one, '✓')
        && !str_contains($one, 'Done: ') && !str_contains($one, 'href='));
    steps_check("$who, list not loaded: says so",
        str_contains($one, 'The client list could not load. Refresh to try again.')
        && !str_contains($one, 'Ask an administrator to add the client first.'));
    steps_check("$who, list not loaded: step 2 is not promoted", !str_contains(steps_item($h, 2), 'is-now') && !str_contains($h, 'btn-primary'));
}

// Technician, no client.
$h = steps_render(false, false);
$one = steps_item($h, 1); $three = steps_item($h, 3);
steps_check('technician: step 1 asks for an administrator and has no button',
    str_contains($one, 'Ask an administrator to add the client first.') && !str_contains($one, 'href='));
steps_check('technician: step 3 has no invite button', !str_contains($three, 'href=') && str_contains($three, 'Each person signs in with their own 8 West ID account.'));
steps_check('technician: no Add client link anywhere', !str_contains($h, 'clients.php'));

// The invite URL is escaped, not printed raw.
$h = steps_render(true, false, true, 'https://id.example.test/users.php?x="><script>');
steps_check('the invite URL is HTML-escaped',
    str_contains($h, 'href="https://id.example.test/users.php?x=&quot;&gt;&lt;script&gt;"') && !str_contains($h, '"><script>'));

// index.php wires the view only for the first-run case and keeps what other tests read.
$index = (string)file_get_contents(dirname(__DIR__) . '/public/index.php');
steps_check('index.php shows the steps only when there is no computer yet',
    preg_match("#if \(\\\$showFirstComputer\): \?>.*?home_first_steps\.php.*?<\?php else: \?>#s", $index) === 1);
steps_check('index.php takes step 1 from mp_home_first_step_clients()',
    str_contains($index, "['known' => \$clientsKnown, 'has_client' => \$hasClient] = mp_home_first_step_clients(\$home);"));
steps_check('index.php keeps the first-run title', str_contains($index, 'Let’s connect your first computer.'));
foreach (['Start here', 'Continue setup', 'Your clients'] as $pinned) steps_check("index.php keeps '$pinned'", str_contains($index, $pinned));
$clients = substr($index, (int)strpos($index, '<section class="home-clients"'));
$clients = substr($clients, 0, (int)strpos($clients, '</section>'));
steps_check('the Your clients section gains nothing new', !str_contains($clients, 'home_first_steps') && !str_contains($clients, 'Invite'));

echo $failed === 0 ? "HOME FIRST STEPS TESTS: $passed passed, 0 failed\n" : "HOME FIRST STEPS TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
