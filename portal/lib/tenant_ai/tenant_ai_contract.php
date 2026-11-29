<?php
/** Westy tenant AI protocol: v1 requests, v1 and v2 answers. Pure helpers; never log arguments or credentials. */
declare(strict_types=1);

const WESTY_TENANT_AI_VERSION = 1;
/** The request is always version 1. An active answer may be version 2: any model of four labs, by API key or subscription. */
const WESTY_TENANT_AI_ANSWER_VERSIONS = [1, 2];
/** A provider id is also its model family for the reviewer/supervisor independence rule. */
const WESTY_TENANT_AI_PROVIDERS = ['openai', 'anthropic', 'xai', 'google'];
const WESTY_TENANT_AI_AUTH_MODES = ['api_key', 'subscription'];
const WESTY_TENANT_AI_CAPABILITIES = ['text', 'structured', 'tools', 'stream', 'image', 'pdf'];
const WESTY_TENANT_AI_RATE_KINDS = ['input', 'cached_input', 'cache_write', 'cache_write_1h', 'output'];
/** This SDK's own per-call ceilings. A model's larger limits are cut to these; smaller ones are kept. */
const WESTY_TENANT_AI_MAX_INPUT_TOKENS = 200000;
const WESTY_TENANT_AI_MAX_OUTPUT_TOKENS = 16000;
/** xAI's own documents disagree on whether its output limit includes reasoning, and publish no cap on reasoning.
 * A reservation for an xAI model therefore adds this many output tokens per round (or the model's own output
 * limit, if smaller), unless its model_info says it does not reason. The result is an estimate, never a bound;
 * westy_tenant_ai_reservation() says so, and the real cost is always in the receipt. */
const WESTY_TENANT_AI_XAI_REASONING_ALLOWANCE = 64000;
const WESTY_TENANT_AI_CATALOG = '2026-10-04.1';
// Additive review edition, separate from the persisted credential compatibility version.
const WESTY_TENANT_AI_CATALOG_REVIEW = '2026-11-20.1';
const WESTY_TENANT_AI_URL = 'https://id.8westit.com/api/svc/tenant-ai.php';
const WESTY_TENANT_AI_APPS = ['milepost', 'safeharbor', 'coastmark', 'logbook', 'coastline_control_panel'];
/** AI staff roles that may carry their own model. l1_tech is the tenant's base selection. The Billing Clerk never has a model. */
const WESTY_TENANT_AI_ROLES = ['l1_tech','reviewer','supervisor','dispatcher','scribe','patch_planner'];
/** Roles whose override must run on a different model family from the base selection. */
const WESTY_TENANT_AI_INDEPENDENT_ROLES = ['reviewer','supervisor'];

/** Frozen v1 catalog: a v1 answer is checked against exactly this list. A v2 answer carries its own model_info.
 * Reviewed standard-tier rates in micro-USD per million tokens; not an invoice. */
