<?php
/**
 * Milepost — Phase 4 (Automation), increment 4: Automation Assistant v1 (AI-Assisted Scripting).
 *
 * Server-side AI layer: natural-language -> reviewed script, and analysis of an existing script.
 * A provider abstraction (config `ai.provider`) keeps the backend swappable later; the default is
 * Anthropic Claude, called via raw cURL — this project intentionally has no composer/vendor (the
 * mailer is hand-rolled too), so we don't pull in the Anthropic PHP SDK.
 *
 * GUARDRAILS baked in here:
 *   - The API key is read from config on the SERVER only and is never returned to the browser.
 *   - Generated scripts NEVER auto-run — this file only ever returns text/structured data.
 *   - The DEV/TEST `stub` provider (canned output) is HARD-GATED behind `ai.allow_stub`; without it
 *     the stub is unusable, so production can never render canned output as if it were real.
 *   - On unconfigured / refusal / API error we return a clear error — we never fabricate output.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/westy_credentials.php';
require_once __DIR__ . '/tenancy.php';               // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/automation_approval.php';   // Phase 4A.8 — the assistant's activation is approval-bound
require_once __DIR__ . '/tenant_ai/tenant_ai_client.php';
require_once __DIR__ . '/tenant_ai/tenant_ai_provider.php';
require_once __DIR__ . '/ai_assistant_routing.php';

/** Every paid call resolves the authenticated/bound MSP, never an input tenant ID. */
function ai_tenant_context(?int $tenantId = null, ?int $revision = null, string $action = 'status', ?string $role = null): array
{
    try {
        $scope = tenant_bound();
        if ($scope === null) {
            $actor = function_exists('current_user') ? current_user() : null;
            if (!is_array($actor) || (int)($actor['id']??0)<1) return ['status'=>'unavailable'];
            $scope = tenant_current();
        }
        if ($scope === null || $scope < 1 || ($tenantId !== null && $tenantId !== $scope)) return ['status'=>'unavailable'];
        $memo=ai_tenant_context_memo_scope();
        $key=json_encode([$scope,$action,$revision,$role],JSON_THROW_ON_ERROR);
        if($action==='status'&&isset($memo['id_status'][$key]))return $memo['id_status'][$key];
        // The terminal handler has finished its live reads. A missing answer cannot cause I/O
        // while the device or a Stop is locked. The next request gets its own signed answers.
        if(isset($memo['terminal_workflows']))return ['status'=>'unavailable'];
        $config = cfg('tenant_ai', []);
        $config = is_array($config) ? $config : [];
        if ($role !== null && ($config['internal_local_tenant_key'] ?? null) === (string)$scope) {
            // Only this local binding can receive a valid legacy response. Ask ID without a role
            // or key first; the signed answer, never the binding alone, selects legacy routing.
            $base = ai_tenant_context($scope,$revision);
            if (($base['status'] ?? '') !== 'active') return $base;
            $revision = $base['revision'];
        }
        $answer=westy_tenant_ai_resolve($config, 'milepost', (string)$scope, $action, $revision, null, $role);
        if($memo!==null){
            if(!in_array($answer['status']??null,['active','internal_legacy'],true)){
                // A changed or unreadable revision also invalidates successful reads earlier in this scope.
                unset($memo['id_status'],$memo['approval']);
                $memo['failures']=($memo['failures']??0)+1;
            }elseif($action==='status'){
                $memo['id_status'][$key]=$answer;
                $memo['id_status'][json_encode([$scope,'status',$answer['revision'],$role],JSON_THROW_ON_ERROR)]=$answer;
            }
        }
        return $answer;
    } catch (Throwable) { return ['status'=>'unavailable']; }
}

/** This host's own subscription runner settings (`tenant_ai.runner` in the protected configuration, absent
 * by default). The address and secret never come from an 8 West ID answer. The shared client checks the shape. */
function ai_tenant_runner_config(): ?array
{
    $config = cfg('tenant_ai', []);
    $runner = is_array($config) ? ($config['runner'] ?? null) : null;
    return is_array($runner) ? $runner : null;
}

/** Every Milepost completion asks the selected route for a structured reply. */
function ai_tenant_answers(array $context): bool
{
    if (($context['status'] ?? '') !== 'active') return false;
    try {
        return in_array('structured', westy_tenant_ai_route($context)['capabilities'], true);
    } catch (Throwable) {
        return false;
    }
}

/** An active selection this host can dispatch. A subscription runs only through the runner configured here;
 * without one it needs setup, and nothing falls back to another provider or a house key. */
function ai_tenant_dispatch_ready(array $context): bool
{
    if (!ai_tenant_answers($context)) return false;
    return westy_tenant_ai_auth($context) !== 'subscription' || westy_tenant_ai_runner_config(ai_tenant_runner_config());
}

/** Display name of a central provider. The two original names are unchanged. */
function ai_tenant_provider_label(string $provider): string
{
    $labels = ['openai'=>'OpenAI', 'anthropic'=>'Anthropic'];
    return $labels[$provider] ?? (string)(westy_tenant_ai_providers()[$provider]['label'] ?? $provider);
}

/** The output allowance one tenant call sends: the configured ceiling, cut to the selected model's own limit
 * when the signed answer states one (version 2). Reservations use the same number. */
function ai_tenant_output_tokens(mixed $modelInfo = null): int
{
    $limit = 16000;
    if (is_array($modelInfo) && is_int($modelInfo['max_output_tokens'] ?? null)) $limit = max(1, min($limit, $modelInfo['max_output_tokens']));
    return min($limit, max(1024, (int)(ai_config()['max_tokens'] ?? 8000)));
}

/** An API key is billed per token, so a version 2 answer must sign an input and an output rate above zero
 * before a call on it can be priced. Missing rates, or a zero one, mean the price is not known: that is never
 * "no charge". Only a subscription has no per-token charge. */
function ai_tenant_api_key_priced(mixed $modelInfo): bool
{
    $rates = is_array($modelInfo) ? ($modelInfo['rates'] ?? null) : null;
    return is_array($rates) && is_int($rates['input'] ?? null) && $rates['input'] > 0
        && is_int($rates['output'] ?? null) && $rates['output'] > 0;
}

/** Only the centrally selected model is offered to an external MSP. */
function ai_provider_catalog(): array
{
    $context = ai_tenant_context();
    if (($context['status'] ?? '') === 'internal_legacy') return ai_legacy_catalog();
    if (($context['status'] ?? '') !== 'active') return [];
    // A version 2 answer names its model; a version 1 answer shows the model id, as before.
    $label = is_string($context['model_info']['label'] ?? null) ? $context['model_info']['label'] : $context['model'];
    return [$context['provider']=>['label'=>ai_tenant_provider_label($context['provider']),
        'default_model'=>$context['model'], 'models'=>[['id'=>$context['model'],'label'=>$label,
            'efforts'=>$context['effort']===''?[]:[$context['effort']]]]]];
}

/** Browser choices cannot override the MSP owner's central selection. No credential in this value. */
function ai_resolve_selection(array $in, ?string $role = null): array
{
    $context = ai_tenant_context(null, null, 'status', $role);
    $selection = ($context['status'] ?? '') === 'internal_legacy' ? ai_legacy_selection($in)
        : ['provider'=>$context['provider']??'', 'model'=>$context['model']??'', 'effort'=>$context['effort']??''];
    $selection += ['_tenant_ai_revision'=>$context['revision']??null,'_tenant_ai_status'=>$context['status']??'unavailable'];
    // A version 2 answer says how the model is reached and describes it. Neither is a credential.
    if ($selection['_tenant_ai_status'] === 'active' && array_key_exists('auth', $context)) {
        $selection += ['_tenant_ai_auth'=>$context['auth'], '_tenant_ai_model_info'=>$context['model_info']??null];
    }
    if ($role !== null && $selection['_tenant_ai_status'] === 'active') {
        $selection += ['_tenant_ai_role'=>$role, '_tenant_ai_role_source'=>$context['role_source'],
            '_tenant_ai_base_provider'=>$context['base_provider']];
    }
    return $selection;
}

function ai_enabled(): bool
{
    if (empty(ai_config()['enabled'])) return false;
    $context = ai_tenant_context();
    return ai_tenant_dispatch_ready($context)
        || (($context['status']??'') === 'internal_legacy' && ai_legacy_enabled());
}

/** Admission hint only. Dispatch still re-resolves; this result never carries a key. */
function ai_tenant_readiness(int $tenantId): array
{
    $context = empty(ai_config()['enabled']) ? ['status'=>'disabled'] : ai_tenant_context($tenantId);
    $public = westy_tenant_ai_public_status($context);
    $public['ready'] = ai_tenant_dispatch_ready($context)
        || (($context['status']??'') === 'internal_legacy' && ai_legacy_enabled());
    return $public;
}

function ai_provider_ready(string $provider): bool
{
    $context = ai_tenant_context();
    return (ai_tenant_dispatch_ready($context) && ($context['provider']??'') === $provider)
        || (($context['status']??'') === 'internal_legacy' && ai_legacy_provider_ready($provider));
}

/** Effective `ai` config merged over safe defaults. User-set keys win. */
function ai_config(): array
{
    $c = cfg('ai', []);
    if (!is_array($c)) $c = [];
    return $c + [
        'enabled'           => false,
        'provider'          => 'anthropic',   // DEFAULT provider when a request doesn't pick one
        'api_key'           => '',            // back-compat: the Anthropic key (also readable as providers.anthropic.api_key)
        'model'             => 'claude-opus-4-8',
        'effort'            => 'medium',
        'max_tokens'        => 8000,
        'timeout'           => 180,
        'rate_limit'        => 20,
        'rate_window_min'   => 60,
        'allow_stub'        => false,   // DEV/TEST ONLY — the stub provider is inert unless this is true
        'endpoint'          => 'https://api.anthropic.com/v1/messages',   // back-compat Anthropic endpoint
        'anthropic_version' => '2023-06-01',
        // Per-provider block. Each entry may set api_key, endpoint, default_model, and a models[] list that
        // REPLACES the built-in catalog for that provider (so model IDs can be corrected in config without a
        // code change). Absent/empty keys fall back to the built-in defaults; anthropic.api_key falls back to
        // the top-level api_key above. Keys are server-side only and never sent to the browser.
        'providers'         => [],
    ];
}

