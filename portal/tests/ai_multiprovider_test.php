<?php
/**
 * Legacy provider helpers and public tenant-authority refusals — hermetic tests. CLI only.
 *
 *   php portal/tests/ai_multiprovider_test.php
 *
 * DB-FREE: the pure functions under test (catalog, selection resolution/validation, request-body builders,
 * response parsers) never touch the database. lib/ai.php requires bootstrap.php, which requires a
 * config/config.php — so the test stands up a THROWAWAY config at that path (backing up any real one and
 * restoring it on shutdown) with a dummy db block that is never connected. Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$cfgPath = __DIR__ . '/../config/config.php';
$backup  = null;
if (file_exists($cfgPath)) { $backup = $cfgPath . '.aitest-bak-' . getmypid(); rename($cfgPath, $backup); }
register_shutdown_function(static function () use ($cfgPath, $backup): void {
    if (is_file($cfgPath)) @unlink($cfgPath);
    if ($backup !== null && is_file($backup)) rename($backup, $cfgPath);
});

$TESTCONFIG = [
    'db' => ['host' => '127.0.0.1', 'name' => 'unused', 'user' => 'unused', 'pass' => 'unused'],  // never connected
    'ai' => [
        'enabled'    => true,
        'provider'   => 'anthropic',
        'api_key'    => '',            // top-level (Anthropic back-compat) — empty here; a per-provider key is set below
        'effort'     => 'medium',
        'max_tokens' => 4242,
        'providers'  => [
            'anthropic' => ['api_key' => 'sk-ant-TEST'],
            'openai'    => ['api_key' => 'sk-oai-TEST'],
            'xai'       => ['api_key' => 'sk-xai-TEST'],
        ],
    ],
];
file_put_contents($cfgPath, '<?php return ' . var_export($TESTCONFIG, true) . ';' . "\n");

// mbstring polyfill: bootstrap.php calls mb_internal_encoding() at load and ai.php uses mb_strlen/mb_substr
// at runtime. Polyfilling (only when the extension is absent) keeps this pure test runnable under a bare
// `php` with no ext flags — so it does not depend on mbstring being installed in the CI guard environment.
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($e = null) { return $e === null ? 'UTF-8' : true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$len); } }

require_once __DIR__ . '/../lib/ai.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* The public entrypoints never infer tenant authority from configured house keys. */
t('unbound public catalog contains no provider or credential', ai_provider_catalog() === []);
t('unbound public selection ignores browser-supplied provider/model/effort',
    ai_resolve_selection(['provider'=>'openai','model'=>'gpt-5','effort'=>'high']) === [
        'provider'=>'','model'=>'','effort'=>'','_tenant_ai_revision'=>null,'_tenant_ai_status'=>'unavailable']);
t('unbound public readiness never falls back to a configured house key',
    !ai_enabled() && !ai_provider_ready('anthropic') && !ai_provider_ready('openai'));
$denied=ai_provider_complete('Synthetic system','Synthetic prompt',['type'=>'object'],
    ['provider'=>'openai','model'=>'gpt-5','effort'=>'high']);
t('unbound public dispatch refuses before legacy provider invocation',
    ($denied['ok']??true)===false && !isset($denied['data']));

/* ── 1. Explicit legacy catalog ───────────────────────────────────────────────────────────────────────────────── */
$cat = ai_legacy_catalog();
t('catalog has the three providers', array_keys($cat) === ['anthropic', 'openai', 'xai']);
t('anthropic default is opus 4.8', $cat['anthropic']['default_model'] === 'claude-opus-4-8');
t('openai default is gpt-5', $cat['openai']['default_model'] === 'gpt-5');
t('xai default is grok-4', $cat['xai']['default_model'] === 'grok-4');
t('haiku has no effort control', (function () use ($cat) {
    foreach ($cat['anthropic']['models'] as $m) if ($m['id'] === 'claude-haiku-4-5') return $m['efforts'] === [];
    return false;
})());
t('grok-4 has no effort control', (function () use ($cat) {
    foreach ($cat['xai']['models'] as $m) if ($m['id'] === 'grok-4') return $m['efforts'] === [];
    return false;
})());
t('grok-3-mini exposes low/high effort', (function () use ($cat) {
    foreach ($cat['xai']['models'] as $m) if ($m['id'] === 'grok-3-mini') return $m['efforts'] === ['low', 'high'];
    return false;
})());

