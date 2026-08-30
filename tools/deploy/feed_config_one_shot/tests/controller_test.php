<?php

declare(strict_types=1);

use EightWest\MilepostFeedConfigOneShot\AtomicPort;
use EightWest\MilepostFeedConfigOneShot\Controller;
use EightWest\MilepostFeedConfigOneShot\FilePort;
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
            'schema' => '8west.milepost.feed-config-repair.locks.v1',
            'operation_id' => Controller::OPERATION_ID,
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
            'schema' => '8west.milepost.feed-config-repair.terminal.v1',
            'operation_id' => Controller::OPERATION_ID,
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
    $files->seed($paths->controllerLock, '', 'root', 'root', 0600);
    $files->seed($paths->idReleaseLock, '', 'root', 'root', 0600);
    $files->seed($paths->idDeployLock, '', 'root', 'root', 0600);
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
    $release = new ReleasePolicy(
        hash('sha256', $auth), strlen($auth),
        hash('sha256', $revocation), strlen($revocation),
        hash('sha256', $pilot), strlen($pilot),
    );
    $atomic = new FakeAtomic($files, $paths, $trace);
    $machine = new FakeMachine($trace, $secret);
    $controller = new Controller($paths, $release, $files, $atomic, $machine);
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

$tests = [];
$tests['fixed production paths include exact canonical locks and isolated roots'] = static function (): void {
    $paths = OperationPaths::production();
    check($paths->toolRoot === '/srv/8west/apps/milepost/deploy/feed-config-repair-20260830');
    check($paths->operationRoot === '/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830');
    check($paths->deployLock === '/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock');
    check($paths->pilotLock === '/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock');
    check($paths->idReleaseLock === '/srv/8west/apps/.ewid-shared-host-operation.lock');
    check($paths->idDeployLock === '/srv/8west/apps/ewid/.deploy.lock');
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
    check($result['result'] === 'pending_human_browser_acceptance');
    check($atomic->deploy === 'owned' && $atomic->pilot === 'owned');
    check(str_contains($files->bytes($paths->milepostConfig), $secret));
    check(!str_contains($files->bytes($paths->pendingReceipt), $secret));
    check(indexOf($trace->events, 'atomic:init-locks') < indexOf($trace->events, 'atomic:acquire-deploy'));
    check(indexOf($trace->events, 'atomic:acquire-deploy') < indexOf($trace->events, 'atomic:acquire-pilot'));
    check(indexOf($trace->events, 'atomic:acquire-pilot') < indexOf($trace->events, 'read:current.sha'));
    check(indexOf($trace->events, 'read:auth.php') < indexOf($trace->events, 'read:config.php'));
    check(indexOf($trace->events, 'atomic:acquire-pilot') < indexOf($trace->events, 'atomic:exchange-apply'));
    check(indexOf($trace->events, 'atomic:exchange-apply') < indexOf($trace->events, 'machine:reload'));
    check(indexOf($trace->events, 'machine:reload') < indexOf($trace->events, 'publish:apply-pending.json'));
    $prepare = json_decode($files->bytes($paths->prepare), true, 16, JSON_THROW_ON_ERROR);
    check(array_keys($prepare) === ['schema', 'operation_id', 'locks_json_sha256', 'before', 'after', 'locks']);
    check(!array_key_exists('source', $prepare) && !array_key_exists('id_config', $prepare));
    $pending = json_decode($files->bytes($paths->pendingReceipt), true, 16, JSON_THROW_ON_ERROR);
    check(array_keys($pending['auth_source']) === ['sha256', 'size', 'dev', 'ino']);
    check(array_keys($pending['id_config']) === ['sha256', 'size', 'dev', 'ino']);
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
    expectReason('pending_live_state_mismatch', static fn () => $controller->run('finalize'));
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
    check(str_contains($launcher, 'prove_root_ancestry'));
    check(str_contains($launcher, "stat -c '%d|%i' -- \"\$APPS_ROOT\""));
    check(str_contains($launcher, 'prove_open_lock "$ID_RELEASE_LOCK" 9'));
    check(str_contains($launcher, '/usr/bin/flock -n 9'));
    check(str_contains($launcher, '/usr/bin/flock -n 8'));
    check(indexOf(explode("\n", $launcher), 'exec 9<"$ID_RELEASE_LOCK"')
        < indexOf(explode("\n", $launcher), 'exec 8<"$ID_DEPLOY_LOCK"'));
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