/**
 * Built-in provider catalog: provider key => [label, default_model, models[]]. Each model is
 * ['id'=>, 'label'=>, 'efforts'=>[...]] where `efforts` is the list of reasoning-effort levels that model
 * accepts ([] = no effort control for that model). This drives the UI's Provider → Model → Effort cascade
 * and the server-side validation of a request's selection. A config `providers.<p>.models` list REPLACES the
 * models here for that provider; `providers.<p>.default_model` overrides the default. PURE (config read only).
 */
function ai_legacy_catalog(bool $includeConfigured = true): array
{
    $cfg  = ai_config();
    $pcfg = is_array($cfg['providers'] ?? null) ? $cfg['providers'] : [];

    // Anthropic effort levels: low..max (Haiku 4.5 does not accept effort → []). OpenAI reasoning effort:
    // minimal/low/medium/high. xAI: only grok-3-mini exposes reasoning_effort (low/high); grok-4/grok-3
    // reason without an effort knob → [].
    $builtin = [
        'anthropic' => ['label' => 'Claude (Anthropic)', 'default_model' => 'claude-opus-4-8', 'models' => [
            ['id' => 'claude-opus-4-8', 'label' => 'Opus 4.8',  'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
            ['id' => 'claude-sonnet-5', 'label' => 'Sonnet 5',  'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
            ['id' => 'claude-haiku-4-5','label' => 'Haiku 4.5', 'efforts' => []],
            ['id' => 'claude-fable-5',  'label' => 'Fable 5',   'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
        ]],
        'openai' => ['label' => 'ChatGPT (OpenAI)', 'default_model' => 'gpt-5', 'models' => [
            ['id' => 'gpt-5',      'label' => 'GPT-5',      'efforts' => ['minimal', 'low', 'medium', 'high']],
            ['id' => 'gpt-5-mini', 'label' => 'GPT-5 mini', 'efforts' => ['minimal', 'low', 'medium', 'high']],
            ['id' => 'o4-mini',    'label' => 'o4-mini',    'efforts' => ['low', 'medium', 'high']],
        ]],
        'xai' => ['label' => 'Grok (xAI)', 'default_model' => 'grok-4', 'models' => [
            ['id' => 'grok-4',      'label' => 'Grok 4',      'efforts' => []],
            ['id' => 'grok-3',      'label' => 'Grok 3',      'efforts' => []],
            ['id' => 'grok-3-mini', 'label' => 'Grok 3 mini', 'efforts' => ['low', 'high']],
        ]],
    ];

    // Approval provenance may enumerate only reviewed built-ins, never a newly
    // injected custom model from unsigned deployment configuration.
    if (!$includeConfigured) return $builtin;
    foreach ($builtin as $p => &$def) {
        $o = is_array($pcfg[$p] ?? null) ? $pcfg[$p] : [];
        if (isset($o['default_model']) && is_string($o['default_model']) && $o['default_model'] !== '') {
            $def['default_model'] = $o['default_model'];
        }
        if (isset($o['models']) && is_array($o['models']) && $o['models']) {
            // A config models list REPLACES the built-ins — normalize each row and drop malformed entries.
            $clean = [];
            foreach ($o['models'] as $m) {
                if (!is_array($m) || !isset($m['id']) || !is_string($m['id']) || trim($m['id']) === '') continue;
                $clean[] = [
                    'id'      => (string)$m['id'],
                    'label'   => isset($m['label']) && is_string($m['label']) ? (string)$m['label'] : (string)$m['id'],
                    'efforts' => (isset($m['efforts']) && is_array($m['efforts']))
                        ? array_values(array_filter($m['efforts'], 'is_string')) : [],
                ];
            }
            if ($clean) $def['models'] = $clean;
        }
    }
    unset($def);
    return $builtin;
}

/** The effective model list for a provider (config override or built-in). [] for an unknown provider. */
function ai_provider_models(string $provider): array
{
    $cat = ai_legacy_catalog();
    return isset($cat[$provider]) ? $cat[$provider]['models'] : [];
}

/**
 * Per-provider API key (server-side only). anthropic falls back to the top-level `ai.api_key` for
 * backward compatibility with existing single-provider config.php files.
 */
function ai_provider_key(string $provider): string
{
    $cfg  = ai_config();
    $pcfg = is_array($cfg['providers'][$provider] ?? null) ? $cfg['providers'][$provider] : [];
    $key  = trim((string)($pcfg['api_key'] ?? ''));
    if ($key === '' && $provider === 'anthropic') $key = trim((string)($cfg['api_key'] ?? ''));
    return $key;
}

/** Credentials are never exposed by catalog or selection responses. */
function ai_provider_auth_header(string $provider): ?string
{
    $config = ai_config();
    $perProvider = is_array($config['providers'][$provider] ?? null) ? $config['providers'][$provider] : [];
    $effective = $perProvider + $config;
    if ($provider === 'anthropic') return westy_anthropic_auth($effective, ai_provider_key($provider), ai_provider_endpoint($provider));
    if (($effective['auth_mode'] ?? 'api_key') !== 'api_key') return null;
    $key = ai_provider_key($provider);
    return $key !== '' ? 'Authorization: Bearer '.$key : null;
}

/** Per-provider endpoint (config override, else the built-in default). */
function ai_provider_endpoint(string $provider): string
{
    $cfg      = ai_config();
    $pcfg     = is_array($cfg['providers'][$provider] ?? null) ? $cfg['providers'][$provider] : [];
    $defaults = [
        'anthropic' => 'https://api.anthropic.com/v1/messages',
        'openai'    => 'https://api.openai.com/v1/chat/completions',
        'xai'       => 'https://api.x.ai/v1/chat/completions',
    ];
    $e = trim((string)($pcfg['endpoint'] ?? ''));
    if ($e === '' && $provider === 'anthropic') $e = trim((string)($cfg['endpoint'] ?? ''));   // back-compat
    return $e !== '' ? $e : ($defaults[$provider] ?? '');
}

/** Does a provider have a usable API key configured? */
function ai_legacy_provider_ready(string $provider): bool
{
    return isset(ai_legacy_catalog()[$provider]) && ai_provider_auth_header($provider) !== null;
}

/**
 * Resolve + VALIDATE a request's provider/model/effort against the catalog, falling back to config
 * defaults. A request can never select an unknown provider, a model not in that provider's list, or an
 * effort the model doesn't accept — anything invalid falls back deterministically. PURE. Returns
 * ['provider'=>, 'model'=>, 'effort'=>] where effort '' means "send no effort parameter".
 */
function ai_legacy_selection(array $in): array
{
    $cfg = ai_config();
    $cat = ai_legacy_catalog();

    $provider = (string)($in['provider'] ?? '');
    if (!isset($cat[$provider])) $provider = (string)($cfg['provider'] ?? 'anthropic');
    if (!isset($cat[$provider])) $provider = (string)(array_key_first($cat) ?? 'anthropic');

    $models = ai_provider_models($provider);
    $ids    = array_column($models, 'id');
    $model  = (string)($in['model'] ?? '');
    if (!in_array($model, $ids, true)) {
        $model = (string)($cat[$provider]['default_model'] ?? '');
        if (!in_array($model, $ids, true)) $model = (string)($ids[0] ?? '');
    }

    $modelEfforts = [];
    foreach ($models as $m) if ($m['id'] === $model) { $modelEfforts = $m['efforts']; break; }
    $effort = (string)($in['effort'] ?? '');
    if (!in_array($effort, $modelEfforts, true)) {
        $cfgEffort = (string)($cfg['effort'] ?? 'medium');
        $effort = in_array($cfgEffort, $modelEfforts, true) ? $cfgEffort
            : (in_array('medium', $modelEfforts, true) ? 'medium' : (string)($modelEfforts[0] ?? ''));
    }
    return ['provider' => $provider, 'model' => $model, 'effort' => $effort];
}

/**
 * Is a REAL, usable provider configured? Controls whether the UI shows the Assistant or the
 * "not set up" notice. The `stub` provider counts as enabled ONLY when `ai.allow_stub` is true, so a
 * production config that (mis)sets provider=stub without the flag falls through to "not configured".
 * With multi-provider config, the Assistant is enabled when ANY provider has a key.
 */
function ai_legacy_enabled(): bool
{
    $c = ai_config();
    if (empty($c['enabled'])) return false;
    if (($c['provider'] ?? '') === 'stub') return !empty($c['allow_stub']);   // dev/test only
    foreach (array_keys(ai_legacy_catalog()) as $p) if (ai_legacy_provider_ready($p)) return true;
    return false;
}

/**
 * Supported script types/platforms. `runnable` = executable by the Windows agent (powershell/cmd only);
 * everything else is a library artifact the Assistant can generate + save but that the agent can't run.
 * Extend this list to add a platform — no engine change required.
 */
function ai_script_types(): array
{
    return [
        ['key' => 'powershell',     'label' => 'PowerShell',            'runnable' => true,  'hint' => 'Windows PowerShell 5.1+ / PowerShell 7. Runs as SYSTEM via the Milepost agent.'],
        ['key' => 'cmd',            'label' => 'CMD (Batch)',           'runnable' => true,  'hint' => 'Windows cmd.exe batch. Runs as SYSTEM via the Milepost agent.'],
        ['key' => 'bash',           'label' => 'Bash',                  'runnable' => false, 'hint' => 'Linux/macOS shell script.'],
        ['key' => 'python',         'label' => 'Python',                'runnable' => false, 'hint' => 'Python 3.'],
        ['key' => 'intune',         'label' => 'Intune remediation',    'runnable' => false, 'hint' => 'Microsoft Intune detection + remediation PowerShell pair.'],
        ['key' => 'msgraph',        'label' => 'Microsoft Graph',       'runnable' => false, 'hint' => 'Microsoft Graph PowerShell / REST.'],
        ['key' => 'azure',          'label' => 'Azure',                 'runnable' => false, 'hint' => 'Azure CLI / Az PowerShell.'],
        ['key' => 'linux',          'label' => 'Linux',                 'runnable' => false, 'hint' => 'General Linux administration.'],
        ['key' => 'cisco_ios',      'label' => 'Cisco IOS',             'runnable' => false, 'hint' => 'Cisco IOS CLI configuration.'],
        ['key' => 'ubiquiti',       'label' => 'Ubiquiti',              'runnable' => false, 'hint' => 'UniFi / EdgeOS.'],
        ['key' => 'proxmox',        'label' => 'Proxmox',               'runnable' => false, 'hint' => 'Proxmox VE shell / pvesh.'],
        ['key' => 'docker_compose', 'label' => 'Docker Compose',        'runnable' => false, 'hint' => 'docker-compose.yml.'],
        ['key' => 'kubernetes',     'label' => 'Kubernetes',            'runnable' => false, 'hint' => 'kubectl commands / manifests.'],
        ['key' => 'ansible',        'label' => 'Ansible',               'runnable' => false, 'hint' => 'Ansible playbook YAML.'],
        ['key' => 'terraform',      'label' => 'Terraform',             'runnable' => false, 'hint' => 'Terraform HCL.'],
        ['key' => 'nist_cmmc',      'label' => 'NIST / CMMC helper',    'runnable' => false, 'hint' => 'Compliance check / remediation helper script.'],
    ];
}

/** Look up one script type by key, or null. */
function ai_type($key): ?array
{
    foreach (ai_script_types() as $t) if ($t['key'] === $key) return $t;
    return null;
}

/**
 * Per-user sliding-window rate check (server-side abuse/cost protection; independent of the frontend).
 * generate + analyze share one budget, counted from the existing audit_log. `rate_limit` <= 0 disables it
 * for a person's own requests. Once the AI staff registry is installed, `rate_limit` <= 0 also STOPS
 * unattended AI work: AI staff make no model calls and open no automatic queues (lib/ai_staff.php).
 * Phase 6.3 §7: 'assistant_diag' provider turns count toward the same budget (the diagnostics loop
 * driver counts its turns exactly like chat turns; the chat endpoint's own check does likewise).
 */
function ai_rate_ok(int $uid): bool
{
    $c      = ai_config();
    $limit  = (int)($c['rate_limit'] ?? 20);
    $window = max(1, (int)($c['rate_window_min'] ?? 60));
    if ($limit <= 0) return true;   // 0 = unlimited (cost protection off — see config comment)
    $cutoff = gmdate('Y-m-d H:i:s', time() - $window * 60);
    $st = db()->prepare(
        "SELECT COUNT(*) FROM audit_log
          WHERE user_id = ? AND action IN ('ai_generate','ai_analyze','assistant_diag') AND created_at >= ?"
    );
    $st->execute([$uid, $cutoff]);
    return (int)$st->fetchColumn() < $limit;
}

/**
 * Conservative review metadata for a save, per the Phase-4 rules:
 *   - never 'approved' on save;  AI-generated -> ai_review_status 'pending', else 'none'
 *   - review_required = 1 for all AI-generated scripts, and for any medium/high-risk script
 *   - unknown/missing risk defaults to 'medium' (which also forces review_required = 1)
 */
function ai_save_meta(string $source, string $platform, ?string $risk): array
{
    $risk = in_array($risk, ['low', 'medium', 'high'], true) ? $risk : 'medium';   // unknown -> medium
    $ai   = ($source === 'generated') ? 1 : 0;
    $reviewReq = ($ai === 1 || in_array($risk, ['medium', 'high'], true)) ? 1 : 0;
    return [
        'platform'         => $platform,
        'risk_level'       => $risk,
        'generated_by_ai'  => $ai,
        'ai_review_status' => $ai === 1 ? 'pending' : 'none',   // never 'approved'
        'review_required'  => $reviewReq,
    ];
}

/* ── Prompt building + high-level actions ─────────────────────────────────────────────────────── */

function ai_system_prompt(): string
{
    return 'You are an MSP automation-scripting assistant for a Windows-focused RMM platform, writing for '
         . 'professional technicians. Produce production-quality scripts with a strong bias toward safety: '
         . 'prefer idempotent, least-privilege approaches, and clearly flag anything destructive or '
         . 'irreversible. Never invent or embed real secrets, credentials, or customer-specific data. '
         . 'Respond ONLY with the requested structured JSON — no prose outside it.';
}

/** JSON schema for a generated-script review (the structured output). */
function ai_generate_schema(): array
{
    $strs = ['type' => 'array', 'items' => ['type' => 'string']];
    return [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'title'                    => ['type' => 'string'],
            'platform'                 => ['type' => 'string'],
            'script'                   => ['type' => 'string'],
            'summary'                  => ['type' => 'string'],
            'explanation'              => $strs,
            'required_permissions'     => $strs,
            'risk_level'               => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
            'assumptions'              => $strs,
            'prerequisites'            => $strs,
            'rollback_steps'           => $strs,
            'test_plan'                => $strs,
            'safety_warnings'          => $strs,
            'suggested_approval_level' => ['type' => 'string'],
        ],
        'required' => ['title', 'platform', 'script', 'summary', 'explanation', 'required_permissions',
                       'risk_level', 'assumptions', 'prerequisites', 'rollback_steps', 'test_plan',
                       'safety_warnings', 'suggested_approval_level'],
    ];
}

/** JSON schema for an existing-script analysis. */
function ai_analyze_schema(): array
{
    $strs = ['type' => 'array', 'items' => ['type' => 'string']];
    return [
        'type' => 'object', 'additionalProperties' => false,
        'properties' => [
            'summary'                => ['type' => 'string'],
            'explanation'            => $strs,
            'risky_commands'         => $strs,
            'required_permissions'   => $strs,
            'suggested_improvements' => $strs,
            'risk_level'             => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
        ],
        'required' => ['summary', 'explanation', 'risky_commands', 'required_permissions',
                       'suggested_improvements', 'risk_level'],
    ];
}

/**
 * Input validation for a generate request — returns an error string, or null if valid. Kept separate so
 * the endpoint can validate BEFORE reserving rate-limit budget / writing an audit row (a malformed request
 * must not cost the user a slot). ai_generate() also calls it as a defensive backstop.
 */
function ai_generate_error(array $in): ?string
{
    if (!ai_type((string)($in['platform'] ?? ''))) return 'Pick a supported script type.';
    if (trim((string)($in['goal'] ?? '')) === '')  return 'Describe what the script should do.';
    return null;
}

/** Input validation for an analyze request — returns an error string, or null if valid. */
function ai_analyze_error(array $in): ?string
{
    if (trim((string)($in['script'] ?? '')) === '') return 'Paste a script to analyze.';
    return null;
}

/** Natural-language -> reviewed script. Returns ['ok'=>bool, 'data'=>array] or ['ok'=>false,'error','validation'?,'refusal'?]. */
function ai_generate(array $in): array
{
    $err = ai_generate_error($in);
    if ($err !== null) return ['ok' => false, 'validation' => true, 'error' => $err];
    $type = ai_type((string)$in['platform']);
    $goal = trim((string)$in['goal']);
    $ctx  = trim((string)($in['context'] ?? ''));
    $cons = trim((string)($in['constraints'] ?? ''));

    $user = "Generate a {$type['label']} script.\n\n"
          . "Platform notes: {$type['hint']}\n\n"
          . "GOAL:\n{$goal}\n\n"
          . ($ctx  !== '' ? "CONTEXT / ENVIRONMENT:\n{$ctx}\n\n" : '')
          . ($cons !== '' ? "CONSTRAINTS:\n{$cons}\n\n" : '')
          . 'Return the structured review. Set risk_level honestly (high for anything destructive, '
          . 'irreversible, or that touches security, Active Directory, or production data). '
          . 'suggested_approval_level should name who should approve before running.';

    $r = ai_provider_complete(ai_system_prompt(), $user, ai_generate_schema(), ai_resolve_selection($in));
    if (!empty($r['ok']) && is_array($r['data'] ?? null)) {
        $r['data']['platform'] = $type['key'];   // trust our catalog key, not the model's echo
    }
    return $r;
}

/** Explain + triage an existing script. Never executes anything. */
function ai_analyze(array $in): array
{
    $err = ai_analyze_error($in);
    if ($err !== null) return ['ok' => false, 'validation' => true, 'error' => $err];
    $script = trim((string)$in['script']);
    if (mb_strlen($script) > 100000) $script = mb_substr($script, 0, 100000);
    $type   = ai_type((string)($in['platform'] ?? ''));
    $plabel = $type ? $type['label'] : 'unknown';

    $user = "Analyze this existing script (platform: {$plabel}). Explain what it does, flag risky or "
          . "destructive commands, list the permissions it needs, and suggest safer improvements. "
          . "Do NOT execute or deploy anything.\n\n---SCRIPT START---\n{$script}\n---SCRIPT END---";

    return ai_provider_complete(ai_system_prompt(), $user, ai_analyze_schema(), ai_resolve_selection($in));
}

/* ── Provider dispatch ────────────────────────────────────────────────────────────────────────── */

/**
 * Route to the selected provider. $sel is a validated selection from ai_resolve_selection() (null =
 * resolve from config defaults). Returns ['ok'=>bool,'data'=>array] | ['ok'=>false,'error','refusal'?].
 * A failure also carries rejected_before_inference=>true when it is certain that no inference ran:
 * the call was never sent, or the tenant's provider answered 401, 403, 404 or 429. The AI staff spend
 * ledger settles such a call at zero. Every other failure may have been billed and says nothing.
 */
function ai_provider_complete(string $system, string $user, array $schema, ?array $sel = null,
    ?int $tenantId = null, ?int $expectedRevision = null): array
{
    if (empty(ai_config()['enabled'])) return ['ok'=>false,'error'=>'AI is disabled on this application.','rejected_before_inference'=>true];
    $sel = $sel ?? ai_resolve_selection([]);
    $expectedRevision = $expectedRevision ?? ($sel['_tenant_ai_revision'] ?? null);
    $role = $sel['_tenant_ai_role'] ?? null;
    if (array_key_exists('_tenant_ai_role',$sel) && !westy_tenant_ai_role($role))
        return ['ok'=>false,'error'=>'The AI selection changed. Start a new request.','rejected_before_inference'=>true];
    $context = ai_tenant_context($tenantId, $expectedRevision, 'resolve', $role);
    $state = $context['status'] ?? '';
    if ($state !== 'active' && ($state !== 'internal_legacy' || $role !== null)) {
        return ['ok'=>false,'error'=>'Your MSP’s AI connection needs setup or changed. Your other tools still work.','rejected_before_inference'=>true];
    }
    if ($state === 'active') {
        $expected = ['provider'=>$sel['provider']??null,'model'=>$sel['model']??null,'effort'=>$sel['effort']??null];
        if ($role !== null) {
            $expected += ['role'=>$role,'role_source'=>$sel['_tenant_ai_role_source']??null,
                'base_provider'=>$sel['_tenant_ai_base_provider']??null];
        }
        foreach ($expected as $field=>$value) {
            if ($value === null || ($context[$field]??null) !== $value) return ['ok'=>false,'error'=>'The AI selection changed. Start a new request.','rejected_before_inference'=>true];
        }
        // API key or subscription is part of the selection. A version 1 answer is always an API key.
        $auth = westy_tenant_ai_auth($context);
        if ($auth !== ($sel['_tenant_ai_auth'] ?? 'api_key')) return ['ok'=>false,'error'=>'The AI selection changed. Start a new request.','rejected_before_inference'=>true];
        if (!ai_tenant_answers($context)) {
            return ['ok'=>false,'reason'=>'model_unsupported','rejected_before_inference'=>true,
                'error'=>'Your MSP’s AI connection needs setup. The selected model does not support structured replies.'];
        }
        $result = westy_tenant_ai_complete($context,$system,
            [['role'=>'user','content'=>[['type'=>'text','text'=>$user]]]],
            ['schema'=>$schema,'max_output_tokens'=>ai_tenant_output_tokens($context['model_info']??null),
                'runner'=>ai_tenant_runner_config()]);
        $data = ($result['ok']??false) ? json_decode($result['text'],true) : null;
        // A subscription turn costs 0 when its usage is known; unknown usage leaves both null. A version 2
        // API key whose signed input or output rate is missing or zero has no known price: unknown, never 0.
        $cost = $result['cost_micro_usd'] ?? null;
        if ($auth !== 'subscription' && array_key_exists('model_info',$context) && !ai_tenant_api_key_priced($context['model_info'])) $cost = null;
        $receipt = ['usage'=>$result['usage']??null,'cost_micro_usd'=>$cost,
            'provider'=>$context['provider'],'model'=>$context['model'],'ai_revision'=>$context['revision']]
            + (array_key_exists('auth',$context) ? ['auth'=>$context['auth']] : []);
        if (($result['ok']??false) !== true && ($result['usage']??null) === null
            && in_array($result['reason']??null, ['needs_setup','credentials_refused','model_unavailable','quota_unavailable'], true)) {
            $receipt['rejected_before_inference'] = true;
        }
        if ($auth === 'subscription' && ($result['ok']??false) !== true && ($result['reason']??null) === 'needs_setup') {
            // No subscription runner is configured on this host (or the reference is unusable). Nothing was sent.
            $result = ['ok'=>false,'reason'=>'needs_setup','error'=>'Your MSP’s AI connection needs setup or changed. Your other tools still work.']+$receipt;
        } else {
            $error = ($result['reason']??null) === 'model_unavailable'
                ? 'The selected model is no longer available from the provider. An administrator can choose another model in 8 West ID AI settings.'
                : 'Your selected AI provider could not complete this request.';
            $result = is_array($data) ? ['ok'=>true,'data'=>$data]+$receipt
                : ['ok'=>false,'error'=>$error]+$receipt;
        }
    } else {
        $result = ai_legacy_complete($system,$user,$schema,$sel);
    }
    // A removal, suspension or selection change during inference cannot authorize an action.
    $fresh = ai_tenant_context($tenantId,$context['revision'],'status',$role);
    $changed = ($fresh['status']??'') !== $state || ($fresh['revision']??null) !== $context['revision']
        || ($state === 'active' && westy_tenant_ai_auth($fresh) !== westy_tenant_ai_auth($context));
    if ($role !== null) {
        foreach ($expected as $field=>$value) if (($fresh[$field]??null) !== $value) $changed = true;
    }
    if ($changed) {
        unset($result['data']);
        return ['ok'=>false,'error'=>'The AI connection changed while responding. Start a new request.']
            + array_intersect_key($result,array_flip(['usage','cost_micro_usd','provider','model','ai_revision','auth']));
    }
    return $result;
}

/** Existing internal provider path, entered only after exact signed ID/local binding. */
function ai_legacy_complete(string $system, string $user, array $schema, ?array $sel = null): array
{
    $c = ai_config();

    // Dev/test stub short-circuit — honored by the CONFIG default provider only, never a request selection.
    if (($c['provider'] ?? '') === 'stub') {
        if (empty($c['allow_stub'])) {
            return ['ok' => false, 'error' => 'The stub AI provider is disabled (ai.allow_stub is not set).'];
        }
        return ai_stub_complete($schema);
    }

    $sel      = $sel ?: ai_legacy_selection([]);
    $provider = (string)$sel['provider'];
    if (!ai_legacy_provider_ready($provider)) {
        return ['ok' => false, 'error' => 'The selected AI provider (' . $provider . ') does not have usable credentials.'];
    }
    switch ($provider) {
        case 'anthropic': return ai_anthropic_complete($system, $user, $schema, $sel);
        case 'openai':    return ai_openai_style_complete($system, $user, $schema, $sel, 'openai');
        case 'xai':       return ai_openai_style_complete($system, $user, $schema, $sel, 'xai');
    }
    return ['ok' => false, 'error' => 'Unknown AI provider: ' . $provider];
}

/* ── PURE request builders + response parsers (no network — unit-testable) ─────────────────────────
   Each build_* returns the request body array; each parse_* maps (http, decoded-json) to the shared
   result shape ['ok'=>true,'data'=>array] | ['ok'=>false,'error',...]. The *_complete() functions below
   are the only ones that touch cURL. */

/** Anthropic Messages request body. Effort is omitted when '' (e.g. Haiku 4.5, which rejects it). */
function ai_anthropic_body(string $system, string $user, array $schema, array $sel, int $maxTokens): array
{
    $out = ['format' => ['type' => 'json_schema', 'schema' => $schema]];
    if (($sel['effort'] ?? '') !== '') $out['effort'] = (string)$sel['effort'];   // low..max; omit if none
    return [
        'model'         => (string)$sel['model'],
        'max_tokens'    => $maxTokens,
        'system'        => $system,
        'thinking'      => ['type' => 'adaptive'],
        'output_config' => $out,
        'messages'      => [['role' => 'user', 'content' => $user]],
    ];
}

/** Parse an Anthropic Messages response. */
function ai_parse_anthropic(int $http, $j): array
{
    if (!is_array($j)) return ['ok' => false, 'error' => 'AI provider returned an unreadable response (HTTP ' . $http . ').'];
    if ($http !== 200 || ($j['type'] ?? '') === 'error') {
        return ['ok' => false, 'error' => 'AI provider error (HTTP ' . $http . ').'];
    }
    if (($j['stop_reason'] ?? '') === 'refusal') {
        return ['ok' => false, 'refusal' => true, 'error' => 'The assistant declined this request.'];
    }
    if (($j['stop_reason'] ?? '') === 'max_tokens') {
        return ['ok' => false, 'error' => 'AI response was truncated. Raise max_tokens or narrow the request.'];
    }
    $text = '';
    foreach ((array)($j['content'] ?? []) as $blk) {
        if (($blk['type'] ?? '') === 'text') { $text = (string)($blk['text'] ?? ''); break; }   // skip thinking blocks
    }
    $data = json_decode($text, true);
    if (!is_array($data)) return ['ok' => false, 'error' => 'The AI response was not valid structured output. Try again, or check the model/config.'];
    return ['ok' => true, 'data' => $data];
}

/**
 * OpenAI / xAI chat-completions request body (both are OpenAI-compatible). `reasoning_effort` is included
 * only when the model accepts one (sel.effort non-empty). OpenAI reasoning models require
 * `max_completion_tokens`; xAI uses `max_tokens`.
 */
function ai_openai_body(string $system, string $user, array $schema, array $sel, string $provider, int $maxTokens): array
{
    $body = [
        'model'    => (string)$sel['model'],
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $user],
        ],
        'response_format' => [
            'type'        => 'json_schema',
            'json_schema' => ['name' => 'milepost_script_review', 'strict' => true, 'schema' => $schema],
        ],
    ];
    if ($provider === 'openai') $body['max_completion_tokens'] = $maxTokens;
    else                        $body['max_tokens']            = $maxTokens;
    if (($sel['effort'] ?? '') !== '') $body['reasoning_effort'] = (string)$sel['effort'];
    return $body;
}

