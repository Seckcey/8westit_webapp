<?php
/** Own-MSP operational destinations; no mail transport or configuration writes. */
declare(strict_types=1);
require_once __DIR__ . '/settings_access.php';

const MP_RECIPIENT_CONTRACT = 'msp-alert-recipients-v1';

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
    $emails = mp_msp_recipient_list($input);
    $tenantId = tenant_require();
    if ($pdo->inTransaction()) throw new RuntimeException('Recipient settings own their transaction.');
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->beginTransaction();
    try {
        // Same active tenant lock order as other tenant writes; recheck the actor at save time.
        $q = $pdo->prepare('SELECT status FROM tenants WHERE id=?' . ($mysql ? ' FOR UPDATE' : ''));
        $q->execute([$tenantId]);
        if ($q->fetchColumn() !== 'active') throw new RuntimeException('This MSP is unavailable.');
        $q = tenant_prepare($pdo, "SELECT id FROM users WHERE tenant_id=? AND id=? AND role='admin' AND is_active=1"
            . ($mysql ? ' FOR UPDATE' : ''), $tenantId);
        $q->execute([$tenantId, $actorId]);
        if ($actorId < 1 || (int)$q->fetchColumn() !== $actorId) throw new RuntimeException('A current MSP administrator is required.');
        $state = mp_msp_recipient_state($pdo, $tenantId, true);
        if (!hash_equals($state['version'], $expected)) throw new RuntimeException('Recipients changed. Reload before saving.');
        // Legacy house arrays remain ignored. Only this explicit save writes the opt-in envelope.
        $value = json_encode($tenantId === MP_SINGLE_TENANT_ID
            ? ['contract' => MP_RECIPIENT_CONTRACT, 'email_to' => $emails] : $emails, JSON_THROW_ON_ERROR);
        $q = $mysql ? tenant_prepare($pdo, 'INSERT INTO tenant_settings (tenant_id,alert_email_to) VALUES (?,?) ON DUPLICATE KEY UPDATE alert_email_to=VALUES(alert_email_to)', $tenantId)
            : tenant_prepare($pdo, 'INSERT INTO tenant_settings (tenant_id,alert_email_to) VALUES (?,?) ON CONFLICT(tenant_id) DO UPDATE SET alert_email_to=excluded.alert_email_to', $tenantId);
        $q->execute([$tenantId, $value]);
        mp_audit_write($pdo, $tenantId, $actorId, null, 'msp_alert_recipients_changed',
            json_encode(['count' => count($emails)], JSON_THROW_ON_ERROR), null, true);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/**
 * What is set today, for the settings list on MSP settings: how many people can sign in, how many
 * clients there are, and whether a company logo is set. Reads only, each for this MSP alone. A
 * value whose read fails is null, so the list leaves it out; it never blocks the page. A refusal by
 * the tenancy seam is not a failed read and is passed on.
 *
 * @return array{people:?int,clients:?int,logo:?bool}
 */
function mp_msp_settings_summary(PDO $pdo, int $tenantId): array
{
    if ($tenantId < 1 || $tenantId !== tenant_require()) throw new InvalidArgumentException('Invalid MSP scope.');
    // Each read is written out where it is made, so the SQL the seam checks is visible in the source.
    $count = static function (callable $read) use ($tenantId): ?int {
        try {
            $q = $read();
            $q->execute([$tenantId]);
            return (int)$q->fetchColumn();
        } catch (TenantScopeMissing|TenantNotScoped $refusal) {
            throw $refusal;
        } catch (Throwable) {
            return null;
        }
    };
    // People who can sign in: switched on and not removed. Before the removed_at column exists the
    // first read fails, and switched on is the whole rule.
    $people = $count(static fn(): PDOStatement => tenant_prepare($pdo, 'SELECT COUNT(*) FROM users WHERE tenant_id=? AND is_active=1 AND removed_at IS NULL', $tenantId))
        ?? $count(static fn(): PDOStatement => tenant_prepare($pdo, 'SELECT COUNT(*) FROM users WHERE tenant_id=? AND is_active=1', $tenantId));
    $clients = $count(static fn(): PDOStatement => tenant_prepare($pdo, 'SELECT COUNT(*) FROM clients WHERE tenant_id=?', $tenantId));
    $logo = $count(static fn(): PDOStatement => tenant_prepare($pdo, 'SELECT COUNT(*) FROM tenant_settings WHERE tenant_id=? AND brand_logo IS NOT NULL', $tenantId));
    return ['people' => $people, 'clients' => $clients, 'logo' => $logo === null ? null : $logo > 0];
}
