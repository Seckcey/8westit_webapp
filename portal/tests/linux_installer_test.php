<?php
declare(strict_types=1);
/** Pure Linux delivery/bootstrap contract. No database, package install, network, or systemd call. */

require_once __DIR__ . '/../lib/linux_installer.php';

$pass = 0; $fail = 0;
function li_check(bool $condition, string $name): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}
function li_throws(callable $call): bool
{
    try { $call(); } catch (InvalidArgumentException|LogicException $e) { return true; }
    return false;
}

$a = str_repeat('a', 64);
$b = str_repeat('b', 64);
$ticket = 'v1.Purpose_Safe-Ticket.signature';
$sourceCommit = str_repeat('c', 40);
$updatePublicKey = base64_encode(str_repeat("\x42", 32));
$cfg = ['package_version' => '0.1.0-1', 'sha256_amd64' => strtoupper($a), 'sha256_arm64' => $b];
li_check(mp_linux_delivery_enabled(['enabled' => true])
    && !mp_linux_delivery_enabled(['enabled' => false])
    && !mp_linux_delivery_enabled(['enabled' => 'false'])
    && !mp_linux_delivery_enabled(['enabled' => 1])
    && !mp_linux_delivery_enabled([])
    && !mp_linux_delivery_enabled(null),
    'A1 delivery enables only for the literal boolean true');
li_check(mp_linux_package_version($cfg) === '0.1.0-1'
    && mp_linux_package_sha256($cfg, 'amd64') === $a
    && mp_linux_package_sha256($cfg, 'arm64') === $b,
    'A2 release version and both architecture pins normalize exactly');
li_check(mp_linux_package_sha256($cfg, 'i386') === null
    && mp_linux_package_sha256(['sha256_amd64' => 'abc'], 'amd64') === null
    && mp_linux_package_version(['package_version' => '../bad']) === null,
    'A3 unknown architectures and malformed release evidence fail closed');

$script = mp_linux_installer_script('https://support.example.test/milepost', $ticket, '0.1.0-1', $a, $b, $updatePublicKey, $sourceCommit);
li_check(substr_count($script, $ticket) === 1
    && str_contains($script, "TICKET='$ticket'")
    && !preg_match('#https://[^\s"\']+[?&](?:ticket|auth|key)=#i', $script),
    'B1 install ticket appears only in a shell variable and never in a URL');
li_check(str_contains($script, 'curl --proto \'=https\' --config -')
    && str_contains($script, 'header = "Authorization: Milepost-Install ${TICKET}"')
    && !preg_match('/curl[^\n]*(?:-H|--header)[^\n]*TICKET/', $script),
    'B2 ticket reaches curl over stdin configuration rather than process argv');
li_check(!str_contains($script, '/usr/bin/printf')
    && !preg_match('#/usr/bin/[A-Za-z0-9._-]+[^\n]*"\$KEY"#', $script)
    && str_contains($script, 'printf \'{\\n  "portal_url"')
    && str_contains($script, '> "$CONFIG_TMP"'),
    'B3 enrollment key reaches only Bash builtin printf and never external-process argv');
li_check(str_contains($script, '[ -L "$CONFIG_PATH" ]')
    && str_contains($script, "root:milepost-agent:640")
    && str_contains($script, 'mktemp "${CONFIG_DIR}/.config.json.XXXXXX"')
    && str_contains($script, '/usr/bin/mv -T -- "$CONFIG_TMP" "$CONFIG_PATH"')
    && str_contains($script, 'Refusing to overwrite'),
    'B4 identity creation is symlink-aware, permission-pinned, temporary, and atomic');
li_check(str_contains($script, 'dpkg-deb --contents "$DEB"')
    && str_contains($script, 'Package safety verification failed')
    && str_contains($script, 'CONFIG_SHA_BEFORE')
    && str_contains($script, 'Preserving the existing device identity configuration'),
    'B5 package/config collision and existing-identity mutation are refused');
li_check(str_contains($script, 'EXPECTED_SHA_AMD64')
    && str_contains($script, 'EXPECTED_SHA_ARM64')
    && str_contains($script, 'dpkg-deb --field "$DEB" Package')
    && str_contains($script, 'dpkg-deb --field "$DEB" Version')
    && str_contains($script, 'dpkg-deb --field "$DEB" Architecture'),
    'B6 architecture hash and Debian metadata are verified before installation');
