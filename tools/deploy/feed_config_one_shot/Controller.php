<?php

declare(strict_types=1);

namespace EightWest\MilepostFeedConfigOneShot;

use JsonException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/StaticConfig.php';

final class OperationPaths
{
    public function __construct(
        public readonly string $toolRoot,
        public readonly string $operationRoot,
        public readonly string $controller,
        public readonly string $launcher,
        public readonly string $staticConfig,
        public readonly string $atomicOps,
        public readonly string $configSourceExec,
        public readonly string $toolInstaller,
        public readonly string $installManifest,
        public readonly string $readinessReceipt,
        public readonly string $controllerLock,
        public readonly string $receiverScript,
        public readonly string $receiverConfig,
        public readonly string $idReleaseLock,
        public readonly string $idDeployLock,
        public readonly string $portalRoot,
        public readonly string $documentRoot,
        public readonly string $backupRoot,
        public readonly string $stateFile,
        public readonly string $deployLock,
        public readonly string $pilotLock,
        public readonly string $milepostConfig,
        public readonly string $idConfig,
        public readonly string $authSource,
        public readonly string $revocationSource,
        public readonly string $pilotSource,
        public readonly string $locksJson,
        public readonly string $preimage,
        public readonly string $prepare,
        public readonly string $swap,
        public readonly string $pendingReceipt,
        public readonly string $terminalReceipt,
        public readonly string $publicUrl,
        public readonly string $feedUrl,
    ) {
    }

    public static function production(): self
    {
        $tool = '/srv/8west/apps/milepost/deploy/feed-config-repair-20260830';
        $operation = '/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830';
        $portal = '/srv/8west/apps/milepost/current';
        $backup = '/srv/8west/apps/milepost/deploy-state/backups';
        return new self(
            $tool,
            $operation,
            $tool . '/Controller.php',
            $tool . '/launcher.sh',
            $tool . '/StaticConfig.php',
            $tool . '/atomic_ops.py',
            $tool . '/config_source_exec.py',
            $tool . '/install_tool_package.py',
            $tool . '/install-manifest.json',
            $tool . '/readiness.json',
            $operation . '/controller.lock',
            '/srv/8west/apps/milepost/deploy/receiver.sh',
            '/srv/8west/apps/milepost/deploy/receiver.conf',
            '/srv/8west/apps/.ewid-shared-host-operation.lock',
            '/srv/8west/apps/ewid/.deploy.lock',
            $portal,
            $portal . '/public',
            $backup,
            '/srv/8west/apps/milepost/deploy-state/current.sha',
            $backup . '/.mp-deploy.lock',
            '/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock',
            $portal . '/config/config.php',
            '/srv/8west/apps/ewid/shared/config.php',
            $portal . '/lib/auth.php',
            $portal . '/lib/suite_revocation.php',
            $portal . '/cron/snmp_health_pilot.php',
            $operation . '/locks.json',
            $operation . '/preimage.php',
            $operation . '/prepare.json',
            $operation . '/config.swap.php',
            $operation . '/apply-pending.json',
            $operation . '/terminal.json',
            'https://support.8westit.com/login.php',
            'https://id.8westit.com/suite-revocations.php',
        );
    }

    /** Test-only fixture layout. Production CLI never calls this factory. */
    public static function fixture(string $root): self
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $tool = $root . '/deploy/feed-config-repair-20260830';
        $operation = $root . '/deploy-state/feed-config-repair-20260830';
        $portal = $root . '/current';
        $backup = $root . '/deploy-state/backups';
        return new self(
            $tool,
            $operation,
            $tool . '/Controller.php',
            $tool . '/launcher.sh',
            $tool . '/StaticConfig.php',
            $tool . '/atomic_ops.py',
            $tool . '/config_source_exec.py',
            $tool . '/install_tool_package.py',
            $tool . '/install-manifest.json',
            $tool . '/readiness.json',
            $operation . '/controller.lock',
            $root . '/deploy/receiver.sh',
            $root . '/deploy/receiver.conf',
            $root . '/.ewid-shared-host-operation.lock',
            $root . '/ewid/.deploy.lock',
            $portal,
            $portal . '/public',
            $backup,
            $root . '/deploy-state/current.sha',
            $backup . '/.mp-deploy.lock',
            $root . '/deploy-state/.snmp-health-pilot-operation.lock',
            $portal . '/config/config.php',
            $root . '/ewid/shared/config.php',
            $portal . '/lib/auth.php',
            $portal . '/lib/suite_revocation.php',
            $portal . '/cron/snmp_health_pilot.php',
            $operation . '/locks.json',
            $operation . '/preimage.php',
            $operation . '/prepare.json',
            $operation . '/config.swap.php',
            $operation . '/apply-pending.json',
            $operation . '/terminal.json',
            'https://support.invalid/login.php',
            'https://id.invalid/suite-revocations.php',
        );
    }
}

final class ReleasePolicy
{
    public function __construct(
        public readonly string $revision,
        public readonly string $authSha256,
        public readonly int $authSize,
        public readonly string $revocationSha256,
        public readonly int $revocationSize,
        public readonly string $pilotSha256,
        public readonly int $pilotSize,
    ) {
    }

    public static function production(): self
    {
        return new self(
            'dafa08808d17b84a366f9e18e940f790bcb35bb4',
            'c858e12663cc646c8f296e465402574fa8928a98bb446883df84f9e56375ed7f',
            54_160,
            'ace59516b4b10b670308d0d8f16c0c7f3074728809655b3e4da5d82261e65d69',
            23_573,
            '61ec80e250f5fa7c56d5401e5cbbf9fad387c6cf1a9070ded2558e0f507c25c4',
            44_728,
        );
    }
}

final class Snapshot
{
    /** @param array{dev:int,ino:int,uid:int,gid:int,mode:int,nlink:int,size:int} $metadata */
    public function __construct(
        public readonly string $path,
        public readonly string $bytes,
        public readonly string $sha256,
        public readonly array $metadata,
    ) {
    }

    /** @return array{sha256:string,dev:int,ino:int,uid:int,gid:int,mode:int,nlink:int,size:int} */
    public function atomicIdentity(): array
    {
        return ['sha256' => $this->sha256] + $this->metadata;
    }
}

interface FilePort
{
    public function acquireControllerLock(string $path): mixed;
    public function releaseControllerLock(mixed $handle): void;
    public function assertDirectory(string $path, string $owner, string $group, int $mode): void;
    public function exists(string $path): bool;
    /** @return list<string> */
    public function listNames(string $directory): array;
    public function snapshot(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
        ?int $exactSize = null,
    ): Snapshot;
    public function snapshotCanonicalIdConfig(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
    ): Snapshot;
    public function canonicalIdConfigChainSha256(): string;
    /** @return array{token:string,directory_dev:int,directory_ino:int,owner_dev:int,owner_ino:int,uid:int,gid:int} */
    public function lockIdentity(string $path, string $token): array;
    public function publishExclusive(
        string $path,
        string $bytes,
        string $owner,
        string $group,
        int $mode,
    ): Snapshot;
    public function removeExact(
        string $path,
        string $sha256,
        string $owner,
        string $group,
        int $mode,
    ): void;
    public function sync(string $path): void;
}

interface AtomicPort
{
    /** @return array{deploy_lock:string,pilot_lock:string} */
    public function status(): array;
    public function initLocks(): void;
    public function acquireDeploy(): void;
    public function acquirePilot(): void;
    public function exchangeApply(): void;
    public function exchangeRollback(): void;
    public function sealFinalize(): void;
    public function sealRollback(): void;
    public function sealAbort(): void;
    public function closeDeploy(): void;
    public function closePilot(): void;
}

interface MachinePort
{
    public function lint(string $path): void;
    public function reloadApache(): void;
    public function publicLogin(string $url): void;
    public function signedFeed(string $url, string $secret): string;
}

final class InheritedIdConfigSource
{
    /** @var resource */
    private mixed $handle;

    /** @param array<int,array{path:string,owner:string,group:string,mode:int|list<int>|null,forbid_write:int}> $parents */
    private function __construct(
        private readonly string $canonicalPath,
        private readonly string $targetPath,
        private readonly string $releaseTarget,
        mixed $handle,
        private readonly array $parents,
    ) {
        $this->handle = $handle;
    }