function westy_tenant_ai_catalog(): array
{
    $common = ['max_input_tokens'=>200000, 'max_output_tokens'=>16000,
        'capabilities'=>['text','structured','tools','stream','image','pdf'],
        // This adapter exposes our typed functions plus images. It never enables a
        // vendor's native computer-use tool or selects another model to obtain it.
        'computer_use'=>['typed_functions_with_images'=>true,'native_api'=>false]];
    return [
        'openai'=>['label'=>'OpenAI','models'=>[
            'gpt-6-luna'=>$common + ['label'=>'GPT-6 Luna','efforts'=>['low','medium','high','xhigh','max'],
                'default_effort'=>'low','rates'=>['input'=>100000,'cached_input'=>10000,'cache_write'=>125000,'cache_write_1h'=>0,'output'=>500000]],
            'gpt-6-astra'=>$common + ['label'=>'GPT-6 Astra','efforts'=>['low','medium','high','xhigh','max'],
                'default_effort'=>'medium','rates'=>['input'=>10000000,'cached_input'=>1000000,'cache_write'=>12500000,'cache_write_1h'=>0,'output'=>50000000]],
            // Official Responses API ID; account access is discovered separately, never inferred from Codex.
            'gpt-6.1-sol'=>$common + ['label'=>'GPT-6.1 Sol','efforts'=>['low','medium','high','xhigh','max'],
                'default_effort'=>'medium','rates'=>['input'=>2000000,'cached_input'=>100000,'cache_write'=>2500000,'cache_write_1h'=>0,'output'=>10000000]],
        ]],
        'anthropic'=>['label'=>'Claude (Anthropic)','models'=>[
            // Reserve the full output allowance inside Haiku's 200k total context.
            'claude-haiku-4-5-20251001'=>['max_input_tokens'=>184000] + $common + ['label'=>'Claude Haiku 4.5','efforts'=>[''],
                'default_effort'=>'','rates'=>['input'=>1000000,'cached_input'=>100000,'cache_write'=>1250000,'cache_write_1h'=>2000000,'output'=>5000000]],
            'claude-sonnet-5-5'=>$common + ['label'=>'Claude Sonnet 5.5','efforts'=>['low','medium','high'],
                'default_effort'=>'medium','rates'=>['input'=>2000000,'cached_input'=>100000,'cache_write'=>2500000,'cache_write_1h'=>4000000,'output'=>10000000]],
            'claude-opus-5-5'=>$common + ['label'=>'Claude Opus 5.5','efforts'=>['low','medium','high'],
                'default_effort'=>'medium','rates'=>['input'=>4000000,'cached_input'=>200000,'cache_write'=>5000000,'cache_write_1h'=>8000000,'output'=>20000000]],
        ]],
    ];
}

function westy_tenant_ai_selection(mixed $provider, mixed $model, mixed $effort): array
{
    if (!is_string($provider) || !is_string($model) || !is_string($effort)) {
        throw new InvalidArgumentException('invalid_selection');
    }
    $entry = westy_tenant_ai_catalog()[$provider]['models'][$model] ?? null;
    if (!is_array($entry) || !in_array($effort,$entry['efforts'],true)) {
        throw new InvalidArgumentException('invalid_selection');
    }
    return ['provider'=>$provider,'model'=>$model,'effort'=>$effort,'catalog'=>WESTY_TENANT_AI_CATALOG];
}

function westy_tenant_ai_family(mixed $provider): string
{
    if (!is_string($provider) || !in_array($provider,WESTY_TENANT_AI_PROVIDERS,true)) {
        throw new InvalidArgumentException('invalid_selection');
    }
    return $provider;
}

/** Checks a v2 model_info and returns it with exactly the known keys, or null. Unknown capabilities are dropped:
 * a capability this SDK does not know never grants anything. A subscription has no per-token price. */
function westy_tenant_ai_model_info(mixed $info, mixed $auth): ?array
{
    if (!is_array($info) || !in_array($auth,WESTY_TENANT_AI_AUTH_MODES,true)) return null;
    $label=$info['label']??null; $efforts=$info['efforts']??null; $default=$info['default_effort']??null;
    $input=$info['max_input_tokens']??null; $output=$info['max_output_tokens']??null;
    $capabilities=$info['capabilities']??null; $rates=$info['rates']??null; $basis=$info['rates_basis']??null;
    if (!is_string($label) || $label==='' || strlen($label)>80 || !mb_check_encoding($label,'UTF-8')
        || preg_match('/[\x00-\x1F\x7F]/',$label)===1
        || !is_array($efforts) || !array_is_list($efforts) || $efforts===[] || count($efforts)>8
        || !is_int($input) || $input<1024 || $input>10000000 || !is_int($output) || $output<1 || $output>1000000
        || !is_array($capabilities) || !array_is_list($capabilities) || count($capabilities)>16) return null;
    foreach ($efforts as $effort) {
        if (!is_string($effort) || preg_match('/\A[a-z0-9_-]{0,24}\z/D',$effort)!==1) return null;
    }
    if (count(array_unique($efforts))!==count($efforts) || !is_string($default) || !in_array($default,$efforts,true)) return null;
    foreach ($capabilities as $capability) if (!is_string($capability)) return null;
    $capabilities=array_values(array_intersect(WESTY_TENANT_AI_CAPABILITIES,$capabilities));
    if (!in_array('text',$capabilities,true)) return null;
    if ($rates!==null) {
        if (!is_array($rates) || count($rates)!==count(WESTY_TENANT_AI_RATE_KINDS)) return null;
        $clean=[];
        foreach (WESTY_TENANT_AI_RATE_KINDS as $kind) {
            if (!is_int($rates[$kind]??null) || $rates[$kind]<0 || $rates[$kind]>1000000000) return null;
            $clean[$kind]=$rates[$kind];
        }
        $rates=$clean;
    }
    $allowed=$auth==='subscription'?($rates===null?['subscription']:[])
        :($rates===null?['unknown']:['reviewed','provider','estimate']);
    if (!in_array($basis,$allowed,true)) return null;
    $checked=['label'=>$label,'efforts'=>$efforts,'default_effort'=>$default,'max_input_tokens'=>$input,
        'max_output_tokens'=>$output,'capabilities'=>$capabilities,'rates'=>$rates,'rates_basis'=>$basis];
    // Optional: false says the model never reasons. Absent means unknown, which is treated as "may reason".
    if (array_key_exists('reasoning',$info)) {
        if (!is_bool($info['reasoning'])) return null;
        $checked['reasoning']=$info['reasoning'];
    }
    return $checked;
}

