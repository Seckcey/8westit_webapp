<?php
declare(strict_types=1);

require_once __DIR__.'/help_page.php';
require_once __DIR__.'/westy_feedback.php';

const MP_HELP_HEALTH_KINDS = [
    'disliked_answer' => 'Disliked answers',
    'gap' => 'Questions with no guide',
    'unhelpful_guide' => 'Guides marked unhelpful',
    'runbook_failed' => 'Runbooks used in failed cases',
    'stale_guide' => 'Guides due for a check',
];
const MP_HELP_HEALTH_EMPTY_PORTAL = ['articles'=>[], 'gaps'=>[], 'items'=>[], 'more'=>false];

/** Only the customer catalog accepts votes in Safeharbor. Unknown historical IDs may be shared. */
function mp_help_health_row_source(string $kind, string $key, array $guides): string
{
    return match ($kind) {
        'disliked_answer' => preg_match('/\A[1-9][0-9]{0,19}\z/D', $key) ? 'list' : 'local',
        'gap' => preg_match('/\Acustomer:[a-f0-9]{64}\z/D', $key) ? 'help_health' : 'local',
        'unhelpful_guide' => mp_feedback_article_id($key) && !in_array($guides[$key]['section'] ?? null, ['milepost','desk'], true)
            ? 'help_health' : 'local',
        default => 'local',
    };
}

function mp_help_health_controls(array $input): array
{
    $days = $input['hh_days'] ?? '7';
    $page = $input['hh_page'] ?? '1';
    if (!in_array($days, ['7','30','90'], true) || !is_string($page)
        || preg_match('/\A[1-9][0-9]{0,3}\z/D', $page)!==1 || (int)$page>1000) {
        throw new InvalidArgumentException('Choose 7, 30 or 90 days and a valid page.');
    }
    return [(int)$days, (int)$page];
}

function mp_help_health_link(int $days, int $page, bool $localOnly = false): string
{
    return 'westy.php?hh_days='.$days.'&hh_page='.$page.($localOnly ? '&hh_local=1' : '').'#westy-help-health';
}

/** Neither remote result can be used after a change to this principal or their visible clients. */
function mp_help_health_scoped_read(PDO $pdo, array $user, int $tenantId, callable $read, ?callable $http = null): array
{
    $actor = mp_feedback_current_actor($user, $tenantId);
    $clients = mp_feedback_scope_customers($pdo, $tenantId);
    $checkScope = static function () use ($pdo, $actor, $tenantId, $clients): void {
        $fresh = require_login();
        if (($fresh['role'] ?? '') !== 'admin' || tenant_require() !== $tenantId
            || mp_feedback_current_actor($fresh, $tenantId) !== $actor
            || mp_feedback_scope_customers($pdo, $tenantId) !== $clients) throw new MpFeedbackException('scope_changed',409);
    };
    // Aggregates have no client IDs to check on reuse. Verify their scope before putting a reply in the cache.
    $checkedHttp = static function (string $token, array $request, int $connect, int $timeout) use ($http, $checkScope): array {
        $reply = ($http ?? 'mp_feedback_http')($token, $request, $connect, $timeout);
        if ($request['action'] === 'help_health') $checkScope();
        return $reply;
    };
    $data = $read($actor, mp_feedback_scoped_transport($actor, $tenantId, $clients, 5, $checkedHttp));
    $checkScope();
    if (isset($data['items'])) mp_feedback_check_customers($data, $clients);
    return $data;
}

function mp_help_health_portal(PDO $pdo, array $user, int $tenantId, int $days, int $page, int $now, string $source = 'all', ?callable $http = null): array
{
    $data = mp_help_health_scoped_read($pdo, $user, $tenantId, static function (array $actor, callable $transport) use ($days,$page,$now,$source): array {
        $data = MP_HELP_HEALTH_EMPTY_PORTAL;
        if ($source === 'all' || $source === 'help_health') {
            $health = mp_feedback_health_read($actor, $days, $transport);
            $data['articles'] = $health['articles'];
            $data['gaps'] = $health['gaps'];
        }
        if ($source === 'all' || $source === 'list') {
            $query = mp_feedback_query(['fb_reaction'=>'down','fb_page'=>(string)$page,
                'fb_from'=>gmdate('Y-m-d', $now-$days*86400), 'fb_to'=>gmdate('Y-m-d', $now)]);
            $answers = mp_feedback_read($actor, $query, false, $transport);
            $data['items'] = $answers['items'];
            $data['more'] = $answers['has_more'];
        }
        return $data;
    }, $http);
    $cutoff = gmdate('Y-m-d\TH:i:s\Z', $now-$days*86400);
    // The review list takes UTC calendar dates. Trim its first day to the same rolling window as the aggregates.
    $items = array_values(array_filter($data['items'], static fn(array $item): bool => $item['reacted_at'] >= $cutoff));
    $data['more'] = $data['more'] && count($items)===count($data['items']) && $page<1000;
    $data['items'] = $items;
    return $data;
}

