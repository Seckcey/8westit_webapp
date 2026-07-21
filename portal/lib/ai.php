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
function ai_provider_catalog(): array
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
    $cat = ai_provider_catalog();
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
function ai_provider_ready(string $provider): bool
{
    return isset(ai_provider_catalog()[$provider]) && ai_provider_key($provider) !== '';
}

/**
 * Resolve + VALIDATE a request's provider/model/effort against the catalog, falling back to config
 * defaults. A request can never select an unknown provider, a model not in that provider's list, or an
 * effort the model doesn't accept — anything invalid falls back deterministically. PURE. Returns
 * ['provider'=>, 'model'=>, 'effort'=>] where effort '' means "send no effort parameter".
 */
function ai_resolve_selection(array $in): array
{
    $cfg = ai_config();
    $cat = ai_provider_catalog();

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
function ai_enabled(): bool
{
    $c = ai_config();
    if (empty($c['enabled'])) return false;
    if (($c['provider'] ?? '') === 'stub') return !empty($c['allow_stub']);   // dev/test only
    foreach (array_keys(ai_provider_catalog()) as $p) if (ai_provider_key($p) !== '') return true;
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
 * generate + analyze share one budget, counted from the existing audit_log. `rate_limit` <= 0 disables it.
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
          WHERE user_id = ? AND action IN ('ai_generate','ai_analyze') AND created_at >= ?"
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
 */
function ai_provider_complete(string $system, string $user, array $schema, ?array $sel = null): array
{
    $c = ai_config();

    // Dev/test stub short-circuit — honored by the CONFIG default provider only, never a request selection.
    if (($c['provider'] ?? '') === 'stub') {
        if (empty($c['allow_stub'])) {
            return ['ok' => false, 'error' => 'The stub AI provider is disabled (ai.allow_stub is not set).'];
        }
        return ai_stub_complete($schema);
    }

    $sel      = $sel ?: ai_resolve_selection([]);
    $provider = (string)$sel['provider'];
    if (!ai_provider_ready($provider)) {
        return ['ok' => false, 'error' => 'The selected AI provider (' . $provider . ') is not configured with an API key.'];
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
        return ['ok' => false, 'error' => 'AI provider error: ' . (string)($j['error']['message'] ?? ('HTTP ' . $http))];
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
    $key = ai_provider_key('anthropic');
    if ($key === '') return ['ok' => false, 'error' => 'Claude (Anthropic) is not configured (no API key).'];

    $body = ai_anthropic_body($system, $user, $schema, $sel, (int)($c['max_tokens'] ?? 8000));
    $res  = ai_http_post(ai_provider_endpoint('anthropic'), [
        'Content-Type: application/json',
        'x-api-key: ' . $key,
        'anthropic-version: ' . (string)($c['anthropic_version'] ?? '2023-06-01'),
    ], $body, (int)($c['timeout'] ?? 180));
    if (!empty($res['error'])) return ['ok' => false, 'error' => $res['error']];
    return ai_parse_anthropic($res['http'], json_decode((string)$res['body'], true));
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
    return ai_parse_openai($res['http'], json_decode((string)$res['body'], true));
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
