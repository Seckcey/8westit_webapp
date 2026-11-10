<?php
/** Original-principal, own-MSP alert recipients only; never admits a local session. */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/managed_customer.php';
require_once __DIR__ . '/msp_settings.php';

const MP_SUITE_SETTINGS_CONTRACT = 'suite-milepost-settings-v1';
const MP_SUITE_SETTINGS_BODY_BYTES = 16384;

class MpSuiteSettingsException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status)
    { parent::__construct($reason); }
}

function mp_suite_settings_request(string $body): array
{
    if (strlen($body) > MP_SUITE_SETTINGS_BODY_BYTES) throw new MpSuiteSettingsException('invalid_request', 413);
    try { $r = json_decode($body, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new MpSuiteSettingsException('invalid_request', 400); }
    if (!is_array($r) || !str_starts_with(ltrim($body), '{')
        || !mp_managed_customer_json_object_keys_unique($body)) throw new MpSuiteSettingsException('invalid_request', 400);
    $keys = ['contract','action','expected_subject','request_nonce'];
    $action = $r['action'] ?? null;
    if ($action === 'save_alert_recipients') $keys = array_merge($keys, ['expected_version','recipients','intent_id']);
    if (!in_array($action, ['discover','read_alert_recipients','save_alert_recipients'], true)
        || !suite_revocation_exact_keys($r, $keys) || $r['contract'] !== MP_SUITE_SETTINGS_CONTRACT
        || !suite_revocation_subject_valid($r['expected_subject'])
        || !is_string($r['request_nonce']) || !mp_managed_customer_uuidv4_valid($r['request_nonce'])) {
        throw new MpSuiteSettingsException('invalid_request', 400);
    }
    if ($action === 'save_alert_recipients') {
        if (!is_string($r['expected_version']) || preg_match('/\A[a-f0-9]{64}\z/D', $r['expected_version']) !== 1
            || !is_string($r['intent_id']) || !mp_managed_customer_uuidv4_valid($r['intent_id'])
            || !is_string($r['recipients'])) throw new MpSuiteSettingsException('invalid_request', 400);
        if (strlen($r['recipients']) > 8192) throw new MpSuiteSettingsException('validation_failed', 422);
    }
    return $r;
}

/** Pure recheck of already signature-verified claims, also used after SQL lock waits. */
function mp_suite_settings_claims_check(array $claims, array $sso, string $expectedSubject, int $now): void
{
    if (!suite_revocation_subject_valid($claims['sub'] ?? null)
        || !is_int($claims['exp'] ?? null) || $claims['exp'] < $now) throw new MpSuiteSettingsException('sign_in', 401);
    if ($claims['sub'] !== $expectedSubject) throw new MpSuiteSettingsException('sign_in', 401);
    $version = suite_sso_session_version_claim($claims);
    if (!$version['present'] || !$version['valid']
        || !in_array(suite_sso_local_role($claims['8west:role'] ?? null), ['admin','tech'], true)
        || !is_array($claims['8west:products'] ?? null) || !in_array('milepost', $claims['8west:products'], true)
        || !is_string($claims['8west:tenant'] ?? null) || !mp_tenant_slug_valid($claims['8west:tenant'])) {
        throw new MpSuiteSettingsException('not_permitted', 403);
    }
    if (suite_mfa_policy_mode($sso['mfa_policy_mode'] ?? 'report') === 'enforce'
        && !suite_mfa_policy_evaluate($claims, $now, (int)($sso['mfa_max_age'] ?? SUITE_MFA_POLICY_MAX_AGE))['compliant']) {
        throw new MpSuiteSettingsException('not_permitted', 403);
    }
}

function mp_suite_settings_feed_check(array $feed, array $claims, int $now, int $minimumGeneratedAt = 0): void
{
    $snapshot = $feed['snapshot'] ?? [];
    if (($feed['status'] ?? null) !== 'ok' || ($snapshot['mode'] ?? null) !== 'versioned'
        || !is_int($snapshot['generated_at'] ?? null) || $snapshot['generated_at'] < $now - 300
        || $snapshot['generated_at'] > $now + 60 || $snapshot['generated_at'] < $minimumGeneratedAt) {
        throw new MpSuiteSettingsException('authorization_unavailable', 503);
    }
    if (suite_revocation_decision($feed, $claims['sub'], $claims['8west:session_version'])['action'] !== 'allow') {
        throw new MpSuiteSettingsException('not_permitted', 403);
    }
}

function mp_suite_settings_actor_check(array $bound, ?array $tenant, ?array $user): void
{
    $claims = $bound['claims'];
    if ($tenant === null || $user === null
        || !auth_tenant_access_decision($bound['tenant_id'], $tenant)['ok']
        || ($tenant['slug'] ?? null) !== $claims['8west:tenant']
        || (int)($user['tenant_id'] ?? 0) !== $bound['tenant_id']
        || (int)($user['id'] ?? 0) !== $bound['user_id']
        || ($user['suite_subject'] ?? null) !== $claims['sub']
        || ($user['role'] ?? null) !== suite_sso_local_role($claims['8west:role'])
        || (int)($user['is_active'] ?? 0) !== 1) throw new MpSuiteSettingsException('not_permitted', 403);
}

/** JWT/JWKS and feed refresh may perform network I/O here, before any transaction. */
function mp_suite_settings_bind(PDO $pdo, string $token, string $expectedSubject): array
{
    if ($pdo->inTransaction()) throw new MpSuiteSettingsException('settings_unavailable', 503);
    $sso = cfg('suite_sso', []);
    if (!is_array($sso) || empty($sso['enabled'])) throw new MpSuiteSettingsException('authorization_unavailable', 503);
    $header = json_decode(suite_jwt_b64url_decode(explode('.', $token)[0]), true);
    if (($header['alg'] ?? null) === 'HS256' && (!is_string($sso['sso_secret'] ?? null) || $sso['sso_secret'] === '')) {
        throw new MpSuiteSettingsException('authorization_unavailable', 503);
    }
    [$claims, $reason] = suite_jwt_verify_configured($token, $sso);
    if (!is_array($claims)) throw new MpSuiteSettingsException(
        $reason === 'jwks_unavailable' ? 'authorization_unavailable' : 'sign_in', $reason === 'jwks_unavailable' ? 503 : 401);
    mp_suite_settings_claims_check($claims, $sso, $expectedSubject, time());
    $feed = suite_revocation_current($sso);
    mp_suite_settings_feed_check($feed, $claims, time());
    tenant_mode($pdo);
    $q = $pdo->prepare('SELECT id,slug,status FROM tenants WHERE slug=?');
    $q->execute([$claims['8west:tenant']]);
    $tenants = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($tenants) !== 1 || (int)$tenants[0]['id'] < 1) throw new MpSuiteSettingsException('not_permitted', 403);
    $tenant = $tenants[0]; $tenantId = (int)$tenant['id'];
    $q = tenant_prepare($pdo, 'SELECT id,tenant_id,suite_subject,role,is_active FROM users WHERE tenant_id=? AND suite_subject=?', $tenantId);
    $q->execute([$tenantId, $claims['sub']]);
    $users = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($users) !== 1) throw new MpSuiteSettingsException('not_permitted', 403);
    $bound = ['claims'=>$claims, 'sso'=>$sso, 'tenant_id'=>$tenantId, 'user_id'=>(int)$users[0]['id'],
        'generated_at'=>$feed['snapshot']['generated_at']];
    mp_suite_settings_actor_check($bound, $tenant, $users[0]);
    return $bound;
}