    public static function fromProcess(string $canonicalPath): self
    {
        $target = $_SERVER['MILEPOST_FEED_ID_CONFIG_TARGET'] ?? '';
        $releaseTarget = $_SERVER['MILEPOST_FEED_ID_RELEASE_TARGET'] ?? '';
        $targetMatch = [];
        if (!is_string($target)
            || preg_match(
                '#^/srv/8west/apps/ewid/shared/legacy-state-[0-9]{8}T[0-9]{6}Z/config/config[.]php$#D',
                $target,
                $targetMatch,
            ) !== 1
            || !is_string($releaseTarget)
            || $canonicalPath !== '/srv/8west/apps/ewid/shared/config.php') {
            throw new RepairFailure('id_config_inherited_contract_invalid');
        }
        if (preg_match(
            '#^/srv/8west/apps/ewid/shared/legacy-state-([0-9]{8}T[0-9]{6}Z)/config/config[.]php$#D',
            $target,
            $targetMatch,
        ) !== 1
            || $releaseTarget !== '/srv/8west/apps/ewid/releases/legacy-' . $targetMatch[1]) {
            throw new RepairFailure('id_config_incident_release_mismatch');
        }
        $legacy = dirname(dirname($target));
        $parents = [
            10 => ['path' => '/', 'owner' => 'root', 'group' => 'root', 'mode' => null, 'forbid_write' => 0022],
            11 => ['path' => '/srv', 'owner' => 'root', 'group' => 'root', 'mode' => null, 'forbid_write' => 0022],
            12 => ['path' => '/srv/8west', 'owner' => 'root', 'group' => 'root', 'mode' => null, 'forbid_write' => 0022],
            13 => ['path' => '/srv/8west/apps', 'owner' => 'root', 'group' => 'root', 'mode' => null, 'forbid_write' => 0022],
            14 => ['path' => '/srv/8west/apps/ewid', 'owner' => 'root', 'group' => 'www-data', 'mode' => 0755, 'forbid_write' => 0],
            15 => ['path' => '/srv/8west/apps/ewid/shared', 'owner' => 'root', 'group' => 'www-data', 'mode' => 0750, 'forbid_write' => 0],
            16 => ['path' => $legacy, 'owner' => 'ubuntu', 'group' => 'www-data', 'mode' => [0755, 02750], 'forbid_write' => 0],
            17 => ['path' => dirname($target), 'owner' => 'ubuntu', 'group' => 'www-data', 'mode' => [0755, 02750], 'forbid_write' => 0],
            18 => ['path' => '/srv/8west/apps/ewid/releases', 'owner' => 'root', 'group' => 'www-data', 'mode' => 0750, 'forbid_write' => 0],
            19 => ['path' => $releaseTarget, 'owner' => 'root', 'group' => 'www-data', 'mode' => 02750, 'forbid_write' => 0],
            20 => ['path' => $releaseTarget . '/config', 'owner' => 'root', 'group' => 'www-data', 'mode' => 02750, 'forbid_write' => 0],
        ];
        $handle = @fopen('php://fd/7', 'rb');
        if (!is_resource($handle)) {
            throw new RepairFailure('id_config_inherited_fd_missing');
        }
        $source = new self($canonicalPath, $target, $releaseTarget, $handle, $parents);
        try {
            $source->reprove();
            return $source;
        } catch (Throwable $error) {
            $source->close();
            throw $error;
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    public function chainSha256(): string
    {
        $file = $this->reprove();
        $parents = [];
        foreach ($this->parents as $rule) {
            $named = @lstat($rule['path']);
            if (!is_array($named)) {
                throw new RepairFailure('id_config_chain_evidence_failed');
            }
            $parents[] = [
                'path' => $rule['path'],
                'dev' => (int) $named['dev'],
                'ino' => (int) $named['ino'],
                'uid' => (int) $named['uid'],
                'gid' => (int) $named['gid'],
                'mode' => (int) $named['mode'] & 07777,
            ];
        }
        $document = [
            'canonical_path' => $this->canonicalPath,
            'canonical_target' => $this->targetPath,
            'release_target' => $this->releaseTarget,
            'parents' => $parents,
            'file' => [
                'dev' => (int) $file['dev'],
                'ino' => (int) $file['ino'],
                'uid' => (int) $file['uid'],
                'gid' => (int) $file['gid'],
                'mode' => (int) $file['mode'] & 07777,
                'nlink' => (int) $file['nlink'],
                'size' => (int) $file['size'],
            ],
        ];
        try {
            return hash('sha256', json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } catch (JsonException) {
            throw new RepairFailure('id_config_chain_evidence_failed');
        }
    }

    public function snapshot(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
    ): Snapshot {
        if ($path !== $this->canonicalPath
            || $owner !== 'ubuntu'
            || $group !== 'www-data'
            || $mode !== 0640
            || $maxBytes !== 8_388_608) {
            throw new RepairFailure('id_config_snapshot_contract_invalid');
        }
        $before = $this->reprove();
        if (@fseek($this->handle, 0, SEEK_SET) !== 0) {
            throw new RepairFailure('id_config_inherited_seek_failed');
        }
        $bytes = stream_get_contents($this->handle, $maxBytes + 1);
        $after = fstat($this->handle);
        if (!is_string($bytes)
            || !is_array($after)
            || strlen($bytes) !== (int) $before['size']
            || !$this->sameStat($before, $after)) {
            throw new RepairFailure('id_config_changed_while_reading');
        }
        $this->reprove();
        return new Snapshot($path, $bytes, hash('sha256', $bytes), [
            'dev' => (int) $after['dev'],
            'ino' => (int) $after['ino'],
            'uid' => (int) $after['uid'],
            'gid' => (int) $after['gid'],
            'mode' => (int) $after['mode'] & 07777,
            'nlink' => (int) $after['nlink'],
            'size' => (int) $after['size'],
        ]);
    }

    /** @return array<string,int> */
    private function reprove(): array
    {
        foreach ($this->parents as $fd => $rule) {
            $fdPath = '/proc/self/fd/' . $fd;
            $named = @lstat($rule['path']);
            $opened = @stat($fdPath);
            $target = @readlink($fdPath);
            if (!is_array($named)
                || !is_array($opened)
                || $target !== $rule['path']
                || (($named['mode'] & 0170000) !== 0040000)
                || is_link($rule['path'])
                || !$this->sameStat($named, $opened)
                || (int) $named['uid'] !== $this->uid($rule['owner'])
                || (int) $named['gid'] !== $this->gid($rule['group'])
                || ($rule['mode'] !== null
                    && !in_array(
                        ((int) $named['mode'] & 07777),
                        is_array($rule['mode']) ? $rule['mode'] : [$rule['mode']],
                        true,
                    ))
                || (((int) $named['mode'] & 07777) & $rule['forbid_write']) !== 0) {
                throw new RepairFailure('id_config_parent_reproof_failed');
            }
        }
        clearstatcache(true, $this->canonicalPath);
        $link = @lstat($this->canonicalPath);
        if (!self::isExactSymlink(
            $link,
            @readlink($this->canonicalPath),
            $this->targetPath,
            $this->uid('root'),
            $this->gid('www-data'),
        )) {
            throw new RepairFailure('id_config_canonical_link_reproof_failed');
        }
        $currentPath = '/srv/8west/apps/ewid/current';
        $releaseConfigLink = $this->releaseTarget . '/config/config.php';
        clearstatcache(true, $currentPath);
        clearstatcache(true, $releaseConfigLink);
        $current = @lstat($currentPath);
        $releaseLink = @lstat($releaseConfigLink);
        if (!self::isExactSymlink(
            $current,
            @readlink($currentPath),
            $this->releaseTarget,
            $this->uid('root'),
            $this->gid('www-data'),
        )) {
            throw new RepairFailure('id_current_link_reproof_failed');
        }
        if (!self::isExactSymlink(
            $releaseLink,
            @readlink($releaseConfigLink),
            $this->canonicalPath,
            $this->uid('root'),
            $this->gid('www-data'),
        )) {
            throw new RepairFailure('id_release_config_link_reproof_failed');
        }
        clearstatcache(true, $this->targetPath);
        $named = @lstat($this->targetPath);
        $opened = fstat($this->handle);
        if (@readlink('/proc/self/fd/7') !== $this->targetPath
            || !is_array($named)
            || !is_array($opened)
            || (($named['mode'] & 0170000) !== 0100000)
            || is_link($this->targetPath)
            || !$this->sameStat($named, $opened)
            || (int) $opened['uid'] !== $this->uid('ubuntu')
            || (int) $opened['gid'] !== $this->gid('www-data')
            || ((int) $opened['mode'] & 07777) !== 0640
            || (int) $opened['nlink'] !== 1
            || (int) $opened['size'] < 1
            || (int) $opened['size'] > 8_388_608) {
            throw new RepairFailure('id_config_inherited_fd_reproof_failed');
        }
        /** @var array<string,int> $opened */
        return $opened;
    }

    /** @param array<string,mixed>|false $link */
    private static function isExactSymlink(
        array|false $link,
        string|false $literalTarget,
        string $expectedTarget,
        int $expectedUid,
        int $expectedGid,
    ): bool {
        return is_array($link)
            && (((int) $link['mode'] & 0170000) === 0120000)
            && (int) $link['uid'] === $expectedUid
            && (int) $link['gid'] === $expectedGid
            && (int) $link['nlink'] === 1
            && $literalTarget === $expectedTarget;
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    private function sameStat(array $left, array $right): bool
    {
        foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $key) {
            if ((int) $left[$key] !== (int) $right[$key]) {
                return false;
            }
        }
        return true;
    }

    private function uid(string $name): int
    {
        $record = function_exists('posix_getpwnam') ? posix_getpwnam($name) : false;
        if (!is_array($record) || !isset($record['uid'])) {
            throw new RepairFailure('id_config_identity_unavailable');
        }
        return (int) $record['uid'];
    }

    private function gid(string $name): int
    {
        $record = function_exists('posix_getgrnam') ? posix_getgrnam($name) : false;
        if (!is_array($record) || !isset($record['gid'])) {
            throw new RepairFailure('id_config_identity_unavailable');
        }
        return (int) $record['gid'];
    }
}

final class PosixFiles implements FilePort
{
    /** @var array<string,int> */
    private array $users = [];
    /** @var array<string,int> */
    private array $groups = [];

    public function __construct(
        private readonly string $atomicScript,
        private readonly InheritedIdConfigSource $idConfigSource,
        private readonly string $toolRevision,
        private readonly string $readinessSha256,
    )
    {
        if (preg_match('/^[0-9a-f]{40}$/D', $this->toolRevision) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $this->readinessSha256) !== 1) {
            throw new RepairFailure('atomic_identity_invalid');
        }
    }

    public function acquireControllerLock(string $path): mixed
    {
        $expected = $this->snapshot($path, 'root', 'root', 0600, 1, 0);
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RepairFailure('controller_lock_open_failed');
        }
        $opened = fstat($handle);
        if (!is_array($opened)
            || (int) $opened['dev'] !== $expected->metadata['dev']
            || (int) $opened['ino'] !== $expected->metadata['ino']
            || !@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RepairFailure('controller_busy');
        }
        return $handle;
    }

    public function releaseControllerLock(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function assertDirectory(string $path, string $owner, string $group, int $mode): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $real = @realpath($path);
        if (!is_array($stat)
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($path)
            || !is_string($real)
            || $real !== $path
            || (int) $stat['uid'] !== $this->uid($owner)
            || (int) $stat['gid'] !== $this->gid($group)
            || ((int) $stat['mode'] & 07777) !== $mode) {
            throw new RepairFailure('directory_metadata_invalid');
        }
    }

    public function exists(string $path): bool
    {
        clearstatcache(true, $path);
        return @lstat($path) !== false;
    }

    public function listNames(string $directory): array
    {
        $items = @scandir($directory, SCANDIR_SORT_ASCENDING);
        if (!is_array($items)) {
            throw new RepairFailure('operation_inventory_failed');
        }
        return array_values(array_filter(
            $items,
            static fn (string $name): bool => $name !== '.' && $name !== '..'
        ));
    }

    public function snapshot(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
        ?int $exactSize = null,
    ): Snapshot {
        clearstatcache(true, $path);
        $named = @lstat($path);
        if (!is_array($named)
            || (($named['mode'] & 0170000) !== 0100000)
            || is_link($path)
            || (int) $named['nlink'] !== 1
            || (int) $named['uid'] !== $this->uid($owner)
            || (int) $named['gid'] !== $this->gid($group)
            || ((int) $named['mode'] & 07777) !== $mode
            || (int) $named['size'] < 0
            || (int) $named['size'] > $maxBytes
            || ($exactSize !== null && (int) $named['size'] !== $exactSize)) {
            throw new RepairFailure('file_metadata_invalid');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RepairFailure('file_open_failed');
        }
        try {
            $opened = fstat($handle);
            if (!is_array($opened) || !$this->sameStat($named, $opened)) {
                throw new RepairFailure('file_identity_changed');
            }
            $bytes = stream_get_contents($handle, $maxBytes + 1);
            $after = fstat($handle);
            if (!is_string($bytes)
                || strlen($bytes) !== (int) $opened['size']
                || !is_array($after)
                || !$this->sameStat($opened, $after)) {
                throw new RepairFailure('file_changed_while_reading');
            }
        } finally {
            fclose($handle);
        }
        return new Snapshot($path, $bytes, hash('sha256', $bytes), [
            'dev' => (int) $after['dev'],
            'ino' => (int) $after['ino'],
            'uid' => (int) $after['uid'],
            'gid' => (int) $after['gid'],
            'mode' => (int) $after['mode'] & 07777,
            'nlink' => (int) $after['nlink'],
            'size' => (int) $after['size'],
        ]);
    }

    public function snapshotCanonicalIdConfig(
        string $path,
        string $owner,
        string $group,
        int $mode,
        int $maxBytes,
    ): Snapshot {
        return $this->idConfigSource->snapshot($path, $owner, $group, $mode, $maxBytes);
    }

    public function canonicalIdConfigChainSha256(): string
    {
        return $this->idConfigSource->chainSha256();
    }

    public function publishExclusive(
        string $path,
        string $bytes,
        string $owner,
        string $group,
        int $mode,
    ): Snapshot {
        if ($bytes === '' || str_contains($bytes, "\0")) {
            throw new RepairFailure('artifact_bytes_invalid');
        }
        $verb = match (basename($path)) {
            'preimage.php' => 'publish-preimage',
            'config.swap.php' => 'publish-swap',
            'prepare.json' => 'publish-prepare',
            'apply-pending.json' => 'publish-pending',
            default => throw new RepairFailure('artifact_publish_contract_invalid'),
        };
        $stage = $path . '.stage';
        if ($this->exists($path)) {
            if ($this->exists($stage)) {
                throw new RepairFailure('artifact_namespace_ambiguous');
            }
            $published = $this->snapshot($path, $owner, $group, $mode, strlen($bytes), strlen($bytes));
            if (!hash_equals($bytes, $published->bytes)) {
                throw new RepairFailure('artifact_conflict');
            }
            return $published;
        }

        if ($verb === 'publish-swap') {
            $raw = Process::run(
                ['/usr/bin/python3.12', $this->atomicScript, 'init-swap-stage'],
                'artifact_stage_initialize_failed',
                $this->atomicEnvironment(),
            );
            if ($raw !== '{"result":"init-swap-stage-ok"}' . "\n") {
                throw new RepairFailure('artifact_stage_initialize_result_invalid');
            }
        }

        $existing = '';
        if ($this->exists($stage)) {
            $staged = $this->snapshot($stage, $owner, $group, $mode, strlen($bytes));
            $existing = $staged->bytes;
            if (!str_starts_with($bytes, $existing)) {
                throw new RepairFailure('artifact_stage_prefix_mismatch');
            }
        }
        $createdByController = $existing === '' && !$this->exists($stage);
        $handle = @fopen($stage, $createdByController ? 'x+b' : 'r+b');
        if (!is_resource($handle)) {
            throw new RepairFailure('artifact_stage_open_failed');
        }
        try {
            if ($createdByController) {
                if (!@chmod($stage, $mode)
                    || !@chown($stage, $this->uid($owner))
                    || !@chgrp($stage, $this->gid($group))) {
                    throw new RepairFailure('artifact_stage_metadata_failed');
                }
            }
            $opened = fstat($handle);
            if (!is_array($opened)
                || (($opened['mode'] & 0170000) !== 0100000)
                || ((int) $opened['mode'] & 07777) !== $mode
                || (int) $opened['uid'] !== $this->uid($owner)
                || (int) $opened['gid'] !== $this->gid($group)
                || (int) $opened['nlink'] !== 1
                || (int) $opened['size'] !== strlen($existing)
                || fseek($handle, strlen($existing), SEEK_SET) !== 0) {
                throw new RepairFailure('artifact_stage_identity_invalid');
            }
            $offset = strlen($existing);
            while ($offset < strlen($bytes)) {
                $written = fwrite($handle, substr($bytes, $offset));
                if (!is_int($written) || $written < 1) {
                    throw new RepairFailure('artifact_stage_write_failed');
                }
                $offset += $written;
            }
            if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                throw new RepairFailure('artifact_stage_sync_failed');
            }
        } finally {
            fclose($handle);
        }
        $this->sync(dirname($stage));
        $staged = $this->snapshot($stage, $owner, $group, $mode, strlen($bytes), strlen($bytes));
        if (!hash_equals($bytes, $staged->bytes)) {
            throw new RepairFailure('artifact_stage_mismatch');
        }
        $raw = Process::run(
            ['/usr/bin/python3.12', $this->atomicScript, $verb],
            'artifact_publish_failed',
            $this->atomicEnvironment(),
        );
        if ($raw !== '{"result":"' . $verb . '-ok"}' . "\n") {
            throw new RepairFailure('artifact_publish_result_invalid');
        }
        if ($this->exists($stage)) {
            throw new RepairFailure('artifact_stage_survived');
        }
        $published = $this->snapshot($path, $owner, $group, $mode, strlen($bytes), strlen($bytes));
        if (!hash_equals($bytes, $published->bytes)) {
            throw new RepairFailure('artifact_publish_mismatch');
        }
        return $published;
    }