/* ── 2. Selection resolution + validation ─────────────────────────────────────────────────────── */
$s = ai_legacy_selection(['provider' => 'openai', 'model' => 'gpt-5', 'effort' => 'high']);
t('a fully valid selection passes through', $s === ['provider' => 'openai', 'model' => 'gpt-5', 'effort' => 'high']);
t('unknown provider falls back to config default (anthropic)',
    ai_legacy_selection(['provider' => 'bogus'])['provider'] === 'anthropic');
t('unknown model falls back to the provider default',
    ai_legacy_selection(['provider' => 'openai', 'model' => 'nope'])['model'] === 'gpt-5');
t('effort not valid for the model is dropped (grok-4 → "")',
    ai_legacy_selection(['provider' => 'xai', 'model' => 'grok-4', 'effort' => 'high'])['effort'] === '');
t('effort dropped for haiku (no effort control)',
    ai_legacy_selection(['provider' => 'anthropic', 'model' => 'claude-haiku-4-5', 'effort' => 'max'])['effort'] === '');
t('invalid effort falls back to config medium when the model supports it',
    ai_legacy_selection(['provider' => 'anthropic', 'model' => 'claude-opus-4-8', 'effort' => 'ultra'])['effort'] === 'medium');
t('a request can never select an unknown provider', isset($cat[ai_legacy_selection(['provider' => 'evil'])['provider']]));
t('grok-3-mini accepts low', ai_legacy_selection(['provider' => 'xai', 'model' => 'grok-3-mini', 'effort' => 'low'])['effort'] === 'low');
t('an empty selection freezes the configured real default',
    ai_legacy_selection([]) === ['provider' => 'anthropic', 'model' => 'claude-opus-4-8', 'effort' => 'medium']);

// Passing that frozen selection into complete() must not bypass the pre-existing dev/test stub branch.
$GLOBALS['CONFIG']['ai']['provider'] = 'stub';
$GLOBALS['CONFIG']['ai']['allow_stub'] = true;
$stubWithSelection = ai_legacy_complete(
    'sys', 'usr', ['type' => 'object'],
    ['provider' => 'anthropic', 'model' => 'claude-opus-4-8', 'effort' => 'medium']
);
t('an explicit frozen selection preserves the configured stub short-circuit',
    ($stubWithSelection['ok'] ?? false) === true && ($stubWithSelection['data']['_stub'] ?? false) === true);
$GLOBALS['CONFIG']['ai']['provider'] = 'anthropic';
unset($GLOBALS['CONFIG']['ai']['allow_stub']);

/* ── 3. Keys / readiness / enabled ────────────────────────────────────────────────────────────── */
t('each provider reports its key', ai_provider_key('anthropic') === 'sk-ant-TEST'
    && ai_provider_key('openai') === 'sk-oai-TEST' && ai_provider_key('xai') === 'sk-xai-TEST');
t('all three providers are ready', ai_legacy_provider_ready('anthropic') && ai_legacy_provider_ready('openai') && ai_legacy_provider_ready('xai'));
t('endpoints default correctly', ai_provider_endpoint('openai') === 'https://api.openai.com/v1/chat/completions'
    && ai_provider_endpoint('xai') === 'https://api.x.ai/v1/chat/completions');
t('ai_enabled is true when a provider has a key', ai_legacy_enabled() === true);

// Anthropic back-compat: with providers.anthropic.api_key empty, the top-level api_key is used.
$GLOBALS['CONFIG']['ai']['providers']['anthropic']['api_key'] = '';
$GLOBALS['CONFIG']['ai']['api_key'] = 'sk-ant-TOPLEVEL';
t('anthropic key falls back to the top-level api_key', ai_provider_key('anthropic') === 'sk-ant-TOPLEVEL');
// With NO keys anywhere, the Assistant is disabled even though enabled=true.
$GLOBALS['CONFIG']['ai']['api_key'] = '';
$GLOBALS['CONFIG']['ai']['providers'] = ['anthropic' => ['api_key' => ''], 'openai' => ['api_key' => ''], 'xai' => ['api_key' => '']];
t('ai_enabled is false when no provider has a key', ai_legacy_enabled() === false);
t('a provider with no key is refused by complete()',
    (ai_legacy_complete('sys', 'usr', ['type' => 'object'], ['provider' => 'openai', 'model' => 'gpt-5', 'effort' => 'high'])['ok'] ?? true) === false);