/** No network or blocking flock: revalidate the current signed cache after all SQL lock waits. */
function mp_suite_settings_locked_check(array $bound, array $tenant, array $user): void
{
    mp_suite_settings_actor_check($bound, $tenant, $user);
    $now = time(); $sso = $bound['sso']; $claims = $bound['claims'];
    mp_suite_settings_claims_check($claims, $sso, $claims['sub'], $now);
    $path = suite_revocation_cache_path($sso);
    $secret = suite_authorization_feed_secret($sso);
    $cached = $path !== null && $secret !== null ? suite_revocation_read_cache($path, $secret, $now, true) : null;
    if ($cached === null) throw new MpSuiteSettingsException('authorization_unavailable', 503);
    mp_suite_settings_feed_check($cached['verified'], $claims, time(), $bound['generated_at']);
}

/** Internal operation over a verified actor; all paths recheck bound rows/cache under SQL locks. */
function mp_suite_settings_run(PDO $pdo, array $bound, array $request): array
{
    if ($pdo->inTransaction()) throw new MpSuiteSettingsException('settings_unavailable', 503);
    $action = $request['action'];
    $admin = suite_sso_local_role($bound['claims']['8west:role']) === 'admin';
    if ($action !== 'discover' && !$admin) throw new MpSuiteSettingsException('not_permitted', 403);
    return tenant_scope($bound['tenant_id'], static function () use ($pdo, $bound, $request, $action, $admin): array {
        $extra = [];
        if ($action === 'save_alert_recipients') {
            try {
                $state = mp_msp_recipient_save_state($pdo, $bound['user_id'], $request['expected_version'], $request['recipients'],
                    static fn(array $tenant, array $user) => mp_suite_settings_locked_check($bound, $tenant, $user));
            } catch (MpMspRecipientAuthorityException) { throw new MpSuiteSettingsException('not_permitted', 403); }
            catch (MpMspRecipientStaleException) { throw new MpSuiteSettingsException('stale_version', 409); }
            catch (InvalidArgumentException) { throw new MpSuiteSettingsException('validation_failed', 422); }
            $extra = ['intent_id'=>$request['intent_id'], 'result'=>'applied', 'state'=>$state];
        } else {
            $pdo->beginTransaction();
            try {
                $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
                $q = $pdo->prepare('SELECT id,slug,status FROM tenants WHERE id=?' . $suffix);
                $q->execute([$bound['tenant_id']]); $tenant = $q->fetch(PDO::FETCH_ASSOC);
                $q = tenant_prepare($pdo, 'SELECT id,tenant_id,suite_subject,role,is_active FROM users WHERE tenant_id=? AND id=?' . $suffix, $bound['tenant_id']);
                $q->execute([$bound['tenant_id'], $bound['user_id']]); $user = $q->fetch(PDO::FETCH_ASSOC);
                mp_suite_settings_actor_check($bound, $tenant ?: null, $user ?: null);
                if ($action === 'read_alert_recipients') $extra = ['state'=>mp_msp_recipient_state($pdo, $bound['tenant_id'], true)];
                mp_suite_settings_locked_check($bound, $tenant, $user);
                if ($action === 'discover') $extra = ['panels'=>$admin ? [['key'=>'alert_recipients','read'=>true,'write'=>true]] : []];
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
        return ['ok'=>true, 'contract'=>MP_SUITE_SETTINGS_CONTRACT, 'action'=>$action,
            'actor_subject'=>$bound['claims']['sub'], 'request_nonce'=>$request['request_nonce'], 'read_at'=>time()] + $extra;
    });
}

function mp_suite_settings_dispatch(PDO $pdo, string $token, string $body): array
{
    $request = mp_suite_settings_request($body);
    $bound = mp_suite_settings_bind($pdo, $token, $request['expected_subject']);
    return mp_suite_settings_run($pdo, $bound, $request);
}
