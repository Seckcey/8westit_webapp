<?php

declare(strict_types=1);

use EightWest\MilepostFeedConfigOneShot\AtomicPort;
use EightWest\MilepostFeedConfigOneShot\Controller;
use EightWest\MilepostFeedConfigOneShot\FilePort;
use EightWest\MilepostFeedConfigOneShot\InheritedIdConfigSource;
use EightWest\MilepostFeedConfigOneShot\MachinePort;
use EightWest\MilepostFeedConfigOneShot\OperationPaths;
use EightWest\MilepostFeedConfigOneShot\ReleasePolicy;
use EightWest\MilepostFeedConfigOneShot\RepairFailure;
use EightWest\MilepostFeedConfigOneShot\Snapshot;

require dirname(__DIR__) . '/Controller.php';

final class TestFailure extends RuntimeException
{
}

final class SkippedTest extends RuntimeException
{
}

if (($argv[1] ?? null) === '--native-id-lock-child') {
    $outer = (string) ($argv[2] ?? '');
    $inner = (string) ($argv[3] ?? '');
    $temporary = (string) ($argv[4] ?? '');
    try {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            throw new RuntimeException('native_root_required');
        }
        $proof = new ReflectionMethod(EightWest\MilepostFeedConfigOneShot\Cli::class, 'proveInheritedIdLock');
        $proof->setAccessible(true);
        $outerHandle = $proof->invoke(null, $outer, 9, 'id_release');
        $innerHandle = $proof->invoke(null, $inner, 8, 'id_deploy');
        foreach ([$outer, $inner] as $path) {
            $pipes = [];
            $process = proc_open(
                ['/usr/bin/flock', '-n', $path, '/usr/bin/true'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                '/',
                ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C', 'LC_ALL' => 'C'],
                ['bypass_shell' => true],
            );
            if (!is_resource($process)) {
                throw new RuntimeException('competitor_start_failed');
            }
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) === 0 || $stdout !== '' || $stderr !== '') {
                throw new RuntimeException('inherited_lock_not_contended');
            }
        }
        fclose($innerHandle);
        fclose($outerHandle);
        if (!@unlink($inner) || !@unlink($outer) || !@rmdir($temporary)) {
            throw new RuntimeException('native_fixture_cleanup_failed');
        }
        echo "native-id-lock-proof-ok\n";
        exit(0);
    } catch (Throwable $error) {
        echo "native-id-lock-proof-failed\n";
        exit(1);
    }
}

final class Trace
{
    /** @var list<string> */
    public array $events = [];

    public function add(string $event): void
    {
        $this->events[] = $event;
    }
}

final class FakeFiles implements FilePort
{
    /** @var array<string,array{owner:string,group:string,mode:int}> */
    private array $directories = [];
    /** @var array<string,array{bytes:string,owner:string,group:string,mode:int,dev:int,ino:int,uid:int,gid:int}> */
    private array $files = [];
    private int $nextInode = 100;
    /** @var list<string> */
    public array $writes = [];
    public string $idConfigChainSha256 = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public function __construct(private readonly Trace $trace)
    {
    }

    public function directory(string $path, string $owner, string $group, int $mode): void
    {
        $this->directories[$path] = compact('owner', 'group', 'mode');
    }

    public function seed(
        string $path,
        string $bytes,
        string $owner,
        string $group,
        int $mode,
        ?int $inode = null,
    ): void {
        $this->files[$path] = [
            'bytes' => $bytes,
            'owner' => $owner,
            'group' => $group,
            'mode' => $mode,
            'dev' => 7,
            'ino' => $inode ?? $this->nextInode++,
            'uid' => $this->uid($owner),
            'gid' => $this->gid($group),
        ];
    }

    public function bytes(string $path): string
    {
        if (!isset($this->files[$path])) {
            throw new TestFailure('missing fixture file ' . $path);
        }
        return $this->files[$path]['bytes'];
    }

    public function mutate(string $path, string $bytes): void
    {
        $this->files[$path]['bytes'] = $bytes;
        $this->files[$path]['ino'] = $this->nextInode++;
    }

    public function drop(string $path): void
    {
        unset($this->files[$path]);
    }

    public function exchange(string $left, string $right): void
    {
        if (!isset($this->files[$left], $this->files[$right])) {
            throw new RepairFailure('fixture_exchange_missing');
        }
        [$this->files[$left], $this->files[$right]] = [$this->files[$right], $this->files[$left]];
        $this->trace->add('atomic:exchange');
    }

    public function acquireControllerLock(string $path): mixed
    {
        $this->snapshot($path, 'root', 'root', 0600, 1, 0);
        $this->trace->add('flock:controller');
        return (object) ['path' => $path];
    }

    public function releaseControllerLock(mixed $handle): void
    {
        $this->trace->add('flock:controller-release');
    }

    public function assertDirectory(string $path, string $owner, string $group, int $mode): void
    {
        if (($this->directories[$path] ?? null) !== compact('owner', 'group', 'mode')) {
            throw new RepairFailure('directory_metadata_invalid');
        }
        $this->trace->add('read-dir:' . basename($path));
    }

    public function exists(string $path): bool
    {
        return isset($this->files[$path]) || isset($this->directories[$path]);
    }

    public function listNames(string $directory): array
    {
        $prefix = rtrim($directory, '/') . '/';
        $names = [];
        foreach (array_keys($this->files) as $path) {
            if (str_starts_with($path, $prefix)) {
                $relative = substr($path, strlen($prefix));
                if ($relative !== '' && !str_contains($relative, '/')) {
                    $names[] = $relative;
                }
            }
        }
        sort($names);
        $this->trace->add('inventory');
        return $names;
    }

    public function snapshot(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
        ?int $exactSize = null,
    ): Snapshot {
        $file = $this->files[$path] ?? null;
        if ($file === null
            || $file['owner'] !== $owner
            || $file['group'] !== $group
            || $file['mode'] !== $mode
            || strlen($file['bytes']) > $maxBytes
            || ($exactSize !== null && strlen($file['bytes']) !== $exactSize)) {
            throw new RepairFailure('file_metadata_invalid');
        }
        $this->trace->add('read:' . basename($path));
        return new Snapshot($path, $file['bytes'], hash('sha256', $file['bytes']), [
            'dev' => $file['dev'],
            'ino' => $file['ino'],
            'uid' => $file['uid'],
            'gid' => $file['gid'],
            'mode' => $file['mode'],
            'nlink' => 1,
            'size' => strlen($file['bytes']),
        ]);
    }

    public function snapshotCanonicalIdConfig(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
    ): Snapshot {
        return $this->snapshot($path, $owner, $group, $mode, $maxBytes);
    }

    public function canonicalIdConfigChainSha256(): string
    {
        return $this->idConfigChainSha256;
    }

