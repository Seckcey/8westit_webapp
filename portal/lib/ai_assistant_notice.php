<?php
/**
 * Milepost — tell administrators when the Assistant approval stops covering the current configuration.
 *
 * The Assistant runs only while an administrator's approval covers its exact current configuration
 * (lib/ai.php, ai_assistant_gate). A model change in 8 West ID, or a release that edits a bound prompt,
 * can make that approval stale. The cron emails the people who can review a blocked configuration. It also
 * records when a human approval carries and can capture the routing for a still-current human approval.
 *
 * No secret, fingerprint, endpoint, connection reference or prompt text ever enters the email or the audit row.
 */
declare(strict_types=1);

require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/mailer.php';

/** audit_log.action of a notice row. */
const MP_ASSISTANT_NOTICE_ACTION = 'assistant_approval_notice';
const MP_ASSISTANT_CARRIED_ACTION = 'assistant_approval_carried';
/** One notice per configuration inside this window; a configuration still blocked after it gets one reminder. */
const MP_ASSISTANT_NOTICE_LOOKBACK_S = 604800;
/** Delivery attempts per configuration inside the window, including attempts with an unknown outcome. */
const MP_ASSISTANT_NOTICE_MAX_FAILED = 3;
const MP_ASSISTANT_NOTICE_MAX_RECIPIENTS = 40;

/**
 * PURE: is a notice due? True only when AI is on, the 8 West ID base answer is definitive ('active' or
 * 'internal_legacy'), the state is exactly stale, and the well-formed decision history's newest row is an approval.
 */
function ai_assistant_notice_due(string $state, ?array $decisions, string $contextStatus, bool $aiEnabled): bool
{
    if (!$aiEnabled || !in_array($contextStatus, ['active', 'internal_legacy'], true) || $state !== MP_APPROVAL_STALE
        || $decisions === null || $decisions === [] || !array_is_list($decisions)) return false;

    $ids = [];
    $latestId = '0';
    $latestDecision = null;
    foreach ($decisions as $row) {
        if (!is_array($row)) return false;
        $id = $row['id'] ?? null;
        $fingerprint = $row['fingerprint'] ?? null;
        $decision = $row['decision'] ?? null;
        if (!(is_int($id) || is_string($id)) || !ctype_digit((string)$id)
            || !is_string($fingerprint) || !preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint)
            || !in_array($decision, ['approved', 'rejected'], true)) return false;

        // PDO can return an unsigned ID as a string. Compare the digits without narrowing to a PHP int.
        $id = ltrim((string)$id, '0');
        if ($id === '' || isset($ids[$id])) return false;
        $ids[$id] = true;
        if (strnatcmp($id, $latestId) > 0) {
            $latestId = $id;
            $latestDecision = $decision;
        }
    }
    return $latestDecision === 'approved';
}

/** PURE: the one-way 16-hex reference a notice row carries in place of the fingerprint. '' for a malformed fingerprint. */
function ai_assistant_notice_ref(string $fingerprint): string
{
    if (!preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint)) return '';
    return substr(hash('sha256', MP_ASSISTANT_NOTICE_ACTION . "\0" . $fingerprint), 0, 16);
}

/** Only a complete notice detail for this reference is a delivery receipt. */
function ai_assistant_notice_result(mixed $detail, string $ref, ?string &$attemptId = null): ?string
{
    $attemptId = null;
    if (!is_string($detail) || !preg_match('/\Aref=([0-9a-fA-F]{16}) result=(attempt|sent|no_recipients|failed) recipients=[0-9]+(?: attempt_id=([1-9][0-9]*))?\z/D', $detail, $match)
        || strtolower($match[1]) !== $ref || (isset($match[3]) && $match[2] !== 'failed')) return null;
    $attemptId = $match[3] ?? null;
    return $match[2];
}

/**
 * PURE: 'send' or 'skip', from this tenant's notice rows inside the lookback window.
 * @param list<array{id?:int|string,detail:string,created_at:string}> $rows audit rows of MP_ASSISTANT_NOTICE_ACTION (UTC datetimes)
 */
function ai_assistant_notice_plan(array $rows, string $ref, int $now): string
{
    $attempts = [];
    return ai_assistant_notice_page_plan($rows, $ref, $now, $attempts);
}

