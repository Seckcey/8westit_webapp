<?php
/** Direct-MSI credentials. Only the exchange input builder reads a row. */
declare(strict_types=1);
require_once __DIR__.'/installer_delivery.php';

const MP_ET_FORM = 'k([1-9a-z][0-9a-z]{0,6})-([0-9a-hjkmnp-tv-z]{26})';
const MP_ET_MAX_ID = 4294967295;

function mp_et_subkey(string $appSecret): ?string
{
    return id_app_secret_ok($appSecret) ? hash_hmac('sha256', 'milepost:msi-enroll-token:subkey:v1', $appSecret, true) : null;
}

function mp_et_form_id(string $token): ?int
{
    if (strlen($token) > 35 || !preg_match('/\A'.MP_ET_FORM.'\z/', strtolower($token), $parts)) return null;
    $id = intval($parts[1], 36);
    return $id <= MP_ET_MAX_ID ? $id : null;
}

function mp_et_make(string $appSecret, int $id): ?string
{
    $key = mp_et_subkey($appSecret);
    if ($key === null || $id < 1 || $id > MP_ET_MAX_ID) return null;
    $digest = hash_hmac('sha256', 'milepost:msi-enroll-token:v1:'.$id, $key, true);
    $alphabet = '0123456789abcdefghjkmnpqrstvwxyz';
    $mac = '';
    $bits = $buffer = $byte = 0;
    for ($i = 0; $i < 26; ++$i) {
        if ($bits < 5) {
            $buffer = ($buffer << 8) | ord($digest[$byte++]);
            $bits += 8;
        }
        $bits -= 5;
        $mac .= $alphabet[$buffer >> $bits];
        $buffer &= (1 << $bits) - 1;
    }
    return 'k'.base_convert((string)$id, 10, 36).'-'.$mac;
}

function mp_et_verify(string $appSecret, string $token): ?int
{
    $id = mp_et_form_id($token);
    if ($id === null) return null;
    $expected = mp_et_make($appSecret, $id);
    return $expected !== null && hash_equals($expected, strtolower($token)) ? $id : null;
}

function mp_et_filename(string $appSecret, int $id, string $client): ?string
{
    $token = mp_et_make($appSecret, $id);
    $slug = trim(substr(id_slug($client), 0, 40), '-');
    return $token === null ? null : 'Milepost-'.($slug === '' ? 'Client' : $slug).'-'.$token.'.msi';
}

function mp_et_from_authorization(array $server): ?string
{
    $header = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($header) || !preg_match('/\AMilepost-Enroll-Token[ \t]+([^ \t]{29,35})\z/i', $header, $parts)) return null;
    return mp_et_form_id($parts[1]) === null ? null : strtolower($parts[1]);
}

function mp_et_redact(string $value, ?string $presentedToken = null): string
{
    if ($presentedToken !== null) $value = str_ireplace($presentedToken, '[redacted]', $value);
    return preg_replace('/'.MP_ET_FORM.'/i', '[redacted]', $value);
}

function mp_et_attempt(string $appSecret, int $id, string $uid): ?string
{
    $key = mp_et_subkey($appSecret);
    if ($key === null || $id < 1 || $id > MP_ET_MAX_ID) return null;
    return substr(hash_hmac('sha256', 'funnel:key:v1:'.$id, $key), 0, 6)
        .substr(hash_hmac('sha256', 'funnel:device:v1:'.$id.':'.strtolower($uid), $key), 0, 10);
}

/** Return only enroll.php's input, or a status/error pair. The optional matched row supplies telemetry ownership. */
function mp_et_exchange_input(string $appSecret, string $body, ?array &$matchedRow = null): array
{
    $matchedRow = null;
    $subkey = mp_et_subkey($appSecret);
    if ($subkey === null) return ['status'=>503, 'error'=>'Enrollment unavailable'];
    $object = strlen($body) <= 4096 ? json_decode($body, false, 4096) : null;
    if (!$object instanceof stdClass || !is_string($object->enroll_token ?? null) || mp_et_form_id($object->enroll_token) === null) {
        return ['status'=>400, 'error'=>'Invalid enrollment token'];
    }
    $token = strtolower($object->enroll_token);
    $id = mp_et_verify($appSecret, $token);
    if ($id !== null) {
        try {
            $matchedRow = tenant_resolve_by('enrollment_key_id', $id);
        } catch (Throwable) {
            return ['status'=>503, 'error'=>'Enrollment unavailable'];
        }
    }
    $input = [];
    foreach (['agent_uid','hostname','os_name','os_version','agent_version','enroll_stop'] as $field) {
        $value = $object->$field ?? null;
        if (is_scalar($value)) $input[$field] = is_string($value) ? mp_et_redact($value, $token) : $value;
    }
    $input['enrollment_key'] = $matchedRow['key_value'] ?? hash_hmac('sha256', 'unrecognized:'.$token, $subkey);
    return $input;
}
