<?php
/**
 * csrf_check() (lib/auth.php): a form token that is not one string is refused like a wrong one, with a 403,
 * never a 500; and a session that was never issued a token accepts nothing, an empty field included. Each case runs the real function, lifted from auth.php, in its own PHP process, because a
 * refusal ends the request. CLI only; no database, no session file, no network.
 *
 *   php portal/tests/csrf_check_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$source = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/auth.php'));
$at = strpos($source, 'function csrf_check(): void');
if ($at === false) { fwrite(STDERR, "auth.php no longer defines csrf_check()\n"); exit(1); }
$open = strpos($source, '{', $at);
for ($i = $open, $depth = 0, $n = strlen($source); $i < $n; $i++) {
    if ($source[$i] === '{') $depth++;
    elseif ($source[$i] === '}' && --$depth === 0) break;
}
$function = substr($source, $at, $i - $at + 1);

$passed = 0; $failed = 0;
/** Run csrf_check() once with this session token and these POST fields; return [status, output]. */
$run = static function ($sessionToken, array $post) use ($function): array {
    $script = "<?php\ndeclare(strict_types=1);\nfunction session_start_secure(): void {}\n" . $function . "\n"
        . '$_SESSION = ' . var_export($sessionToken === null ? [] : ['csrf' => $sessionToken], true) . ";\n"
        . '$_POST = ' . var_export($post, true) . ";\n"
        . "register_shutdown_function(static function (): void { echo \"\\n__STATUS__\" . (http_response_code() ?: 200); });\n"
        . "csrf_check();\necho 'ACCEPTED';\n";
    $file = tempnam(sys_get_temp_dir(), 'mp-csrf-');
    file_put_contents($file, $script);
    $pipes = [];
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    @unlink($file);
    $status = preg_match('/__STATUS__(\d+)/', (string)$out, $m) === 1 ? (int)$m[1] : 0;
    return [$status, (string)$out, (string)$err];
};
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "ok $name\n"; } else { $failed++; fwrite(STDERR, "FAIL $name\n"); }
};

$token = str_repeat('a1', 16);
[$s, $o, $e] = $run($token, ['csrf' => $token]);
$check('the session\'s own token is accepted', $s === 200 && str_contains($o, 'ACCEPTED') && $e === '');
[$s, $o, $e] = $run($token, ['csrf' => 'wrong']);
$check('a wrong token is refused with a 403', $s === 403 && !str_contains($o, 'ACCEPTED') && $e === '');
[$s, $o, $e] = $run($token, []);
$check('a missing token is refused with a 403', $s === 403 && !str_contains($o, 'ACCEPTED') && $e === '');
foreach (['csrf[]=x' => ['csrf' => ['x']], 'csrf[a]=token' => ['csrf' => ['a' => $token]], 'a number' => ['csrf' => 12345]] as $what => $post) {
    [$s, $o, $e] = $run($token, $post);
    $check("a token that is not one string ($what) is refused with a 403, not a 500", $s === 403 && !str_contains($o, 'ACCEPTED')
        && !str_contains($e . $o, 'TypeError') && !str_contains($e . $o, 'Fatal'));
}
[$s, $o, $e] = $run(['not', 'a', 'string'], ['csrf' => 'x']);
$check('a session token that is not one string refuses every request, without a 500', $s === 403 && !str_contains($e . $o, 'Fatal'));

// A session that was never issued a token accepts nothing: '' equals '', so without this an empty or missing
// field would pass there (a forged sign-in into a fresh session, for one).
foreach (['no token issued, an empty field' => [null, ['csrf' => '']], 'no token issued, no field' => [null, []],
    'an empty token, an empty field' => ['', ['csrf' => '']], 'no token issued, any field' => [null, ['csrf' => 'x']]] as $what => [$session, $post]) {
    [$s, $o, $e] = $run($session, $post);
    $check("$what is refused with a 403", $s === 403 && !str_contains($o, 'ACCEPTED') && !str_contains($e . $o, 'Fatal'));
}

echo "CSRF CHECK TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