    public function publishExclusive(
        string $path,
        string $bytes,
        string $owner,
        string $group,
        int $mode,
    ): Snapshot {
        if (isset($this->files[$path])) {
            $existing = $this->snapshot($path, $owner, $group, $mode, strlen($bytes), strlen($bytes));
            if (!hash_equals($bytes, $existing->bytes) || isset($this->files[$path . '.stage'])) {
                throw new RepairFailure('artifact_conflict');
            }
            return $existing;
        }
        $stage = $path . '.stage';
        if (isset($this->files[$stage])) {
            $existing = $this->snapshot($stage, $owner, $group, $mode, strlen($bytes));
            if (!str_starts_with($bytes, $existing->bytes)) {
                throw new RepairFailure('artifact_stage_prefix_mismatch');
            }
            $this->files[$stage]['bytes'] = $bytes;
            $this->trace->add('resume:' . basename($stage));
        } else {
            $this->seed($stage, $bytes, $owner, $group, $mode);
            $this->trace->add('stage:' . basename($stage));
        }
        $this->files[$path] = $this->files[$stage];
        unset($this->files[$stage]);
        $event = 'publish:' . basename($path);
        $this->writes[] = $event;
        $this->trace->add($event);
        return $this->snapshot($path, $owner, $group, $mode, max(1, strlen($bytes)), strlen($bytes));
    }

    public function lockIdentity(string $path, string $token): array
    {
        $role = str_contains($token, '-deploy-') ? 'deploy' : 'pilot';
        return [
            'token' => $token,
            'directory_dev' => 7,
            'directory_ino' => $role === 'deploy' ? 800 : 900,
            'owner_dev' => 7,
            'owner_ino' => $role === 'deploy' ? 801 : 901,
            'uid' => 0,
            'gid' => 0,
        ];
    }

    public function removeExact(
        string $path,
        string $sha256,
        string $owner,
        string $group,
        int $mode,
    ): void {
        $snapshot = $this->snapshot($path, $owner, $group, $mode, 8_388_608);
        if (!hash_equals($sha256, $snapshot->sha256)) {
            throw new RepairFailure('artifact_remove_refused');
        }
        unset($this->files[$path]);
        $event = 'remove:' . basename($path);
        $this->writes[] = $event;
        $this->trace->add($event);
    }

    public function sync(string $path): void
    {
        $this->trace->add('sync:' . basename($path));
    }

    private function uid(string $owner): int
    {
        return ['root' => 0, 'ubuntu' => 1000, 'mpdeploy' => 1001][$owner] ?? 9999;
    }

    private function gid(string $group): int
    {
        return ['root' => 0, 'www-data' => 33, 'mpdeploy' => 1001][$group] ?? 9999;
    }
}

final class FakeAtomic implements AtomicPort
{
    public string $deploy = 'absent';
    public string $pilot = 'absent';
    public bool $failPilotAcquire = false;

    public function __construct(
        private readonly FakeFiles $files,
        private readonly OperationPaths $paths,
        private readonly Trace $trace,
        private readonly string $toolRevision,
        private readonly string $readinessSha256,
    ) {
    }

    public function status(): array
    {
        $this->trace->add('atomic:status:' . $this->deploy . ':' . $this->pilot);
        return ['deploy_lock' => $this->deploy, 'pilot_lock' => $this->pilot];
    }