    public function lockIdentity(string $path, string $token): array
    {
        if (preg_match('/^mp-feed-config-20260830-(?:deploy|pilot)-[0-9a-f]{64}$/D', $token) !== 1) {
            throw new RepairFailure('lock_token_invalid');
        }
        clearstatcache(true, $path);
        $before = @lstat($path);
        $real = @realpath($path);
        $items = @scandir($path, SCANDIR_SORT_ASCENDING);
        if (!is_array($before)
            || (($before['mode'] & 0170000) !== 0040000)
            || is_link($path)
            || $real !== $path
            || (int) $before['uid'] !== 0
            || (int) $before['gid'] !== 0
            || ((int) $before['mode'] & 07777) !== 0700
            || $items !== ['.', '..', 'owner']) {
            throw new RepairFailure('canonical_lock_identity_invalid');
        }
        $owner = $this->snapshot($path . '/owner', 'root', 'root', 0600, 256, strlen($token) + 1);
        if (!hash_equals($token . "\n", $owner->bytes)) {
            throw new RepairFailure('canonical_lock_owner_invalid');
        }
        clearstatcache(true, $path);
        $after = @lstat($path);
        if (!is_array($after) || !$this->sameStat($before, $after)) {
            throw new RepairFailure('canonical_lock_changed');
        }
        return [
            'token' => $token,
            'directory_dev' => (int) $after['dev'],
            'directory_ino' => (int) $after['ino'],
            'owner_dev' => $owner->metadata['dev'],
            'owner_ino' => $owner->metadata['ino'],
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
        if (!hash_equals($sha256, $snapshot->sha256) || !@unlink($path)) {
            throw new RepairFailure('artifact_remove_refused');
        }
        $this->sync(dirname($path));
        if ($this->exists($path)) {
            throw new RepairFailure('artifact_remove_unconfirmed');
        }
    }

    public function sync(string $path): void
    {
        Process::run(['/usr/bin/sync', '-f', $path], 'sync_failed');
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    private function sameStat(array $left, array $right): bool
    {
        foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $key) {
            if ((int) $left[$key] !== (int) $right[$key]) {
                return false;
            }
        }
        return true;
    }

    private function uid(string $name): int
    {
        if (!isset($this->users[$name])) {
            $record = function_exists('posix_getpwnam') ? posix_getpwnam($name) : false;
            if (!is_array($record) || !isset($record['uid'])) {
                throw new RepairFailure('required_user_missing');
            }
            $this->users[$name] = (int) $record['uid'];
        }
        return $this->users[$name];
    }

    private function gid(string $name): int
    {
        if (!isset($this->groups[$name])) {
            $record = function_exists('posix_getgrnam') ? posix_getgrnam($name) : false;
            if (!is_array($record) || !isset($record['gid'])) {
                throw new RepairFailure('required_group_missing');
            }
            $this->groups[$name] = (int) $record['gid'];
        }
        return $this->groups[$name];
    }

    /** @return array{MILEPOST_FEED_TOOL_REVISION:string,MILEPOST_FEED_READINESS_SHA256:string} */
    private function atomicEnvironment(): array
    {
        return [
            'MILEPOST_FEED_TOOL_REVISION' => $this->toolRevision,
            'MILEPOST_FEED_READINESS_SHA256' => $this->readinessSha256,
        ];
    }
}

final class Process
{
    /** @param list<string> $command */
    public static function run(array $command, string $reason, array $extraEnvironment = []): string
    {
        $environment = ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C', 'LC_ALL' => 'C'];
        foreach ($extraEnvironment as $key => $value) {
            $valid = ($key === 'MILEPOST_FEED_TOOL_REVISION'
                    && is_string($value)
                    && preg_match('/^[0-9a-f]{40}$/D', $value) === 1)
                || ($key === 'MILEPOST_FEED_READINESS_SHA256'
                    && is_string($value)
                    && preg_match('/^[0-9a-f]{64}$/D', $value) === 1);
            if (!$valid || array_key_exists($key, $environment)) {
                throw new RepairFailure($reason);
            }
            $environment[$key] = $value;
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = @proc_open(
            $command,
            $descriptors,
            $pipes,
            '/',
            $environment,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            throw new RepairFailure($reason);
        }
        $stdout = stream_get_contents($pipes[1], 65_537);
        $stderr = stream_get_contents($pipes[2], 65_537);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if (!is_string($stdout)
            || !is_string($stderr)
            || strlen($stdout) > 65_536
            || strlen($stderr) > 65_536
            || $exit !== 0
            || $stderr !== '') {
            throw new RepairFailure($reason);
        }
        return $stdout;
    }
}

final class ProductionAtomic implements AtomicPort
{
    public function __construct(
        private readonly string $script,
        private readonly string $toolRevision,
        private readonly string $readinessSha256,
    ) {
        if (preg_match('/^[0-9a-f]{40}$/D', $this->toolRevision) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $this->readinessSha256) !== 1) {
            throw new RepairFailure('atomic_identity_invalid');
        }
    }

    public function status(): array
    {
        $value = $this->invoke('status');
        if (array_keys($value) !== ['deploy_lock', 'pilot_lock']) {
            throw new RepairFailure('atomic_status_shape_invalid');
        }
        foreach (['deploy_lock', 'pilot_lock'] as $key) {
            if (!is_string($value[$key])
                || !in_array($value[$key], ['absent', 'owned', 'foreign', 'malformed'], true)) {
                throw new RepairFailure('atomic_status_value_invalid');
            }
        }
        /** @var array{deploy_lock:string,pilot_lock:string} $value */
        return $value;
    }

    public function acquireDeploy(): void { $this->expect('acquire-deploy'); }
    public function initLocks(): void { $this->expect('init-locks'); }
    public function acquirePilot(): void { $this->expect('acquire-pilot'); }
    public function exchangeApply(): void { $this->expect('exchange-apply'); }
    public function exchangeRollback(): void { $this->expect('exchange-rollback'); }
    public function sealFinalize(): void { $this->expect('seal-finalize'); }
    public function sealRollback(): void { $this->expect('seal-rollback'); }
    public function sealAbort(): void { $this->expect('seal-abort'); }
    public function closeDeploy(): void { $this->expect('close-deploy'); }
    public function closePilot(): void { $this->expect('close-pilot'); }

    private function expect(string $verb): void
    {
        $value = $this->invoke($verb);
        if (array_keys($value) !== ['result'] || $value['result'] !== $verb . '-ok') {
            throw new RepairFailure('atomic_result_invalid');
        }
    }

    /** @return array<string,mixed> */
    private function invoke(string $verb): array
    {
        $raw = Process::run(
            ['/usr/bin/python3.12', $this->script, $verb],
            'atomic_command_failed',
            [
                'MILEPOST_FEED_TOOL_REVISION' => $this->toolRevision,
                'MILEPOST_FEED_READINESS_SHA256' => $this->readinessSha256,
            ],
        );
        if ($raw === '' || strlen($raw) > 4096 || !str_ends_with($raw, "\n") || substr_count($raw, "\n") !== 1) {
            throw new RepairFailure('atomic_output_invalid');
        }
        try {
            $value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RepairFailure('atomic_output_invalid');
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new RepairFailure('atomic_output_invalid');
        }
        return $value;
    }
}

final class ProductionMachine implements MachinePort
{
    public function lint(string $path): void
    {
        $output = Process::run(['/usr/bin/php8.3', '-n', '-l', $path], 'php_lint_failed');
        if (!str_contains($output, 'No syntax errors detected')) {
            throw new RepairFailure('php_lint_failed');
        }
    }

    public function reloadApache(): void
    {
        Process::run(['/usr/bin/systemctl', 'reload', 'apache2'], 'apache_reload_failed');
    }

    public function publicLogin(string $url): void
    {
        $response = $this->get($url, false);
        if ($response['status'] !== 200
            || $response['effective_url'] !== $url
            || $response['locations'] !== 0) {
            throw new RepairFailure('public_login_validation_failed');
        }
    }

    public function signedFeed(string $url, string $secret): string
    {
        if (strlen($secret) < 32 || strlen($secret) > 4096) {
            throw new RepairFailure('feed_secret_invalid');
        }
        $response = $this->get($url, true);
        if ($response['status'] !== 200
            || $response['effective_url'] !== $url
            || $response['locations'] !== 0
            || strtolower(trim(explode(';', $response['content_type'], 2)[0])) !== 'application/json'
            || count($response['signatures']) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $response['signatures'][0]) !== 1
            || !hash_equals(hash_hmac('sha256', $response['body'], $secret), $response['signatures'][0])) {
            throw new RepairFailure('signed_feed_validation_failed');
        }
        try {
            $document = json_decode($response['body'], false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RepairFailure('signed_feed_shape_invalid');
        }
        if (!$document instanceof \stdClass) {
            throw new RepairFailure('signed_feed_shape_invalid');
        }
        $keys = array_keys(get_object_vars($document));
        sort($keys);
        $legacy = ['count', 'generated_at', 'revoked'];
        $versioned = ['authorization_count', 'authorizations', 'count', 'generated_at', 'revoked'];
        sort($legacy);
        sort($versioned);
        $shape = $keys === $legacy ? 'legacy' : ($keys === $versioned ? 'versioned' : '');
        if ($shape === ''
            || !is_int($document->count ?? null)
            || $document->count < 0
            || !is_array($document->revoked ?? null)
            || count($document->revoked) !== $document->count
            || !is_string($document->generated_at ?? null)) {
            throw new RepairFailure('signed_feed_shape_invalid');
        }
        $generated = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $document->generated_at, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$generated instanceof \DateTimeImmutable
            || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))
            || abs(time() - $generated->getTimestamp()) > 900) {
            throw new RepairFailure('signed_feed_freshness_invalid');
        }
        if ($shape === 'versioned'
            && (!is_int($document->authorization_count ?? null)
                || $document->authorization_count < 0
                || !is_array($document->authorizations ?? null)
                || count($document->authorizations) !== $document->authorization_count)) {
            throw new RepairFailure('signed_feed_shape_invalid');
        }
        return $shape;
    }

    /** @return array{status:int,effective_url:string,content_type:string,locations:int,signatures:list<string>,body:string} */
    private function get(string $url, bool $bodyRequired): array
    {
        if (!function_exists('curl_init')) {
            throw new RepairFailure('curl_extension_required');
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RepairFailure('http_init_failed');
        }
        $body = '';
        $overflow = false;
        $locations = 0;
        $signatures = [];
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [$bodyRequired ? 'Accept: application/json' : 'Accept: text/html'],
            CURLOPT_USERAGENT => '8west-milepost-feed-config-repair-20260830/1.0',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$locations, &$signatures): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $name = strtolower(trim(substr($line, 0, $colon)));
                    $value = trim(substr($line, $colon + 1));
                    if ($name === 'location') {
                        $locations++;
                    } elseif ($name === 'x-suite-signature') {
                        $signatures[] = $value;
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$overflow, $bodyRequired): int {
                if (!$bodyRequired) {
                    return strlen($chunk);
                }
                if (strlen($body) + strlen($chunk) > 16_777_216) {
                    $overflow = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $effective = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        $contentType = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
        curl_close($handle);
        if ($ok !== true || $overflow || ($bodyRequired && $body === '')) {
            throw new RepairFailure('http_request_failed');
        }
        return [
            'status' => $status,
            'effective_url' => $effective,
            'content_type' => $contentType,
            'locations' => $locations,
            'signatures' => $signatures,
            'body' => $body,
        ];
    }
}