/** A v2 model id is whatever the lab (or the subscription runner) lists. Google's goes into a URL path. */
function westy_tenant_ai_model_id(mixed $provider, mixed $model): bool
{
    return is_string($provider) && is_string($model)
        && preg_match($provider==='google'?'/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D':'/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/D',$model)===1;
}

function westy_tenant_ai_selection_v2(mixed $provider, mixed $auth, mixed $model, mixed $effort, mixed $info): array
{
    $info=westy_tenant_ai_model_info($info,$auth);
    if ($info===null || !in_array($provider,WESTY_TENANT_AI_PROVIDERS,true) || !westy_tenant_ai_model_id($provider,$model)
        || !is_string($effort) || !in_array($effort,$info['efforts'],true)) {
        throw new InvalidArgumentException('invalid_selection');
    }
    return ['provider'=>$provider,'auth'=>$auth,'model'=>$model,'effort'=>$effort,'model_info'=>$info];
}

/** One checked view of either answer version: provider, auth, model, effort and model_info. A selection that
 * carries model_info is version 2; otherwise it must be in the frozen v1 catalog, which is always an API key. */
function westy_tenant_ai_selected(array $selection): array
{
    if (array_key_exists('model_info',$selection)) {
        return westy_tenant_ai_selection_v2($selection['provider']??null,$selection['auth']??null,
            $selection['model']??null,$selection['effort']??null,$selection['model_info']);
    }
    if (($selection['auth']??'api_key')!=='api_key') throw new InvalidArgumentException('invalid_selection');
    $v1=westy_tenant_ai_selection($selection['provider']??null,$selection['model']??null,$selection['effort']??null);
    $entry=westy_tenant_ai_catalog()[$v1['provider']]['models'][$v1['model']];
    return ['provider'=>$v1['provider'],'auth'=>'api_key','model'=>$v1['model'],'effort'=>$v1['effort'],
        'model_info'=>['label'=>$entry['label'],'efforts'=>$entry['efforts'],'default_effort'=>$entry['default_effort'],
            'max_input_tokens'=>$entry['max_input_tokens'],'max_output_tokens'=>$entry['max_output_tokens'],
            'capabilities'=>$entry['capabilities'],'rates'=>$entry['rates'],'rates_basis'=>'reviewed']];
}

/** The auth mode of a resolved answer. A v1 answer has no auth field and is always an API key. */
function westy_tenant_ai_auth(array $selection): string
{
    $auth=$selection['auth']??'api_key';
    return is_string($auth)?$auth:'';
}

/** The model's limits, cut to this SDK's per-call ceilings. */
function westy_tenant_ai_limits(array $selection): array
{
    $info=westy_tenant_ai_selected($selection)['model_info'];
    return ['max_input_tokens'=>min($info['max_input_tokens'],WESTY_TENANT_AI_MAX_INPUT_TOKENS),
        'max_output_tokens'=>min($info['max_output_tokens'],WESTY_TENANT_AI_MAX_OUTPUT_TOKENS)];
}

