<?php
/** Shared P2 scratch schema and fixtures. Callers supply their own disposable database and portal. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/sql_file.php';

function li_test_schema(PDO $db): void
{
    mp_test_execute_sql_file($db, __DIR__ . '/../db/schema.sql');
    // Fresh bootstrap already has the P1 tables and usage columns. Job types live in migrations.
    li_test_apply_job_enum($db);
}

/** Advance the fixture's strict jobs ENUM using the shipped P1 definition. */
function li_test_apply_job_enum(PDO $db): void
{
    $migration = file_get_contents(mp_test_migration('2026-12-04_lan_install_v2.sql'));
    $alters = array_filter(mp_test_sql_statements($migration), static fn(string $sql): bool =>
        preg_match('/^ALTER TABLE jobs\b/im', $sql) === 1);
    if (count($alters) !== 1) throw new RuntimeException('Missing P1 job type definition');
    $db->exec(reset($alters));
}

/** Use the real writer even when seeding deliberately malformed historical payloads for a refusal. */
function li_test_job(PDO $db, int $agentId, string $payload, string $status = 'running',
    string $type = 'lan_install', string $via = 'poll'): int
{
    $id = mp_job_insert($db, $agentId, null, $type, $payload);
    $db->prepare('UPDATE jobs SET status=?, delivered_via=?, picked_at=IF(?="queued",NULL,UTC_TIMESTAMP()) WHERE id=?')
        ->execute([$status, $via, $status, $id]);
    return $id;
}

function li_test_row(PDO $db, string $sql, array $params): ?array
{
    $s = $db->prepare($sql);
    $s->execute($params);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

function li_test_targets(): array
{
    return [
        ['ip' => '192.0.2.31', 'mac' => '02:00:00:00:00:31', 'name' => 'fixture-one', 'node_id' => 31],
        ['ip' => '192.0.2.32', 'mac' => null, 'name' => null],
    ];
}

function li_test_payload(array $pin, string $mode = 'machine', ?int $ref = null, int $deployment = 1): string
{
    return li_build_payload($deployment, li_test_targets(), $pin, 'https://fixture.invalid',
        ['mode' => $mode, 'cred_ref' => $ref]);
}