final class ReceiverBindings
{
    /** @return array<string,string> */
    public static function parse(string $bytes): array
    {
        if ($bytes === '' || str_contains($bytes, "\0") || str_contains($bytes, "\r")) {
            throw new RepairFailure('receiver_config_encoding_invalid');
        }
        $selected = [
            'MP_PORTAL_ROOT', 'MP_DOCROOT', 'MP_BACKUP_ROOT', 'MP_STATE_FILE',
            'MP_BASE_URL', 'MP_LOCK_FILE',
        ];
        $values = [];
        foreach (explode("\n", $bytes) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $mentions = array_values(array_filter(
                $selected,
                static fn (string $name): bool => preg_match('/\b' . preg_quote($name, '/') . '\b/', $trimmed) === 1
            ));
            if ($mentions === []) {
                continue;
            }
            if (preg_match('/^(?:export\s+)?(MP_[A-Z_]+)=(\"|\')([^\"\'\r\n]*)\2\s*(?:#.*)?$/D', $trimmed, $match) !== 1
                || !in_array($match[1], $selected, true)
                || count($mentions) !== 1
                || $mentions[0] !== $match[1]
                || array_key_exists($match[1], $values)) {
                throw new RepairFailure('receiver_config_literal_invalid');
            }
            $values[$match[1]] = $match[3];
        }
        foreach (['MP_PORTAL_ROOT', 'MP_DOCROOT', 'MP_BACKUP_ROOT', 'MP_STATE_FILE', 'MP_BASE_URL'] as $required) {
            if (!isset($values[$required])) {
                throw new RepairFailure('receiver_config_required_value_missing');
            }
        }
        return $values;
    }

    public static function prove(array $values, OperationPaths $paths): void
    {
        $expected = [
            'MP_PORTAL_ROOT' => $paths->portalRoot,
            'MP_DOCROOT' => $paths->documentRoot,
            'MP_BACKUP_ROOT' => $paths->backupRoot,
            'MP_STATE_FILE' => $paths->stateFile,
            'MP_BASE_URL' => 'https://support.8westit.com',
        ];
        foreach ($expected as $name => $value) {
            if (($values[$name] ?? null) !== $value) {
                throw new RepairFailure('receiver_config_binding_mismatch');
            }
        }
        $lock = $values['MP_LOCK_FILE'] ?? ($values['MP_BACKUP_ROOT'] . '/.mp-deploy.lock');
        if ($lock !== $paths->deployLock) {
            throw new RepairFailure('receiver_deploy_lock_mismatch');
        }
    }
}

final class RepairPlan
{
    /** @param array{before_sha256:string,after_sha256:string,patch_kind:string,after_bytes:string} $patch */
    public function __construct(
        public readonly Snapshot $config,
        public readonly Snapshot $idConfig,
        public readonly Snapshot $auth,
        public readonly Snapshot $revocation,
        public readonly Snapshot $pilot,
        public readonly string $revision,
        public readonly array $patch,
        public readonly string $secret,
    ) {
    }
}

final class RepairedProof
{
    public function __construct(
        public readonly Snapshot $config,
        public readonly Snapshot $idConfig,
        public readonly Snapshot $auth,
        public readonly Snapshot $revocation,
        public readonly Snapshot $pilot,
        public readonly string $revision,
        public readonly string $secret,
    ) {
    }
}

final class Controller
{
    public const OPERATION_ID = 'milepost-id-feed-config-repair-20260830';
    private const LOCKS_SCHEMA = '8west.milepost.feed-config-repair.locks.v2';
    private const PREPARE_SCHEMA = '8west.milepost.feed-config-repair.prepare.v2';
    private const PENDING_SCHEMA = '8west.milepost.feed-config-repair.apply-pending.v2';
    private const TERMINAL_SCHEMA = '8west.milepost.feed-config-repair.terminal.v2';
    /** @var array<string,mixed> */
    private array $readiness = [];
    private string $readinessSha256 = '';

    public function __construct(
        private readonly OperationPaths $paths,
        private readonly ReleasePolicy $release,
        private readonly string $toolRevision,
        private readonly string $expectedReadinessSha256,
        private readonly FilePort $files,
        private readonly AtomicPort $atomic,
        private readonly MachinePort $machine,
    ) {
    }

    /** @return array<string,int|string> */
    public function run(string $mode): array
    {
        if (!in_array($mode, ['plan', 'apply', 'finalize', 'recover', 'rollback'], true)) {
            throw new RepairFailure('mode_refused');
        }
        $handle = $this->files->acquireControllerLock($this->paths->controllerLock);
        try {
            $this->proveFixedLayout();
            return match ($mode) {
                'plan' => $this->plan(),
                'apply' => $this->apply(),
                'finalize' => $this->finalize(),
                'recover' => $this->recover(),
                'rollback' => $this->rollback(),
            };
        } finally {
            $this->files->releaseControllerLock($handle);
        }
    }

    /** @return array<string,int|string> */
    private function plan(): array
    {
        $this->assertInventory(['controller.lock']);
        $this->assertLocks('absent', 'absent');
        $plan = $this->buildPlan(true);
        try {
            return [
                'mode' => 'plan',
                'result' => 'ready',
                'operation_id' => self::OPERATION_ID,
                'revision' => $plan->revision,
                'before_sha256' => $plan->patch['before_sha256'],
                'after_sha256' => $plan->patch['after_sha256'],
                'patch_kind' => $plan->patch['patch_kind'],
                'machine_checks' => 'passed',
                'production_write' => 0,
            ];
        } finally {
            unset($plan);
        }
    }

    /** @return array<string,int|string> */
    private function apply(): array
    {
        $inventory = $this->inventory();
        if ($this->files->exists($this->paths->pendingReceipt)) {
            $pending = $this->readPending();
            $this->assertPendingState($pending);
            return $this->status('apply', 'already_pending', 0);
        }
        if ($inventory !== ['controller.lock']) {
            throw new RepairFailure('quarantine_existing_operation_state');
        }
        $this->assertLocks('absent', 'absent');
        $this->atomic->initLocks();
        try {
            $this->atomic->acquireDeploy();
            $this->atomic->acquirePilot();
        } catch (Throwable $error) {
            try {
                $this->abortBeforeConfigArtifacts();
            } catch (Throwable) {
                throw new RepairFailure('quarantine_partial_lock_acquire');
            }
            throw $this->reason($error, 'lock_acquire_failed');
        }
        $plan = null;
        $stage = null;
        $exchanged = false;
        try {
            $this->assertLocks('owned', 'owned');
            $plan = $this->buildPlan(true);
            $preimage = $this->files->exists($this->paths->preimage)
                ? $this->files->snapshot($this->paths->preimage, 'root', 'root', 0600, 8_388_608)
                : $this->files->publishExclusive(
                    $this->paths->preimage,
                    $plan->config->bytes,
                    'root',
                    'root',
                    0600,
                );
            if (!hash_equals($plan->config->sha256, $preimage->sha256)) {
                throw new RepairFailure('preimage_verification_failed');
            }
            $stage = $this->files->exists($this->paths->swap)
                ? $this->files->snapshot($this->paths->swap, 'mpdeploy', 'www-data', 0640, 8_388_608)
                : $this->files->publishExclusive(
                    $this->paths->swap,
                    $plan->patch['after_bytes'],
                    'mpdeploy',
                    'www-data',
                    0640,
                );
            $this->machine->lint($this->paths->swap);
            if (!hash_equals($plan->patch['after_sha256'], $stage->sha256)) {
                throw new RepairFailure('repair_stage_verification_failed');
            }
            $prepare = $this->encodePrepare($plan, $stage);
            $this->assertNoSecret($prepare, $plan->secret);
            $this->files->publishExclusive($this->paths->prepare, $prepare, 'root', 'root', 0600);
            $this->assertPlanUnchanged($plan);
            $this->atomic->exchangeApply();
            $exchanged = true;
            $this->files->sync($this->paths->milepostConfig);
            $this->files->sync($this->paths->operationRoot);
            $this->assertRepaired($plan);
            $this->machine->reloadApache();
            $this->machine->publicLogin($this->paths->publicUrl);
            $feedShape = $this->machine->signedFeed($this->paths->feedUrl, $plan->secret);
            $pending = $this->encodePending($plan, $feedShape);
            $this->assertNoSecret($pending, $plan->secret);
            $this->files->publishExclusive($this->paths->pendingReceipt, $pending, 'root', 'root', 0600);
            $this->assertLocks('owned', 'owned');
            return $this->status('apply', 'pending_human_browser_acceptance', 1) + [
                'revision' => $plan->revision,
                'before_sha256' => $plan->patch['before_sha256'],
                'after_sha256' => $plan->patch['after_sha256'],
                'machine_checks' => 'passed',
                'human_browser_acceptance' => 'required',
                'locks' => 'held',
            ];
        } catch (Throwable $error) {
            if ($exchanged && $plan instanceof RepairPlan) {
                try {
                    $this->rollbackAfterFailure($plan);
                } catch (Throwable) {
                    throw new RepairFailure('quarantine_post_exchange_failure');
                }
            } elseif ($this->inventory() === ['controller.lock', 'locks.json']) {
                try {
                    $this->abortBeforeConfigArtifacts();
                } catch (Throwable) {
                    throw new RepairFailure('quarantine_preartifact_failure');
                }
            }
            throw $this->reason($error, 'apply_failed');
        } finally {
            unset($stage, $plan);
        }
    }

    /** @return array<string,int|string> */
    private function finalize(): array
    {
        if ($this->files->exists($this->paths->terminalReceipt)) {
            $terminal = $this->readTerminal();
            if (($terminal['outcome'] ?? null) !== 'finalize') {
                throw new RepairFailure('terminal_outcome_conflict');
            }
            $this->finishTerminalClose($terminal);
            return $this->status('finalize', 'already_finalized', 0);
        }
        $this->assertLocks('owned', 'owned');
        $pending = $this->readPending();
        $prepare = $this->readPrepare();
        $this->assertPrepareLockIdentities($prepare);
        $this->assertPendingMatchesPrepare($pending, $prepare);
        $this->assertConfigIdentity($prepare['after']);
        $proof = $this->buildRepairedProof();
        try {
            $this->assertPendingMatchesRepaired($pending, $proof);
            $this->machine->lint($this->paths->milepostConfig);
            $this->machine->publicLogin($this->paths->publicUrl);
            $shape = $this->machine->signedFeed($this->paths->feedUrl, $proof->secret);
            if (($pending['feed_shape'] ?? null) !== $shape) {
                throw new RepairFailure('pending_machine_evidence_changed');
            }
            $this->atomic->sealFinalize();
            $terminal = $this->readTerminal();
            if ($terminal['outcome'] !== 'finalize') {
                throw new RepairFailure('terminal_outcome_conflict');
            }
            $this->finishTerminalClose($terminal);
            return $this->status('finalize', 'completed', 1) + [
                'human_browser_acceptance' => 'confirmed_by_finalize_invocation',
                'locks' => 'closed',
            ];
        } finally {
            unset($proof);
        }
    }

    /** @return array<string,int|string> */
    private function rollback(): array
    {
        if ($this->files->exists($this->paths->terminalReceipt)) {
            $terminal = $this->readTerminal();
            if (($terminal['outcome'] ?? null) !== 'rollback') {
                throw new RepairFailure('terminal_outcome_conflict');
            }
            $this->finishTerminalClose($terminal);
            return $this->status('rollback', 'already_restored', 0);
        }
        $this->assertLocks('owned', 'owned');
        $pending = $this->readPending();
        $prepare = $this->readPrepare();
        $this->assertPrepareLockIdentities($prepare);
        $this->assertPendingMatchesPrepare($pending, $prepare);
        $this->assertConfigIdentity($prepare['after']);
        $this->atomic->exchangeRollback();
        $this->files->sync($this->paths->milepostConfig);
        $this->assertConfigIdentity($prepare['before']);
        $this->machine->lint($this->paths->milepostConfig);
        $this->machine->reloadApache();
        $this->machine->publicLogin($this->paths->publicUrl);
        $this->atomic->sealRollback();
        $terminal = $this->readTerminal();
        if ($terminal['outcome'] !== 'rollback') {
            throw new RepairFailure('terminal_outcome_conflict');
        }
        $this->finishTerminalClose($terminal);
        return $this->status('rollback', 'completed', 1) + ['locks' => 'closed'];
    }