/** Carry only charged attempts across pages. Legacy failure receipts each count as one attempt. */
function ai_assistant_notice_page_plan(array $rows, string $ref, int $now, array &$attempts): string
{
    if (strlen($ref) !== 16 || !ctype_xdigit($ref)) return 'skip';
    $ref = strtolower($ref);
    $after = gmdate('Y-m-d H:i:s', $now - MP_ASSISTANT_NOTICE_LOOKBACK_S);
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $at = $row['created_at'] ?? null;
        if (!is_string($at) || $at <= $after) continue;
        $result = ai_assistant_notice_result($row['detail'] ?? null, $ref, $attemptId);
        if ($result === null) continue;
        if ($result === 'sent' || $result === 'no_recipients') return 'skip';
        $id = $attemptId ?? $row['id'] ?? null;
        if (is_string($id) || is_int($id)) $attempts['id=' . $id] = true;
        else $attempts[] = true;
        if (count($attempts) >= MP_ASSISTANT_NOTICE_MAX_FAILED) return 'skip';
    }
    return 'send';
}

/**
 * PURE: the email. $review is ai_assistant_review_context(); $baseUrl is cfg('base_url').
 * @return array{0:string,1:string} subject and plain-text body
 */
function ai_assistant_notice_message(array $review, string $baseUrl): array
{
    // Model labels come from ID. Keep display text on one line and omit anything resembling a
    // locator, provider key, fingerprint or opaque runner reference, even in a display field.
    $text = static function (mixed $value): ?string {
        if (!is_string($value)) return null;
        $line = trim(preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value) ?? '');
        if ($line === '' || preg_match('~[/\\\\@]|\bunix:|\b(?:sk-|xai-|AIza)[^\s]{16,}|[A-Za-z0-9_-]{32,}~i', $line)) return null;
        return $line;
    };
    $route = static fn(mixed $auth): string => $auth === 'subscription' ? 'subscription' : 'API key';
    $subject = $review['subject'] ?? [];
    $provider = $text($subject['provider'] ?? '');
    // Version 1 always used an API key. Internal legacy material has no tenant routing or public auth mode.
    $baseRoute = isset($subject['tenant_ai_auth']) || isset($subject['tenant_ai_effort'])
        ? $route($subject['tenant_ai_auth'] ?? 'api_key') : 'local connection';
    $lines = [
        'The Script assistant configuration has changed since its last approval.',
        'AI staff will start no new unattended work until an administrator approves the current configuration.',
        '',
        'Assistant — ' . ($provider === null ? 'provider unavailable' : ai_tenant_provider_label($provider))
            . ', ' . ($text($subject['model'] ?? '') ?? 'model unavailable')
            . ' (' . $baseRoute . ')',
    ];
    if (!empty($review['roles_unavailable'])) {
        $lines[] = 'The models used by the overridden AI staff roles could not be read.';
    } else {
        foreach ($review['roles'] ?? [] as $role) {
            if (!is_array($role)) continue;
            $label = $text($role['model_label'] ?? null) ?? $text($role['model'] ?? null) ?? 'model unavailable';
            $lines[] = ($text($role['role_label'] ?? null) ?? 'AI staff role') . ' — '
                . ($text($role['provider_label'] ?? null) ?? 'provider unavailable') . ', ' . $label
                . ' (' . $route($role['auth'] ?? 'api_key') . ')';
        }
    }
    $why = $text($review['explanation'] ?? '');
    if ($why !== null) $lines[] = $why;

    $page = 'automation_approvals.php';
    if (preg_match('~\Ahttps://(?:[A-Za-z0-9.-]+|\[[A-Fa-f0-9:.]+\])(?::[0-9]+)?/?\z~', $baseUrl)
        && filter_var($baseUrl, FILTER_VALIDATE_URL) !== false && !preg_match('/[a-f0-9]{64}/i', $baseUrl)) {
        $page = rtrim($baseUrl, '/') . '/' . $page;
    }
    $lines[] = '';
    $lines[] = 'Review the current configuration in Automation Approvals.';
    $lines[] = $page;
    $lines[] = 'Only an administrator can approve this configuration. This email carries no credentials.';
    return ['Review your Milepost Script assistant approval', implode("\n", $lines) . "\n"];
}

/** This tenant's alert recipients plus its active administrators' addresses: valid, unique, at most 40. */
function ai_assistant_notice_recipients(PDO $pdo, int $tenantId): array
{
    if (tenant_require() !== $tenantId) throw new TenantNotScoped('Assistant notice recipients must belong to the current MSP.');
    $alerts = mp_alert_recipients($pdo, $tenantId)['email_to'];
    $admins = tenant_query($pdo, "SELECT email FROM users WHERE tenant_id = ? AND is_active = 1 AND role = 'admin' ORDER BY id",
        [$tenantId]);
    $admins->setFetchMode(PDO::FETCH_COLUMN, 0);
    $to = [];
    foreach ([$alerts, $admins] as $source) {
        foreach ($source as $address) {
            if (!is_string($address) || preg_match('/[\x00-\x1f\x7f]/', $address)) continue;
            $address = trim($address);
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) continue;
            $to[strtolower($address)] ??= $address;
            if (count($to) === MP_ASSISTANT_NOTICE_MAX_RECIPIENTS) return array_values($to);
        }
    }
    return array_values($to);
}