    public function initLocks(): void
    {
        $this->trace->add('atomic:init-locks');
        $deployToken = implode('', ['mp-feed-config-20260830-deploy-', str_repeat('a', 64)]);
        $pilotToken = implode('', ['mp-feed-config-20260830-pilot-', str_repeat('b', 64)]);
        $raw = json_encode([
            'schema' => '8west.milepost.feed-config-repair.locks.v2',
            'operation_id' => Controller::OPERATION_ID,
            'tool_revision' => $this->toolRevision,
            'readiness_sha256' => $this->readinessSha256,
            'uid' => 0,
            'gid' => 0,
            'deploy_token' => $deployToken,
            'pilot_token' => $pilotToken,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $this->files->publishExclusive($this->paths->locksJson, $raw, 'root', 'root', 0600);
    }
    public function acquireDeploy(): void
    {
        if (!$this->files->exists($this->paths->locksJson)) {
            throw new RepairFailure('fixture_locks_missing');
        }
        $this->deploy = 'owned';
        $this->trace->add('atomic:acquire-deploy');
    }
    public function acquirePilot(): void
    {
        if ($this->deploy !== 'owned') {
            throw new RepairFailure('fixture_lock_order');
        }
        if ($this->failPilotAcquire) {
            throw new RepairFailure('fixture_pilot_acquire_failed');
        }
        $this->pilot = 'owned';
        $this->trace->add('atomic:acquire-pilot');
    }
    public function exchangeApply(): void
    {
        $this->trace->add('atomic:exchange-apply');
        $this->files->exchange($this->paths->milepostConfig, $this->paths->swap);
    }
    public function exchangeRollback(): void
    {
        $this->trace->add('atomic:exchange-rollback');
        $this->files->exchange($this->paths->milepostConfig, $this->paths->swap);
    }
    public function sealFinalize(): void { $this->seal('finalize'); }
    public function sealRollback(): void { $this->seal('rollback'); }
    public function sealAbort(): void { $this->seal('abort'); }
    public function closeDeploy(): void
    {
        if (!$this->files->exists($this->paths->terminalReceipt)) {
            throw new RepairFailure('fixture_terminal_required');
        }
        if ($this->pilot !== 'absent') {
            throw new RepairFailure('fixture_close_order');
        }
        $this->deploy = 'absent';
        $this->trace->add('atomic:close-deploy');
    }
    public function closePilot(): void
    {
        if (!$this->files->exists($this->paths->terminalReceipt)) {
            throw new RepairFailure('fixture_terminal_required');
        }
        $this->pilot = 'absent';
        $this->trace->add('atomic:close-pilot');
    }

    private function seal(string $outcome): void
    {
        $this->trace->add('atomic:seal-' . $outcome);
        if ($this->files->exists($this->paths->terminalReceipt)) {
            $existing = json_decode($this->files->bytes($this->paths->terminalReceipt), true, 8, JSON_THROW_ON_ERROR);
            if (($existing['outcome'] ?? null) !== $outcome) {
                throw new RepairFailure('fixture_terminal_conflict');
            }
            return;
        }
        if ($outcome === 'abort') {
            if (!in_array($this->files->listNames($this->paths->operationRoot), [
                ['controller.lock', 'locks.json'],
                ['controller.lock', 'locks.json', 'terminal.json.stage'],
            ], true)) {
                throw new RepairFailure('fixture_abort_artifacts_present');
            }
        } elseif ($this->deploy !== 'owned'
            || $this->pilot !== 'owned'
            || !$this->files->exists($this->paths->prepare)) {
            throw new RepairFailure('fixture_seal_state_invalid');
        }
        $locksBytes = $this->files->bytes($this->paths->locksJson);
        $prepareSha = null;
        $configSha = null;
        $configDev = null;
        $configIno = null;
        if ($outcome !== 'abort') {
            $prepareBytes = $this->files->bytes($this->paths->prepare);
            $prepareSha = hash('sha256', $prepareBytes);
            $config = $this->files->snapshot(
                $this->paths->milepostConfig,
                'mpdeploy',
                'www-data',
                0640,
                8_388_608,
            );
            $configSha = $config->sha256;
            $configDev = $config->metadata['dev'];
            $configIno = $config->metadata['ino'];
        }
        $raw = json_encode([
            'schema' => '8west.milepost.feed-config-repair.terminal.v2',
            'operation_id' => Controller::OPERATION_ID,
            'tool_revision' => $this->toolRevision,
            'readiness_sha256' => $this->readinessSha256,
            'outcome' => $outcome,
            'locks_json_sha256' => hash('sha256', $locksBytes),
            'prepare_sha256' => $prepareSha,
            'config_sha256' => $configSha,
            'config_dev' => $configDev,
            'config_ino' => $configIno,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $this->files->publishExclusive($this->paths->terminalReceipt, $raw, 'root', 'root', 0600);
    }
}

final class FakeMachine implements MachinePort
{
    public int $feedCalls = 0;
    public ?int $failFeedAt = null;

    public function __construct(private readonly Trace $trace, private readonly string $secret)
    {
    }

    public function lint(string $path): void { $this->trace->add('machine:lint:' . basename($path)); }
    public function reloadApache(): void { $this->trace->add('machine:reload'); }
    public function publicLogin(string $url): void { $this->trace->add('machine:public'); }
    public function signedFeed(string $url, string $secret): string
    {
        $this->feedCalls++;
        $this->trace->add('machine:feed');
        if (!hash_equals($this->secret, $secret)) {
            throw new RepairFailure('fixture_secret_mismatch');
        }
        if ($this->failFeedAt === $this->feedCalls) {
            throw new RepairFailure('signed_feed_validation_failed');
        }
        return 'versioned';
    }
}

/** @return array{Controller,OperationPaths,FakeFiles,FakeAtomic,FakeMachine,Trace,string,string} */
function fixture(): array
{
    $trace = new Trace();
    $paths = OperationPaths::fixture('/fixture');
    $files = new FakeFiles($trace);
    $files->directory($paths->toolRoot, 'root', 'root', 0700);
    $files->directory($paths->operationRoot, 'root', 'root', 0700);
    $files->seed($paths->controller, '<?php // controller', 'root', 'root', 0600);
    $files->seed($paths->launcher, '#!/bin/bash', 'root', 'root', 0700);
    $files->seed($paths->staticConfig, '<?php // static', 'root', 'root', 0600);
    $files->seed($paths->atomicOps, '# python', 'root', 'root', 0600);
    $files->seed($paths->configSourceExec, '# config source python', 'root', 'root', 0600);
    $files->seed($paths->toolInstaller, '# package installer python', 'root', 'root', 0600);
    $files->seed($paths->controllerLock, '', 'root', 'root', 0600);
    $files->seed($paths->idReleaseLock, '', 'root', 'root', 0600);
    $files->seed($paths->idDeployLock, '', 'root', 'root', 0600);
    $files->seed($paths->receiverScript, '#!/bin/bash receiver', 'mpdeploy', 'mpdeploy', 0755);
    $files->seed($paths->receiverConfig, implode("\n", [
        'MP_PORTAL_ROOT="' . $paths->portalRoot . '"',
        'MP_DOCROOT="' . $paths->documentRoot . '"',
        'MP_BACKUP_ROOT="' . $paths->backupRoot . '"',
        'MP_STATE_FILE="' . $paths->stateFile . '"',
        'MP_BASE_URL="https://support.8westit.com"',
        'MP_LOCK_FILE="' . $paths->deployLock . '"',
        '',
    ]), 'mpdeploy', 'mpdeploy', 0600);
    $revision = str_repeat('a', 40);
    $files->seed($paths->stateFile, $revision . "\n", 'mpdeploy', 'mpdeploy', 0644);
    $auth = "auth-source\n";
    $revocation = "revocation-source\n";
    $pilot = "pilot-source\n";
    $files->seed($paths->authSource, $auth, 'mpdeploy', 'mpdeploy', 0644);
    $files->seed($paths->revocationSource, $revocation, 'mpdeploy', 'mpdeploy', 0644);
    $files->seed($paths->pilotSource, $pilot, 'mpdeploy', 'mpdeploy', 0644);
    $secret = implode('', ['fixture-feed-', 'secret-', '0123456789abcdef']);
    $idConfig = "<?php\nreturn ['suite' => ['sso_secret' => '" . $secret . "']];\n";
    $target = "<?php\nreturn ['suite_sso' => ['token_algorithms' => ['RS256']], 'unrelated' => 7];\n";
    $files->seed($paths->idConfig, $idConfig, 'ubuntu', 'www-data', 0640);
    $files->seed($paths->milepostConfig, $target, 'mpdeploy', 'www-data', 0640);
    $toolRevision = str_repeat('b', 40);
    $release = new ReleasePolicy(
        $revision,
        hash('sha256', $auth), strlen($auth),
        hash('sha256', $revocation), strlen($revocation),
        hash('sha256', $pilot), strlen($pilot),
    );
    $installed = [
        'Controller.php' => [$paths->controller, 'root', 'root', 0600],
        'StaticConfig.php' => [$paths->staticConfig, 'root', 'root', 0600],
        'atomic_ops.py' => [$paths->atomicOps, 'root', 'root', 0600],
        'config_source_exec.py' => [$paths->configSourceExec, 'root', 'root', 0600],
        'install_tool_package.py' => [$paths->toolInstaller, 'root', 'root', 0600],
        'launcher.sh' => [$paths->launcher, 'root', 'root', 0700],
        'receiver.sh' => [$paths->receiverScript, 'mpdeploy', 'mpdeploy', 0755],
    ];
    $destinations = [];
    $evidence = [];
    foreach ($installed as $name => [$path, $owner, $group, $mode]) {
        $snapshot = $files->snapshot($path, $owner, $group, $mode, 1_048_576);
        $destinations[$name] = [
            'destination' => $path,
            'owner' => $owner,
            'group' => $group,
            'mode' => $mode,
            'sha256' => $snapshot->sha256,
            'size' => $snapshot->metadata['size'],
        ];
        $evidence[$name] = ['sha256' => $snapshot->sha256] + $snapshot->metadata;
    }
    $manifestBytes = json_encode([
        'schema' => '8west.milepost.feed-config-repair.install-manifest.v1',
        'tool_revision' => $toolRevision,
        'portal_revision' => $revision,
        'files' => $destinations,
        'receiver_contract' => [
            'command_prefix' => 'milepost-feed-config-',
            'launcher' => $paths->launcher,
            'modes' => ['plan', 'apply', 'finalize', 'recover', 'rollback'],
            'identity_frame' => 'lowercase-hex40-newline-lowercase-hex64-newline',
        ],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    $files->seed($paths->installManifest, $manifestBytes, 'root', 'root', 0600);
    $manifest = $files->snapshot($paths->installManifest, 'root', 'root', 0600, 65_536);
    $receiverConfig = $files->snapshot($paths->receiverConfig, 'mpdeploy', 'mpdeploy', 0600, 262_144);
    $idSnapshot = $files->snapshotCanonicalIdConfig($paths->idConfig, 'ubuntu', 'www-data', 0640, 8_388_608);
    $contractBytes = json_encode([
        'MP_PORTAL_ROOT' => $paths->portalRoot,
        'MP_DOCROOT' => $paths->documentRoot,
        'MP_BACKUP_ROOT' => $paths->backupRoot,
        'MP_STATE_FILE' => $paths->stateFile,
        'MP_BASE_URL' => 'https://support.8westit.com',
        'MP_LOCK_FILE' => $paths->deployLock,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    $readinessBytes = json_encode([
        'schema' => '8west.milepost.feed-config-repair.readiness.v1',
        'tool_revision' => $toolRevision,
        'portal_revision' => $revision,
        'manifest' => ['sha256' => $manifest->sha256] + $manifest->metadata,
        'files' => $evidence,
        'receiver_config' => ['sha256' => $receiverConfig->sha256] + $receiverConfig->metadata,
        'receiver_contract_sha256' => hash('sha256', $contractBytes),
        'id_config' => ['sha256' => $idSnapshot->sha256] + $idSnapshot->metadata,
        'id_config_chain_sha256' => $files->canonicalIdConfigChainSha256(),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    $files->seed($paths->readinessReceipt, $readinessBytes, 'root', 'root', 0600);
    $readinessSnapshot = $files->snapshot($paths->readinessReceipt, 'root', 'root', 0600, 65_536);
    $atomic = new FakeAtomic($files, $paths, $trace, $toolRevision, $readinessSnapshot->sha256);
    $machine = new FakeMachine($trace, $secret);
    $controller = new Controller(
        $paths,
        $release,
        $toolRevision,
        $readinessSnapshot->sha256,
        $files,
        $atomic,
        $machine,
    );
    $trace->events = [];
    return [$controller, $paths, $files, $atomic, $machine, $trace, $secret, $target];
}

function check(bool $condition, string $message = 'check failed'): void
{
    if (!$condition) {
        throw new TestFailure($message);
    }
}

function indexOf(array $events, string $event): int
{
    $index = array_search($event, $events, true);
    if (!is_int($index)) {
        throw new TestFailure('missing trace event ' . $event);
    }
    return $index;
}

function expectReason(string $reason, callable $callback): void
{
    try {
        $callback();
    } catch (RepairFailure $error) {
        check($error->getMessage() === $reason, 'expected ' . $reason . ', got ' . $error->getMessage());
        return;
    }
    throw new TestFailure('expected refusal ' . $reason);
}

function assertEveryInheritedSymlinkRejectsMetadata(string $field): void
{
    $proof = new ReflectionMethod(InheritedIdConfigSource::class, 'isExactSymlink');
    $proof->setAccessible(true);
    $targets = [
        '/srv/8west/apps/ewid/shared/legacy-state-20260830T000000Z/config/config.php',
        '/srv/8west/apps/ewid/releases/legacy-20260830T000000Z',
        '/srv/8west/apps/ewid/shared/config.php',
    ];
    foreach ($targets as $target) {
        $valid = ['mode' => 0120777, 'uid' => 0, 'gid' => 33, 'nlink' => 1];
        check($proof->invoke(null, $valid, $target, $target, 0, 33) === true);
        $invalid = $valid;
        $invalid[$field] = $field === 'nlink' ? 2 : $invalid[$field] + 1;
        check(
            $proof->invoke(null, $invalid, $target, $target, 0, 33) === false,
            'wrong ' . $field . ' accepted for ' . $target,
        );
    }
}

$tests = [];
$tests['fixed production paths include exact canonical locks and isolated roots'] = static function (): void {
    $paths = OperationPaths::production();
    $release = ReleasePolicy::production();
    check($paths->toolRoot === '/srv/8west/apps/milepost/deploy/feed-config-repair-20260830');
    check($paths->operationRoot === '/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830');
    check($paths->deployLock === '/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock');
    check($paths->pilotLock === '/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock');
    check($paths->idReleaseLock === '/srv/8west/apps/.ewid-shared-host-operation.lock');
    check($paths->idDeployLock === '/srv/8west/apps/ewid/.deploy.lock');
    check($release->revision === 'dafa08808d17b84a366f9e18e940f790bcb35bb4');
    check($release->authSha256 === 'c858e12663cc646c8f296e465402574fa8928a98bb446883df84f9e56375ed7f');
    check($release->authSize === 54_160);
    check($release->revocationSha256 === 'ace59516b4b10b670308d0d8f16c0c7f3074728809655b3e4da5d82261e65d69');
    check($release->revocationSize === 23_573);
    check($release->pilotSha256 === '61ec80e250f5fa7c56d5401e5cbbf9fad387c6cf1a9070ded2558e0f507c25c4');
    check($release->pilotSize === 44_728);
};

$tests['all three inherited config symlinks reject a wrong uid'] = static function (): void {
    $source = (string) file_get_contents(dirname(__DIR__) . '/Controller.php');
    check(substr_count($source, 'self::isExactSymlink(') === 3, 'all three reproof call sites required');
    assertEveryInheritedSymlinkRejectsMetadata('uid');
};

$tests['all three inherited config symlinks reject a wrong gid'] = static function (): void {
    assertEveryInheritedSymlinkRejectsMetadata('gid');
};

$tests['all three inherited config symlinks reject nlink greater than one'] = static function (): void {
    assertEveryInheritedSymlinkRejectsMetadata('nlink');
};

$tests['plan refuses a different valid deployed revision without writes'] = static function (): void {
    [$controller, $paths, $files] = fixture();
    $files->mutate($paths->stateFile, str_repeat('b', 40) . "\n");
    expectReason('approved_source_revision_mismatch', static fn () => $controller->run('plan'));
    check($files->writes === []);
};

$tests['every mode refuses whitespace framed portal revisions without writes'] = static function (): void {
    $revision = str_repeat('a', 40);
    $cases = [
        " " . substr($revision, 1) . "\n" => 'deployed_revision_invalid',
        substr($revision, 0, 39) . " \n" => 'deployed_revision_invalid',
        substr($revision, 0, 39) . "\r\n" => 'deployed_revision_invalid',
        substr($revision, 0, 39) . "\n\n" => 'deployed_revision_invalid',
        $revision . "\r\n" => 'file_metadata_invalid',
        $revision . "\n\n" => 'file_metadata_invalid',
    ];
    foreach ($cases as $bytes => $reason) {
        foreach (['plan', 'apply', 'finalize', 'recover', 'rollback'] as $mode) {
            [$controller, $paths, $files] = fixture();
            $files->mutate($paths->stateFile, $bytes);
            expectReason($reason, static fn () => $controller->run($mode));
            check($files->writes === []);
        }
    }
};

$tests['rollback and recover refuse portal drift before touching pending evidence'] = static function (): void {
    foreach (['rollback', 'recover'] as $mode) {
        [$controller, $paths, $files, $atomic] = fixture();
        $controller->run('apply');
        $writes = count($files->writes);
        $files->mutate($paths->stateFile, str_repeat('b', 40) . "\n");
        expectReason('approved_source_revision_mismatch', static fn () => $controller->run($mode));
        check(count($files->writes) === $writes, $mode . ' changed evidence after portal drift');
        check($atomic->deploy === 'owned' && $atomic->pilot === 'owned', $mode . ' released marker evidence');
    }
};

$tests['plan is read only and performs no lock mutation'] = static function (): void {
    [$controller, , $files, , , $trace] = fixture();
    $result = $controller->run('plan');
    check($result['result'] === 'ready');
    check($result['production_write'] === 0);
    check($files->writes === []);
    foreach ($trace->events as $event) {
        check(!str_starts_with($event, 'atomic:acquire'));
        check(!str_starts_with($event, 'atomic:exchange'));
        check(!str_starts_with($event, 'atomic:close'));
        check($event !== 'machine:reload');
    }
};

$tests['apply orders locks, exchange, reload, receipt and leaves locks pending'] = static function (): void {
    [$controller, $paths, $files, $atomic, , $trace, $secret] = fixture();
    $result = $controller->run('apply');
    check($result['result'] === 'pending_human_browser_acceptance', 'apply result');
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned', 'locks owned');
    check(str_contains($files->bytes($paths->milepostConfig), $secret), 'target patched');
    check(!str_contains($files->bytes($paths->pendingReceipt), $secret), 'pending redacted');
    check(indexOf($trace->events, 'atomic:init-locks') < indexOf($trace->events, 'atomic:acquire-deploy'), 'init before deploy');
    check(indexOf($trace->events, 'atomic:acquire-deploy') < indexOf($trace->events, 'atomic:acquire-pilot'), 'deploy before pilot');
    $stateReads = array_keys($trace->events, 'read:current.sha', true);
    check(count($stateReads) >= 2, 'fixed layout and locked source revision must both be checked');
    check(indexOf($trace->events, 'atomic:acquire-pilot') < max($stateReads), 'pilot before locked source state');
    check(indexOf($trace->events, 'read:auth.php') < indexOf($trace->events, 'read:config.php'), 'sources before config');
    check(indexOf($trace->events, 'atomic:acquire-pilot') < indexOf($trace->events, 'atomic:exchange-apply'), 'pilot before exchange');
    check(indexOf($trace->events, 'atomic:exchange-apply') < indexOf($trace->events, 'machine:reload'), 'exchange before reload');
    check(indexOf($trace->events, 'machine:reload') < indexOf($trace->events, 'publish:apply-pending.json'), 'reload before pending');
    $prepare = json_decode($files->bytes($paths->prepare), true, 16, JSON_THROW_ON_ERROR);
    check(array_keys($prepare) === [
        'schema', 'operation_id', 'tool_revision', 'readiness_sha256',
        'locks_json_sha256', 'before', 'after', 'locks',
    ], 'prepare keys');
    check(!array_key_exists('source', $prepare) && !array_key_exists('id_config', $prepare), 'prepare redacted');
    $pending = json_decode($files->bytes($paths->pendingReceipt), true, 16, JSON_THROW_ON_ERROR);
    check(array_keys($pending['auth_source']) === ['sha256', 'size', 'dev', 'ino'], 'auth evidence');
    check(array_keys($pending['id_config']) === ['sha256', 'size', 'dev', 'ino'], 'id evidence');
};

$tests['pilot acquisition failure seals abort and closes staged locks in order'] = static function (): void {
    [$controller, $paths, $files, $atomic, , $trace, , $target] = fixture();
    $atomic->failPilotAcquire = true;
    expectReason('fixture_pilot_acquire_failed', static fn () => $controller->run('apply'));
    check($files->bytes($paths->milepostConfig) === $target);
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent');
    check(indexOf($trace->events, 'atomic:seal-abort') < indexOf($trace->events, 'atomic:close-pilot'));
    check(indexOf($trace->events, 'atomic:close-pilot') < indexOf($trace->events, 'atomic:close-deploy'));
    $terminal = json_decode($files->bytes($paths->terminalReceipt), true, 8, JSON_THROW_ON_ERROR);
    check($terminal['outcome'] === 'abort');
};

$tests['finalize rechecks repaired state and closes pilot before deploy'] = static function (): void {
    [$controller, $paths, $files, $atomic, , $trace, $secret] = fixture();
    $controller->run('apply');
    $result = $controller->run('finalize');
    check($result['result'] === 'completed');
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent');
    check(str_contains($files->bytes($paths->milepostConfig), $secret));
    check($files->exists($paths->terminalReceipt));
    check(!$files->exists($paths->swap));
    check(indexOf($trace->events, 'publish:terminal.json') < indexOf($trace->events, 'atomic:close-pilot'));
    check(indexOf($trace->events, 'atomic:close-pilot') < indexOf($trace->events, 'atomic:close-deploy'));
};

$tests['manual rollback restores exact original and closes after receipt'] = static function (): void {
    [$controller, $paths, $files, $atomic, , $trace, , $target] = fixture();
    $controller->run('apply');
    $result = $controller->run('rollback');
    check($result['result'] === 'completed', 'rollback result');
    check($files->bytes($paths->milepostConfig) === $target, 'rollback bytes');
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent', 'rollback locks');
    $rollbackIndex = indexOf($trace->events, 'atomic:exchange-rollback');
    $reloadIndexes = array_keys($trace->events, 'machine:reload', true);
    check($reloadIndexes !== [] && max($reloadIndexes) > $rollbackIndex, 'rollback reload ordering');
    check(indexOf($trace->events, 'publish:terminal.json') < indexOf($trace->events, 'atomic:close-pilot'), 'rollback terminal ordering');
};

$tests['recover rolls back an exact unreceipted repaired state'] = static function (): void {
    [$controller, $paths, $files, $atomic, , , , $target] = fixture();
    $controller->run('apply');
    $files->drop($paths->pendingReceipt);
    $result = $controller->run('recover');
    check($result['result'] === 'rolled_back_unreceipted_repair');
    check($files->bytes($paths->milepostConfig) === $target);
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent');
};

$tests['recover preserves a valid pending browser gate'] = static function (): void {
    [$controller, , , $atomic] = fixture();
    $controller->run('apply');
    $result = $controller->run('recover');
    check($result['result'] === 'pending_human_browser_acceptance');
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
};

$tests['recover seals abort when lock staging finished before config work'] = static function (): void {
    [$controller, $paths, $files, $atomic, , $trace] = fixture();
    $atomic->initLocks();
    $result = $controller->run('recover');
    check($result['result'] === 'aborted_before_config_artifacts');
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent');
    check(indexOf($trace->events, 'atomic:seal-abort') < indexOf($trace->events, 'atomic:close-pilot'));
    $terminal = json_decode($files->bytes($paths->terminalReceipt), true, 8, JSON_THROW_ON_ERROR);
    check($terminal['outcome'] === 'abort');
};

$tests['recover replays deterministic terminal stages for every terminal outcome'] = static function (): void {
    foreach (['abort', 'rollback', 'finalize'] as $outcome) {
        [$controller, $paths, $files, $atomic] = fixture();
        if ($outcome === 'abort') {
            $atomic->initLocks();
            $atomic->sealAbort();
        } else {
            $controller->run('apply');
            if ($outcome === 'rollback') {
                $atomic->exchangeRollback();
                $atomic->sealRollback();
            } else {
                $atomic->sealFinalize();
            }
        }
        $raw = $files->bytes($paths->terminalReceipt);
        $files->drop($paths->terminalReceipt);
        $files->seed($paths->terminalReceipt . '.stage', substr($raw, 0, 19), 'root', 'root', 0600);
        $result = $controller->run('recover');
        check($result['result'] === 'terminal_stage_close_completed', $outcome . ' result');
        check($files->bytes($paths->terminalReceipt) === $raw, $outcome . ' bytes');
        check(!$files->exists($paths->terminalReceipt . '.stage'), $outcome . ' stage');
        check($atomic->deploy === 'absent' && $atomic->pilot === 'absent', $outcome . ' locks');
    }
};

$tests['recover reconstructs exact partial artifacts and restores original'] = static function (): void {
    [$controller, $paths, $files, $atomic, , , , $target] = fixture();
    $atomic->initLocks();
    $atomic->acquireDeploy();
    $atomic->acquirePilot();
    $files->seed($paths->preimage, $target, 'root', 'root', 0600);
    $patch = EightWest\MilepostFeedConfigOneShot\StaticConfig::planAuthorizationFeedSecret(
        $files->bytes($paths->idConfig),
        $target,
    );
    $files->seed($paths->swap, $patch['after_bytes'], 'mpdeploy', 'www-data', 0640);
    unset($patch);
    $result = $controller->run('recover');
    check($result['result'] === 'reconstructed_and_recovered_original');
    check($files->bytes($paths->milepostConfig) === $target);
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent');
    check($files->exists($paths->prepare));
};

$tests['recover resumes torn preimage swap and prepare stages without guessing'] = static function (): void {
    foreach (['preimage', 'swap', 'prepare'] as $kind) {
        [$controller, $paths, $files, $atomic, , , , $target] = fixture();
        $controller->run('apply');
        $preimage = $files->bytes($paths->preimage);
        $swap = $files->bytes($paths->swap);
        $prepare = $files->bytes($paths->prepare);
        $files->drop($paths->pendingReceipt);
        $atomic->exchangeRollback();
        $files->drop($paths->prepare);
        if ($kind === 'preimage') {
            $files->drop($paths->preimage);
            $files->seed($paths->preimage . '.stage', substr($preimage, 0, 7), 'root', 'root', 0600);
        } elseif ($kind === 'swap') {
            $files->drop($paths->swap);
            $files->seed($paths->swap . '.stage', substr($swap, 0, 9), 'mpdeploy', 'www-data', 0640);
        } else {
            $files->seed($paths->prepare . '.stage', substr($prepare, 0, 13), 'root', 'root', 0600);
        }
        $result = $controller->run('recover');
        check($result['result'] === 'reconstructed_and_recovered_original', $kind . ' result');
        check($files->bytes($paths->milepostConfig) === $target, $kind . ' original');
        check($atomic->deploy === 'absent' && $atomic->pilot === 'absent', $kind . ' locks');
        check(!$files->exists(match ($kind) {
            'preimage' => $paths->preimage . '.stage',
            'swap' => $paths->swap . '.stage',
            default => $paths->prepare . '.stage',
        }), $kind . ' stage');
    }
};

$tests['recover resumes a torn pending receipt and preserves the browser gate'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $pending = $files->bytes($paths->pendingReceipt);
    $files->drop($paths->pendingReceipt);
    $files->seed($paths->pendingReceipt . '.stage', substr($pending, 0, 17), 'root', 'root', 0600);
    $result = $controller->run('recover');
    check($result['result'] === 'pending_human_browser_acceptance');
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check($files->bytes($paths->pendingReceipt) === $pending);
    check(!$files->exists($paths->pendingReceipt . '.stage'));
};

$tests['recover refuses mismatched partial artifacts without closing locks'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $atomic->initLocks();
    $atomic->acquireDeploy();
    $atomic->acquirePilot();
    $files->seed($paths->preimage, "<?php return ['foreign' => true];\n", 'root', 'root', 0600);
    expectReason('quarantine_partial_preimage_mismatch', static fn () => $controller->run('recover'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check(!$files->exists($paths->terminalReceipt));
};

$tests['foreign config state is quarantined without overwrite or close'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $files->drop($paths->pendingReceipt);
    $files->mutate($paths->milepostConfig, "<?php return ['foreign' => true];\n");
    expectReason('quarantine_foreign_config_state', static fn () => $controller->run('recover'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check($files->bytes($paths->milepostConfig) === "<?php return ['foreign' => true];\n");
};

$tests['extra operation artifact is quarantined without overwrite or close'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $files->drop($paths->pendingReceipt);
    $files->seed($paths->operationRoot . '/foreign.txt', 'foreign', 'root', 'root', 0600);
    expectReason('quarantine_operation_inventory', static fn () => $controller->run('recover'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check($files->bytes($paths->operationRoot . '/foreign.txt') === 'foreign');
};

$tests['finalize refuses same-byte ID config replacement and keeps locks'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $files->mutate($paths->idConfig, $files->bytes($paths->idConfig));
    expectReason('readiness_id_config_mismatch', static fn () => $controller->run('finalize'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check(!$files->exists($paths->terminalReceipt));
};

$tests['finalize refuses same-byte Milepost config inode replacement and keeps locks'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $files->mutate($paths->milepostConfig, $files->bytes($paths->milepostConfig));
    expectReason('config_state_identity_mismatch', static fn () => $controller->run('finalize'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check(!$files->exists($paths->terminalReceipt));
};

$tests['finalize refuses a substituted lock-plan tool revision'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $locks = json_decode($files->bytes($paths->locksJson), true, 8, JSON_THROW_ON_ERROR);
    $locks['tool_revision'] = str_repeat('e', 40);
    $files->mutate(
        $paths->locksJson,
        json_encode($locks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n",
    );
    expectReason('locks_contract_invalid', static fn () => $controller->run('finalize'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
};

$tests['recover refuses a substituted terminal readiness digest'] = static function (): void {
    [$controller, $paths, $files, $atomic] = fixture();
    $controller->run('apply');
    $atomic->sealFinalize();
    $terminal = json_decode($files->bytes($paths->terminalReceipt), true, 8, JSON_THROW_ON_ERROR);
    $terminal['readiness_sha256'] = str_repeat('e', 64);
    $files->mutate(
        $paths->terminalReceipt,
        json_encode($terminal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n",
    );
    expectReason('terminal_receipt_invalid', static fn () => $controller->run('recover'));
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
};

$tests['post exchange validation failure restores original and closes'] = static function (): void {
    [$controller, $paths, $files, $atomic, $machine, , , $target] = fixture();
    $machine->failFeedAt = 2;
    expectReason('signed_feed_validation_failed', static fn () => $controller->run('apply'));
    check($files->bytes($paths->milepostConfig) === $target);
    check($atomic->deploy === 'absent' && $atomic->pilot === 'absent');
};

$tests['receipts and result never serialize the source secret'] = static function (): void {
    [$controller, $paths, $files, , , , $secret] = fixture();
    $result = $controller->run('apply');
    $final = $controller->run('finalize');
    $haystack = json_encode($result, JSON_THROW_ON_ERROR)
        . json_encode($final, JSON_THROW_ON_ERROR)
        . $files->bytes($paths->prepare)
        . $files->bytes($paths->pendingReceipt)
        . $files->bytes($paths->terminalReceipt);
    check(!str_contains($haystack, $secret));
};

$tests['terminal finalize is replay safe and does not rerun exchange or reload'] = static function (): void {
    [$controller, , , , , $trace] = fixture();
    $controller->run('apply');
    $controller->run('finalize');
    $exchangeCount = count(array_keys($trace->events, 'atomic:exchange-apply', true));
    $reloadCount = count(array_keys($trace->events, 'machine:reload', true));
    $result = $controller->run('finalize');
    check($result['result'] === 'already_finalized');
    check(count(array_keys($trace->events, 'atomic:exchange-apply', true)) === $exchangeCount);
    check(count(array_keys($trace->events, 'machine:reload', true)) === $reloadCount);
};

$tests['operation documents are closed canonical JSON and private metadata'] = static function (): void {
    [$controller, $paths, $files] = fixture();
    $controller->run('apply');
    foreach ([$paths->locksJson, $paths->prepare, $paths->pendingReceipt] as $path) {
        $snapshot = $files->snapshot($path, 'root', 'root', 0600, 65_536);
        check(str_ends_with($snapshot->bytes, "\n") && substr_count($snapshot->bytes, "\n") === 1);
        $value = json_decode($snapshot->bytes, true, 32, JSON_THROW_ON_ERROR);
        check(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n" === $snapshot->bytes);
    }
    $files->snapshot($paths->preimage, 'root', 'root', 0600, 8_388_608);
    $files->snapshot($paths->swap, 'mpdeploy', 'www-data', 0640, 8_388_608);
};

$tests['receiver bindings reject shell expressions without writes'] = static function (): void {
    [$controller, $paths, $files] = fixture();
    $files->mutate($paths->receiverConfig, 'MP_PORTAL_ROOT="$(touch /tmp/refused)"' . "\n");
    expectReason('receiver_config_required_value_missing', static fn () => $controller->run('plan'));
    check($files->writes === []);
};

$tests['unknown mode is refused without writes'] = static function (): void {
    [$controller, , $files] = fixture();
    expectReason('mode_refused', static fn () => $controller->run('unknown'));
    check($files->writes === []);
};

$tests['launcher is fixed root-only sanitized and takes ID lock first'] = static function (): void {
    $launcher = (string) file_get_contents(dirname(__DIR__) . '/launcher.sh');
    check(str_contains($launcher, '/srv/8west/apps/.ewid-shared-host-operation.lock'));
    check(str_contains($launcher, '/srv/8west/apps/ewid/.deploy.lock'));
    check(str_contains($launcher, "readonly ID_APP_ROOT='/srv/8west/apps/ewid'"));
    check(str_contains($launcher, 'prove_root_ancestry'));
    check(str_contains($launcher, 'for path in / /srv /srv/8west "$APPS_ROOT"; do'));
    check(str_contains($launcher, 'prove_root_directory "$path"'));
    check(str_contains($launcher, "readonly MILEPOST_ROOT='/srv/8west/apps/milepost'"));
    check(str_contains($launcher, "readonly DEPLOY_ROOT='/srv/8west/apps/milepost/deploy'"));
    check(str_contains($launcher, 'prove_tool_boundary()'));
    check(str_contains($launcher, 'prove_named_empty_lock()'));
    check(str_contains($launcher, '^regular\ empty\ file\|0\|0\|600\|1\|0\|[0-9]+\|[0-9]+$'));
    check(str_contains($launcher, '"$kind" == directory && "$uid" == 0 && "$gid" == "$expected_deploy_gid"'));
    check(str_contains($launcher, '"$kind" == directory && "$uid" == 0 && "$gid" == 0 && "$mode" == 700'));
    check(str_contains($launcher, '"$kind" == \'regular file\' && "$uid" == 0 && "$gid" == 0'));
    $toolBoundary = strpos($launcher, 'if ! prove_root_ancestry');
    $firstConfigExec = strpos($launcher, '/usr/bin/python3 -I "$CONFIG_SOURCE_EXEC" supervisor-preflight');
    check(is_int($toolBoundary) && is_int($firstConfigExec) && $toolBoundary < $firstConfigExec);
    check(str_contains($launcher, "stat -c '%d|%i' -- \"\$APPS_ROOT\""));
    check(str_contains($launcher, 'prove_open_lock "$ID_RELEASE_LOCK" 9'));
    check(str_contains($launcher, '/usr/bin/flock -n 9'));
    check(str_contains($launcher, '/usr/bin/flock -n 8'));
    $releaseOpen = strpos($launcher, 'exec 9<"$ID_RELEASE_LOCK"');
    $deployOpen = strpos($launcher, 'exec 8<"$ID_DEPLOY_LOCK"');
    check(is_int($releaseOpen) && is_int($deployOpen) && $releaseOpen < $deployOpen);
    $supervisedStart = strpos(
        $launcher,
        "if [[ \"\$mode\" == 'install-readiness' ]]; then\n  # The reviewed ID supervisor",
    );
    $supervisedEnd = is_int($supervisedStart) ? strpos($launcher, "\nelse\n", $supervisedStart) : false;
    check(is_int($supervisedStart) && is_int($supervisedEnd));
    $supervised = substr($launcher, $supervisedStart, $supervisedEnd - $supervisedStart);
    check(str_contains($supervised, 'prove_open_lock "$ID_RELEASE_LOCK" 7'));
    check(str_contains($supervised, 'prove_open_lock "$ID_DEPLOY_LOCK" 8'));
    check(str_contains($supervised, 'prove_inherited_lock_held 7'));
    check(str_contains($supervised, 'prove_inherited_lock_held 8'));
    check(str_contains($supervised, 'prove_inherited_lock_held 30'));
    check(str_contains($supervised, 'prove_inherited_lock_held 31'));
    check(str_contains($supervised, '/proc/self/fd/30'));
    check(str_contains($supervised, '/proc/self/fd/31'));
    check(str_contains($supervised, 'supervisor-preflight'));
    check(str_contains(
        $supervised,
        'prove_physical_directory_identity "$ID_APP_ROOT" "$supervisor_app_root_id"',
    ));
    check(str_contains(
        $supervised,
        'prove_physical_directory_identity "$APPS_ROOT" "$supervisor_outer_parent_id"',
    ));
    check(str_contains(
        $supervised,
        '[[ "$supervisor_outer_parent_id" == "$supervisor_app_root_id" ]]',
    ));
    foreach ([
        'EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED',
        'EWID_SHARED_LOCK_INHERITED',
        'EWID_SHARED_LOCK_RUN_ID',
        'EWID_SHARED_LOCK_FDS_READY',
        'EWID_SHARED_OPERATION_SUPERVISED',
        'EWID_SHARED_APP_ROOT_ID',
        'EWID_SHARED_OUTER_PARENT_ID',
        'EWID_SHARED_OUTER_LOCK_ID',
        'EWID_SHARED_ID_LOCK_ID',
        'EWID_SHARED_OUTER_LOCK_FD',
        'EWID_SHARED_ID_LOCK_FD',
        'EWID_SHARED_MILEPOST_LOCK_FD',
        'EWID_SHARED_PILOT_LOCK_FD',
        'EWID_SHARED_MILEPOST_TOKEN',
        'EWID_SHARED_MILEPOST_PARENT_ID',
        'EWID_SHARED_MILEPOST_LOCK_ID',
        'EWID_SHARED_MILEPOST_OWNER_ID',
        'EWID_SHARED_PILOT_TOKEN',
        'EWID_SHARED_PILOT_PARENT_ID',
        'EWID_SHARED_PILOT_LOCK_ID',
        'EWID_SHARED_PILOT_OWNER_ID',
    ] as $name) {
        check(str_contains($supervised, $name));
    }
    check(!str_contains($supervised, 'EWID_SHARED_OPERATION_RECEIPT_FD'));
    check(!str_contains($supervised, 'exec 9<') && !str_contains($supervised, 'exec 8<'));
    check(!str_contains($supervised, '/usr/bin/flock'));
    $heldProof = substr(
        $launcher,
        strpos($launcher, 'prove_inherited_lock_held()'),
        strpos($launcher, "\n}\n\nprove_physical_directory_identity", strpos($launcher, 'prove_inherited_lock_held()'))
            - strpos($launcher, 'prove_inherited_lock_held()') + 2,
    );
    check(str_contains($heldProof, 'os.major(opened.st_dev)'));
    check(str_contains($heldProof, 'os.minor(opened.st_dev)'));
    check(str_contains($heldProof, 'opened.st_ino'));
    $configSource = (string) file_get_contents(dirname(__DIR__) . '/config_source_exec.py');
    check(str_contains($configSource, 'SUPERVISOR_FDS: Final = frozenset({7, 8, 30, 31})'));
    check(str_contains($configSource, '_prove_descriptor_flock('));
    check(str_contains($configSource, '_prove_supervisor_descriptors(os.environ, internal_fds=internal_fds)'));
    check(!str_contains($configSource, 'EWID_SHARED_OPERATION_RECEIPT_FD'));
    check(str_contains(
        $configSource,
        'SUDO_RULE: Final = SUDOERS_PARENT + "/8west-milepost-feed-config-repair-20260830"',
    ));
    check(str_contains(
        $configSource,
        '"mpdeploy ALL=(root) NOPASSWD:NOSETENV: sha256:"',
    ));
    check(str_contains(
        $configSource,
        '_prove_operational_sudo_rule(arguments[2], arguments[3])',
    ));
    $controllerSource = (string) file_get_contents(dirname(__DIR__) . '/Controller.php');
    check(str_contains($controllerSource, "@fopen('php://fd/' . \$fd"));
    check(!str_contains($controllerSource, '@fopen($fdPath'));
    check(str_contains($controllerSource, "\$stage = \$path . '.stage'"));
    check(!str_contains($controllerSource, "@fopen(\$path, 'x+b')"));
    foreach (['init-swap-stage', 'publish-preimage', 'publish-swap', 'publish-prepare', 'publish-pending'] as $verb) {
        check(str_contains($controllerSource, $verb));
    }
    check(str_contains($launcher, "/usr/bin/env -i"));
    check(str_contains($launcher, 'plan|apply|finalize|recover|rollback'));
    check(preg_match('/^\s*(?:\.|source)\s+/m', $launcher) === 0);
};

$tests['native Linux inherited ID lock descriptors are distinct and contended'] = static function (): void {
    if (PHP_OS_FAMILY !== 'Linux') {
        throw new SkippedTest('native Linux required');
    }
    $shell = <<<'BASH'
set -euo pipefail
temporary="$(/usr/bin/mktemp -d /tmp/mp-feed-id-lock-proof.XXXXXX)"
outer="${temporary}/outer.lock"
inner="${temporary}/inner.lock"
: >"${outer}"
: >"${inner}"
/usr/bin/chown 0:0 "${outer}" "${inner}"
/usr/bin/chmod 0600 "${outer}" "${inner}"
exec 9<"${outer}"
/usr/bin/flock -n 9
exec 8<"${inner}"
/usr/bin/flock -n 8
exec "$1" "$2" --native-id-lock-child "${outer}" "${inner}" "${temporary}"
BASH;
    $command = ['/bin/bash', '-c', $shell, 'native-lock-proof', PHP_BINARY, __FILE__];
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        array_unshift($command, '/usr/bin/sudo', '-n');
    }
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        '/',
        ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C', 'LC_ALL' => 'C'],
        ['bypass_shell' => true],
    );
    check(is_resource($process), 'native proof process failed to start');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, 'native proof process failed: ' . trim((string) $stderr));
    check($stdout === "native-id-lock-proof-ok\n");
    check($stderr === '');
};

$passed = 0;
$skipped = 0;
$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo 'PASS ', $name, "\n";
        $passed++;
    } catch (SkippedTest $error) {
        echo 'SKIP ', $name, ': ', $error->getMessage(), "\n";
        $skipped++;
    } catch (Throwable $error) {
        echo 'FAIL ', $name, ': ', $error->getMessage(), "\n";
        $failed++;
    }
}
echo 'TOTAL ', count($tests), "\n";
echo 'SKIPPED ', $skipped, "\n";
echo 'FAILED ', $failed, "\n";
exit($failed === 0 ? 0 : 1);