/** The retained question exists only at its source. Forms, marks and URLs carry an opaque key. */
function mp_help_health_gap_key(string $surface, string $question): string
{
    return $surface.':'.hash('sha256', $question);
}

function mp_help_health_stale(array $guides, int $now): array
{
    $today = new DateTimeImmutable(gmdate('Y-m-d', $now), new DateTimeZone('UTC'));
    $rows = [];
    // mp_help_set has already checked approval and selected the sections published on the Milepost Help page.
    foreach ($guides as $id=>$guide) {
        if ($guide['app']==='coastmark') continue;
        $date = $guide['last_verified']['date'];
        $verified = new DateTimeImmutable($date, $today->getTimezone());
        $age = (int)$verified->diff($today)->format('%r%a');
        if ($age>90) {
            $rows[] = ['kind'=>'stale_guide','key'=>$id,'title'=>$guide['title'],'metric'=>$age,'detail'=>'Last checked '.$date.' (UTC)'];
        }
    }
    return $rows;
}

function mp_help_health_runbooks(PDO $pdo, int $tenantId, string $since, string $until): array
{
    try {
        return tenant_query($pdo, "SELECT b.id,b.title,COUNT(*) AS cases FROM ai_supervisor_reviews s
            JOIN westy_runbook_recalls r ON r.tenant_id=s.tenant_id AND r.case_id=s.case_id
            JOIN westy_runbooks b ON b.tenant_id=r.tenant_id AND b.id=r.runbook_id
            WHERE s.tenant_id=? AND s.verdict IN ('fault_zero','void') AND s.created_at BETWEEN ? AND ?
            GROUP BY b.id,b.title", [$tenantId,$since,$until], $tenantId)->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0)===1146 || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && str_contains($error->getMessage(), 'no such table:'))) return [];
        throw $error;
    }
}

function mp_help_health_marks(PDO $pdo, int $tenantId, bool $markedOnly = false): array
{
    $stmt = tenant_query($pdo, "SELECT m.row_kind,m.row_key,m.state,m.metric,m.updated_at,u.username FROM help_health_marks m
        LEFT JOIN users u ON u.tenant_id=m.tenant_id AND u.id=m.user_id
        WHERE m.tenant_id=? AND (?='all' OR m.state='marked') ORDER BY m.row_kind,m.row_key",
        [$tenantId,$markedOnly ? 'marked' : 'all'], $tenantId);
    $marks = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $mark) $marks[$mark['row_kind'].'/'.$mark['row_key']] = $mark;
    return $marks;
}

function mp_help_health_hidden(?array $mark, int $metric, bool $complete = true): bool
{
    if (($mark['state'] ?? null) !== 'dismissed') return false;
    $baseline = (int)$mark['metric'];
    // When the portal is offline, a smaller vote count may simply be missing its contribution.
    if (!$complete && $metric < $baseline) return true;
    return $metric===$baseline || 2 * abs($metric-$baseline) < $baseline;
}