/** Held for an API-key model whose price nobody knows: the highest reviewed rate of any provider, per kind. */
function westy_tenant_ai_ceiling_rates(): array
{
    $ceiling=array_fill_keys(WESTY_TENANT_AI_RATE_KINDS,0);
    foreach (westy_tenant_ai_catalog() as $provider) foreach ($provider['models'] as $model) {
        foreach ($model['rates'] as $kind=>$rate) $ceiling[$kind]=max($ceiling[$kind],$rate);
    }
    return $ceiling;
}

function westy_tenant_ai_role(mixed $role): bool
{
    return is_string($role) && in_array($role,WESTY_TENANT_AI_ROLES,true);
}

function westy_tenant_ai_role_overrides(mixed $value): ?array
{
    if (!is_array($value) || !array_is_list($value) || count($value)>5) return null;
    $previous=0; // The base role at index zero cannot have an override.
    foreach ($value as $role) {
        $index=array_search($role,WESTY_TENANT_AI_ROLES,true);
        if ($index===false || $index<=$previous) return null;
        $previous=$index;
    }
    return $value;
}

function westy_tenant_ai_local_key(mixed $key): bool
{
    return is_string($key) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}\z/D',$key) === 1;
}

function westy_tenant_ai_api_key(string $provider, mixed $key): bool
{
    if (!is_string($key) || strlen($key)<20 || strlen($key)>512 || preg_match('/[^\x21-\x7e]/',$key)) return false;
    return match ($provider) {
        'openai'=>str_starts_with($key,'sk-') && !str_starts_with($key,'sk-ant-'),
        'anthropic'=>str_starts_with($key,'sk-ant-api'),
        'xai'=>str_starts_with($key,'xai-'),
        // Google issues more than one key shape, so only another lab's key is ruled out.
        'google'=>!str_starts_with($key,'sk-') && !str_starts_with($key,'xai-'),
        default=>false,
    };
}

/** The runner's reference to one tenant's signed-in subscription. It is a credential: never log or show it, and
 * send it nowhere but the runner. The sign-in itself stays in the runner; no token ever reaches a consumer. */
function westy_tenant_ai_runner_connection(mixed $runner): bool
{
    return is_array($runner) && array_keys($runner)===['connection'] && is_string($runner['connection'])
        && preg_match('/\A[A-Za-z0-9_-]{32,128}\z/D',$runner['connection'])===1;
}

/** @param string|null $role Validated here so malformed input receives the protocol's invalid_request error. */
function westy_tenant_ai_request(string $app, string $localKey, string $action, ?int $revision = null, mixed $role = null): array
{
    if (!in_array($app,WESTY_TENANT_AI_APPS,true) || !westy_tenant_ai_local_key($localKey)
        || !in_array($action,['status','resolve'],true) || ($revision !== null && $revision<0)
        || ($role!==null && !westy_tenant_ai_role($role))) {
        throw new InvalidArgumentException('invalid_request');
    }
    $request=['version'=>1,'app'=>$app,'local_tenant_key'=>$localKey,'action'=>$action,'expected_revision'=>$revision];
    if ($role!==null) $request['role']=$role;
    return $request;
}

function westy_tenant_ai_signature(string $direction, string $timestamp, string $nonce, string $body, string $secret, int $status = 0): string
{
    if (!in_array($direction,['request','response'],true) || preg_match('/\A[0-9a-f]{64}\z/D',$secret)!==1) {
        throw new InvalidArgumentException('invalid_service_configuration');
    }
    return hash_hmac('sha256',"8west-tenant-ai-v1\n".$direction."\nPOST\n/api/svc/tenant-ai.php\n"
        .$timestamp."\n".$nonce."\n".$status."\n".hash('sha256',$body),hex2bin($secret));
}