/** Parse an OpenAI / xAI chat-completions response (shared shape). */
function ai_parse_openai(int $http, $j): array
{
    if (!is_array($j)) return ['ok' => false, 'error' => 'AI provider returned an unreadable response (HTTP ' . $http . ').'];
    if ($http !== 200 || isset($j['error'])) {
        $msg = is_array($j['error'] ?? null) ? (string)($j['error']['message'] ?? '') : (string)($j['error'] ?? '');
        return ['ok' => false, 'error' => 'AI provider error: ' . ($msg !== '' ? $msg : ('HTTP ' . $http))];
    }
    $choice = (array)($j['choices'][0] ?? []);
    $msg    = (array)($choice['message'] ?? []);
    if (trim((string)($msg['refusal'] ?? '')) !== '') {
        return ['ok' => false, 'refusal' => true, 'error' => 'The assistant declined this request.'];
    }
    if (($choice['finish_reason'] ?? '') === 'length') {
        return ['ok' => false, 'error' => 'AI response was truncated. Raise max_tokens or narrow the request.'];
    }
    $data = json_decode((string)($msg['content'] ?? ''), true);
    if (!is_array($data)) return ['ok' => false, 'error' => 'The AI response was not valid structured output. Try again, or check the model/config.'];
    return ['ok' => true, 'data' => $data];
}