/** audit_log is outside tenant_prepare's scoped table list. The bound tenant and UTC range lead its index. */
function ai_assistant_notice_audit_plan(PDO $pdo, string $ref, int $now): string
{
    $tenantId = tenant_require();
    $read = $pdo->prepare('SELECT id, detail, created_at FROM audit_log
        WHERE tenant_id = ? AND created_at > ? AND action = ? AND detail LIKE ?
          AND (? IS NULL OR (created_at, id) < (?, ?))
        ORDER BY created_at DESC, id DESC LIMIT 64');
    $after = gmdate('Y-m-d H:i:s', $now - MP_ASSISTANT_NOTICE_LOOKBACK_S);
    $beforeAt = null;
    $beforeId = null;
    $attempts = [];
    do {
        $read->execute([$tenantId, $after, MP_ASSISTANT_NOTICE_ACTION, 'ref=' . $ref . ' %', $beforeAt, $beforeAt, $beforeId]);
        $page = $read->fetchAll(PDO::FETCH_ASSOC);
        $plan = ai_assistant_notice_page_plan($page, $ref, $now, $attempts);
        if ($plan === 'skip' || count($page) < 64) return $plan;
        $last = end($page);
        $beforeAt = $last['created_at'];
        $beforeId = $last['id'];
    } while (true);
}

/** The cron holds the tenant queue lock across this lookup and write, as it does for notice delivery. */
function ai_assistant_notice_carried(PDO $pdo, string $ref, int $decisionId, int $now): void
{
    $tenantId = tenant_require();
    $read = $pdo->prepare('SELECT detail FROM audit_log WHERE tenant_id=? AND created_at>? AND action=? AND detail LIKE ?
        ORDER BY created_at DESC, id DESC');
    $read->execute([$tenantId, gmdate('Y-m-d H:i:s', $now - MP_ASSISTANT_NOTICE_LOOKBACK_S),
        MP_ASSISTANT_CARRIED_ACTION, 'ref=' . $ref . ' decision=%']);
    while (($detail = $read->fetchColumn()) !== false) {
        if (preg_match('/\Aref=([0-9a-f]{16}) decision=[1-9][0-9]*\z/D', $detail, $match) && $match[1] === $ref) return;
    }
    mp_audit_write($pdo, $tenantId, null, null, MP_ASSISTANT_CARRIED_ACTION, 'ref=' . $ref . ' decision=' . $decisionId, '', true);
}

/** Commit the reservation under the cron's tenant queue lock before handing mail to the transport. */
function ai_assistant_notice_reserve(PDO $pdo, string $ref, int $recipients): string
{
    $tenantId = tenant_require();
    if (!$pdo->beginTransaction()) throw new RuntimeException('Notice reservation unavailable.');
    try {
        mp_audit_write($pdo, $tenantId, null, null, MP_ASSISTANT_NOTICE_ACTION,
            'ref=' . $ref . ' result=attempt recipients=' . $recipients, '', true);
        $id = $pdo->lastInsertId();
        if (!is_string($id) || !preg_match('/\A[1-9][0-9]*\z/D', $id)) throw new RuntimeException('Notice attempt ID unavailable.');
        if (!$pdo->commit()) throw new RuntimeException('Notice reservation unavailable.');
        return $id;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

/** Mail transports can echo an address, URL or server-supplied text. Keep the operation and protocol status. */
function ai_assistant_notice_mail_error(?string $err): string
{
    [$operation, $reply] = array_pad(explode(': ', substr((string)$err, 0, 200), 2), 2, '');
    if (str_starts_with($operation, 'RCPT TO <')) $operation = 'RCPT TO rejected';
    if (preg_match('/\AGraph (?:token request|sendMail) (?:failed|rejected \(HTTP [0-9]{3}\))\z/D', $operation)) return $operation;
    if (!in_array($operation, ['no recipients', 'php mail() returned false', 'connect failed', 'bad greeting',
        'EHLO rejected', 'STARTTLS rejected', 'TLS negotiation failed', 'EHLO after STARTTLS rejected',
        'AUTH LOGIN rejected', 'AUTH user rejected', 'AUTH failed', 'MAIL FROM rejected', 'RCPT TO rejected',
        'DATA rejected', 'message rejected'], true)) return 'unspecified mailer failure';
    if ($operation === 'connect failed' && preg_match('/\(([0-9]{1,6})\)\z/D', $reply, $match)) {
        return $operation . ' (' . $match[1] . ')';
    }
    if (preg_match('/\A([245][0-9]{2}(?:[ -][245]\.[0-9]{1,3}\.[0-9]{1,3})?)\b/', $reply, $match)) {
        return $operation . ': ' . $match[1];
    }
    return $operation;
}

/**
 * The cron seam, for the bound tenant. Returns 'not_due', 'skipped', 'no_recipients', 'sent', 'failed' or
 * 'unavailable'. Never throws, except a tenancy refusal (TenantScopeMissing, TenantNotScoped), which is re-thrown.
 * @param ?callable(array,string,string,?string&):bool $mail test seam; defaults to mailer_send
 */
function ai_assistant_notice_tick(PDO $pdo, ?callable $mail = null, ?int $now = null): string
{
    try {
        $tenantId = tenant_require();
        if ($pdo->inTransaction()) return 'unavailable';
        ai_assistant_routing_backfill($pdo);
        $enabled = ai_enabled();
        if (!$enabled) return 'not_due';
        $status = ai_tenant_context()['status'] ?? '';
        if (!in_array($status, ['active', 'internal_legacy'], true)) return 'not_due';
        $material = ai_assistant_material();
        // ID can go offline between reads. Even the empty selection has a hash, but it names no configuration.
        if ($material['provider'] === '') return 'not_due';
        $fingerprint = ai_assistant_fingerprint($material, true);
        $decisions = automation_approval_decisions_for('assistant', MP_ASSISTANT_SUBJECT_ID, $pdo);
        $state = ai_assistant_resolve_decisions($decisions, $fingerprint, $activation, $routing, $pdo);
        if ($state === MP_APPROVAL_APPROVED && ($activation['source'] ?? null) === 'approval_carry') {
            ai_assistant_notice_carried($pdo, ai_assistant_notice_ref($fingerprint), $activation['decision_id'], $now ?? time());
            return 'not_due';
        }
        if (!ai_assistant_notice_due($state, $decisions, $status, $enabled)) return 'not_due';

        $ref = ai_assistant_notice_ref($fingerprint);
        if (ai_assistant_notice_audit_plan($pdo, $ref, $now ?? time()) === 'skip') return 'skipped';
        $to = ai_assistant_notice_recipients($pdo, $tenantId);
        $result = 'no_recipients';
        $attemptLink = '';
        if ($to !== []) {
            // The card re-reads the gate and history. An approval, rejection, ID outage or new configuration
            // during the audit/recipient lookup cancels this delivery.
            $enabled = ai_enabled();
            if (!$enabled) return 'not_due';
            $status = ai_tenant_context()['status'] ?? '';
            $review = ai_assistant_review_context(forNotice: true, pdo: $pdo);
            if (!hash_equals($fingerprint, $review['fingerprint'])
                || !ai_assistant_notice_due($review['subject_state'], $review['history'], $status, $enabled)) return 'not_due';
            [$subject, $body] = ai_assistant_notice_message($review, (string)cfg('base_url', ''));
            if ($pdo->inTransaction()) return 'unavailable';
            $attemptId = ai_assistant_notice_reserve($pdo, $ref, count($to));
            $error = null;
            try {
                $result = ($mail ?? 'mailer_send')($to, $subject, $body, $error) === true ? 'sent' : 'failed';
                if ($result === 'failed') $error = ai_assistant_notice_mail_error($error);
            } catch (TenantScopeMissing|TenantNotScoped $e) {
                throw $e;
            } catch (Throwable $e) {
                $result = 'failed';
                $error = get_debug_type($e);
            }
            if ($result === 'failed') {
                error_log('[milepost] assistant approval notice not sent: ' . substr((string)$error, 0, 200));
                $attemptLink = ' attempt_id=' . $attemptId;
            }
        }
        mp_audit_write($pdo, $tenantId, null, null, MP_ASSISTANT_NOTICE_ACTION,
            'ref=' . $ref . ' result=' . $result . ' recipients=' . count($to) . $attemptLink, '', true);
        return $result;
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('[milepost] assistant approval notice unavailable: ' . get_class($e));
        return 'unavailable';
    }
}