    /** @return array<string,int|string> */
    private function recover(): array
    {
        $locks = $this->atomic->status();
        if (in_array('foreign', $locks, true) || in_array('malformed', $locks, true)) {
            throw new RepairFailure('quarantine_foreign_lock_state');
        }
        if ($this->files->exists($this->paths->terminalReceipt)) {
            $terminal = $this->readTerminal();
            $this->finishTerminalClose($terminal);
            return $this->status('recover', 'terminal_close_completed', 1);
        }
        if ($this->files->exists($this->paths->terminalReceipt . '.stage')) {
            return $this->recoverTerminalStage($locks);
        }
        if (!$this->files->exists($this->paths->prepare)) {
            return $this->recoverWithoutPrepare($locks);
        }
        if ($locks !== ['deploy_lock' => 'owned', 'pilot_lock' => 'owned']) {
            throw new RepairFailure('quarantine_partial_or_missing_lock_state');
        }
        $prepare = $this->readPrepare();
        $this->assertPrepareLockIdentities($prepare);
        $this->assertKnownInventoryForRecovery();
        $current = $this->files->snapshot($this->paths->milepostConfig, 'mpdeploy', 'www-data', 0640, 8_388_608);
        if ($this->snapshotMatchesIdentity($current, $prepare['after'])) {
            if ($this->files->exists($this->paths->pendingReceipt)) {
                $pending = $this->readPending();
                $this->assertPendingMatchesPrepare($pending, $prepare);
                return $this->status('recover', 'pending_human_browser_acceptance', 0) + ['locks' => 'held'];
            }
            if ($this->files->exists($this->paths->pendingReceipt . '.stage')) {
                $proof = $this->buildRepairedProof();
                try {
                    $preimage = $this->files->snapshot(
                        $this->paths->preimage,
                        'root',
                        'root',
                        0600,
                        8_388_608,
                    );
                    $patch = StaticConfig::planAuthorizationFeedSecret(
                        $proof->idConfig->bytes,
                        $preimage->bytes,
                    );
                    if (!hash_equals((string) $prepare['before']['sha256'], $preimage->sha256)
                        || !hash_equals((string) $prepare['after']['sha256'], $proof->config->sha256)
                        || !hash_equals($patch['after_sha256'], $proof->config->sha256)) {
                        throw new RepairFailure('pending_stage_live_state_mismatch');
                    }
                    $plan = new RepairPlan(
                        $preimage,
                        $proof->idConfig,
                        $proof->auth,
                        $proof->revocation,
                        $proof->pilot,
                        $proof->revision,
                        $patch,
                        $proof->secret,
                    );
                    $this->machine->lint($this->paths->milepostConfig);
                    $this->machine->publicLogin($this->paths->publicUrl);
                    $shape = $this->machine->signedFeed($this->paths->feedUrl, $proof->secret);
                    $pendingBytes = $this->encodePending($plan, $shape);
                    $this->assertNoSecret($pendingBytes, $proof->secret);
                    $this->files->publishExclusive(
                        $this->paths->pendingReceipt,
                        $pendingBytes,
                        'root',
                        'root',
                        0600,
                    );
                    $pending = $this->readPending();
                    $this->assertPendingState($pending);
                    return $this->status('recover', 'pending_human_browser_acceptance', 0)
                        + ['locks' => 'held'];
                } finally {
                    unset($proof, $plan, $patch);
                }
            }
            $this->atomic->exchangeRollback();
            $this->files->sync($this->paths->milepostConfig);
            $this->assertConfigIdentity($prepare['before']);
            $this->machine->lint($this->paths->milepostConfig);
            $this->machine->reloadApache();
            $this->machine->publicLogin($this->paths->publicUrl);
            $this->atomic->sealRollback();
            $terminal = $this->readTerminal();
            $this->finishTerminalClose($terminal);
            return $this->status('recover', 'rolled_back_unreceipted_repair', 1) + ['locks' => 'closed'];
        }
        if ($this->snapshotMatchesIdentity($current, $prepare['before'])) {
            $this->machine->lint($this->paths->milepostConfig);
            $this->machine->reloadApache();
            $this->machine->publicLogin($this->paths->publicUrl);
            $this->atomic->sealRollback();
            $terminal = $this->readTerminal();
            $this->finishTerminalClose($terminal);
            return $this->status('recover', 'recovered_original', 1) + ['locks' => 'closed'];
        }
        throw new RepairFailure('quarantine_foreign_config_state');
    }

    /** @param array{deploy_lock:string,pilot_lock:string} $locks @return array<string,int|string> */
    private function recoverWithoutPrepare(array $locks): array
    {
        $inventory = $this->inventory();
        if ($inventory === ['controller.lock', 'locks.json.stage']
            && $locks === ['deploy_lock' => 'absent', 'pilot_lock' => 'absent']) {
            $this->atomic->initLocks();
            $inventory = $this->inventory();
            $locks = $this->atomic->status();
        }
        if ($inventory === ['controller.lock', 'locks.json']) {
            // A crash may leave the durable plan before either strict lock stage,
            // after only deploy, or part-way through pilot.  init-locks is the
            // sole dirfd-based idempotent completer for those exact states.
            $this->atomic->initLocks();
            $this->atomic->sealAbort();
            $terminal = $this->readTerminal();
            if ($terminal['outcome'] !== 'abort') {
                throw new RepairFailure('terminal_outcome_conflict');
            }
            $this->finishTerminalClose($terminal);
            return $this->status('recover', 'aborted_before_config_artifacts', 1) + ['locks' => 'closed'];
        }
        $allowed = [
            'config.swap.php', 'config.swap.php.stage', 'controller.lock', 'locks.json',
            'preimage.php', 'preimage.php.stage', 'prepare.json.stage',
        ];
        foreach ($inventory as $name) {
            if (!in_array($name, $allowed, true)) {
                throw new RepairFailure('quarantine_partial_prepare_state');
            }
        }
        if (!in_array('preimage.php', $inventory, true)
            && !in_array('preimage.php.stage', $inventory, true)
            || $locks !== ['deploy_lock' => 'owned', 'pilot_lock' => 'owned']) {
            throw new RepairFailure('quarantine_partial_prepare_state');
        }
        $plan = $this->buildPlan(false);
        try {
            $preimage = $this->files->exists($this->paths->preimage)
                ? $this->files->snapshot($this->paths->preimage, 'root', 'root', 0600, 8_388_608)
                : $this->files->publishExclusive(
                    $this->paths->preimage,
                    $plan->config->bytes,
                    'root',
                    'root',
                    0600,
                );
            if (!hash_equals($plan->config->sha256, $preimage->sha256)
                || !hash_equals($plan->config->bytes, $preimage->bytes)) {
                throw new RepairFailure('quarantine_partial_preimage_mismatch');
            }
            $stage = $this->files->exists($this->paths->swap)
                ? $this->files->snapshot($this->paths->swap, 'mpdeploy', 'www-data', 0640, 8_388_608)
                : $this->files->publishExclusive(
                    $this->paths->swap,
                    $plan->patch['after_bytes'],
                    'mpdeploy',
                    'www-data',
                    0640,
                );
            if (!hash_equals($plan->patch['after_sha256'], $stage->sha256)
                || !hash_equals($plan->patch['after_bytes'], $stage->bytes)) {
                throw new RepairFailure('quarantine_partial_swap_mismatch');
            }
            $this->machine->lint($this->paths->swap);
            $this->assertPlanUnchanged($plan);
            $prepare = $this->encodePrepare($plan, $stage);
            $this->assertNoSecret($prepare, $plan->secret);
            $this->files->publishExclusive($this->paths->prepare, $prepare, 'root', 'root', 0600);
            $this->machine->lint($this->paths->milepostConfig);
            $this->machine->reloadApache();
            $this->machine->publicLogin($this->paths->publicUrl);
            $this->atomic->sealRollback();
            $terminal = $this->readTerminal();
            if ($terminal['outcome'] !== 'rollback') {
                throw new RepairFailure('terminal_outcome_conflict');
            }
            $this->finishTerminalClose($terminal);
            return $this->status('recover', 'reconstructed_and_recovered_original', 1) + ['locks' => 'closed'];
        } finally {
            unset($plan);
        }
    }

    /** @param array{deploy_lock:string,pilot_lock:string} $locks @return array<string,int|string> */
    private function recoverTerminalStage(array $locks): array
    {
        if ($this->files->exists($this->paths->terminalReceipt)) {
            throw new RepairFailure('quarantine_terminal_namespace_ambiguous');
        }
        if (!$this->files->exists($this->paths->prepare)) {
            $this->assertInventory(['controller.lock', 'locks.json', 'terminal.json.stage']);
            $this->atomic->sealAbort();
        } else {
            if ($locks !== ['deploy_lock' => 'owned', 'pilot_lock' => 'owned']) {
                throw new RepairFailure('quarantine_partial_or_missing_lock_state');
            }
            $prepare = $this->readPrepare();
            $this->assertPrepareLockIdentities($prepare);
            $this->assertKnownInventoryForRecovery();
            $current = $this->files->snapshot(
                $this->paths->milepostConfig,
                'mpdeploy',
                'www-data',
                0640,
                8_388_608,
            );
            if ($this->snapshotMatchesIdentity($current, $prepare['after'])) {
                // The protected deterministic stage is evidence that finalize
                // was already invoked; atomic verifies its exact byte prefix.
                $this->atomic->sealFinalize();
            } elseif ($this->snapshotMatchesIdentity($current, $prepare['before'])) {
                $this->atomic->sealRollback();
            } else {
                throw new RepairFailure('quarantine_foreign_config_state');
            }
        }
        $terminal = $this->readTerminal();
        $this->finishTerminalClose($terminal);
        return $this->status('recover', 'terminal_stage_close_completed', 1) + ['locks' => 'closed'];
    }

    private function proveFixedLayout(): void
    {
        $this->files->assertDirectory($this->paths->toolRoot, 'root', 'root', 0700);
        $this->files->assertDirectory($this->paths->operationRoot, 'root', 'root', 0700);
        $this->snapshotFixedPortalRevision();
        $expectedInventory = [
            'Controller.php', 'StaticConfig.php', 'atomic_ops.py', 'config_source_exec.py',
            'install-manifest.json', 'install_tool_package.py', 'launcher.sh', 'readiness.json',
        ];
        if ($this->files->listNames($this->paths->toolRoot) !== $expectedInventory) {
            throw new RepairFailure('tool_tree_inventory_invalid');
        }
        $installed = [
            'Controller.php' => $this->files->snapshot(
                $this->paths->controller,
                'root',
                'root',
                0600,
                1_048_576,
            ),
            'StaticConfig.php' => $this->files->snapshot(
                $this->paths->staticConfig,
                'root',
                'root',
                0600,
                1_048_576,
            ),
            'atomic_ops.py' => $this->files->snapshot(
                $this->paths->atomicOps,
                'root',
                'root',
                0600,
                1_048_576,
            ),
            'config_source_exec.py' => $this->files->snapshot(
                $this->paths->configSourceExec,
                'root',
                'root',
                0600,
                1_048_576,
            ),
            'install_tool_package.py' => $this->files->snapshot(
                $this->paths->toolInstaller,
                'root',
                'root',
                0600,
                1_048_576,
            ),
            'launcher.sh' => $this->files->snapshot(
                $this->paths->launcher,
                'root',
                'root',
                0700,
                262_144,
            ),
            'receiver.sh' => $this->files->snapshot(
                $this->paths->receiverScript,
                'mpdeploy',
                'mpdeploy',
                0755,
                1_048_576,
            ),
        ];
        $this->files->snapshot($this->paths->idReleaseLock, 'root', 'root', 0600, 1, 0);
        $this->files->snapshot($this->paths->idDeployLock, 'root', 'root', 0600, 1, 0);
        $receiver = $this->files->snapshot($this->paths->receiverConfig, 'mpdeploy', 'mpdeploy', 0600, 262_144);
        $bindings = ReceiverBindings::parse($receiver->bytes);
        ReceiverBindings::prove($bindings, $this->paths);
        $manifest = $this->files->snapshot(
            $this->paths->installManifest,
            'root',
            'root',
            0600,
            65_536,
        );
        $readiness = $this->files->snapshot(
            $this->paths->readinessReceipt,
            'root',
            'root',
            0600,
            65_536,
        );
        $this->proveInstallManifest($manifest, $installed);
        $this->proveReadinessReceipt($readiness, $manifest, $installed, $receiver, $bindings);
    }