// restore keys for the remaining tests
$credentialPath = tempnam(sys_get_temp_dir(), 'milepost-wif-');
$savedAi = $GLOBALS['CONFIG']['ai'];
try {
    $token = sprintf('sk-ant-oat01-%s', str_repeat('FAKE', 10));
    $document = ['version'=>1, 'app'=>'milepost', 'environment'=>'testing', 'token_type'=>'Bearer', 'access_token'=>$token, 'expires_at'=>time()+600];
    file_put_contents($credentialPath, json_encode($document)); chmod($credentialPath, 0640);
    $GLOBALS['CONFIG']['ai'] = array_replace($savedAi, ['auth_mode'=>'federation', 'credential_file'=>$credentialPath, 'credential_app'=>'milepost', 'credential_environment'=>'testing']);
    t('keyless federation is ready', ai_legacy_provider_ready('anthropic') && ai_legacy_enabled());
    t('federation emits Bearer only', ai_provider_auth_header('anthropic') === 'Authorization: Bearer '.$token);
    $GLOBALS['CONFIG']['ai']['providers']['openai']['api_key'] = 'old-static-key';
    t('federation prevents provider fallback', !ai_legacy_provider_ready('openai'));
    $document['expires_at'] = time()-1;
    file_put_contents($credentialPath, json_encode($document));
    t('expired federation is unavailable', !ai_legacy_enabled());
    t('Anthropic errors cannot echo credentials', !str_contains(ai_parse_anthropic(401, ['error'=>['message'=>$token]])['error'], $token));
} finally {
    unlink($credentialPath);
    $GLOBALS['CONFIG']['ai'] = $savedAi;
}
$GLOBALS['CONFIG']['ai']['providers'] = ['anthropic' => ['api_key' => 'sk-ant-TEST'], 'openai' => ['api_key' => 'sk-oai-TEST'], 'xai' => ['api_key' => 'sk-xai-TEST']];

/* ── 4. Config model override (correct model IDs without a code change) ────────────────────────── */
$GLOBALS['CONFIG']['ai']['providers']['openai']['models'] = [['id' => 'gpt-6-custom', 'label' => 'Custom', 'efforts' => ['high']]];
$GLOBALS['CONFIG']['ai']['providers']['openai']['default_model'] = 'gpt-6-custom';
t('a config models[] list replaces the built-in catalog', array_column(ai_provider_models('openai'), 'id') === ['gpt-6-custom']);
t('resolve uses the overridden default model', ai_legacy_selection(['provider' => 'openai'])['model'] === 'gpt-6-custom');
unset($GLOBALS['CONFIG']['ai']['providers']['openai']['models'], $GLOBALS['CONFIG']['ai']['providers']['openai']['default_model']);

/* ── 5. Request-body builders (pure) ──────────────────────────────────────────────────────────── */
$schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']];

$ab = ai_anthropic_body('SYS', 'USR', $schema, ['provider' => 'anthropic', 'model' => 'claude-opus-4-8', 'effort' => 'high'], 8000);
t('anthropic body sets model/max_tokens/system', $ab['model'] === 'claude-opus-4-8' && $ab['max_tokens'] === 8000 && $ab['system'] === 'SYS');
t('anthropic body uses adaptive thinking + json_schema format',
    $ab['thinking'] === ['type' => 'adaptive'] && $ab['output_config']['format']['type'] === 'json_schema');
