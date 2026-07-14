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
        'provider'          => 'anthropic',
        'api_key'           => '',
        'model'             => 'claude-opus-4-8',
        'effort'            => 'medium',
        'max_tokens'        => 8000,
        'timeout'           => 180,
        'rate_limit'        => 20,
        'rate_window_min'   => 60,
        'allow_stub'        => false,   // DEV/TEST ONLY — the stub provider is inert unless this is true
        'endpoint'          => 'https://api.anthropic.com/v1/messages',
        'anthropic_version' => '2023-06-01',
    ];
}

/**
 * Is a REAL, usable provider configured? Controls whether the UI shows the Assistant or the
 * "not set up" notice. The `stub` provider counts as enabled ONLY when `ai.allow_stub` is true, so a
 * production config that (mis)sets provider=stub without the flag falls through to "not configured".
 */
function ai_enabled(): bool
{
    $c = ai_config();
    if (empty($c['enabled'])) return false;
    if (($c['provider'] ?? '') === 'stub') return !empty($c['allow_stub']);   // dev/test only
    return trim((string)($c['api_key'] ?? '')) !== '';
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

    $r = ai_provider_complete(ai_system_prompt(), $user, ai_generate_schema());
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

    return ai_provider_complete(ai_system_prompt(), $user, ai_analyze_schema());
}

/* ── Provider dispatch ────────────────────────────────────────────────────────────────────────── */

/** Route to the configured provider. Returns ['ok'=>bool, 'data'=>array] | ['ok'=>false,'error','refusal'?]. */
function ai_provider_complete(string $system, string $user, array $schema): array
{
    $c = ai_config();
    $provider = (string)($c['provider'] ?? 'anthropic');

    if ($provider === 'stub') {
        // HARD GATE: the stub returns canned, non-real output for local/dev testing ONLY. Without the
        // explicit allow_stub flag it is inert — and callers surface this like "not configured", so
        // production can never show canned output.
        if (empty($c['allow_stub'])) {
            return ['ok' => false, 'error' => 'The stub AI provider is disabled (ai.allow_stub is not set).'];
        }
        return ai_stub_complete($schema);
    }
    if ($provider === 'anthropic') {
        return ai_anthropic_complete($system, $user, $schema, $c);
    }
    return ['ok' => false, 'error' => 'Unknown AI provider: ' . $provider];
}

/** Anthropic Claude via raw cURL. No temperature/top_p/top_k (they 400 on Opus 4.8). */
function ai_anthropic_complete(string $system, string $user, array $schema, array $c): array
{
    $key = trim((string)($c['api_key'] ?? ''));
    if ($key === '') return ['ok' => false, 'error' => 'AI is not configured (no API key).'];

    $effort = in_array($c['effort'] ?? 'medium', ['low', 'medium', 'high'], true) ? (string)$c['effort'] : 'medium';
    $body = [
        'model'      => (string)($c['model'] ?? 'claude-opus-4-8'),
        'max_tokens' => (int)($c['max_tokens'] ?? 8000),
        'system'     => $system,
        'thinking'   => ['type' => 'adaptive'],
        'output_config' => [
            'effort' => $effort,
            'format' => ['type' => 'json_schema', 'schema' => $schema],
        ],
        'messages'   => [['role' => 'user', 'content' => $user]],
    ];

    $ch = curl_init((string)($c['endpoint'] ?? 'https://api.anthropic.com/v1/messages'));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => (int)($c['timeout'] ?? 180),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $key,
            'anthropic-version: ' . (string)($c['anthropic_version'] ?? '2023-06-01'),
        ],
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_SLASHES),
    ]);
    $resp  = curl_exec($ch);
    $errno = curl_errno($ch);
    $cerr  = curl_error($ch);
    $http  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0) return ['ok' => false, 'error' => 'Could not reach the AI provider (' . $cerr . ').'];
    $j = json_decode((string)$resp, true);
    if (!is_array($j)) return ['ok' => false, 'error' => 'AI provider returned an unreadable response (HTTP ' . $http . ').'];
    if ($http !== 200 || ($j['type'] ?? '') === 'error') {
        return ['ok' => false, 'error' => 'AI provider error: ' . (string)($j['error']['message'] ?? ('HTTP ' . $http))];
    }
    if (($j['stop_reason'] ?? '') === 'refusal') {
        return ['ok' => false, 'refusal' => true, 'error' => 'The assistant declined this request.'];
    }
    if (($j['stop_reason'] ?? '') === 'max_tokens') {
        // Hit the output ceiling — the structured JSON is truncated. Say so specifically; don't fabricate.
        return ['ok' => false, 'error' => 'AI response was truncated. Raise max_tokens or narrow the request.'];
    }
    // The structured JSON lives in the first text block (thinking blocks come first — skip them).
    $text = '';
    foreach ((array)($j['content'] ?? []) as $blk) {
        if (($blk['type'] ?? '') === 'text') { $text = (string)($blk['text'] ?? ''); break; }
    }
    $data = json_decode($text, true);
    if (!is_array($data)) {
        // Structured output failed — do NOT fabricate; return a clear provider/config error.
        return ['ok' => false, 'error' => 'The AI response was not valid structured output. Try again, or check the model/config.'];
    }
    return ['ok' => true, 'data' => $data];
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