    /** @param array<string,Snapshot> $installed */
    private function proveInstallManifest(Snapshot $manifest, array $installed): void
    {
        $value = $this->decodeExactJson($manifest->bytes, 'install_manifest_invalid');
        if ($this->encodeJson($value) !== $manifest->bytes
            || array_keys($value) !== ['schema', 'tool_revision', 'portal_revision', 'files', 'receiver_contract']
            || $value['schema'] !== '8west.milepost.feed-config-repair.install-manifest.v1'
            || $value['tool_revision'] !== $this->toolRevision
            || $value['portal_revision'] !== $this->release->revision
            || !is_array($value['files'] ?? null)
            || array_keys($value['files']) !== array_keys($installed)
            || !is_array($value['receiver_contract'] ?? null)) {
            throw new RepairFailure('install_manifest_invalid');
        }
        $expectedPaths = [
            'Controller.php' => $this->paths->controller,
            'StaticConfig.php' => $this->paths->staticConfig,
            'atomic_ops.py' => $this->paths->atomicOps,
            'config_source_exec.py' => $this->paths->configSourceExec,
            'install_tool_package.py' => $this->paths->toolInstaller,
            'launcher.sh' => $this->paths->launcher,
            'receiver.sh' => $this->paths->receiverScript,
        ];
        foreach ($installed as $name => $snapshot) {
            $entry = $value['files'][$name] ?? null;
            if (!is_array($entry)
                || array_keys($entry) !== ['destination', 'owner', 'group', 'mode', 'sha256', 'size']
                || $entry['destination'] !== $expectedPaths[$name]
                || $entry['owner'] !== ($name === 'receiver.sh' ? 'mpdeploy' : 'root')
                || $entry['group'] !== ($name === 'receiver.sh' ? 'mpdeploy' : 'root')
                || $entry['mode'] !== ($name === 'launcher.sh' ? 0700 : ($name === 'receiver.sh' ? 0755 : 0600))
                || $entry['sha256'] !== $snapshot->sha256
                || $entry['size'] !== $snapshot->metadata['size']) {
                throw new RepairFailure('install_manifest_file_mismatch');
            }
        }
        $contract = $value['receiver_contract'];
        if (array_keys($contract) !== [
                'command_prefix', 'launcher', 'modes', 'identity_frame',
            ]
            || $contract['command_prefix'] !== 'milepost-feed-config-'
            || $contract['launcher'] !== $this->paths->launcher
            || $contract['modes'] !== ['plan', 'apply', 'finalize', 'recover', 'rollback']
            || $contract['identity_frame']
                !== 'lowercase-hex40-newline-lowercase-hex64-newline') {
            throw new RepairFailure('install_manifest_receiver_contract_mismatch');
        }
    }

