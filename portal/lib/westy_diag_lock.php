<?php
/** Tenant-scoped advisory locks shared by diagnostic drivers and passive workers. */
declare(strict_types=1);

function diag_lock(PDO $pdo, string $scope): ?string
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return 'fixture';
    $name = 'westy:' . tenant_require() . ':' . $scope;
    $s = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $s->execute([$name]);
    if ((int)$s->fetchColumn() !== 1) return null;
    return $name;
}

function diag_unlock(PDO $pdo, ?string $name): void
{
    if ($name === null || $name === 'fixture') return;
    $s = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $s->execute([$name]);
}
