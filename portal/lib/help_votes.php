<?php
declare(strict_types=1);

require_once __DIR__.'/tenancy.php';

function mp_help_votes_ready(PDO $pdo): bool
{
    static $ready = null;
    $ready ??= new WeakMap();
    if (isset($ready[$pdo])) return $ready[$pdo];

    $tenantId = tenant_require();
    try {
        tenant_query($pdo, 'SELECT helpful FROM help_article_votes WHERE tenant_id = ? LIMIT 0', [$tenantId], $tenantId);
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) === 1146 || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            && str_contains($error->getMessage(), 'no such table: help_article_votes'))) {
            return $ready[$pdo] = false;
        }
        throw $error;
    }
    return $ready[$pdo] = true;
}

/** @return array<string, bool> Unexpired votes keyed by article ID. */
function mp_help_votes_for(PDO $pdo, int $tenantId, int $userId): array
{
    $rows = tenant_query($pdo, 'SELECT article_id, helpful FROM help_article_votes
        WHERE tenant_id = ? AND user_id = ? AND expires_at > UTC_TIMESTAMP()', [$tenantId, $userId], $tenantId);
    return array_map('boolval', $rows->fetchAll(PDO::FETCH_KEY_PAIR));
}

function mp_help_vote_set(PDO $pdo, int $tenantId, int $userId, string $articleId, ?bool $helpful): void
{
    if ($helpful === null) {
        $clear = tenant_prepare($pdo, 'DELETE FROM help_article_votes
            WHERE tenant_id = ? AND user_id = ? AND article_id = ?', $tenantId);
        $clear->execute([$tenantId, $userId, $articleId]);
        return;
    }

    // The user ID is global. Verify its owner on insert and keep an old owner's row intact on a PK collision.
    $save = tenant_prepare($pdo, 'INSERT INTO help_article_votes
        (tenant_id, user_id, article_id, helpful, created_at, updated_at, expires_at)
        SELECT u.tenant_id, u.id, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 400 DAY
        FROM users u WHERE u.tenant_id = ? AND u.id = ?
        ON DUPLICATE KEY UPDATE
            helpful = IF(help_article_votes.tenant_id = u.tenant_id, ?, help_article_votes.helpful),
            updated_at = IF(help_article_votes.tenant_id = u.tenant_id, UTC_TIMESTAMP(), help_article_votes.updated_at),
            expires_at = IF(help_article_votes.tenant_id = u.tenant_id, UTC_TIMESTAMP() + INTERVAL 400 DAY, help_article_votes.expires_at)', $tenantId);
    $save->execute([$articleId, (int)$helpful, $tenantId, $userId, (int)$helpful]);
    // An identical vote in the same second can also affect zero rows. Only acknowledge a vote this person owns.
    if ($save->rowCount() === 0 && (mp_help_votes_for($pdo, $tenantId, $userId)[$articleId] ?? null) !== $helpful) {
        throw new RuntimeException('Vote could not be saved.');
    }
}

function mp_help_votes_purge(PDO $pdo, int $tenantId, int $limit = 200): int
{
    if ($limit <= 0) return 0;
    $delete = tenant_prepare($pdo, 'DELETE FROM help_article_votes WHERE tenant_id = ? AND expires_at <= UTC_TIMESTAMP()
        ORDER BY expires_at LIMIT ?', $tenantId);
    $delete->bindValue(1, $tenantId, PDO::PARAM_INT);
    $delete->bindValue(2, $limit, PDO::PARAM_INT);
    $delete->execute();
    return $delete->rowCount();
}