/** Build the same scoped view for the hub and its form action. Only the remote pair is optional. */
function mp_help_health_view(PDO $pdo, array $user, int $tenantId, int $days, int $page, ?callable $portal = null, ?int $now = null, string $source = 'all'): array
{
    $now ??= time();
    $since = gmdate('Y-m-d H:i:s', $now-$days*86400);
    $until = gmdate('Y-m-d H:i:s', $now);
    $marks = mp_help_health_marks($pdo, $tenantId);
    $guides = mp_help_set($user, $catalogAvailable);
    $rows = mp_help_health_stale($guides, $now);
    $localGaps = tenant_query($pdo, "SELECT MIN(question) AS question,COUNT(*) AS n,MAX(created_at) AS last_seen
        FROM help_gap_questions WHERE tenant_id=? AND surface='technician' AND created_at BETWEEN ? AND ? AND expires_at>?
        GROUP BY HEX(help_gap_questions.question) ORDER BY n DESC,last_seen DESC,HEX(help_gap_questions.question) LIMIT 50",
        [$tenantId,$since,$until,$until], $tenantId);
    foreach ($localGaps->fetchAll(PDO::FETCH_ASSOC) as $gap) {
        $rows[] = ['kind'=>'gap','key'=>mp_help_health_gap_key('technician', $gap['question']),'title'=>$gap['question'],
            'metric'=>(int)$gap['n'],'detail'=>'Technician chat'];
    }
    $votes = tenant_query($pdo, 'SELECT article_id,COUNT(*) FROM help_article_votes WHERE tenant_id=? AND helpful=0
        AND updated_at BETWEEN ? AND ? AND expires_at>? GROUP BY article_id', [$tenantId,$since,$until,$until], $tenantId)
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (mp_help_health_runbooks($pdo, $tenantId, $since, $until) as $book) {
        $rows[] = ['kind'=>'runbook_failed','key'=>(string)$book['id'],'title'=>$book['title'],'metric'=>(int)$book['cases'],
            'detail'=>'Recalled in a case the Supervisor marked as zero charge or void'];
    }
    $remoteAvailable = null;
    $remote = MP_HELP_HEALTH_EMPTY_PORTAL;
    if ($source !== 'local') {
        try {
            $remote = ($portal ?? 'mp_help_health_portal')($pdo, $user, $tenantId, $days, $page, $now, $source);
            $remoteAvailable = true;
        } catch (Throwable) {
            $remoteAvailable = false;
        }
    }
    foreach ($remote['items'] as $item) {
        $titles = array_map(static fn(string $id): string => $guides[$id]['title'] ?? $id, $item['sources']);
        $rows[] = ['kind'=>'disliked_answer','key'=>$item['id'],'title'=>'Disliked answer #'.$item['id'],'metric'=>1,
            'detail'=>$titles ? 'Guides used: '.implode(', ', $titles) : 'No guide cited'];
    }
    foreach ($remote['gaps'] as $gap) {
        $rows[] = ['kind'=>'gap','key'=>mp_help_health_gap_key('customer', $gap['question']),'title'=>$gap['question'],
            'metric'=>$gap['count'],'detail'=>'Client portal and Companion'];
    }
    $remoteVotes = array_column($remote['articles'], 'votes_unhelpful', 'article_id');
    foreach (array_keys($votes + $remoteVotes) as $id) {
        $localCount = (int)($votes[$id] ?? 0);
        $shared = mp_help_health_row_source('unhelpful_guide', $id, $guides) === 'help_health';
        $remoteCount = $shared ? (int)($remoteVotes[$id] ?? 0) : 0;
        if ($localCount+$remoteCount===0) continue;
        $detail = 'Milepost: '.$localCount;
        if ($shared && $remoteAvailable) $detail .= ' · Client portal and Companion: '.$remoteCount;
        $rows[] = ['kind'=>'unhelpful_guide','key'=>$id,'title'=>$guides[$id]['title'] ?? $id,
            'metric'=>$localCount+$remoteCount,'detail'=>$detail];
    }
    usort($rows, static fn(array $a, array $b): int => $b['metric']<=>$a['metric']
        ?: strcmp($a['title'],$b['title']) ?: strcmp($a['key'],$b['key']));
    $visible = [];
    foreach ($rows as $row) {
        $id = $row['kind'].'/'.$row['key'];
        $mark = $marks[$id] ?? null;
        $complete = $remoteAvailable === true || $row['kind'] !== 'unhelpful_guide'
            || mp_help_health_row_source($row['kind'], $row['key'], $guides) === 'local';
        if (!mp_help_health_hidden($mark, $row['metric'], $complete)) {
            $visible[$id] = $row + ['marked'=>($mark['state'] ?? '')==='marked'];
        }
    }
    return ['rows'=>$visible,'remote_available'=>$remoteAvailable,'catalog_available'=>$catalogAvailable,'more'=>$remote['more']];
}

/** Use the server's current row and metric. A changed membership cannot save an administrator decision. */
function mp_help_health_save(PDO $pdo, int $tenantId, int $userId, array $row, string $state): bool
{
    if (!in_array($state, ['marked','dismissed'], true)) throw new InvalidArgumentException('Invalid action.');
    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $pdo) use ($tenantId,$userId,$row,$state): bool {
        $member = tenant_query($pdo, 'SELECT role FROM users WHERE tenant_id=? AND id=? AND is_active=1 FOR SHARE',
            [$tenantId,$userId], $tenantId);
        if ($member->fetchColumn()!=='admin') return false;
        tenant_query($pdo, 'INSERT INTO help_health_marks (tenant_id,row_kind,row_key,state,metric,user_id)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE state=?,metric=?,user_id=?,updated_at=UTC_TIMESTAMP()',
            [$tenantId,$row['kind'],$row['key'],$state,$row['metric'],$userId,$state,$row['metric'],$userId], $tenantId);
        return true;
    });
}