/** Anthropic Claude via raw cURL. No temperature/top_p/top_k (they 400 on Opus 4.8). */
function ai_anthropic_complete(string $system, string $user, array $schema, array $sel): array
{
    $c   = ai_config();
    $auth = ai_provider_auth_header('anthropic');
    if ($auth === null) return ['ok' => false, 'error' => 'Claude credentials are unavailable.'];

    $body = ai_anthropic_body($system, $user, $schema, $sel, (int)($c['max_tokens'] ?? 8000));
    $res  = ai_http_post(ai_provider_endpoint('anthropic'), [
        'Content-Type: application/json',
        $auth,
        'anthropic-version: ' . (string)($c['anthropic_version'] ?? '2023-06-01'),
    ], $body, (int)($c['timeout'] ?? 180));
    if (!empty($res['error'])) return ['ok' => false, 'error' => $res['error']];
    $json=json_decode((string)$res['body'],true);
    return ai_parse_anthropic($res['http'],$json)+ai_legacy_usage_receipt($sel,$json);
}

/** OpenAI (ChatGPT) or xAI (Grok) via raw cURL — both OpenAI-compatible chat completions. */
function ai_openai_style_complete(string $system, string $user, array $schema, array $sel, string $provider): array
{
    $c   = ai_config();
    $key = ai_provider_key($provider);
    if ($key === '') return ['ok' => false, 'error' => 'The selected AI provider (' . $provider . ') is not configured (no API key).'];

    $body = ai_openai_body($system, $user, $schema, $sel, $provider, (int)($c['max_tokens'] ?? 8000));
    $res  = ai_http_post(ai_provider_endpoint($provider), [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $key,
    ], $body, (int)($c['timeout'] ?? 180));
    if (!empty($res['error'])) return ['ok' => false, 'error' => $res['error']];
    $json=json_decode((string)$res['body'],true);
    return ai_parse_openai($res['http'],$json)+ai_legacy_usage_receipt($sel,$json);
}