li_check(str_contains($script, "CONFIG_DIR='/etc/milepost-agent'")
    && str_contains($script, '/usr/bin/systemctl is-failed --quiet milepost-agent.service')
    && str_contains($script, '/usr/bin/systemctl reset-failed milepost-agent.service')
    && str_contains($script, '/usr/bin/systemctl enable --now milepost-agent.service')
    && strpos($script, '/usr/bin/systemctl reset-failed milepost-agent.service')
        < strpos($script, '/usr/bin/systemctl enable --now milepost-agent.service')
    && str_contains($script, 'for _attempt in {1..20}'),
    'B7 install destination, failed-state recovery, and bounded service readiness check are explicit');
li_check(str_contains($script, '# shellcheck disable=SC2329  # invoked indirectly by the EXIT trap below')
    && str_contains($script, 'trap cleanup EXIT'),
    'B7a the only rendered ShellCheck suppression is bound to the explicit EXIT-trap cleanup');
li_check(!preg_match('/(?:echo|printf)[^\n]*(?:TICKET|KEY).*>&2/', $script)
    && !str_contains($script, 'set -x'),
    'B8 installer has no ticket/key logging or shell trace path');
li_check(str_contains($script, "UPDATE_PUBLIC_KEY='$updatePublicKey'")
    && str_contains($script, "SOURCE_COMMIT='$sourceCommit'")
    && str_contains($script, 'UPDATE_KEY_PATH="${CONFIG_DIR}/update-public-key"')
    && str_contains($script, '/usr/bin/mv -T -- "$UPDATE_KEY_TMP" "$UPDATE_KEY_PATH"')
    && str_contains($script, "'root:root:600:1'")
    && str_contains($script, '/usr/bin/dpkg --force-confold --install "$DEB"'),
    'B9 the canonical trust anchor is installed atomically and package upgrades preserve root policy');
li_check(str_contains($script, 'milepost.linux_rollback.v1')
    && str_contains($script, '"source_commit":"%s"')
    && str_contains($script, '"${UPDATER_DIR}/installed.json"'),
    'B10 rollback metadata binds the cached package hash, architecture, version, and source commit');

li_check(li_throws(fn() => mp_linux_installer_script('http://example.test', $ticket, '0.1.0-1', $a, $b, null, $sourceCommit))
    && li_throws(fn() => mp_linux_installer_script('https://example.test', 'bad ticket', '0.1.0-1', $a, $b, null, $sourceCommit))
    && li_throws(fn() => mp_linux_installer_script('https://example.test', $ticket, '../1', $a, $b, null, $sourceCommit))
    && li_throws(fn() => mp_linux_installer_script('https://example.test', $ticket, '0.1.0-1', 'bad', $b, null, $sourceCommit)),
    'C1 unsafe origins, ticket shapes, versions, and hashes are rejected');
li_check(li_throws(fn() => mp_linux_installer_script('https://example.test', $ticket, '0.1.0-1', $a, $b, 'bad', $sourceCommit))
    && li_throws(fn() => mp_linux_installer_script('https://example.test', $ticket, '0.1.0-1', $a, $b, $updatePublicKey, 'bad')),
    'C1a malformed update trust anchors and source commits are rejected');

if (PHP_OS_FAMILY === 'Windows') {
    li_check(true, 'C2 rendered bash syntax is checked by the Linux CI runner (local Windows skip)');
} else {
    $tmp = tempnam(sys_get_temp_dir(), 'milepost-linux-installer-');
    $syntaxOk = false;
    if (is_string($tmp)) {
        file_put_contents($tmp, $script);
        $command = '/bin/bash -n ' . escapeshellarg($tmp) . ' 2>&1';
        exec($command, $output, $status);
        $syntaxOk = $status === 0;
        @unlink($tmp);
    }
    li_check($syntaxOk, 'C2 rendered Linux installer passes bash -n');
}

echo "\n" . ($fail === 0 ? 'LINUX INSTALLER TESTS PASSED' : 'LINUX INSTALLER TESTS FAILED')
    . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