/** Resolve titles at download time. A mark must never extend the retention or scope of a question. */
function mp_help_health_csv(PDO $pdo, array $user, int $tenantId, ?callable $http = null): string
{
    $marks = mp_help_health_marks($pdo, $tenantId, true);
    $guides = mp_help_set($user);
    $localGaps = $customerGaps = $books = [];
    $neededCustomer = [];
    $hasLocalGap = $hasRunbook = false;
    foreach ($marks as $mark) {
        if ($mark['row_kind']==='runbook_failed') $hasRunbook = true;
        if ($mark['row_kind']!=='gap') continue;
        if (str_starts_with($mark['row_key'], 'technician:')) $hasLocalGap = true;
        else $neededCustomer[$mark['row_key']] = true;
    }
    if ($hasLocalGap) {
        $localGaps = tenant_query($pdo, "SELECT DISTINCT m.row_key,q.question FROM help_gap_questions q
            JOIN help_health_marks m ON m.tenant_id=q.tenant_id AND m.row_kind='gap' AND m.state='marked'
            AND m.row_key=CONCAT('technician:',SHA2(q.question,256))
            WHERE q.tenant_id=? AND q.expires_at>?", [$tenantId,gmdate('Y-m-d H:i:s')], $tenantId)->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    if ($hasRunbook) {
        $books = tenant_query($pdo, "SELECT b.id,b.title FROM westy_runbooks b
            JOIN help_health_marks m ON m.tenant_id=b.tenant_id AND m.row_kind='runbook_failed' AND m.row_key=CAST(b.id AS CHAR)
            WHERE b.tenant_id=? AND m.state='marked'", [$tenantId], $tenantId)->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    if ($neededCustomer) {
        try {
            $customerGaps = mp_help_health_scoped_read($pdo, $user, $tenantId, static function (array $actor, callable $transport) use ($neededCustomer): array {
                $found = [];
                foreach ([7,30,90] as $days) {
                    foreach (mp_feedback_health_read($actor, $days, $transport)['gaps'] as $gap) {
                        $key = mp_help_health_gap_key('customer', $gap['question']);
                        if (isset($neededCustomer[$key])) $found[$key] = $gap['question'];
                    }
                    if (count($found)===count($neededCustomer)) break;
                }
                return $found;
            }, $http);
        } catch (Throwable) {
            // Keep the administrator's decision exportable using a content-free title.
        }
    }
    $stream = fopen('php://memory', 'w+');
    try {
        fputcsv($stream, ['kind','key','title','metric','marked by','marked at'], ',', '"', '', "\r\n");
        foreach ($marks as $mark) {
            $key = $mark['row_key'];
            $title = match ($mark['row_kind']) {
                'gap' => $localGaps[$key] ?? $customerGaps[$key] ?? 'Question text unavailable',
                'disliked_answer' => 'Disliked answer #'.$key,
                'runbook_failed' => $books[$key] ?? 'Runbook #'.$key,
                default => $guides[$key]['title'] ?? $key,
            };
            $cells = [$mark['row_kind'],$key,$title,$mark['metric'],$mark['username'] ?? 'Former administrator',$mark['updated_at'].' UTC'];
            fputcsv($stream, array_map('mp_feedback_csv_cell', $cells), ',', '"', '', "\r\n");
        }
        rewind($stream);
        return stream_get_contents($stream);
    } finally {
        fclose($stream);
    }
}