/** Accounting metadata only; assistant material, prompts and approved output are unchanged. */
function ai_legacy_usage_receipt(array $selection,mixed $json):array
{
    $provider=$selection['provider']??'';$model=$selection['model']??'';
    $receipt=['provider'=>$provider,'model'=>$model,'usage'=>null,'cost_micro_usd'=>null];
    if(!is_array($json)||($json['model']??null)!==$model
        ||!isset(westy_tenant_ai_catalog()[$provider]['models'][$model]))return $receipt;
    $raw=$json['usage']??null;
    if($provider==='openai'&&is_array($raw)){
        // Chat Completions does not write a prompt cache; cached reads are disjoint.
        $raw=['input_tokens'=>$raw['prompt_tokens']??null,'output_tokens'=>$raw['completion_tokens']??null,
            'input_tokens_details'=>['cached_tokens'=>$raw['prompt_tokens_details']['cached_tokens']??0,'cache_write_tokens'=>0]];
    }
    // Accounting must never fail a completion: a selection this catalog cannot price returns no usage.
    try{
        $usage=westy_tenant_ai_usage($provider,$raw);
        $entry=westy_tenant_ai_catalog()[$provider]['models'][$model];
        $cost=$usage===null?null:westy_tenant_ai_cost(['provider'=>$provider,'model'=>$model,'effort'=>$entry['default_effort']],$usage);
        if($usage!==null&&$cost!==null){$receipt['usage']=$usage;$receipt['cost_micro_usd']=$cost;}
    }catch(Throwable){}
    return $receipt;
}

/** One place that touches cURL. Returns ['http'=>int,'body'=>string] or ['error'=>string]. */
function ai_http_post(string $url, array $headers, array $body, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_SLASHES),
    ]);
    $resp  = curl_exec($ch);
    $errno = curl_errno($ch);
    $cerr  = curl_error($ch);
    $http  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno !== 0) return ['error' => 'Could not reach the AI provider (' . $cerr . ').'];
    return ['http' => $http, 'body' => (string)$resp];
}

/**
 * DEV/TEST-only canned response. `_stub` marks every payload so the UI renders a loud "STUB" banner and
 * nobody can mistake it for real model output. Unreachable in production (gated by ai.allow_stub above).
 */
function ai_stub_complete(array $schema): array
{
    $isGenerate = isset($schema['properties']['script']);
    if ($isGenerate) {
        return ['ok' => true, 'data' => [
            '_stub'                    => true,
            'title'                    => '[STUB] Example script',
            'platform'                 => 'powershell',
            'script'                   => "# [STUB OUTPUT — not from a real AI provider]\nWrite-Output 'hello from the stub'",
            'summary'                  => 'Stub summary — canned, non-real output for local testing only.',
            'explanation'              => ['Line 1: a comment marking this as stub output.', 'Line 2: writes a greeting.'],
            'required_permissions'     => ['None (stub).'],
            'risk_level'               => 'low',
            'assumptions'              => ['This is stub output.'],
            'prerequisites'            => ['None.'],
            'rollback_steps'           => ['None needed.'],
            'test_plan'                => ['Run and confirm it prints the greeting.'],
            'safety_warnings'          => ['STUB OUTPUT — do not use in production.'],
            'suggested_approval_level' => 'peer review',
        ]];
    }
    return ['ok' => true, 'data' => [
        '_stub'                  => true,
        'summary'                => 'Stub analysis — canned, non-real output for local testing only.',
        'explanation'            => ['This is stub output.'],
        'risky_commands'         => [],
        'required_permissions'   => ['None (stub).'],
        'suggested_improvements' => ['This is stub output.'],
        'risk_level'             => 'low',
    ]];
}

/* ── Phase 4A.8 — the assistant FEATURE is bound to the version-bound approval gate. ──────────────────
   The assistant is a singleton feature (no DB row), so its approval subject is ('assistant', fixed
   sentinel id 1). Its fingerprint binds ONLY the non-secret material revision — the resolved provider and
   model, the system prompt (as a hash), and the script-type catalog keys — so a material configuration
   change (a different provider/model, an edited prompt, a changed type catalog) automatically makes a
   prior approval stale. An API key, endpoint, or any other secret NEVER enters the fingerprint, the
   decision record, the review summary, or any output: rotating a key must not invalidate an approval, and
   an approval must never leak one. The gate (ai_assistant_gate) is usable iff ai_enabled() AND the current
   fingerprint is approved; approval is one prerequisite — it never means production-ready. */

/** The fixed sentinel subject id for the singleton assistant approval subject. */
const MP_ASSISTANT_SUBJECT_ID = 1;

/**
 * The assistant's non-secret material revision, using the current signed tenant selection. Contains ONLY
 * provider key, resolved model id, the system prompt text, and the script-type catalog keys. Never an API
 * key, endpoint, or any other secret.
 */
function ai_assistant_material(): array
{
    $sel = ai_resolve_selection([]);
    // Phase 6.3: the diagnostics persona prompt is approval-bound material too — a change to it
    // must stale the assistant approval exactly like the chat prompt (spec §6). The constant lives
    // in westy_diag.php; load it lazily so ai.php keeps working standalone in hermetic tests.
    if (!defined('WESTY_DIAG_SYSTEM_PROMPT')) {
        $wd = __DIR__ . '/westy_diag.php';
        if (is_file($wd)) require_once $wd;
    }
    $workflowPrompt = '';
    $workflowConfig = cfg('westy_workflow', []);
    if (is_array($workflowConfig) && ($workflowConfig['enabled'] ?? false) === true) {
        require_once __DIR__ . '/westy_workflow_policy.php';
        $workflowPrompt = "\n" . WESTY_WORKFLOW_PROMPT . "\n" . json_encode(westy_workflow_checks(), JSON_THROW_ON_ERROR);
    }
    // Standalone staff sessions also use native proposal/review instructions.
    // Bind installed native material even when alert-ticket workflows are off.
    $nativePrompt = '';
    $nativePolicy = __DIR__ . '/endpoint_terminal_policy.php';
    if (is_file($nativePolicy)) {
        require_once $nativePolicy; // Pure include; no database or transport.
        $nativePrompt = "\n" . WESTY_TERMINAL_ALERT_PROMPT . "\n" . ENDPOINT_TERMINAL_REVIEW_PROMPT . "\n" . ENDPOINT_TERMINAL_ALERT_SCOPE
            . "\n" . ENDPOINT_TERMINAL_ATTENDED_SCOPE . "\n" . ENDPOINT_TERMINAL_AUTOMATIC_UPDATES_SCOPE
            . "\n" . ENDPOINT_TERMINAL_AUTO_REVIEW_PROMPT . "\n" . ENDPOINT_TERMINAL_AUTO_SCOPE;
        if(is_file(__DIR__.'/westy_adaptive.php')){
            require_once __DIR__.'/westy_adaptive.php';
            $nativePrompt.="\n".westy_adaptive_material();
        }
    }
    $material = [
        'provider'      => (string)$sel['provider'],
        'model'         => (string)$sel['model'],
        'system_prompt' => ai_system_prompt(),
        'diag_prompt'   => (defined('WESTY_DIAG_SYSTEM_PROMPT') ? (string)WESTY_DIAG_SYSTEM_PROMPT : '') . $workflowPrompt . $nativePrompt,
        'script_types'  => array_map(static fn ($t) => (string)$t['key'], ai_script_types()),
    ];
    if (($sel['_tenant_ai_status'] ?? '') === 'active') $material['tenant_ai_effort'] = (string)$sel['effort'];
    return $material;
}

/**
 * PURE: the assistant's canonical fingerprint — SHA-256 (via the Phase 4A.4 canon) over an explicitly
 * ordered whitelist of the material fields: provider, resolved model, a HASH of the system prompt, and the
 * ordered script-type catalog keys. Any key outside this whitelist in $m (e.g. an injected api_key or
 * endpoint) is IGNORED — secrets can never perturb the fingerprint, and rotating a key never invalidates an
 * approval. Deterministic across PHP processes.
 */
function ai_assistant_fingerprint(array $m, bool $current = false): string
{
    if ($current) $m = ai_assistant_role_material($m);
    $types = $m['script_types'] ?? [];
    if (!is_array($types)) $types = [];
    $fields = [
        ['t', 'assistant'],
        ['provider', (string)($m['provider'] ?? '')],
        ['model', (string)($m['model'] ?? '')],
        ['system_prompt_sha256', hash('sha256', (string)($m['system_prompt'] ?? ''))],
        ['diag_prompt_sha256', hash('sha256', (string)($m['diag_prompt'] ?? ''))],
        ['script_types', implode(',', array_map('strval', $types))],
    ];
    if (array_key_exists('tenant_ai_effort', $m)) $fields[] = ['tenant_ai_effort', (string)$m['tenant_ai_effort']];
    // Only version 2 material names its auth mode. Version 1 material has no such field, so its
    // fingerprint is the one it always was.
    if (array_key_exists('tenant_ai_auth', $m)) {
        if (!in_array($m['tenant_ai_auth'], WESTY_TENANT_AI_AUTH_MODES, true)) return '';
        $fields[] = ['tenant_ai_auth', $m['tenant_ai_auth']];
    }
    if (array_key_exists('tenant_ai_role_revision',$m)) {
        if (!is_int($m['tenant_ai_role_revision'])) return '';
        $fields[] = ['tenant_ai_role_revision', (string)$m['tenant_ai_role_revision']];
    }
    return mp_approval_canon($fields);
}

/** A provider and model in the reviewed (frozen) catalog. A version 1 answer can name no other; a version 2
 * answer can name any model its lab lists. */
function ai_assistant_reviewed_model(mixed $provider, mixed $model): bool
{
    return is_string($provider) && is_string($model) && isset(westy_tenant_ai_catalog()[$provider]['models'][$model]);
}

/** A reviewed model reached the way it was reviewed: with an API key. A version 1 answer names no auth mode
 * and is always an API key. A subscription runs the model inside the lab's own client, so it is another route. */
function ai_assistant_reviewed_route(mixed $provider, mixed $model, mixed $auth = 'api_key'): bool
{
    return $auth === 'api_key' && ai_assistant_reviewed_model($provider, $model);
}