function westy_tenant_ai_valid_signature(string $signature, string $direction, string $timestamp, string $nonce,
    string $body, string $secret, int $status = 0, ?int $now = null): bool
{
    if (preg_match('/\A[0-9]{10}\z/D',$timestamp)!==1 || abs(($now ?? time())-(int)$timestamp)>60
        || preg_match('/\A[0-9a-f]{32}\z/D',$nonce)!==1 || preg_match('/\A[0-9a-f]{64}\z/D',$signature)!==1) return false;
    return hash_equals(westy_tenant_ai_signature($direction,$timestamp,$nonce,$body,$secret,$status),$signature);
}

/** A conservative hold: unknown/partial usage keeps the full reservation. It is a true bound except where
 * westy_tenant_ai_reservation() marks it an estimate. */
function westy_tenant_ai_reserve(array $selection, int $inputBound, int $outputBound, int $rounds = 1): int
{
    return westy_tenant_ai_reservation($selection,$inputBound,$outputBound,$rounds)['micro_usd'];
}

/** The hold and how far to trust it. `estimate` is true, with the reasons listed, when the figure is not a bound:
 * `unknown_rates` (no price is known, so the highest reviewed rates are held), `estimated_rates` (8 West ID sent an
 * estimated price) or `xai_reasoning` (an allowance for xAI reasoning that its output limit may not cover). */
function westy_tenant_ai_reservation(array $selection, int $inputBound, int $outputBound, int $rounds = 1): array
{
    $selected=westy_tenant_ai_selected($selection); $limits=westy_tenant_ai_limits($selection);
    if ($inputBound<0 || $inputBound>$limits['max_input_tokens'] || $outputBound<1
        || $outputBound>$limits['max_output_tokens'] || $rounds<1 || $rounds>8) throw new InvalidArgumentException('invalid_budget');
    // A subscription has no per-token charge. An unknown price holds the highest reviewed rates.
    if ($selected['auth']==='subscription') return ['micro_usd'=>0,'estimate'=>false,'estimate_reasons'=>[]];
    $info=$selected['model_info']; $reasons=[];
    $rates=$info['rates']??westy_tenant_ai_ceiling_rates();
    if ($info['rates']===null) $reasons[]='unknown_rates';
    elseif ($info['rates_basis']==='estimate') $reasons[]='estimated_rates';
    // xAI doubles every rate of a request whose prompt reaches 200,000 tokens. Its reasoning may be billed beyond
    // the output limit; a model with no effort control can still reason, so only model_info can rule it out.
    $xai=$selected['provider']==='xai';
    $factor=$xai && $inputBound>=200000?2:1;
    if ($xai && ($info['reasoning']??true)!==false) {
        $outputBound+=min(WESTY_TENANT_AI_XAI_REASONING_ALLOWANCE,$info['max_output_tokens']);
        $reasons[]='xai_reasoning';
    }
    return ['micro_usd'=>(int)ceil(($inputBound*max($rates['input'],$rates['cache_write'],$rates['cache_write_1h'])
        +$outputBound*$rates['output'])*$rounds*$factor/1000000),'estimate'=>$reasons!==[],'estimate_reasons'=>$reasons];
}

function westy_tenant_ai_cost(array $selection, array $usage): ?int
{
    $selected=westy_tenant_ai_selected($selection);
    $rates=$selected['model_info']['rates'];
    $total=0;
    foreach (WESTY_TENANT_AI_RATE_KINDS as $kind) {
        if (!is_int($usage[$kind]??null) || $usage[$kind]<0 || $usage[$kind]>2000000) return null;
    }
    // Known usage on a subscription costs nothing per token. No known price means an unknown cost, never zero.
    if ($selected['auth']==='subscription') return 0;
    if ($rates===null) return null;
    if ($selection['provider']==='openai' && $usage['cache_write_1h']!==0) return null;
    $input=$usage['input']+$usage['cached_input']+$usage['cache_write']+$usage['cache_write_1h'];
    // Retain accurate receipts even if a caller violated its smaller input budget.
    $long=$selection['provider']==='openai' && $input>272000;
    // xAI doubles every rate of a request whose prompt reaches 200,000 tokens.
    $double=$selection['provider']==='xai' && $input>=200000;
    foreach($rates as $kind=>$rate)$total += $usage[$kind]*$rate*($long?($kind==='output'?1.5:2):($double?2:1));
    return (int)ceil($total/1000000);
}
