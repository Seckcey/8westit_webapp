<?php
/** Own-MSP operational destinations; no mail transport or configuration writes. */
declare(strict_types=1);
require_once __DIR__ . '/settings_access.php';

const MP_RECIPIENT_CONTRACT = 'msp-alert-recipients-v1';

class MpMspRecipientAuthorityException extends RuntimeException {}
class MpMspRecipientStaleException extends RuntimeException {}

function mp_msp_recipient_list(string $input): array
{
    if (strlen($input) > 8192) throw new InvalidArgumentException('Use at most 40 email addresses.');
    $items = preg_split('/[\s,;]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $emails = [];
    foreach ($items as $email) {
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Enter valid email addresses separated by commas or lines.');
        }
        if (!in_array($email, $emails, true)) $emails[] = $email;
    }
    if (count($emails) > 40) throw new InvalidArgumentException('Use at most 40 email addresses.');
    return $emails;
}

function mp_msp_recipient_state(PDO $pdo, int $tenantId, bool $lock = false): array
{
    if ($tenantId < 1 || $tenantId !== tenant_require()) throw new InvalidArgumentException('Invalid MSP scope.');
    $q = tenant_prepare($pdo, 'SELECT alert_email_to FROM tenant_settings WHERE tenant_id=?'
        . ($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''), $tenantId);
    $q->execute([$tenantId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $stored = $row === false ? null : $row['alert_email_to'];
    $effective = mp_alert_recipients($pdo, $tenantId)['email_to'];
    // Bind the rendered state to both storage and current config fallback. No GET writes.
    return ['email_to' => $effective,
        'version' => hash('sha256', json_encode([$tenantId, $stored, $effective], JSON_THROW_ON_ERROR))];
}

function mp_msp_recipient_save(PDO $pdo, int $actorId, string $expected, string $input): void
{
    mp_msp_recipient_save_transaction($pdo, $actorId, $expected, $input);
}

/** Same save transaction; an internal caller may recheck its bound actor after all lock waits. */
function mp_msp_recipient_save_state(
    PDO $pdo, int $actorId, string $expected, string $input, ?callable $authorizeLocked = null
): array
{
    return mp_msp_recipient_save_transaction($pdo, $actorId, $expected, $input, $authorizeLocked, true);
}

/** Internal shared write; local void callers retain their original read/write sequence. */
function mp_msp_recipient_save_transaction(
    PDO $pdo, int $actorId, string $expected, string $input, ?callable $authorizeLocked = null, bool $captureState = false
): ?array
{
    $emails = mp_msp_recipient_list($input);
    $tenantId = tenant_require();
    if ($pdo->inTransaction()) throw new RuntimeException('Recipient settings own their transaction.');
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->beginTransaction();
    try {
        // Same active tenant lock order as other tenant writes; recheck the actor at save time.
        $tenantColumns = $authorizeLocked === null ? 'id,status' : 'id,slug,status';
        $q = $pdo->prepare('SELECT ' . $tenantColumns . ' FROM tenants WHERE id=?' . ($mysql ? ' FOR UPDATE' : ''));
        $q->execute([$tenantId]);
        $tenant = $q->fetch(PDO::FETCH_ASSOC);
        if (!$tenant || $tenant['status'] !== 'active') throw new MpMspRecipientAuthorityException('This MSP is unavailable.');
        $actorColumns = $authorizeLocked === null ? 'id' : 'id,tenant_id,suite_subject,role,is_active';
        $q = tenant_prepare($pdo, 'SELECT ' . $actorColumns . " FROM users WHERE tenant_id=? AND id=? AND role='admin' AND is_active=1"
            . ($mysql ? ' FOR UPDATE' : ''), $tenantId);
        $q->execute([$tenantId, $actorId]);
        $actor = $q->fetch(PDO::FETCH_ASSOC);
        if ($actorId < 1 || !$actor || (int)$actor['id'] !== $actorId) throw new MpMspRecipientAuthorityException('A current MSP administrator is required.');
        $state = mp_msp_recipient_state($pdo, $tenantId, true);
        if ($authorizeLocked !== null) $authorizeLocked($tenant, $actor);
        if (!hash_equals($state['version'], $expected)) throw new MpMspRecipientStaleException('Recipients changed. Reload before saving.');
        // Legacy house arrays remain ignored. Only this explicit save writes the opt-in envelope.
        $value = json_encode($tenantId === MP_SINGLE_TENANT_ID
            ? ['contract' => MP_RECIPIENT_CONTRACT, 'email_to' => $emails] : $emails, JSON_THROW_ON_ERROR);
        $q = $mysql ? tenant_prepare($pdo, 'INSERT INTO tenant_settings (tenant_id,alert_email_to) VALUES (?,?) ON DUPLICATE KEY UPDATE alert_email_to=VALUES(alert_email_to)', $tenantId)
            : tenant_prepare($pdo, 'INSERT INTO tenant_settings (tenant_id,alert_email_to) VALUES (?,?) ON CONFLICT(tenant_id) DO UPDATE SET alert_email_to=excluded.alert_email_to', $tenantId);
        $q->execute([$tenantId, $value]);
        mp_audit_write($pdo, $tenantId, $actorId, null, 'msp_alert_recipients_changed',
            json_encode(['count' => count($emails)], JSON_THROW_ON_ERROR), null, true);
        $saved = $captureState ? mp_msp_recipient_state($pdo, $tenantId, true) : null;
        $pdo->commit();
        return $saved;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