/**
 * The model each overridden AI staff role runs on. A version 2 override can name any model its lab lists,
 * whatever the base answer is, so the base answer alone does not say what the roles run. Each role is read
 * from 8 West ID exactly as its callers read it, pinned to the base answer's revision: one status request
 * per overridden role, no key. A role whose read fails is read once more at once, with the same timeout,
 * before it counts as unreadable. Returns [] with no overrides, and null when any overridden role cannot
 * be read as an override of this base at this revision, so every caller fails closed.
 * Outside an explicit terminal/reservation scope, a successful result is kept by ai_assistant_role_memo(), keyed by tenant,
 * routing revision, base provider and the overridden roles. The base answer is always read fresh and names
 * the revision, and 8 West ID never reuses a revision, so a later read at the same revision would find the
 * same role models. A failure is never kept: the next read asks 8 West ID again.
 * @return array<string,array{provider:string,model:string,auth:string,effort:string,label:string,reviewed:bool}>|null
 */
function ai_assistant_role_models(array $context): ?array
{
    $overrides = $context['role_overrides'] ?? [];
    if (!is_array($overrides) || ($context['status'] ?? null) !== 'active' || !is_int($context['revision'] ?? null)) return null;
    if ($overrides === []) return [];
    try { $tenant = tenant_effective(); } catch (Throwable) { $tenant = null; }
    $key = is_int($tenant) && $tenant > 0
        ? json_encode([$tenant, $context['revision'], $context['provider'] ?? null, array_values($overrides)]) : false;
    $memo = &ai_assistant_role_memo();
    $useProcessMemo=ai_tenant_context_memo_scope()===null && is_string($key);
    if ($useProcessMemo && array_key_exists($key, $memo)) return $memo[$key];
    $read = static function (string $role) use ($context): ?array {
        $answer = ai_tenant_context(null, $context['revision'], 'status', $role);
        if (($answer['status'] ?? null) !== 'active' || ($answer['revision'] ?? null) !== $context['revision']
            || ($answer['role'] ?? null) !== $role || ($answer['role_source'] ?? null) !== 'override'
            || ($answer['base_provider'] ?? null) !== ($context['provider'] ?? null)
            || !is_string($answer['provider'] ?? null) || !is_string($answer['model'] ?? null)
            || !is_string($answer['effort'] ?? null)) return null;
        $auth = westy_tenant_ai_auth($answer);
        if (!in_array($auth, WESTY_TENANT_AI_AUTH_MODES, true)) return null;
        $label = $answer['model_info']['label'] ?? (westy_tenant_ai_catalog()[$answer['provider']]['models'][$answer['model']]['label'] ?? null);
        return ['provider' => $answer['provider'], 'model' => $answer['model'], 'auth' => $auth, 'effort' => $answer['effort'],
            'label' => is_string($label) && $label !== '' ? $label : $answer['model'],
            'reviewed' => ai_assistant_reviewed_model($answer['provider'], $answer['model'])];
    };
    $models = [];
    foreach ($overrides as $role) {
        if (!westy_tenant_ai_role($role) || isset($models[$role])) return null;
        $entry = $read($role) ?? $read($role);   // one immediate retry, then fail closed
        if ($entry === null) return null;
        $models[$role] = $entry;
    }
    if ($useProcessMemo) $memo[$key] = $models;
    return $models;
}

/** The process memo of successful ai_assistant_role_models() results. Only that function writes it. */
function &ai_assistant_role_memo(): array
{
    static $memo = [];
    return $memo;
}

/**
 * PURE: holds for initial central activation and the legacy fingerprint-only carry. The snapshot
 * rule checks the base and every role separately against the human decision.
 *   model             the base model is outside the reviewed catalog;
 *   roles_unavailable the model of an overridden role could not be read;
 *   role_model        an overridden role runs a model outside the reviewed catalog;
 *   subscription      with no history ($initial), the base is reached with a subscription: activation alone
 *                     never approves one. An approval made on a subscription base still carries between two
 *                     reviewed models of the same lab on that route, because the fingerprint names the base auth mode. It
 *                     does not name a role's, so a role on a subscription is held on both paths.
 * $roles is ai_assistant_role_models() for the same answer.
 */
function ai_assistant_routing_holds(array $context, ?array $roles, bool $initial): array
{
    $holds = [];
    if (array_key_exists('model_info', $context)
        && !ai_assistant_reviewed_model($context['provider'] ?? null, $context['model'] ?? null)) $holds[] = 'model';
    $subscription = $initial && westy_tenant_ai_auth($context) !== 'api_key';
    if ($roles === null) {
        $holds[] = 'roles_unavailable';
    } else {
        $unreviewed = false;
        foreach ($roles as $role) {
            if (($role['reviewed'] ?? null) !== true) $unreviewed = true;
            if (($role['auth'] ?? null) !== 'api_key') $subscription = true;
        }
        if ($unreviewed) $holds[] = 'role_model';
    }
    if ($subscription) $holds[] = 'subscription';
    return $holds;
}

/**
 * For the callers that never read the Assistant gate (Supervisor sampling, the runbook reviewer and the
 * terminal reviewer). A reviewed model on an API key, the only route they could reach before version 2,
 * runs as it always did. Any other route needs either the human decision on the exact current fingerprint
 * or the human snapshot covering this specific base/role selection. A selection that is not active keeps
 * the caller's own handling.
 */
function ai_assistant_selection_cleared(array $selection, ?PDO $pdo = null): bool
{
    if (($selection['_tenant_ai_status'] ?? null) !== 'active') return true;
    if (ai_assistant_reviewed_route($selection['provider'] ?? null, $selection['model'] ?? null,
        array_key_exists('_tenant_ai_auth', $selection) ? $selection['_tenant_ai_auth'] : 'api_key')) return true;
    try {
        $base = ai_assistant_material();
        $context = array_key_exists('tenant_ai_effort', $base) ? ai_tenant_context() : null;
        $fingerprint = ai_assistant_fingerprint(ai_assistant_role_material($base, $context));
        if (preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint) !== 1) return false;
        $decisions = automation_approval_decisions_for('assistant', MP_ASSISTANT_SUBJECT_ID, $pdo);
        $state = automation_approval_resolve($decisions, $fingerprint);
        if ($state !== MP_APPROVAL_STALE) return $state === MP_APPROVAL_APPROVED;
        if (($context['status'] ?? null) !== 'active' || !ai_assistant_routing_policy($pdo)
            || ai_assistant_routing_carry($decisions, $fingerprint, $context, $pdo, $why, $roles) === null) return false;
        $role = $selection['_tenant_ai_role'] ?? 'l1_tech';
        if (!westy_tenant_ai_role($role)) return false;
        $slot = $roles[$role] ?? $context;
        return ($selection['_tenant_ai_revision'] ?? $context['revision']) === $context['revision']
            && ($selection['provider'] ?? null) === $slot['provider'] && ($selection['model'] ?? null) === $slot['model']
            && ($selection['effort'] ?? null) === $slot['effort']
            && (array_key_exists('_tenant_ai_auth', $selection) ? $selection['_tenant_ai_auth'] : 'api_key') === westy_tenant_ai_auth($slot);
    } catch (Throwable) { return false; }
}

/** Compose current role routing with the pinned S1 base material. Historical fingerprint comparisons
 * remain pure. A conflicting signed base snapshot cannot authorize a different configuration.
 * A version 2 answer (it carries model_info) also adds its auth mode here: an API key calls the model
 * directly and a subscription runs it inside the lab's own client, so how the model is reached is
 * approval-bound. A version 1 answer adds nothing, so its material and fingerprint are unchanged.
 * Every current fingerprint is taken through this function; the base material alone names no auth mode. */
function ai_assistant_role_material(array $material, ?array $status = null): array
{
    if (!array_key_exists('tenant_ai_effort',$material)) return $material;
    $status ??= ai_tenant_context();
    $v2 = array_key_exists('model_info',$status);
    $auth = $v2 ? ($status['auth']??null) : null;
    if (($status['status']??null)!=='active' || $status['provider']!==$material['provider']
        || $status['model']!==$material['model'] || $status['effort']!==$material['tenant_ai_effort']
        // Material that already names an auth mode must name this answer's.
        || (array_key_exists('tenant_ai_auth',$material) && $material['tenant_ai_auth']!==$auth)) {
        return $material + ['tenant_ai_role_revision'=>null];
    }
    if ($v2) $material['tenant_ai_auth'] = $auth;
    return empty($status['role_overrides']) ? $material : $material + ['tenant_ai_role_revision'=>$status['revision']];
}

/**
 * PURE assistant activation GATE: the assistant may be used ONLY when the approval state of its exact
 * current fingerprint is 'approved'; everything else (unreviewed, rejected, stale, storage-unavailable,
 * malformed) fails closed. ai_enabled() is enforced SEPARATELY by the caller (the endpoint keeps its
 * existing not-set-up refusal), so this governs the version-bound approval prerequisite only. Returns
 * ['ok'=>bool,'reason'=>bucket,'error'=>?string] with a safe message — never a fingerprint, key, config
 * value, or DB detail.
 */
function ai_assistant_gate(string $approvalState): array
{
    if ($approvalState === MP_APPROVAL_APPROVED) {
        return ['ok' => true, 'reason' => 'approved', 'error' => null];
    }
    $bucket = automation_approval_reason_bucket($approvalState);
    switch ($bucket) {
        case 'stale':
            $msg = 'The Automation Assistant configuration changed since it was last approved. An administrator must approve the exact current revision on the Automation Approvals page before the Assistant can be used.';
            break;
        case 'storage_unavailable':
            $msg = 'Assistant approval status is currently unavailable, so the Assistant cannot be used. Try again once approval storage is reachable.';
            break;
        case 'malformed':
            $msg = 'The Automation Assistant could not be validated for approval, so it cannot be used.';
            break;
        default: // approval_blocked — rejected | unreviewed | unknown
            $msg = 'The Automation Assistant is not approved for its exact current configuration. An administrator must approve the current revision on the Automation Approvals page before the Assistant can be used.';
    }
    return ['ok' => false, 'reason' => $bucket, 'error' => $msg];
}

/**
 * Prove that the latest positive review differs only in a known provider/model/effort.
 * Legacy rows contain hashes, not material snapshots. Reconstructing their exact hash
 * with CURRENT prompts/workflows/types preserves those approvals without guessing
 * unknown custom models or treating arbitrary stale history as consent.
 *
 * Version 2 material (it names its auth mode) can name any model a lab lists, so BOTH sides
 * must be reviewed: the current model must be in the reviewed catalog as well, and the route
 * must be the same. A version 1 or legacy approval was always made on an API key, so it carries
 * only to an API key; an approval made on a subscription carries only to a subscription of the same lab.
 * Version 1 material is compared exactly as it always was.
 */
