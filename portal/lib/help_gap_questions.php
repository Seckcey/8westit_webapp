<?php
declare(strict_types=1);

function mp_help_gap_how_to(string $question): bool
{
    return preg_match('/\b(?:how|where|can\s+i|what\s+does)\b/iu', $question) === 1;
}

function mp_help_gap_covered(array $matches): bool
{
    foreach ($matches as $row) {
        if (($row['covers'] ?? true) === true) return true;
    }
    return false;
}

function mp_help_gap_text(string $question): string
{
    require_once __DIR__.'/westy_workflow_learning.php';
    if (!mb_check_encoding($question, 'UTF-8')) return '';
    $clean = westy_case_text($question, PHP_INT_MAX);
    return mb_strcut(trim(preg_replace('/\s+/u', ' ', $clean) ?? ''), 0, 200, 'UTF-8');
}

/** Best effort, one insert, with a short wait for both row and metadata locks. */
function mp_help_gap_record(array $user, string $question, array $matches, ?PDO $pdo = null): void
{
    if (mp_help_gap_covered($matches) || !mp_help_gap_how_to($question)) return;
    try {
        $tenantId = tenant_require();
        if ((int)($user['tenant_id'] ?? 0) !== $tenantId) return;
        $text = mp_help_gap_text($question);
        if ($text === '') return;
        $pdo ??= db();
        $waits = null;
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $waits = $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout')->fetch(PDO::FETCH_NUM);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout=1, SESSION lock_wait_timeout=1');
        }
        try {
            $now = time();
            tenant_query($pdo, "INSERT INTO help_gap_questions (tenant_id,user_id,surface,question,created_at,expires_at)
                SELECT u.tenant_id,u.id,'technician',?,?,? FROM users u JOIN tenants t ON t.id=u.tenant_id
                WHERE u.tenant_id=? AND u.id=? AND u.is_active=1 AND u.role IN ('admin','tech') AND t.status='active'",
                [$text, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + 90*86400), $tenantId, (int)$user['id']], $tenantId);
        } finally {
            if ($waits !== null) {
                $pdo->exec('SET SESSION innodb_lock_wait_timeout='.(int)$waits[0].', SESSION lock_wait_timeout='.(int)$waits[1]);
            }
        }
    } catch (Throwable) {
        // The chat reply is already complete. Driver errors can contain the question.
    }
}

function mp_help_gap_expire(PDO $pdo, int $tenantId): int
{
    try {
        return tenant_query($pdo, 'DELETE FROM help_gap_questions WHERE tenant_id=? AND expires_at<=?
            ORDER BY expires_at,id LIMIT 500', [$tenantId, gmdate('Y-m-d H:i:s')], $tenantId)->rowCount();
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0)===1146) return 0;
        throw $error;
    }
}