t('anthropic body includes effort when set', ($ab['output_config']['effort'] ?? null) === 'high');
$abNo = ai_anthropic_body('SYS', 'USR', $schema, ['provider' => 'anthropic', 'model' => 'claude-haiku-4-5', 'effort' => ''], 8000);
t('anthropic body OMITS effort when empty (haiku)', !array_key_exists('effort', $abNo['output_config']));
t('anthropic body sends no temperature/top_p/top_k', !isset($ab['temperature']) && !isset($ab['top_p']) && !isset($ab['top_k']));

$ob = ai_openai_body('SYS', 'USR', $schema, ['provider' => 'openai', 'model' => 'gpt-5', 'effort' => 'high'], 'openai', 8000);
t('openai body uses max_completion_tokens (not max_tokens)', ($ob['max_completion_tokens'] ?? null) === 8000 && !isset($ob['max_tokens']));
t('openai body uses strict json_schema response_format', $ob['response_format']['type'] === 'json_schema'
    && $ob['response_format']['json_schema']['strict'] === true);
t('openai body includes reasoning_effort when set', ($ob['reasoning_effort'] ?? null) === 'high');
t('openai body has system+user messages', $ob['messages'][0]['role'] === 'system' && $ob['messages'][1]['role'] === 'user');

$xb = ai_openai_body('SYS', 'USR', $schema, ['provider' => 'xai', 'model' => 'grok-4', 'effort' => ''], 'xai', 8000);
t('xai body uses max_tokens (not max_completion_tokens)', ($xb['max_tokens'] ?? null) === 8000 && !isset($xb['max_completion_tokens']));
t('xai body OMITS reasoning_effort when empty (grok-4)', !isset($xb['reasoning_effort']));

/* ── 6. Response parsers (pure) ───────────────────────────────────────────────────────────────── */
$good = json_encode(['x' => 'ok']);
$aOk  = ai_parse_anthropic(200, ['content' => [['type' => 'thinking', 'text' => 'hmm'], ['type' => 'text', 'text' => $good]]]);
t('parse_anthropic reads the text block after thinking', ($aOk['ok'] ?? false) === true && $aOk['data']['x'] === 'ok');
t('parse_anthropic flags refusal', (ai_parse_anthropic(200, ['stop_reason' => 'refusal', 'content' => []])['refusal'] ?? false) === true);
t('parse_anthropic flags truncation', str_contains((string)ai_parse_anthropic(200, ['stop_reason' => 'max_tokens', 'content' => []])['error'], 'truncated'));
t('parse_anthropic surfaces an API error', (ai_parse_anthropic(500, ['type' => 'error', 'error' => ['message' => 'boom']])['ok'] ?? true) === false);
t('parse_anthropic rejects non-JSON structured output', (ai_parse_anthropic(200, ['content' => [['type' => 'text', 'text' => 'not json']]])['ok'] ?? true) === false);

$oOk = ai_parse_openai(200, ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => $good]]]]);
t('parse_openai reads message.content JSON', ($oOk['ok'] ?? false) === true && $oOk['data']['x'] === 'ok');
t('parse_openai flags a refusal', (ai_parse_openai(200, ['choices' => [['message' => ['refusal' => 'no']]]])['refusal'] ?? false) === true);
t('parse_openai flags truncation (finish_reason=length)', str_contains((string)ai_parse_openai(200, ['choices' => [['finish_reason' => 'length', 'message' => ['content' => '']]]])['error'], 'truncated'));
t('parse_openai surfaces an API error', (ai_parse_openai(401, ['error' => ['message' => 'bad key']])['ok'] ?? true) === false);
t('parse_openai rejects non-JSON content', (ai_parse_openai(200, ['choices' => [['message' => ['content' => 'nope']]]])['ok'] ?? true) === false);

/* ── 7. Keys are never echoed by the pure builders ────────────────────────────────────────────── */
$dump = json_encode([$ab, $ob, $xb, ai_legacy_catalog()]);
t('no API key material appears in any request body / catalog', strpos((string)$dump, 'sk-ant-TEST') === false
    && strpos((string)$dump, 'sk-oai-TEST') === false && strpos((string)$dump, 'sk-xai-TEST') === false);

echo "\n";
if ($FAIL === 0) { echo "ALL $PASS ASSERTIONS PASSED\n"; exit(0); }
echo "$FAIL FAILED, $PASS passed\n";
exit(1);