function ai_assistant_prior_approval_same_behavior(array $decisions, array $material): bool
{
    $latest = null; $ids = [];
    foreach ($decisions as $decision) {
        if (!is_array($decision)
            || !(is_int($decision['id'] ?? null) || (is_string($decision['id'] ?? null) && ctype_digit($decision['id'])))
            || (int)$decision['id'] < 1 || isset($ids[(int)$decision['id']])
            || !is_string($decision['fingerprint'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/D', $decision['fingerprint']) !== 1
            || !in_array($decision['decision'] ?? null, ['approved','rejected'], true)) return false;
        $ids[(int)$decision['id']] = true;
        if ($latest === null || (int)$decision['id'] > (int)$latest['id']) $latest = $decision;
    }
    if ($latest === null || $latest['decision'] !== 'approved') return false;
    $v2 = array_key_exists('tenant_ai_auth', $material);
    if ($v2 && !ai_assistant_reviewed_model($material['provider'] ?? null, $material['model'] ?? null)) return false;
    // Fingerprints with no auth field (version 1 and legacy) were approved on an API key.
    $apiKey = !$v2 || $material['tenant_ai_auth'] === 'api_key';
    $matches = static fn(array $candidate): bool => hash_equals($latest['fingerprint'], ai_assistant_fingerprint($candidate));
    foreach (westy_tenant_ai_catalog() as $provider => $entry) {
        // A subscription runs inside its own lab's client, so an approval made on one carries only within that lab.
        if (!$apiKey && $provider !== ($material['provider'] ?? null)) continue;
        foreach ($entry['models'] as $model => $details) {
            foreach ($details['efforts'] as $effort) {
                // Version 2 material keeps its own auth mode here: an earlier version 2 approval on the same route.
                $candidate = array_replace($material, ['provider'=>$provider, 'model'=>$model, 'tenant_ai_effort'=>$effort]);
                if ($matches($candidate)) return true;
                if ($v2 && $apiKey) {
                    unset($candidate['tenant_ai_auth']);
                    if ($matches($candidate)) return true;
                }
            }
            if (!$apiKey) continue;
            // The original legacy fingerprint did not contain an effort field.
            $candidate = array_replace($material, ['provider'=>$provider, 'model'=>$model]);
            unset($candidate['tenant_ai_effort'], $candidate['tenant_ai_auth']);
            if ($matches($candidate)) return true;
        }
    }
    if (!$apiKey) return false;
    foreach (ai_legacy_catalog(false) as $provider => $entry) {
        foreach ($entry['models'] as $model) {
            $candidate = array_replace($material, ['provider'=>$provider, 'model'=>$model['id']]);
            unset($candidate['tenant_ai_effort'], $candidate['tenant_ai_auth']);
            if ($matches($candidate)) return true;
        }
    }
    return false;
}

/**
 * An exact human decision takes precedence. With stale history, a valid routing snapshot on the
 * newest human approval decides whether it carries. The legacy fingerprint rule runs only when
 * no valid snapshot can be read. No path here writes an approval.
 * $routing receives the base answer and, once they were read, the role models this decision used.
 */
function ai_assistant_resolve_decisions(?array $decisions, string $fingerprint, ?array &$activation = null, ?array &$routing = null, ?PDO $pdo = null): string
{
    $activation = null; $routing = null;
    $state = automation_approval_resolve($decisions, $fingerprint);
    $initial = $decisions === [] && $state === MP_APPROVAL_UNREVIEWED;
    if (!$initial && ($state !== MP_APPROVAL_STALE || !is_array($decisions))) return $state;
    if (preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) return MP_APPROVAL_MALFORMED;
    try {
        if (!ai_assistant_routing_policy($pdo)) return $state;
        $context = ai_tenant_context();
        if (($context['status'] ?? '') !== 'active' || !is_int($context['revision'] ?? null) || $context['revision'] < 1) return $state;
        $routing = ['context' => $context];
        if (!$initial) {
            $id = ai_assistant_routing_carry($decisions, $fingerprint, $context, $pdo, $why, $roles, $snapshotLoaded);
            if ($id !== null) {
                $routing['roles'] = $roles;
                $activation = ['source' => 'approval_carry', 'revision' => $context['revision'], 'decision_id' => $id];
                return MP_APPROVAL_APPROVED;
            }
            if ($why) $routing['carry_holds'] = $why;
            if ($roles !== null || in_array('roles_unavailable', $why, true)) $routing['roles'] = $roles;
            if ($snapshotLoaded) return $state;
        }
        // Activation and the legacy fingerprint-only carry cover only reviewed models. A version 2
        // answer (it carries model_info) can name any model its lab lists.
        // The base answer alone decides these two, before any role is read.
        if (ai_assistant_routing_holds($context, [], $initial) !== []) return $state;
        if (!$initial) {
            $material = ai_assistant_role_material(ai_assistant_material(), $context);
            if (!hash_equals($fingerprint, ai_assistant_fingerprint($material))
                || !ai_assistant_prior_approval_same_behavior($decisions, $material)) return $state;
        }
        // A role override can name any model too, even under a version 1 base answer. Every overridden
        // role must be readable, on a reviewed model and reached with an API key.
        $routing['roles'] = ai_assistant_role_models($context);
        if (ai_assistant_routing_holds($context, $routing['roles'], $initial) !== []) return $state;
        if (!$initial) {
            // A scoped request pins the signed answer for this revision. The next request
            // reads ID again. Outside that scope this is a second signed revision check.
            $fresh = ai_tenant_context(null, $context['revision']);
            if (!ai_assistant_routing_unchanged($context, $fresh)) return $state;
        }
        $activation = ['source' => 'tenant_ai_activation', 'revision' => $context['revision']];
        return MP_APPROVAL_APPROVED;
    } catch (Throwable) { return MP_APPROVAL_STORAGE; }
}

/** Read-only current activation state; unavailable storage and explicit decisions fail closed. */
function ai_assistant_approval_state(): array
{
    $memo=ai_tenant_context_memo_scope();
    if($memo===null)$fp=ai_assistant_fingerprint(ai_assistant_material(),true);
    $decisions = automation_approval_decisions_for('assistant', MP_ASSISTANT_SUBJECT_ID);
    if($memo!==null){
        // A local decision can change independently of ID. Never reuse approval for different history.
        $tenant=tenant_bound();
        $key=$tenant!==null&&$decisions!==null?'approval:'.$tenant.':'.hash('sha256',serialize($decisions)):null;
        if($key!==null&&isset($memo['approval'][$key]))return $memo['approval'][$key];
        $failures=$memo['failures']??0;
        $fp=ai_assistant_fingerprint(ai_assistant_material(),true);
    }
    $state = ai_assistant_resolve_decisions($decisions, $fp, $activation);
    $result=['state' => $state, 'fingerprint' => $fp,
            'source' => $activation['source'] ?? 'approval_history', 'ai_revision' => $activation['revision'] ?? null];
    if($memo!==null&&$key!==null&&$state!==MP_APPROVAL_STORAGE&&($memo['failures']??0)===$failures)$memo['approval'][$key]=$result;
    return $result;
}

/**
 * ONE review context for the assistant on the Automation Approvals page — same shape as
 * automation_approval_review_context() so the page's token/badge/history/decision UI works unchanged.
 * 'subject' is the non-secret material revision (provider/model/system_prompt/script_types — never a key
 * or endpoint); 'history' is the append-only assistant decision list, or null when storage is unavailable.
 * The notice uses its original hold wording. Only the Approvals card presents snapshot-specific facts.
 */
function ai_assistant_review_context(bool $forNotice = false, ?PDO $pdo = null): array
{
    $base     = ai_assistant_material();
    // Only a tenant connection has routing to compose; anything else keeps the base material as it is.
    $status   = array_key_exists('tenant_ai_effort', $base) ? ai_tenant_context() : null;
    $material = ai_assistant_role_material($base, $status);
    $fp       = ai_assistant_fingerprint($material);
    $dec      = automation_approval_decisions_for('assistant', MP_ASSISTANT_SUBJECT_ID, $pdo);
    $state    = ai_assistant_resolve_decisions($dec, $fp, $activation, $routing, $pdo);

    // What the overridden AI staff roles run. An administrator approving here approves these too (the
    // fingerprint binds the routing revision), so the card names each one. Never a key or a connection.
    $extra = []; $roles = [];
    $routed = is_array($status) && ($status['status'] ?? null) === 'active';
    if ($routed && !$forNotice) {
        try {
            if (($activation['source'] ?? null) === 'approval_carry' || ai_assistant_routing_table($pdo ?? db())) $extra['routing_snapshot_available'] = true;
        } catch (Throwable) { /* An unreadable schema cannot promise a snapshot on the card. */ }
    }
    if ($routed && !empty($status['role_overrides'])) {
        $roles = is_array($routing) && array_key_exists('roles', $routing) && ($routing['context']['revision'] ?? null) === $status['revision']
            ? $routing['roles'] : ai_assistant_role_models($status);
        if ($roles === null) $extra['roles_unavailable'] = true;
        else foreach ($roles as $role => $entry) {
            $extra['roles'][] = ['role' => $role, 'role_label' => ai_assistant_role_label($role),
                'provider' => $entry['provider'], 'provider_label' => ai_tenant_provider_label($entry['provider']),
                'model' => $entry['model'], 'model_label' => $entry['label'], 'auth' => $entry['auth'], 'reviewed' => $entry['reviewed']]
                + (isset($extra['routing_snapshot_available']) ? ['effort' => $entry['effort']] : []);
        }
    }
    // Why neither activation nor an earlier approval covers this configuration, when that is the case.
    $initial = $dec === [] && $state === MP_APPROVAL_UNREVIEWED;
    $holds = $routed && in_array($state, [MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE], true)
        ? ai_assistant_routing_holds($status, $roles, $initial) : [];
    $why = [];
    if (in_array('model', $holds, true)) $why[] = 'Your MSP’s AI connection uses a model that has not been reviewed for the Assistant.';
    if (in_array('role_model', $holds, true)) $why[] = 'An AI staff role uses a model that has not been reviewed for the Assistant.';
    if (in_array('roles_unavailable', $holds, true)) $why[] = 'The models used by AI staff roles could not be read, so they could not be checked.';
    if (in_array('subscription', $holds, true)) {
        // Name what is on the subscription: the connection itself (only ever held with no history), or a role.
        $subscription = isset($extra['routing_snapshot_available']) ? ' with a subscription, which needs an administrator’s approval.'
            : ' with a subscription, which is never approved automatically.';
        if ($initial && westy_tenant_ai_auth($status) !== 'api_key') $why[] = 'Your MSP’s AI connection reaches a model' . $subscription;
        $planRoles = [];
        foreach (is_array($roles) ? $roles : [] as $role => $entry) if (($entry['auth'] ?? null) !== 'api_key') $planRoles[] = ai_assistant_role_label($role);
        if ($planRoles) {
            $lastRole = array_pop($planRoles);
            $why[] = 'The ' . ($planRoles ? implode(', ', $planRoles) . ' and ' . $lastRole . ' roles reach their models' : $lastRole . ' role reaches its model')
                . $subscription;
        }
    }
    if ($why) $why[] = $holds === ['subscription'] || isset($extra['routing_snapshot_available']) ? 'An administrator must approve the Assistant on this configuration once.'
        : 'This configuration is not approved automatically, and an approval of any other configuration does not carry over to it. An administrator must approve the Assistant on this exact configuration.';
    if (!$forNotice && $state === MP_APPROVAL_STALE && !empty($routing['carry_holds'])) {
        $sentences = [
            'behavior' => "The Assistant's instructions or the kinds of script it may write changed since the approval.",
            'roles' => 'The set of AI staff roles with their own model has changed.',
            'model' => 'A changed model or effort setting is outside the reviewed catalog.',
            'route' => 'A model moved between an API key and a subscription.',
            'lab' => 'A subscription moved to a different model provider.',
            'roles_unavailable' => 'The model and effort for an overridden AI staff role could not be read.',
            'routing_changed' => 'The AI configuration changed while Milepost was checking the approval.',
            'decision_changed' => 'An administrator recorded a different decision while Milepost was checking the approval.',
        ];
        $why = [];
        foreach ($routing['carry_holds'] as $reason) $why[] = $sentences[$reason];
        $why[] = 'An administrator must review the current configuration.';
        $holds = array_values(array_unique(array_merge($holds, $routing['carry_holds'])));
    }
    if ($holds) $extra['review_holds'] = $holds;
    if (array_intersect(['model', 'role_model'], $holds)) $extra['model_review_required'] = true;
    $explanation = $activation ? 'Enabled by your MSP’s active AI connection. Your Westy restrictions and action approval requirements still apply.'
        : implode(' ', $why);
    if (($activation['source'] ?? null) === 'approval_carry') {
        $when = '';
        foreach ($dec as $row) {
            if ((int)$row['id'] === $activation['decision_id'] && preg_match('/\A(\d{4}-\d{2}-\d{2})\b/',
                (string)($row['decided_at'] ?? ''), $date)) $when = ' recorded on ' . $date[1];
        }
        $explanation = 'Carried from the administrator approval' . $when . '. Every changed model or effort is a reviewed choice on the same kind of connection.';
    }
    return ['ok' => ($fp !== ''), 'kind' => 'assistant', 'id' => MP_ASSISTANT_SUBJECT_ID,
            'subject' => $material, 'script' => null, 'fingerprint' => $fp,
            'subject_state' => $state, 'script_state' => '', 'effective_state' => $state, 'history' => $dec,
            'source' => $activation['source'] ?? 'approval_history', 'ai_revision' => $activation['revision'] ?? null,
            // Shown on the card. Empty when the card's own "approved / changed" line already says it all.
            'explanation' => $explanation]
        + $extra;
}

/** Display name of an AI staff role that can carry its own model. */
function ai_assistant_role_label(string $role): string
{
    return ['reviewer' => 'Reviewer', 'supervisor' => 'Supervisor', 'dispatcher' => 'Dispatcher', 'scribe' => 'Scribe',
        'patch_planner' => 'Update Planner'][$role] ?? $role;
}

/**
 * APPEND an assistant decision (approve/reject) TRANSACTIONALLY, mirroring automation_approval_record():
 * one transaction range-locks the assistant decision rows, computes the fingerprint from the CURRENT
 * material (config/code — there is no subject row to lock), refuses unless it equals the reviewed-revision
 * $expectedFp, inserts the append-only decision, reads it back and confirms every field, writes the
 * approved central routing from those same reads when snapshot storage is installed, recomputes the
 * fingerprint and confirms it is unchanged, confirms the insert is the newest decision for that
 * fingerprint, and commits only after all confirmation succeeds. Any failure rolls back with a generic safe
 * error. Approving never turns anything on — `ai.enabled` stays a separate operational switch, and the
 * endpoint re-checks approval on every request. On a pre-4A.8 ENUM the INSERT fails and this fails closed.
 */
function ai_assistant_record_decision(string $decision, string $note, ?int $uid, string $expectedFp = ''): array
{
    if (!in_array($decision, ['approved', 'rejected'], true))               return ['ok' => false, 'error' => 'Unknown decision.'];
    if ($decision === 'rejected' && trim($note) === '')                     return ['ok' => false, 'error' => 'A reason is required to reject.'];
    if (preg_match('/^[0-9a-f]{64}$/', $expectedFp) !== 1) {
        return ['ok' => false, 'error' => 'No reviewed revision was supplied, so no decision was recorded. Reload the Automation Approvals page and review the current revision before deciding.'];
    }

    $fail = ['ok' => false, 'error' => 'The decision could not be recorded (approval storage unavailable or the configuration changed).'];
    try { $pdo = db(); } catch (Throwable $e) { return $fail; }
    if ($pdo->inTransaction()) return $fail;
    try { $pdo->beginTransaction(); } catch (Throwable $e) { return $fail; }
    try {
        mp_lock_decisions($pdo, 'assistant', MP_ASSISTANT_SUBJECT_ID);   // gap-lock the range we insert into

        // One read of the routing gives the fingerprint and, for an approval, the role models it covers
        // (the same composition as ai_assistant_fingerprint($material, true)).
        $base   = ai_assistant_material();
        $status = array_key_exists('tenant_ai_effort', $base) ? ai_tenant_context() : null;
        $material = ai_assistant_role_material($base, $status);
        $fp = ai_assistant_fingerprint($material);
        if (!preg_match('/^[0-9a-f]{64}$/', $fp)) { $pdo->rollBack(); return ['ok' => false, 'error' => 'The Assistant could not be validated, so no decision was recorded.']; }
        if (!hash_equals($fp, $expectedFp)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'The Assistant configuration changed since you opened it for review. Reload the Automation Approvals page and review the current revision before deciding.'];
        }
        // An approval covers what every overridden AI staff role runs, so it is never recorded while one of
        // those models cannot be read: it could cover a model nobody was shown. A rejection is always allowed.
        $roles = $decision === 'approved' && ($status['status'] ?? null) === 'active' && !empty($status['role_overrides'])
            ? ai_assistant_role_models($status) : [];
        if ($roles === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'The models used by AI staff roles could not be read just now, so the Assistant was not approved. Reload the Automation Approvals page and try again.'];
        }
        $noteVal = mb_substr(trim($note), 0, 500);   // bounded operator note (never a secret)

        tenant_prepare($pdo, 'INSERT INTO automation_approval_decisions (tenant_id, subject_type, subject_id, fingerprint, decision, note, decided_by) VALUES (?,?,?,?,?,?,?)')
            ->execute([tenant_require(), 'assistant', MP_ASSISTANT_SUBJECT_ID, $fp, $decision, $noteVal, $uid]);
        $newId = (int)$pdo->lastInsertId();

        // Read the inserted row back and confirm every field.
        $rb = tenant_prepare($pdo, 'SELECT id, subject_type, subject_id, fingerprint, decision, decided_by FROM automation_approval_decisions WHERE id=? AND tenant_id=?');
        $rb->execute([$newId, tenant_require()]);
        $row = $rb->fetch();
        if (!$row || (int)$row['id'] !== $newId || (string)$row['subject_type'] !== 'assistant'
            || (int)$row['subject_id'] !== MP_ASSISTANT_SUBJECT_ID
            || !hash_equals($fp, (string)$row['fingerprint']) || (string)$row['decision'] !== $decision
            || (int)($row['decided_by'] ?? 0) !== (int)($uid ?? 0)) {
            $pdo->rollBack(); return ['ok' => false, 'error' => 'The decision could not be confirmed and was not recorded as applied.'];
        }
        if ($decision === 'approved' && array_key_exists('tenant_ai_effort', $material) && ai_assistant_routing_table($pdo)) {
            $snapshot = ai_assistant_routing_snapshot($material, $roles);
            if ($snapshot === null) throw new UnexpectedValueException('Invalid Assistant routing snapshot.');
            ai_assistant_routing_write($pdo, $newId, $snapshot);
        }
        // Recompute the fingerprint and confirm it is unchanged.
        if (!hash_equals($fp, ai_assistant_fingerprint(ai_assistant_material(), true))) { $pdo->rollBack(); return ['ok' => false, 'error' => 'The configuration changed while recording; no decision was applied.']; }

        // Confirm the inserted row is the NEWEST decision for this fingerprint.
        $bestId = -1;
        foreach (mp_lock_decisions($pdo, 'assistant', MP_ASSISTANT_SUBJECT_ID) as $d) {
            if (hash_equals($fp, (string)($d['fingerprint'] ?? '')) && (int)$d['id'] > $bestId) $bestId = (int)$d['id'];
        }
        if ($bestId !== $newId) { $pdo->rollBack(); return ['ok' => false, 'error' => 'A newer decision was recorded concurrently; please retry.']; }

        $decNow = mp_lock_decisions($pdo, 'assistant', MP_ASSISTANT_SUBJECT_ID);
        $state  = automation_approval_resolve($decNow, $fp);
        $pdo->commit();
        return ['ok' => true, 'error' => null, 'decision_id' => $newId, 'fingerprint' => $fp,
                'decision' => $decision, 'state' => $state, 'effective_state' => $state,
                'subject_state' => $state, 'script_state' => ''];
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) { /* connection lost */ }
        // Phase 7 / T-1: a tenancy refusal is NOT "approval storage unavailable". Reported as $fail it
        // sends the administrator to check MySQL and the provider config, while the real defect — a
        // caller with no tenant in scope — leaves no trace but tenancy.php's MP_TENANCY_REFUSED log
        // line. Re-thrown AFTER the rollback, so the transaction is still closed and the fault is loud.
        if ($e instanceof TenantScopeMissing || $e instanceof TenantNotScoped) throw $e;
        return $fail;
    }
}