    /**
     * @param array<string,Snapshot> $installed
     * @param array<string,string> $bindings
     */
    private function proveReadinessReceipt(
        Snapshot $receipt,
        Snapshot $manifest,
        array $installed,
        Snapshot $receiverConfig,
        array $bindings,
    ): void {
        $value = $this->decodeExactJson($receipt->bytes, 'readiness_receipt_invalid');
        $fileEvidence = [];
        foreach ($installed as $name => $snapshot) {
            $fileEvidence[$name] = $this->readinessIdentity($snapshot);
        }
        $contractDigest = hash(
            'sha256',
            $this->encodeJson([
                'MP_PORTAL_ROOT' => $bindings['MP_PORTAL_ROOT'],
                'MP_DOCROOT' => $bindings['MP_DOCROOT'],
                'MP_BACKUP_ROOT' => $bindings['MP_BACKUP_ROOT'],
                'MP_STATE_FILE' => $bindings['MP_STATE_FILE'],
                'MP_BASE_URL' => $bindings['MP_BASE_URL'],
                'MP_LOCK_FILE' => $bindings['MP_LOCK_FILE'] ?? ($bindings['MP_BACKUP_ROOT'] . '/.mp-deploy.lock'),
            ]),
        );
        if ($this->encodeJson($value) !== $receipt->bytes
            || array_keys($value) !== [
                'schema', 'tool_revision', 'portal_revision', 'manifest', 'files',
                'receiver_config', 'receiver_contract_sha256', 'id_config',
                'id_config_chain_sha256',
            ]
            || $value['schema'] !== '8west.milepost.feed-config-repair.readiness.v1'
            || $receipt->sha256 !== $this->expectedReadinessSha256
            || $value['tool_revision'] !== $this->toolRevision
            || $value['portal_revision'] !== $this->release->revision
            || ($value['manifest'] ?? null) !== $this->readinessIdentity($manifest)
            || ($value['files'] ?? null) !== $fileEvidence
            || ($value['receiver_config'] ?? null) !== $this->readinessIdentity($receiverConfig)
            || ($value['receiver_contract_sha256'] ?? null) !== $contractDigest
            || !$this->validReadinessIdentity($value['id_config'] ?? null)
            || !is_string($value['id_config_chain_sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $value['id_config_chain_sha256']) !== 1) {
            throw new RepairFailure('readiness_receipt_mismatch');
        }
        $this->readiness = $value;
        $this->readinessSha256 = $receipt->sha256;
    }

    private function buildPlan(bool $network): RepairPlan
    {
        $revision = $this->snapshotFixedPortalRevision();
        $auth = $this->files->snapshot(
            $this->paths->authSource,
            'mpdeploy',
            'mpdeploy',
            0644,
            16_777_216,
            $this->release->authSize,
        );
        $revocation = $this->files->snapshot(
            $this->paths->revocationSource,
            'mpdeploy',
            'mpdeploy',
            0644,
            16_777_216,
            $this->release->revocationSize,
        );
        $pilot = $this->files->snapshot(
            $this->paths->pilotSource,
            'mpdeploy',
            'mpdeploy',
            0644,
            16_777_216,
            $this->release->pilotSize,
        );
        if (!hash_equals($this->release->authSha256, $auth->sha256)
            || !hash_equals($this->release->revocationSha256, $revocation->sha256)
            || !hash_equals($this->release->pilotSha256, $pilot->sha256)) {
            throw new RepairFailure('approved_source_hash_mismatch');
        }
        $config = $this->files->snapshot($this->paths->milepostConfig, 'mpdeploy', 'www-data', 0640, 8_388_608);
        $id = $this->files->snapshotCanonicalIdConfig(
            $this->paths->idConfig,
            'ubuntu',
            'www-data',
            0640,
            8_388_608,
        );
        $this->assertReadinessIdConfig($id);
        $patch = StaticConfig::planAuthorizationFeedSecret($id->bytes, $config->bytes);
        $idArray = PhpArrayConfig::parse($id->bytes)->staticArray();
        $secret = ConfigContract::idFeedSigningSecret($idArray);
        unset($idArray);
        if (!hash_equals($config->sha256, $patch['before_sha256'])
            || !hash_equals(hash('sha256', $patch['after_bytes']), $patch['after_sha256'])) {
            throw new RepairFailure('static_patch_hash_mismatch');
        }
        if ($network) {
            $this->machine->publicLogin($this->paths->publicUrl);
            $this->machine->signedFeed($this->paths->feedUrl, $secret);
        }
        return new RepairPlan($config, $id, $auth, $revocation, $pilot, $revision, $patch, $secret);
    }

    private function buildRepairedProof(): RepairedProof
    {
        $revision = $this->snapshotFixedPortalRevision();
        $auth = $this->files->snapshot(
            $this->paths->authSource,
            'mpdeploy',
            'mpdeploy',
            0644,
            16_777_216,
            $this->release->authSize,
        );
        $revocation = $this->files->snapshot(
            $this->paths->revocationSource,
            'mpdeploy',
            'mpdeploy',
            0644,
            16_777_216,
            $this->release->revocationSize,
        );
        $pilot = $this->files->snapshot(
            $this->paths->pilotSource,
            'mpdeploy',
            'mpdeploy',
            0644,
            16_777_216,
            $this->release->pilotSize,
        );
        if (!hash_equals($this->release->authSha256, $auth->sha256)
            || !hash_equals($this->release->revocationSha256, $revocation->sha256)
            || !hash_equals($this->release->pilotSha256, $pilot->sha256)) {
            throw new RepairFailure('approved_source_hash_mismatch');
        }
        $config = $this->files->snapshot($this->paths->milepostConfig, 'mpdeploy', 'www-data', 0640, 8_388_608);
        $id = $this->files->snapshotCanonicalIdConfig(
            $this->paths->idConfig,
            'ubuntu',
            'www-data',
            0640,
            8_388_608,
        );
        $this->assertReadinessIdConfig($id);
        $idArray = PhpArrayConfig::parse($id->bytes)->staticArray();
        $secret = ConfigContract::idFeedSigningSecret($idArray);
        unset($idArray);
        $target = PhpArrayConfig::parse($config->bytes)->staticArray();
        ConfigContract::assertTargetAfter($target, $secret);
        unset($target);
        return new RepairedProof($config, $id, $auth, $revocation, $pilot, $revision, $secret);
    }

    private function assertPlanUnchanged(RepairPlan $plan): void
    {
        $current = $this->files->snapshot($this->paths->milepostConfig, 'mpdeploy', 'www-data', 0640, 8_388_608);
        $id = $this->files->snapshotCanonicalIdConfig(
            $this->paths->idConfig,
            'ubuntu',
            'www-data',
            0640,
            8_388_608,
        );
        $this->assertReadinessIdConfig($id);
        $state = $this->files->snapshot($this->paths->stateFile, 'mpdeploy', 'mpdeploy', 0644, 41, 41);
        if (!hash_equals($plan->config->sha256, $current->sha256)
            || !hash_equals($plan->config->bytes, $current->bytes)
            || !hash_equals($plan->idConfig->sha256, $id->sha256)
            || !hash_equals($plan->revision . "\n", $state->bytes)) {
            throw new RepairFailure('live_state_changed_before_exchange');
        }
    }

    private function snapshotFixedPortalRevision(): string
    {
        $state = $this->files->snapshot(
            $this->paths->stateFile,
            'mpdeploy',
            'mpdeploy',
            0644,
            41,
            41,
        );
        if (preg_match('/^[0-9a-f]{40}\n$/D', $state->bytes) !== 1) {
            throw new RepairFailure('deployed_revision_invalid');
        }
        $expected = $this->release->revision . "\n";
        if (!hash_equals($expected, $state->bytes)) {
            throw new RepairFailure('approved_source_revision_mismatch');
        }
        return $this->release->revision;
    }

    private function assertReadinessIdConfig(Snapshot $snapshot): void
    {
        if ($this->readiness === []
            || ($this->readiness['id_config'] ?? null) !== $this->readinessIdentity($snapshot)
            || ($this->readiness['id_config_chain_sha256'] ?? null)
                !== $this->files->canonicalIdConfigChainSha256()) {
            throw new RepairFailure('readiness_id_config_mismatch');
        }
    }

    private function assertRepaired(RepairPlan $plan): void
    {
        $current = $this->files->snapshot($this->paths->milepostConfig, 'mpdeploy', 'www-data', 0640, 8_388_608);
        if (!hash_equals($plan->patch['after_sha256'], $current->sha256)
            || !hash_equals($plan->patch['after_bytes'], $current->bytes)) {
            throw new RepairFailure('repaired_config_verification_failed');
        }
        $parsed = PhpArrayConfig::parse($current->bytes)->staticArray();
        ConfigContract::assertTargetAfter($parsed, $plan->secret);
        unset($parsed);
    }

    private function rollbackAfterFailure(RepairPlan $plan): void
    {
        $this->atomic->exchangeRollback();
        $this->files->sync($this->paths->milepostConfig);
        $this->assertConfigIdentity($plan->config->atomicIdentity());
        $this->machine->lint($this->paths->milepostConfig);
        $this->machine->reloadApache();
        $this->machine->publicLogin($this->paths->publicUrl);
        $this->atomic->sealRollback();
        $terminal = $this->readTerminal();
        $this->finishTerminalClose($terminal);
    }

    private function abortBeforeConfigArtifacts(): void
    {
        $this->assertInventory(['controller.lock', 'locks.json']);
        $this->atomic->sealAbort();
        $terminal = $this->readTerminal();
        if ($terminal['outcome'] !== 'abort') {
            throw new RepairFailure('terminal_outcome_conflict');
        }
        $this->finishTerminalClose($terminal);
    }

    /** @param array<string,mixed> $identity */
    private function assertConfigIdentity(array $identity): void
    {
        if (!$this->validIdentity($identity)) {
            throw new RepairFailure('recorded_config_identity_invalid');
        }
        $current = $this->files->snapshot($this->paths->milepostConfig, 'mpdeploy', 'www-data', 0640, 8_388_608);
        if (!$this->snapshotMatchesIdentity($current, $identity)) {
            throw new RepairFailure('config_state_identity_mismatch');
        }
    }

    /** @param array<string,mixed> $identity */
    private function snapshotMatchesIdentity(Snapshot $snapshot, array $identity): bool
    {
        if (!$this->validIdentity($identity) || !hash_equals((string) $identity['sha256'], $snapshot->sha256)) {
            return false;
        }
        foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size'] as $key) {
            if ($snapshot->metadata[$key] !== $identity[$key]) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string,mixed> */
    private function readLocks(): array
    {
        $snapshot = $this->files->snapshot($this->paths->locksJson, 'root', 'root', 0600, 16_384);
        if (!str_ends_with($snapshot->bytes, "\n") || substr_count($snapshot->bytes, "\n") !== 1) {
            throw new RepairFailure('locks_contract_invalid');
        }
        $value = $this->decodeExactJson($snapshot->bytes, 'locks_contract_invalid');
        if (array_keys($value) !== [
                'schema', 'operation_id', 'tool_revision', 'readiness_sha256',
                'uid', 'gid', 'deploy_token', 'pilot_token',
            ]
            || $value['schema'] !== self::LOCKS_SCHEMA
            || $value['operation_id'] !== self::OPERATION_ID
            || $value['tool_revision'] !== $this->toolRevision
            || $value['readiness_sha256'] !== $this->readinessSha256
            || $value['uid'] !== 0
            || $value['gid'] !== 0
            || !is_string($value['deploy_token'] ?? null)
            || preg_match('/^mp-feed-config-20260830-deploy-[0-9a-f]{64}$/D', $value['deploy_token']) !== 1
            || !is_string($value['pilot_token'] ?? null)
            || preg_match('/^mp-feed-config-20260830-pilot-[0-9a-f]{64}$/D', $value['pilot_token']) !== 1
            || hash_equals($value['deploy_token'], $value['pilot_token'])) {
            throw new RepairFailure('locks_contract_invalid');
        }
        return ['value' => $value, 'sha256' => $snapshot->sha256];
    }

    /** @return array<string,mixed> */
    private function readPrepare(): array
    {
        $snapshot = $this->files->snapshot($this->paths->prepare, 'root', 'root', 0600, 65_536);
        $value = $this->decodeExactJson($snapshot->bytes, 'prepare_json_invalid');
        if (array_keys($value) !== [
                'schema', 'operation_id', 'tool_revision', 'readiness_sha256',
                'locks_json_sha256', 'before', 'after', 'locks',
            ]
            || $value['schema'] !== self::PREPARE_SCHEMA
            || $value['operation_id'] !== self::OPERATION_ID
            || $value['tool_revision'] !== $this->toolRevision
            || $value['readiness_sha256'] !== $this->readinessSha256
            || !is_string($value['locks_json_sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $value['locks_json_sha256']) !== 1
            || !$this->validIdentity($value['before'] ?? null)
            || !$this->validIdentity($value['after'] ?? null)
            || !is_array($value['locks'] ?? null)
            || array_keys($value['locks']) !== ['deploy', 'pilot']
            || !$this->validLockIdentity($value['locks']['deploy'] ?? null, 'deploy')
            || !$this->validLockIdentity($value['locks']['pilot'] ?? null, 'pilot')) {
            throw new RepairFailure('prepare_contract_invalid');
        }
        $locks = $this->readLocks();
        if (!hash_equals($value['locks_json_sha256'], $locks['sha256'])
            || !hash_equals($value['locks']['deploy']['token'], $locks['value']['deploy_token'])
            || !hash_equals($value['locks']['pilot']['token'], $locks['value']['pilot_token'])) {
            throw new RepairFailure('prepare_locks_mismatch');
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private function readPending(): array
    {
        $snapshot = $this->files->snapshot($this->paths->pendingReceipt, 'root', 'root', 0600, 65_536);
        $value = $this->decodeExactJson($snapshot->bytes, 'pending_receipt_invalid');
        $expectedKeys = [
            'schema', 'operation_id', 'tool_revision', 'readiness_sha256',
            'revision', 'prepare_sha256',
            'before_sha256', 'after_sha256', 'auth_source', 'revocation_source',
            'pilot_source', 'id_config', 'patch_kind',
            'machine_checks', 'feed_shape', 'human_browser_acceptance',
        ];
        if (array_keys($value) !== $expectedKeys
            || $value['schema'] !== self::PENDING_SCHEMA
            || $value['operation_id'] !== self::OPERATION_ID
            || $value['tool_revision'] !== $this->toolRevision
            || $value['readiness_sha256'] !== $this->readinessSha256
            || $value['machine_checks'] !== 'passed'
            || $value['human_browser_acceptance'] !== 'pending'
            || !in_array($value['feed_shape'], ['legacy', 'versioned'], true)
            || !is_string($value['revision'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', $value['revision']) !== 1
            || !in_array($value['patch_kind'] ?? null, ['insert_missing_key', 'replace_empty_literal'], true)) {
            throw new RepairFailure('pending_receipt_invalid');
        }
        foreach (['prepare_sha256', 'before_sha256', 'after_sha256'] as $key) {
            if (!is_string($value[$key]) || preg_match('/^[0-9a-f]{64}$/D', $value[$key]) !== 1) {
                throw new RepairFailure('pending_receipt_invalid');
            }
        }
        foreach (['auth_source', 'revocation_source', 'pilot_source', 'id_config'] as $key) {
            if (!$this->validEvidenceIdentity($value[$key] ?? null)) {
                throw new RepairFailure('pending_receipt_invalid');
            }
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private function readTerminal(): array
    {
        $snapshot = $this->files->snapshot($this->paths->terminalReceipt, 'root', 'root', 0600, 65_536);
        $value = $this->decodeExactJson($snapshot->bytes, 'terminal_receipt_invalid');
        if (array_keys($value) !== [
                'schema', 'operation_id', 'tool_revision', 'readiness_sha256', 'outcome',
                'locks_json_sha256',
                'prepare_sha256', 'config_sha256', 'config_dev', 'config_ino',
            ]
            || $value['schema'] !== self::TERMINAL_SCHEMA
            || $value['operation_id'] !== self::OPERATION_ID
            || $value['tool_revision'] !== $this->toolRevision
            || $value['readiness_sha256'] !== $this->readinessSha256
            || !in_array($value['outcome'], ['finalize', 'rollback', 'abort'], true)
            || !is_string($value['locks_json_sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $value['locks_json_sha256']) !== 1) {
            throw new RepairFailure('terminal_receipt_invalid');
        }
        if ($value['outcome'] === 'abort') {
            if ($value['prepare_sha256'] !== null
                || $value['config_sha256'] !== null
                || $value['config_dev'] !== null
                || $value['config_ino'] !== null) {
                throw new RepairFailure('terminal_receipt_invalid');
            }
        } elseif (!is_string($value['prepare_sha256'])
            || preg_match('/^[0-9a-f]{64}$/D', $value['prepare_sha256']) !== 1
            || !is_string($value['config_sha256'])
            || preg_match('/^[0-9a-f]{64}$/D', $value['config_sha256']) !== 1
            || !is_int($value['config_dev'])
            || $value['config_dev'] < 1
            || !is_int($value['config_ino'])
            || $value['config_ino'] < 1) {
            throw new RepairFailure('terminal_receipt_invalid');
        }
        $locks = $this->readLocks();
        if (!hash_equals($value['locks_json_sha256'], $locks['sha256'])) {
            throw new RepairFailure('terminal_locks_mismatch');
        }
        return $value;
    }

    private function assertPendingState(array $pending): void
    {
        $this->assertLocks('owned', 'owned');
        $prepare = $this->readPrepare();
        $this->assertPrepareLockIdentities($prepare);
        $this->assertPendingMatchesPrepare($pending, $prepare);
        $this->assertConfigIdentity($prepare['after']);
    }

    private function assertPrepareLockIdentities(array $prepare): void
    {
        if (!isset($prepare['locks']['deploy'], $prepare['locks']['pilot'])
            || !$this->validLockIdentity($prepare['locks']['deploy'], 'deploy')
            || !$this->validLockIdentity($prepare['locks']['pilot'], 'pilot')) {
            throw new RepairFailure('prepare_lock_identity_invalid');
        }
        $deploy = $this->files->lockIdentity(
            $this->paths->deployLock,
            (string) $prepare['locks']['deploy']['token'],
        );
        $pilot = $this->files->lockIdentity(
            $this->paths->pilotLock,
            (string) $prepare['locks']['pilot']['token'],
        );
        if ($deploy !== $prepare['locks']['deploy'] || $pilot !== $prepare['locks']['pilot']) {
            throw new RepairFailure('prepare_lock_identity_mismatch');
        }
    }

    private function assertPendingMatchesPrepare(array $pending, array $prepare): void
    {
        $prepareBytes = $this->files->snapshot($this->paths->prepare, 'root', 'root', 0600, 65_536)->bytes;
        if (!hash_equals((string) $pending['prepare_sha256'], hash('sha256', $prepareBytes))
            || $pending['tool_revision'] !== $prepare['tool_revision']
            || $pending['readiness_sha256'] !== $prepare['readiness_sha256']
            || !hash_equals((string) $pending['before_sha256'], (string) $prepare['before']['sha256'])
            || !hash_equals((string) $pending['after_sha256'], (string) $prepare['after']['sha256'])) {
            throw new RepairFailure('pending_prepare_mismatch');
        }
    }

    private function assertPendingMatchesRepaired(array $pending, RepairedProof $proof): void
    {
        if ($pending['revision'] !== $proof->revision
            || !hash_equals((string) $pending['after_sha256'], $proof->config->sha256)
            || $pending['auth_source'] !== $this->evidenceIdentity($proof->auth)
            || $pending['revocation_source'] !== $this->evidenceIdentity($proof->revocation)
            || $pending['pilot_source'] !== $this->evidenceIdentity($proof->pilot)
            || $pending['id_config'] !== $this->evidenceIdentity($proof->idConfig)) {
            throw new RepairFailure('pending_live_state_mismatch');
        }
    }

    private function finishTerminalClose(array $terminal): void
    {
        $prepare = null;
        if ($terminal['outcome'] === 'abort') {
            $this->assertInventory(['controller.lock', 'locks.json', 'terminal.json']);
        } else {
            $this->assertTerminalInventoryKnown();
            $prepareSnapshot = $this->files->snapshot($this->paths->prepare, 'root', 'root', 0600, 65_536);
            $prepare = $this->readPrepare();
            $identity = $terminal['outcome'] === 'finalize' ? $prepare['after'] : $prepare['before'];
            if (!hash_equals((string) $terminal['prepare_sha256'], $prepareSnapshot->sha256)
                || !hash_equals((string) $terminal['config_sha256'], (string) $identity['sha256'])
                || $terminal['config_dev'] !== $identity['dev']
                || $terminal['config_ino'] !== $identity['ino']) {
                throw new RepairFailure('terminal_prepare_mismatch');
            }
            $current = $this->files->snapshot(
                $this->paths->milepostConfig,
                'mpdeploy',
                'www-data',
                0640,
                8_388_608,
            );
            if (!hash_equals((string) $terminal['config_sha256'], $current->sha256)
                || $terminal['config_dev'] !== $current->metadata['dev']
                || $terminal['config_ino'] !== $current->metadata['ino']) {
                throw new RepairFailure('terminal_config_mismatch');
            }
        }
        $locks = $this->atomic->status();
        if (in_array('foreign', $locks, true) || in_array('malformed', $locks, true)) {
            throw new RepairFailure('quarantine_foreign_lock_state');
        }
        if (!in_array($locks, [
            ['deploy_lock' => 'owned', 'pilot_lock' => 'owned'],
            ['deploy_lock' => 'owned', 'pilot_lock' => 'absent'],
            ['deploy_lock' => 'absent', 'pilot_lock' => 'absent'],
        ], true)) {
            throw new RepairFailure('quarantine_partial_lock_close');
        }
        if ($terminal['outcome'] === 'abort') {
            // Abort may close an unacquired stage or an acquired canonical lock.
            // Atomic owns that distinction; status intentionally reports only
            // canonical locks, so both idempotent close verbs are mandatory.
            $this->atomic->closePilot();
            $this->atomic->closeDeploy();
        } else {
            if ($locks['pilot_lock'] === 'owned') {
                $this->atomic->closePilot();
            }
            if ($locks['deploy_lock'] === 'owned') {
                $this->atomic->closeDeploy();
            }
        }
        $this->assertLocks('absent', 'absent');
        if (is_array($prepare) && $this->files->exists($this->paths->swap)) {
            $this->removeSwapForState(
                $prepare,
                $terminal['outcome'] === 'finalize' ? 'before' : 'after',
            );
        }
    }

    private function removeSwapForState(array $prepare, string $identity): void
    {
        if (!$this->files->exists($this->paths->swap)) {
            return;
        }
        if (!isset($prepare[$identity]) || !$this->validIdentity($prepare[$identity])) {
            throw new RepairFailure('swap_record_invalid');
        }
        $this->files->removeExact(
            $this->paths->swap,
            (string) $prepare[$identity]['sha256'],
            'mpdeploy',
            'www-data',
            0640,
        );
    }

    private function assertLocks(string $deploy, string $pilot): void
    {
        $status = $this->atomic->status();
        if ($status !== ['deploy_lock' => $deploy, 'pilot_lock' => $pilot]) {
            if (in_array('foreign', $status, true) || in_array('malformed', $status, true)) {
                throw new RepairFailure('quarantine_foreign_lock_state');
            }
            throw new RepairFailure('lock_state_mismatch');
        }
    }

    /** @return list<string> */
    private function inventory(): array
    {
        return $this->files->listNames($this->paths->operationRoot);
    }

    /** @param list<string> $expected */
    private function assertInventory(array $expected): void
    {
        $actual = $this->inventory();
        sort($expected);
        if ($actual !== $expected) {
            throw new RepairFailure('quarantine_operation_inventory');
        }
    }

    private function assertKnownInventoryForRecovery(): void
    {
        $allowed = [
            'apply-pending.json', 'apply-pending.json.stage', 'config.swap.php', 'controller.lock',
            'locks.json', 'preimage.php', 'prepare.json', 'terminal.json.stage',
        ];
        foreach ($this->inventory() as $name) {
            if (!in_array($name, $allowed, true)) {
                throw new RepairFailure('quarantine_operation_inventory');
            }
        }
        foreach (['controller.lock', 'locks.json', 'preimage.php', 'prepare.json'] as $required) {
            if (!in_array($required, $this->inventory(), true)) {
                throw new RepairFailure('quarantine_operation_inventory');
            }
        }
    }

    private function assertTerminalInventoryKnown(): void
    {
        $allowed = [
            'apply-pending.json', 'config.swap.php', 'controller.lock', 'locks.json',
            'preimage.php', 'prepare.json', 'terminal.json',
        ];
        $actual = $this->inventory();
        foreach ($actual as $name) {
            if (!in_array($name, $allowed, true)) {
                throw new RepairFailure('quarantine_operation_inventory');
            }
        }
        foreach (['controller.lock', 'locks.json', 'preimage.php', 'prepare.json', 'terminal.json'] as $required) {
            if (!in_array($required, $actual, true)) {
                throw new RepairFailure('quarantine_operation_inventory');
            }
        }
    }

    private function encodePrepare(RepairPlan $plan, Snapshot $stage): string
    {
        $locks = $this->readLocks();
        $deploy = $this->files->lockIdentity(
            $this->paths->deployLock,
            (string) $locks['value']['deploy_token'],
        );
        $pilot = $this->files->lockIdentity(
            $this->paths->pilotLock,
            (string) $locks['value']['pilot_token'],
        );
        return $this->encodeJson([
            'schema' => self::PREPARE_SCHEMA,
            'operation_id' => self::OPERATION_ID,
            'tool_revision' => $this->toolRevision,
            'readiness_sha256' => $this->readinessSha256,
            'locks_json_sha256' => $locks['sha256'],
            'before' => $plan->config->atomicIdentity(),
            'after' => $stage->atomicIdentity(),
            'locks' => ['deploy' => $deploy, 'pilot' => $pilot],
        ]);
    }

    private function encodePending(RepairPlan $plan, string $feedShape): string
    {
        $prepare = $this->files->snapshot($this->paths->prepare, 'root', 'root', 0600, 65_536);
        return $this->encodeJson([
            'schema' => self::PENDING_SCHEMA,
            'operation_id' => self::OPERATION_ID,
            'tool_revision' => $this->toolRevision,
            'readiness_sha256' => $this->readinessSha256,
            'revision' => $plan->revision,
            'prepare_sha256' => $prepare->sha256,
            'before_sha256' => $plan->patch['before_sha256'],
            'after_sha256' => $plan->patch['after_sha256'],
            'auth_source' => $this->evidenceIdentity($plan->auth),
            'revocation_source' => $this->evidenceIdentity($plan->revocation),
            'pilot_source' => $this->evidenceIdentity($plan->pilot),
            'id_config' => $this->evidenceIdentity($plan->idConfig),
            'patch_kind' => $plan->patch['patch_kind'],
            'machine_checks' => 'passed',
            'feed_shape' => $feedShape,
            'human_browser_acceptance' => 'pending',
        ]);
    }

    /** @param array<string,mixed> $value */
    private function encodeJson(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        } catch (JsonException) {
            throw new RepairFailure('receipt_encoding_failed');
        }
    }

    /** @return array<string,mixed> */
    private function decodeJson(string $bytes, string $reason): array
    {
        if ($bytes === '' || strlen($bytes) > 65_536 || str_contains($bytes, "\r") || str_contains($bytes, "\0")) {
            throw new RepairFailure($reason);
        }
        try {
            $value = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RepairFailure($reason);
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new RepairFailure($reason);
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private function decodeExactJson(string $bytes, string $reason): array
    {
        if (!str_ends_with($bytes, "\n") || substr_count($bytes, "\n") !== 1) {
            throw new RepairFailure($reason);
        }
        $value = $this->decodeJson($bytes, $reason);
        try {
            $canonical = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        } catch (JsonException) {
            throw new RepairFailure($reason);
        }
        if (!hash_equals($canonical, $bytes)) {
            throw new RepairFailure($reason);
        }
        return $value;
    }

    private function validIdentity(mixed $value): bool
    {
        if (!is_array($value)
            || array_keys($value) !== ['sha256', 'dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size']
            || !is_string($value['sha256'])
            || preg_match('/^[0-9a-f]{64}$/D', $value['sha256']) !== 1) {
            return false;
        }
        foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 0) {
                return false;
            }
        }
        return $value['dev'] > 0 && $value['ino'] > 0 && $value['mode'] === 0640 && $value['nlink'] === 1;
    }

    private function validLockIdentity(mixed $value, string $role): bool
    {
        if (!is_array($value)
            || array_keys($value) !== [
                'token', 'directory_dev', 'directory_ino', 'owner_dev', 'owner_ino', 'uid', 'gid',
            ]
            || !is_string($value['token'] ?? null)
            || preg_match(
                '/^mp-feed-config-20260830-' . preg_quote($role, '/') . '-[0-9a-f]{64}$/D',
                $value['token'],
            ) !== 1) {
            return false;
        }
        foreach (['directory_dev', 'directory_ino', 'owner_dev', 'owner_ino', 'uid', 'gid'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 0) {
                return false;
            }
        }
        return $value['directory_dev'] > 0
            && $value['directory_ino'] > 0
            && $value['owner_dev'] > 0
            && $value['owner_ino'] > 0
            && $value['uid'] === 0
            && $value['gid'] === 0;
    }

    /** @return array{sha256:string,size:int,dev:int,ino:int} */
    private function evidenceIdentity(Snapshot $snapshot): array
    {
        return [
            'sha256' => $snapshot->sha256,
            'size' => $snapshot->metadata['size'],
            'dev' => $snapshot->metadata['dev'],
            'ino' => $snapshot->metadata['ino'],
        ];
    }

    /** @return array{sha256:string,dev:int,ino:int,uid:int,gid:int,mode:int,nlink:int,size:int} */
    private function readinessIdentity(Snapshot $snapshot): array
    {
        return [
            'sha256' => $snapshot->sha256,
            'dev' => $snapshot->metadata['dev'],
            'ino' => $snapshot->metadata['ino'],
            'uid' => $snapshot->metadata['uid'],
            'gid' => $snapshot->metadata['gid'],
            'mode' => $snapshot->metadata['mode'],
            'nlink' => $snapshot->metadata['nlink'],
            'size' => $snapshot->metadata['size'],
        ];
    }

    private function validReadinessIdentity(mixed $value): bool
    {
        if (!is_array($value)
            || array_keys($value) !== ['sha256', 'dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size']
            || !is_string($value['sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $value['sha256']) !== 1) {
            return false;
        }
        foreach (['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 0) {
                return false;
            }
        }
        return $value['dev'] > 0 && $value['ino'] > 0 && $value['nlink'] === 1;
    }

    private function validEvidenceIdentity(mixed $value): bool
    {
        if (!is_array($value)
            || array_keys($value) !== ['sha256', 'size', 'dev', 'ino']
            || !is_string($value['sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $value['sha256']) !== 1) {
            return false;
        }
        foreach (['size', 'dev', 'ino'] as $key) {
            if (!is_int($value[$key]) || $value[$key] < 0) {
                return false;
            }
        }
        return $value['dev'] > 0 && $value['ino'] > 0;
    }

    private function exactUtc(mixed $value): bool
    {
        if (!is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value) !== 1) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        return $date instanceof \DateTimeImmutable
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d\TH:i:s\Z') === $value;
    }

    private function assertNoSecret(string $bytes, string $secret): void
    {
        if ($secret === '' || str_contains($bytes, $secret)) {
            throw new RepairFailure('secret_redaction_failed');
        }
    }

    /** @return array<string,int|string> */
    private function status(string $mode, string $result, int $write): array
    {
        return [
            'mode' => $mode,
            'result' => $result,
            'operation_id' => self::OPERATION_ID,
            'production_write' => $write,
        ];
    }

    private function reason(Throwable $error, string $fallback): RepairFailure
    {
        $reason = $error instanceof RepairFailure ? $error->getMessage() : $fallback;
        if (preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $reason) !== 1) {
            $reason = $fallback;
        }
        return new RepairFailure($reason);
    }
}

final class Cli
{
    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        if (count($argv) !== 4
            || !in_array($argv[1], ['plan', 'apply', 'finalize', 'recover', 'rollback'], true)
            || preg_match('/^[0-9a-f]{40}$/D', $argv[2]) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $argv[3]) !== 1) {
            self::emit(['ok' => false, 'reason' => 'mode_refused']);
            return 64;
        }
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || PHP_OS_FAMILY !== 'Linux') {
            self::emit(['ok' => false, 'reason' => 'root_linux_required']);
            return 1;
        }
        $paths = OperationPaths::production();
        $idReleaseProof = null;
        $idDeployProof = null;
        $idConfigSource = null;
        try {
            $script = @realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
            if ($script !== $paths->controller || __FILE__ !== $paths->controller) {
                throw new RepairFailure('fixed_entry_path_required');
            }
            $idReleaseProof = self::proveInheritedIdLock($paths->idReleaseLock, 9, 'id_release');
            $idDeployProof = self::proveInheritedIdLock($paths->idDeployLock, 8, 'id_deploy');
            $idConfigSource = InheritedIdConfigSource::fromProcess($paths->idConfig);
            $controller = new Controller(
                $paths,
                ReleasePolicy::production(),
                $argv[2],
                $argv[3],
                new PosixFiles($paths->atomicOps, $idConfigSource, $argv[2], $argv[3]),
                new ProductionAtomic($paths->atomicOps, $argv[2], $argv[3]),
                new ProductionMachine(),
            );
            self::emit(['ok' => true] + $controller->run($argv[1]));
            return 0;
        } catch (Throwable $error) {
            $reason = $error instanceof RepairFailure ? $error->getMessage() : 'unexpected_failure';
            if (preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $reason) !== 1) {
                $reason = 'unexpected_failure';
            }
            self::emit(['ok' => false, 'reason' => $reason]);
            return 1;
        } finally {
            if ($idConfigSource instanceof InheritedIdConfigSource) {
                $idConfigSource->close();
            }
            if (is_resource($idDeployProof)) {
                fclose($idDeployProof);
            }
            if (is_resource($idReleaseProof)) {
                fclose($idReleaseProof);
            }
        }
    }

    private static function proveInheritedIdLock(string $expectedPath, int $fd, string $role): mixed
    {
        if (!in_array([$fd, $role], [[9, 'id_release'], [8, 'id_deploy']], true)) {
            throw new RepairFailure('id_lock_proof_contract_invalid');
        }
        $fdPath = '/proc/self/fd/' . $fd;
        $target = @readlink($fdPath);
        // php://fd duplicates the inherited descriptor and therefore preserves
        // its open-file description. Reopening /proc/self/fd/9 could create a
        // separate open-file description and self-conflict on Linux flock.
        $handle = @fopen('php://fd/' . $fd, 'rb');
        clearstatcache(true, $expectedPath);
        $named = @lstat($expectedPath);
        $real = @realpath($expectedPath);
        if ($target !== $expectedPath
            || !is_resource($handle)
            || !is_array($named)
            || (($named['mode'] & 0170000) !== 0100000)
            || is_link($expectedPath)
            || $real !== $expectedPath) {
            throw new RepairFailure($role . '_lock_proof_missing');
        }
        $stat = fstat($handle);
        if (!is_array($stat)
            || (int) $stat['dev'] !== (int) $named['dev']
            || (int) $stat['ino'] !== (int) $named['ino']
            || (($stat['mode'] & 0170000) !== 0100000)
            || ((int) $stat['mode'] & 07777) !== 0600
            || (int) $stat['uid'] !== 0
            || (int) $stat['gid'] !== 0
            || (int) $stat['nlink'] !== 1
            || (int) $stat['size'] !== 0
            || !@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RepairFailure($role . '_lock_proof_invalid');
        }
        return $handle;
    }

    /** @param array<string,int|string|bool> $value */
    private static function emit(array $value): void
    {
        try {
            echo json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
        } catch (JsonException) {
            echo "{\"ok\":false,\"reason\":\"output_encoding_failed\"}\n";
        }
    }
}

if (isset($_SERVER['SCRIPT_FILENAME'])
    && is_string($_SERVER['SCRIPT_FILENAME'])
    && @realpath($_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    exit(Cli::main($argv));
}
