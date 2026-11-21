'use strict';

/**
 * Regression proof for the post-commit alert side effect in metrics_snapshot.php.
 *
 * The real endpoint is copied into a temporary, DB/network-free fixture and executed with two
 * accepted agents in different tenant scopes. Alert evaluation for the first agent throws a
 * deliberately sensitive exception; the second must still run, the already-committed metrics
 * response must remain intact, and stderr may expose only the bounded aggregate failure count.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const ENDPOINT_REL = 'portal/public/api/svc/metrics_snapshot.php';

test('one alert failure is contained and later tenants run without changing the metrics response', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-metrics-alert-isolation-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));

  const endpointDir = path.join(root, 'public', 'api', 'svc');
  const libDir = path.join(root, 'lib');
  const marker = path.join(root, 'alert-events.txt');
  fs.mkdirSync(endpointDir, { recursive: true });
  fs.mkdirSync(libDir, { recursive: true });
  fs.copyFileSync(path.join(REPO_ROOT, ENDPOINT_REL), path.join(endpointDir, 'metrics_snapshot.php'));

  fs.writeFileSync(path.join(libDir, 'svc_auth.php'), String.raw`<?php
if (!function_exists('mb_substr')) {
    function mb_substr(string $value, int $start, ?int $length = null): string {
        return $length === null ? substr($value, $start) : substr($value, $start, $length);
    }
}
final class FakeStatement {
    private string $sql;
    private array $args = [];
    public function __construct(string $sql) { $this->sql = $sql; }
    public function execute(array $args = []): bool { $this->args = $args; return true; }
    public function fetch(): array|false {
        if (!str_starts_with($this->sql, 'SELECT a.id')) return false;
        $id = (int)$this->args[0];
        return ['id' => $id, 'tenant_id' => $id === 1 ? 101 : 202, 'tenant_status' => 'active'];
    }
}
final class FakePdo {
    public function prepare(string $sql): FakeStatement { return new FakeStatement($sql); }
    public function beginTransaction(): bool { return true; }
    public function commit(): bool {
        file_put_contents((string)getenv('MP_ALERT_MARKER'), "commit\n", FILE_APPEND);
        return true;
    }
    public function rollBack(): bool { return true; }
}
function enforce_https(): void {}
function require_service(): void {}
function read_json_body(): array {
    return ['items' => [
        ['agent_id' => 2, 'tenant_id' => 202, 'online' => true, 'cpu' => 42],
        ['agent_id' => 1, 'tenant_id' => 101, 'online' => true, 'cpu' => 91],
    ]];
}
function db(): FakePdo { return new FakePdo(); }
function audit($actor, $tenant, string $event, string $details): void {}
function json_err(string $message, int $status): never { fwrite(STDOUT, json_encode(['error' => $message])); exit(1); }
function json_out(array $response): never { fwrite(STDOUT, json_encode($response)); exit(0); }
`);

  fs.writeFileSync(path.join(libDir, 'tenancy.php'), String.raw`<?php
function tenant_mode(): string { return 'pool'; }
function mp_svc_tenant_gate(?array $row, mixed $claim, string $mode, mixed $status): array {
    return ['ok' => true, 'tenant_id' => (int)$row['tenant_id']];
}
function tenant_scope(int $tenantId, callable $callback): mixed {
    file_put_contents((string)getenv('MP_ALERT_MARKER'), "scope:$tenantId\n", FILE_APPEND);
    return $callback();
}
`);

  fs.writeFileSync(path.join(libDir, 'alerts.php'), String.raw`<?php
function alerts_enabled(): bool { return true; }
function alerts_evaluate($pdo, int $agentId, array $samples, string $sampledAt): void {
    if ($agentId === 1) {
        throw new RuntimeException('SENSITIVE agent=1 tenant=101 internal/path.php stack-data');
    }
    file_put_contents((string)getenv('MP_ALERT_MARKER'), "alert:$agentId\n", FILE_APPEND);
}
`);

  const run = spawnSync('php', [path.join(endpointDir, 'metrics_snapshot.php')], {
    cwd: root,
    encoding: 'utf8',
    env: { ...process.env, REQUEST_METHOD: 'POST', MP_ALERT_MARKER: marker },
  });
  if (run.error && run.error.code === 'ENOENT') {
    if (IN_CI) assert.fail('php is unavailable in CI — the alert-isolation behavioral proof must not skip');
    t.skip('php CLI not available locally');
    return;
  }
  assert.equal(run.status, 0, `endpoint failed:\n${run.stdout}${run.stderr}`);

  assert.deepEqual(JSON.parse(run.stdout), {
    ok: true,
    updated: 2,
    skipped: 0,
    history: 2,
  }, 'the post-commit alert failure must not alter or decorate the metrics response');
  assert.equal(fs.readFileSync(marker, 'utf8'), 'commit\nscope:101\nscope:202\nalert:2\n',
    'the later agent in a different tenant scope must still be evaluated after the first throws');
  assert.equal(run.stderr.trim(), 'metrics_snapshot: post-commit alert failures=1',
    'stderr must contain only the bounded aggregate failure count');
  assert.doesNotMatch(run.stderr, /SENSITIVE|agent=|tenant=|RuntimeException|internal\/path|stack/i,
    'no identifier, exception message/type, path, or stack may leak');
});
