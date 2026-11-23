<?php
/**
 * Milepost — Phase 4A.4: Version-Bound Automation Approval Gate.
 *
 * A separate, EXPLICIT, VERSION-BOUND production-approval layer for autonomous automation. Approval is one
 * prerequisite among several (master switch, individual enablement, AI review); it never, on its own, turns
 * anything on, creates a job, runs a script, invokes AI, contacts an endpoint, or makes anything
 * production_ready.
 *
 * SAFETY MODEL (fail closed):
 *   - Approval is bound to the EXACT current material revision via a canonical, deterministic SHA-256
 *     fingerprint over an explicitly-ordered whitelist of material fields. Editing any material field
 *     changes the fingerprint, so a decision recorded for an older fingerprint can NEVER authorize the new
 *     revision. Approval never survives a changed script body — the script fingerprint binds a hash of the
 *     body, and the schedule/automation fingerprint binds the script fingerprint.
 *   - A current personal decision or the workspace policy for exact pinned built-ins can supply approval.
 *     A current rejection, missing decision storage, malformed material, a missing reference and pending
 *     AI review take precedence. A latest rejection or unknown decision in the item or its script history
 *     also withholds standing approval. Personal decision recording and saved-script runs use personal decisions.
 *   - The raw script body NEVER enters a fingerprint input verbatim, the decision record, an audit line, or
 *     a returned snapshot — only its normalized SHA-256.
 *
 * This library requires ONLY bootstrap.php (db/cfg/e). It deliberately does NOT require scripts.php or
 * automation.php: the hermetic containment tests copy those files WITHOUT this one, so they must never hard-
 * require it. The pure helpers take injected arrays and are exhaustively testable without a database; the DB
 * wrappers fetch subject/decision rows with self-contained generic queries and fail closed on any error.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

// Optional only for the isolated historical fixtures that copy this file without the Slice 1 module.
// In the complete portal, v2 policy material is attached before an automation fingerprint is computed.
$mpSelfHealingLib = __DIR__ . '/self_healing.php';
if (is_file($mpSelfHealingLib)) require_once $mpSelfHealingLib;
$mpScriptCatalogLib = __DIR__ . '/script_catalog.php';
if (is_file($mpScriptCatalogLib)) require_once $mpScriptCatalogLib;
if (is_file(__DIR__ . '/automation_standing.php')) require_once __DIR__ . '/automation_standing.php';

/** A legacy row has no extra contract. A declared v2 row must still equal its exact catalogue profile. */
function automation_approval_v2_contract_valid(string $kind, array $subject, array $script): bool
{
    if ($kind !== 'automation' || !array_key_exists('v2_policy', $subject) || $subject['v2_policy'] === null) {
        return true;
    }
    if (!function_exists('mp_catalog_self_heal_contract')) return false;
    $contract = mp_catalog_self_heal_contract($subject, $script);
    return !empty($contract['ok']) && (string)($contract['mode'] ?? '') === 'v2';
}

/* ── Fixed, safe approval-state model. Only APPROVED satisfies the production-approval prerequisite. ─── */
const MP_APPROVAL_APPROVED          = 'approved';
const MP_APPROVAL_REJECTED          = 'rejected';
const MP_APPROVAL_UNREVIEWED        = 'unreviewed';
const MP_APPROVAL_STALE             = 'stale';
const MP_APPROVAL_MISSING_REFERENCE = 'missing_reference';
const MP_APPROVAL_AI_REVIEW         = 'ai_review_required';
const MP_APPROVAL_STORAGE           = 'storage_unavailable';
const MP_APPROVAL_MALFORMED         = 'malformed';

/** The complete, fixed set of approval states. */
function automation_approval_states(): array
{
    return [
        MP_APPROVAL_APPROVED, MP_APPROVAL_REJECTED, MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE,
        MP_APPROVAL_MISSING_REFERENCE, MP_APPROVAL_AI_REVIEW, MP_APPROVAL_STORAGE, MP_APPROVAL_MALFORMED,
    ];
}

/* ── Canonical fingerprints (PURE, deterministic across PHP processes). ────────────────────────────── */

/**
 * Hash an EXPLICITLY ORDERED list of [key, scalar] pairs to a lowercase SHA-256. Determinism is guaranteed
 * by: the fixed order built by the caller (never the input array's insertion order), explicit scalar casts
 * (no locale/number formatting), and JSON encoding that escapes newlines/unicode so no CRLF/LF or encoding
 * difference can perturb the structure. Returns '' if the structure cannot be encoded (→ treated as
 * malformed / fail-closed by the state layer). Never emits a raw script body — callers pass a body HASH.
 */
function mp_approval_canon(array $orderedPairs): string
{
    $out = [];
    foreach ($orderedPairs as $pair) {
        $k = (string)$pair[0];
        $v = $pair[1];
        if (is_bool($v))       $v = $v ? '1' : '0';
        elseif ($v === null)   $v = "\x00null";        // unambiguous, stable null marker
        elseif (is_int($v))    $v = (string)$v;
        else                   $v = (string)$v;
        $out[] = [$k, $v];
    }
    $json = json_encode($out, JSON_UNESCAPED_SLASHES);
    if ($json === false) return '';
    return hash('sha256', $json);
}

/** SHA-256 of a script body with line endings normalized to LF, so a pure CRLF/LF re-encoding is not material. */
function mp_approval_body_hash(string $body): string
{
    return hash('sha256', str_replace(["\r\n", "\r"], "\n", $body));
}

/**
 * Script fingerprint — binds identity, version, language, platform, risk, AI/review provenance, and a HASH
 * of the exact body. Returns '' (→ malformed) when the row lacks an id or a body key.
 */
function automation_approval_script_fingerprint(array $s): string
{
    if ((int)($s['id'] ?? 0) <= 0)   return '';
    if (!array_key_exists('body', $s)) return '';
    $pairs = [
        ['t', 'script'],
        ['id', (int)$s['id']],
        ['version', (int)($s['version'] ?? 0)],
        ['language', (string)($s['language'] ?? '')],
        ['platform', (string)($s['platform'] ?? ($s['language'] ?? ''))],
        ['risk_level', (!isset($s['risk_level']) || $s['risk_level'] === null) ? '' : (string)$s['risk_level']],
        ['generated_by_ai', !empty($s['generated_by_ai']) ? 1 : 0],
        ['review_required', !empty($s['review_required']) ? 1 : 0],
        ['ai_review_status', (string)($s['ai_review_status'] ?? 'none')],
        ['body_sha256', mp_approval_body_hash((string)$s['body'])],
    ];

    // Preserve every historical fingerprint byte-for-byte while provenance is absent. Once an explicit
    // catalog import/adoption stamps provenance, bind the stable source identity and revision. A partial,
    // malformed, or global provenance claim fails closed; the operational import timestamp is validated but
    // deliberately not fingerprinted. Community copies use a separate contract and bind both sides of the
    // publication relationship so neither a different importer nor a different publisher/publication can
    // inherit an approval.
    $catalogKey = $s['catalog_key'] ?? null;
    $catalogRevision = $s['catalog_revision'] ?? null;
    $catalogImportedAt = $s['catalog_imported_at'] ?? null;
    $communityPublicationId = $s['community_publication_id'] ?? null;
    $communityPublisherTenantId = $s['community_publisher_tenant_id'] ?? null;
    $hasAny = $catalogKey !== null || $catalogRevision !== null || $catalogImportedAt !== null;
    $hasAnyCommunity = $communityPublicationId !== null || $communityPublisherTenantId !== null;

    if ($hasAnyCommunity) {
        $positiveDecimal = static function ($value, string $maximum): ?string {
            if (!is_int($value) && !is_string($value)) return null;
            if (is_int($value) && $value <= 0) return null;
            $raw = is_int($value) ? (string)$value : $value;
            if (preg_match('/^[1-9][0-9]*$/D', $raw) !== 1) return null;
            if (strlen($raw) > strlen($maximum)
                || (strlen($raw) === strlen($maximum) && strcmp($raw, $maximum) > 0)) return null;
            return $raw;
        };
        $tenantId = $positiveDecimal($s['tenant_id'] ?? null, '4294967295');
        $publisherTenantId = $positiveDecimal($communityPublisherTenantId, '4294967295');
        $publicationId = $positiveDecimal($communityPublicationId, '18446744073709551615');
        if ($tenantId === null || $publisherTenantId === null || $publicationId === null
            || $tenantId === $publisherTenantId
            || !is_string($catalogKey)
            || preg_match('/^community_[0-9a-f]{32}$/D', $catalogKey) !== 1
            || !is_string($catalogRevision) || preg_match('/^[0-9a-f]{64}$/D', $catalogRevision) !== 1
            || !function_exists('mp_catalog_imported_at_valid')
            || !mp_catalog_imported_at_valid($catalogImportedAt)) return '';
        $pairs[] = ['community_contract', 'v1'];
        $pairs[] = ['tenant_id', $tenantId];
        $pairs[] = ['community_publisher_tenant_id', $publisherTenantId];
        $pairs[] = ['community_publication_id', $publicationId];
        $pairs[] = ['catalog_key', $catalogKey];
        $pairs[] = ['catalog_revision', $catalogRevision];
        return mp_approval_canon($pairs);
    }

    // The community_ namespace can only be claimed by the complete community contract above.
    if (is_string($catalogKey) && strncmp($catalogKey, 'community_', 10) === 0) return '';
    if ($hasAny) {
        if (!is_string($catalogKey) || preg_match('/^[a-z0-9_]{3,64}$/D', $catalogKey) !== 1
            || !is_string($catalogRevision) || preg_match('/^[0-9a-f]{64}$/D', $catalogRevision) !== 1
            || !function_exists('mp_catalog_imported_at_valid')
            || !mp_catalog_imported_at_valid($catalogImportedAt)
            || (int)($s['tenant_id'] ?? 0) <= 0) return '';
        $pairs[] = ['catalog_contract', 'v1'];
        $pairs[] = ['tenant_id', (int)$s['tenant_id']];
        $pairs[] = ['catalog_key', $catalogKey];
        $pairs[] = ['catalog_revision', $catalogRevision];
    }
    return mp_approval_canon($pairs);
}

/** Schedule fingerprint — binds the schedule's material fields AND the exact current script fingerprint. */
function automation_approval_schedule_fingerprint(array $sc, string $scriptFp): string
{
    if ((int)($sc['id'] ?? 0) <= 0) return '';
    if ($scriptFp === '')           return '';
    return mp_approval_canon([
        ['t', 'schedule'],
        ['id', (int)$sc['id']],
        ['script_id', (int)($sc['script_id'] ?? 0)],
        ['script_fp', $scriptFp],
        ['name', (string)($sc['name'] ?? '')],
        ['scope_type', (string)($sc['scope_type'] ?? '')],
        ['scope_id', (!isset($sc['scope_id']) || $sc['scope_id'] === null) ? '' : (string)(int)$sc['scope_id']],
        ['recurrence', (string)($sc['recurrence'] ?? '')],
        ['interval_min', (!isset($sc['interval_min']) || $sc['interval_min'] === null) ? '' : (string)(int)$sc['interval_min']],
        ['at_time', (!isset($sc['at_time']) || $sc['at_time'] === null) ? '' : (string)$sc['at_time']],
        ['dow', (!isset($sc['dow']) || $sc['dow'] === null) ? '' : (string)(int)$sc['dow']],
    ]);
}

/** Automation fingerprint — binds the automation's material fields AND the exact current script fingerprint. */
function automation_approval_automation_fingerprint(array $au, string $scriptFp): string
{
    if ((int)($au['id'] ?? 0) <= 0) return '';
    if ($scriptFp === '')           return '';
    $pairs = [
        ['t', 'automation'],
        ['id', (int)$au['id']],
        ['script_id', (int)($au['script_id'] ?? 0)],
        ['script_fp', $scriptFp],
        ['name', (string)($au['name'] ?? '')],
        ['match_rule', (string)($au['match_rule'] ?? '')],
        ['match_severity', (string)($au['match_severity'] ?? '')],
        ['scope_type', (string)($au['scope_type'] ?? '')],
        ['scope_id', (!isset($au['scope_id']) || $au['scope_id'] === null) ? '' : (string)(int)$au['scope_id']],
        ['cooldown_min', (string)(int)($au['cooldown_min'] ?? 0)],
        ['max_per_day', (string)(int)($au['max_per_day'] ?? 0)],
    ];

    // Preserve every historical legacy fingerprint byte-for-byte. Only a row that actually carries a
    // v2 policy gains this explicitly ordered material, so changing a trigger, verifier deadline, circuit,
    // endpoint freshness budget, or tenant ceiling invalidates its approval.
    $policy = $au['v2_policy'] ?? null;
    if ($policy !== null) {
        if (!is_array($policy) || !function_exists('self_healing_v2_policy_validate')) return '';
        $valid = self_healing_v2_policy_validate($policy, (int)$au['id']);
        if (empty($valid['ok']) || !is_array($valid['policy'] ?? null)) return '';
        $p = $valid['policy'];
        $pairs[] = ['mode', 'self_healing_v2'];
        $pairs[] = ['v2_match_rule_key', (string)$p['match_rule_key']];
        $pairs[] = ['v2_match_metric_key', (string)$p['match_metric_key']];
        $pairs[] = ['v2_match_instance', (string)$p['match_instance']];
        $pairs[] = ['v2_verification_timeout_min', (int)$p['verification_timeout_min']];
        $pairs[] = ['v2_circuit_failure_limit', (int)$p['circuit_failure_limit']];
        $pairs[] = ['v2_circuit_window_min', (int)$p['circuit_window_min']];
        $pairs[] = ['v2_tenant_hourly_cap', (int)$p['tenant_hourly_cap']];
        $pairs[] = ['v2_eligible_seen_within_min', (int)$p['eligible_seen_within_min']];
    }
    return mp_approval_canon($pairs);
}

/* ── Decision resolution + state (PURE, injected). ────────────────────────────────────────────────── */

/**
 * Resolve the newest decision for the EXACT current fingerprint. $decisions is the subject's full decision
 * list (each an array with id/fingerprint/decision); null means storage is unavailable. Returns one of
 * approved | rejected | unreviewed | stale | malformed | storage_unavailable. An unknown decision value on
 * the newest matching row fails closed as malformed.
 */
function automation_approval_resolve(?array $decisions, string $currentFp): string
{
    if ($decisions === null) return MP_APPROVAL_STORAGE;
    if ($currentFp === '')   return MP_APPROVAL_MALFORMED;
    if (count($decisions) === 0) return MP_APPROVAL_UNREVIEWED;

    $bestId = -1;
    $bestDecision = null;
    foreach ($decisions as $d) {
        if (!is_array($d)) return MP_APPROVAL_MALFORMED;
        $fp = (string)($d['fingerprint'] ?? '');
        if ($fp === '' || !hash_equals($currentFp, $fp)) continue;
        $id = (int)($d['id'] ?? 0);
        if ($id > $bestId) { $bestId = $id; $bestDecision = (string)($d['decision'] ?? ''); }
    }
    if ($bestId < 0) return MP_APPROVAL_STALE;              // decisions exist, but none for the current revision
    if ($bestDecision === 'approved') return MP_APPROVAL_APPROVED;
    if ($bestDecision === 'rejected') return MP_APPROVAL_REJECTED;
    return MP_APPROVAL_MALFORMED;                           // unknown decision value → fail closed
}

/** PURE: an AI-generated script that requires AI review and is NOT yet AI-approved (fails closed). */
function automation_approval_ai_blocked(array $s): bool
{
    return !empty($s['generated_by_ai'])
        && !empty($s['review_required'])
        && (string)($s['ai_review_status'] ?? 'none') !== 'approved';
}

/**
 * PURE script approval STATE. Priority (most specific / most blocking first): missing reference → malformed
 * fingerprint → storage unavailable → an explicit current-fingerprint 'rejected' → an AI script still
 * awaiting AI review (ai_review_required, which can never be 'approved') → otherwise the decision state
 * (approved | unreviewed | stale). Only MP_APPROVAL_APPROVED permits use.
 */
function automation_approval_script_state(?array $script, ?array $decisions, ?array $standing = null, ?string &$source = null,
    ?bool &$blockedByRejection = null): string
{
    $source = null;
    $blockedByRejection = false;
    if ($script === null) return MP_APPROVAL_MISSING_REFERENCE;
    $fp = automation_approval_script_fingerprint($script);
    if ($fp === '')        return MP_APPROVAL_MALFORMED;
    if ($decisions === null) return MP_APPROVAL_STORAGE;

    $state = automation_approval_resolve($decisions, $fp);
    if ($state === MP_APPROVAL_MALFORMED) return MP_APPROVAL_MALFORMED;
    if ($state === MP_APPROVAL_REJECTED)  return MP_APPROVAL_REJECTED;
    if (automation_approval_ai_blocked($script)) return MP_APPROVAL_AI_REVIEW;
    $source = $state === MP_APPROVAL_APPROVED ? 'person' : null;
    if ($standing !== null && function_exists('automation_standing_approval_source')) {
        $source = automation_standing_approval_source($state, 'script', null, $script, $standing, $decisions, null, $blockedByRejection);
    }
    return $source === 'standing' ? MP_APPROVAL_APPROVED : $state;
}

/**
 * PURE schedule/automation approval STATE — the SUBJECT'S OWN decision state (the referenced-script state is
 * checked separately by the gate). Standing approval for a fix requires both decision histories.
 * Missing subject or missing referenced script → missing_reference.
 */
function automation_approval_subject_state(string $kind, ?array $subject, ?array $script, ?array $subjectDecisions,
    ?array $standing = null, ?string &$source = null, ?array $scriptDecisions = null, ?bool &$blockedByRejection = null): string
{
    $source = null;
    $blockedByRejection = false;
    if ($subject === null) return MP_APPROVAL_MISSING_REFERENCE;
    if ($script === null)  return MP_APPROVAL_MISSING_REFERENCE;
    if (!automation_approval_v2_contract_valid($kind, $subject, $script)) return MP_APPROVAL_MALFORMED;
    $scriptFp = automation_approval_script_fingerprint($script);
    if ($scriptFp === '') return MP_APPROVAL_MALFORMED;
    $subjFp = $kind === 'schedule'
        ? automation_approval_schedule_fingerprint($subject, $scriptFp)
        : automation_approval_automation_fingerprint($subject, $scriptFp);
    if ($subjFp === '') return MP_APPROVAL_MALFORMED;
    if ($subjectDecisions === null) return MP_APPROVAL_STORAGE;

    $state = automation_approval_resolve($subjectDecisions, $subjFp);
    if ($state === MP_APPROVAL_MALFORMED) return MP_APPROVAL_MALFORMED;
    $source = $state === MP_APPROVAL_APPROVED ? 'person' : null;
    if ($standing !== null && function_exists('automation_standing_approval_source')) {
        $source = automation_standing_approval_source($state, $kind, $subject, $script, $standing, $subjectDecisions, $scriptDecisions, $blockedByRejection);
    }
    return $source === 'standing' ? MP_APPROVAL_APPROVED : $state;
}

/** Resolve both sides once from the same rows. Only an actual policy contribution adds attribution. */
function automation_approval_material_states(string $kind, ?array $subject, ?array $script, ?array $subjectDecisions,
    ?array $scriptDecisions, ?array $standing): array
{
    $scriptState = automation_approval_script_state($script, $scriptDecisions, $standing, $scriptSource, $scriptRejection);
    $subjectRejection = false;
    if ($kind === 'script') {
        $subjectState = $scriptState;
        $subjectSource = $scriptSource;
    } else {
        $subjectState = automation_approval_subject_state($kind, $subject, $script, $subjectDecisions, $standing, $subjectSource,
            $scriptDecisions, $subjectRejection);
    }
    $states = ['subject_state' => $subjectState, 'script_state' => $scriptState];
    if (($scriptRejection || $subjectRejection) && !array_diff([$subjectState, $scriptState],
            [MP_APPROVAL_UNREVIEWED, MP_APPROVAL_STALE, MP_APPROVAL_APPROVED])) {
        $states['rejection_note'] = 'A person rejected an earlier version, so the built-in scripts policy does not apply. Approve the current version to use it.';
    }
    if ($subjectSource === 'standing' || $scriptSource === 'standing') {
        $states['standing_approval'] = ['kind' => $kind, 'subject_id' => (int)($subject['id'] ?? 0),
            'script_id' => (int)$script['id'], 'item' => $subjectSource, 'script' => $scriptSource,
            'revision' => (int)$standing['revision']];
    }
    return $states;
}

/** The non-locking policy snapshot for displays. Historical installations may lack policy storage. */
function automation_approval_display_policy(): ?array
{
    if (!function_exists('automation_standing_read')) return null;
    try { return automation_standing_read(db()); }
    catch (TenantScopeMissing|TenantNotScoped $error) { throw $error; }
    catch (Throwable $error) { return null; }
}

/* ── Enable/dispatch gate + safe messaging (PURE). ─────────────────────────────────────────────────── */

/** PURE: map a state to a safe aggregate reason bucket for cron output and refusal messaging. */
function automation_approval_reason_bucket(string $state): string
{
    switch ($state) {
        case MP_APPROVAL_APPROVED:          return 'approved';
        case MP_APPROVAL_STORAGE:           return 'storage_unavailable';
        case MP_APPROVAL_MISSING_REFERENCE: return 'missing_reference';
        case MP_APPROVAL_STALE:             return 'stale';
        case MP_APPROVAL_MALFORMED:         return 'malformed';
        default:                            return 'approval_blocked';  // rejected | unreviewed | ai_review_required | unknown
    }
}

/** PURE safe operator refusal message for a reason bucket — never a fingerprint, body, config, or DB detail. */
function automation_approval_refusal(string $bucket): string
{
    switch ($bucket) {
        case 'stale':
            return 'This was changed after it was approved, so its approval expired for safety. Open the Approvals page (top menu), approve the current version, then turn it on.';
        case 'missing_reference':
            return 'This item or its referenced script is missing, so it cannot be turned on.';
        case 'storage_unavailable':
            return 'Approval status is currently unavailable, so turning this on is refused. Try again once approval storage is reachable.';
        case 'malformed':
            return 'This item could not be validated for approval, so turning it on is refused.';
        default: // approval_blocked
            return 'This needs approval before it can run. Open the Approvals page (top menu) and click Approve, then turn it on.';
    }
}

/**
 * PURE enable/dispatch gate. Permitted ONLY when BOTH the subject and its referenced script are 'approved';
 * everything else fails closed. The master switch is enforced SEPARATELY by the caller (mp_toggle_decision
 * for the toggle, the top-of-cron master gate for dispatch), so this governs the version-bound approval
 * prerequisites only. Returns ['ok'=>bool,'reason'=>bucket,'error'=>?string].
 */
function automation_approval_gate(string $subjectState, string $scriptState): array
{
    if ($subjectState === MP_APPROVAL_APPROVED && $scriptState === MP_APPROVAL_APPROVED) {
        return ['ok' => true, 'reason' => 'approved', 'error' => null];
    }
    $blocking = $subjectState !== MP_APPROVAL_APPROVED ? $subjectState : $scriptState;
    $bucket   = automation_approval_reason_bucket($blocking);
    return ['ok' => false, 'reason' => $bucket, 'error' => automation_approval_refusal($bucket)];
}

/**
 * PURE: the EFFECTIVE approval prerequisite of a schedule/automation, combining its OWN state with its
 * referenced-script state. It is 'approved' ONLY when BOTH are approved; otherwise it surfaces the blocking
 * state (the subject's if the subject is not approved, else the script's). The UI uses this so an "Approved"
 * badge can never appear while the referenced script is rejected/unreviewed/stale/AI-blocked/missing/etc.
 */
function automation_approval_effective_state(string $subjectState, string $scriptState): string
{
    if ($subjectState === MP_APPROVAL_APPROVED && $scriptState === MP_APPROVAL_APPROVED) return MP_APPROVAL_APPROVED;
    return $subjectState !== MP_APPROVAL_APPROVED ? $subjectState : $scriptState;
}

/** PURE: a short, safe human label for a state (badges/history) — no sensitive content. */
function automation_approval_label(string $state, ?string $source = null): string
{
    if ($state === MP_APPROVAL_APPROVED && $source === 'standing') return 'Approved by the built-in scripts policy';
    switch ($state) {
        case MP_APPROVAL_APPROVED:          return 'Approved';
        case MP_APPROVAL_REJECTED:          return 'Rejected';
        case MP_APPROVAL_UNREVIEWED:        return 'Not reviewed';
        case MP_APPROVAL_STALE:             return 'Changed since approval';
        case MP_APPROVAL_MISSING_REFERENCE: return 'Reference missing';
        case MP_APPROVAL_AI_REVIEW:         return 'AI review required';
        case MP_APPROVAL_STORAGE:           return 'Approval status unavailable';
        case MP_APPROVAL_MALFORMED:         return 'Cannot be validated';
        default:                            return 'Unknown';
    }
}

/* ── Approval-vs-activation separation + truthful success copy (PURE). ─────────────────────────────── */

/**
 * PURE activation-safety guard for a decision. An approval must NEVER itself be the step that completes the
 * prerequisites for an already-live item; recording it is one prerequisite, never the activation. Returns a
 * SAFE refusal message when an APPROVAL must be refused, or null when the decision may proceed.
 *
 *   - REJECTION ($decision !== 'approved') is ALWAYS permitted — it safely blocks execution, so it is allowed
 *     even while the subject is On.
 *   - Approving a schedule/automation is refused while the subject row is On ($subjectEnabled === 1): turn it
 *     Off, review it, approve it, then use the separate Turn on action.
 *   - Approving a SCRIPT is refused while any enabled schedule/automation still references it
 *     ($enabledReferencingCount > 0): those referencing items must be turned Off first.
 *
 * The caller evaluates this from LOCKED rows (the subject's is_enabled, a COUNT of enabled referencing rows),
 * so a concurrent ON toggle — which needs the same locked script row through automation_approval_guarded —
 * either waits for this transaction and then performs its own fully-revalidated activation, or fails closed.
 */
function mp_approval_activation_guard(string $kind, string $decision, int $subjectEnabled, int $enabledReferencingCount): ?string
{
    if ($decision !== 'approved') return null;   // rejection safely blocks execution — always allowed
    if ($kind === 'script') {
        if ($enabledReferencingCount > 0) {
            return 'This script is referenced by a schedule or alert-triggered fix that is currently On. Turn those Off first, then approve this script — approving must not be the step that lets a live item run.';
        }
        return null;
    }
    // schedule | automation
    if ($subjectEnabled === 1) {
        return 'This item is currently On. Turn it Off, review it, approve it, then use the separate Turn on action — approving must not itself make a live item executable.';
    }
    return null;
}

/**
 * PURE: a safe human phrase for the EFFECTIVE state shown in a success flash. It is the state's own label,
 * plus — for a schedule/automation whose OWN decision is approved but whose referenced script is not — an
 * explicit ", because the referenced script is not approved" so the copy never implies the item can run.
 */
function mp_approval_effective_label(string $effectiveState, bool $referencedScriptBlocks): string
{
    $label = automation_approval_label($effectiveState);
    if ($referencedScriptBlocks && $effectiveState !== MP_APPROVAL_APPROVED) {
        $label .= ', because the referenced script is not approved';
    }
    return $label;
}

/**
 * PURE truthful success copy for a committed decision. It states the recorded decision, the ACTUAL effective
 * state, and — always — that nothing was turned on. It never claims the item is runnable, enabled, activated,
 * safe, healthy, or production-ready.
 */
function mp_approval_success_flash(string $decision, string $effectiveLabel): string
{
    return 'Decision recorded: ' . $decision . '. Effective state: ' . $effectiveLabel . '. Nothing was turned on.';
}

/* ── DB-backed wrappers (self-contained; fail closed on any error). ────────────────────────────────── */

/**
 * The subject's full append-only decision history, newest first, or null when approval storage is
 * unavailable (the table is absent — migration not applied — or the query fails). Exposes only
 * id/fingerprint/decision/note/decided_by/decided_at; never a script body. Phase 4A.8 adds the 'assistant'
 * subject kind (the singleton AI Automation Assistant, fixed sentinel id 1): on a pre-4A.8 ENUM a
 * WHERE subject_type='assistant' query simply matches nothing (unreviewed → fail closed), and recording
 * fails closed on the INSERT.
 */
function automation_approval_decisions_for(string $subjectType, int $subjectId, ?PDO $pdo = null, ?int $tenantId = null): ?array
{
    if (!in_array($subjectType, ['script', 'schedule', 'automation', 'assistant'], true) || $subjectId <= 0) return null;
    try {
        $tenantId ??= tenant_require();
        $st = tenant_prepare($pdo ?? db(),
            'SELECT id, fingerprint, decision, note, decided_by, decided_at
               FROM automation_approval_decisions
              WHERE subject_type=? AND subject_id=? AND tenant_id=? ORDER BY id DESC', $tenantId
        );
        $st->execute([$subjectType, $subjectId, $tenantId]);
        return $st->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;   // a seam refusal is a mis-scoped caller, never "storage unavailable"
    } catch (Throwable $e) {
        return null;   // fail closed — never a driver message
    }
}

/** Read the currently approved tenant catalog entry on the caller's connection. */
function automation_approved_catalog_script(PDO $pdo, int $tenantId, string $key): ?array
{
    $script = tenant_query($pdo, 'SELECT * FROM scripts WHERE tenant_id=? AND catalog_key=?',
        [$tenantId, $key], $tenantId)->fetch(PDO::FETCH_ASSOC);
    if (!$script || $script['catalog_key'] !== $key) return null;
    $history = automation_approval_decisions_for('script', (int)$script['id'], $pdo, $tenantId);
    $standing = automation_standing_read($pdo, false, $tenantId);
    return automation_approval_script_state($script, $history, $standing) === MP_APPROVAL_APPROVED ? $script : null;
}

/** Non-locking material for the standing-policy preview and its transactional recheck, ordered by subject ID.
 * Missing or foreign scripts cannot gain standing approval. Query failures propagate to the caller.
 */
function automation_approval_standing_material(PDO $pdo, string $kind): Generator
{
    $tenantId = tenant_require();
    $subjects = match ($kind) {
        'automation' => tenant_query($pdo, 'SELECT a.*, p.automation_id, p.match_rule_key, p.match_metric_key, p.match_instance,
            p.verification_timeout_min, p.circuit_failure_limit, p.circuit_window_min, p.tenant_hourly_cap, p.eligible_seen_within_min
            FROM automations a LEFT JOIN automation_v2_policies p ON p.automation_id=a.id
            WHERE a.tenant_id=? AND a.is_enabled<>0 ORDER BY a.id', [$tenantId]),
        'schedule' => tenant_query($pdo, 'SELECT * FROM script_schedules
            WHERE tenant_id=? AND is_enabled<>0 ORDER BY id', [$tenantId]),
    };
    // Fetch shared bodies once per batch, and only the decision fields the gate consumes.
    foreach (array_chunk($subjects->fetchAll(PDO::FETCH_ASSOC), 200) as $batch) {
        $subjectIds = array_column($batch, 'id');
        $scriptIds = array_values(array_unique(array_column($batch, 'script_id')));
        $subjectMarks = implode(',', array_fill(0, count($subjectIds), '?'));
        $scriptMarks = implode(',', array_fill(0, count($scriptIds), '?'));
        $scripts = tenant_query($pdo, "SELECT * FROM scripts WHERE tenant_id=? AND id IN ($scriptMarks)",
            [$tenantId, ...$scriptIds])->fetchAll(PDO::FETCH_ASSOC);
        $scripts = array_column($scripts, null, 'id');
        $history = tenant_query($pdo, "SELECT id, subject_type, subject_id, fingerprint, decision
            FROM automation_approval_decisions WHERE tenant_id=? AND
            ((subject_type=? AND subject_id IN ($subjectMarks)) OR (subject_type='script' AND subject_id IN ($scriptMarks)))",
            [$tenantId, $kind, ...$subjectIds, ...$scriptIds]);
        $decisions = [];
        foreach ($history as $row) $decisions[$row['subject_type']][$row['subject_id']][] = $row;

        foreach ($batch as $subject) {
            $id = (int)$subject['id'];
            $script = $scripts[$subject['script_id']] ?? null;
            if ($script === null) continue;
            if ($kind === 'automation' && $subject['automation_id'] !== null) {
                $validated = self_healing_v2_policy_validate($subject, $id);
                if (!$validated['ok']) continue;
                $subject['v2_policy'] = $validated['policy'];
            }
            yield [$subject, $script, $decisions[$kind][$id] ?? [], $decisions['script'][$script['id']] ?? []];
        }
    }
}

/** Fetch one subject row (script/schedule/automation) by id, or null. Self-contained (no scripts.php). */
function automation_approval_fetch_subject(string $kind, int $id): ?array
{
    if ($id <= 0) return null;
    try {
        $pdo = db();
        // Three literal statements, not "FROM $table": an interpolated table name is invisible to
        // BOTH tenancy scanners (the runtime verifier and the repo guard read the literal text
        // `$table`, which matches no scoped name) — this was a scoped read that slipped every
        // guard. Scripts read with the catalogue form: a built-in (NULL-tenant) script must stay
        // approvable by the tenant whose schedule runs it.
        $st = match ($kind) {
            'script'     => tenant_prepare($pdo, 'SELECT * FROM scripts WHERE id=? AND (tenant_id IS NULL OR tenant_id=?)'),
            'schedule'   => tenant_prepare($pdo, 'SELECT * FROM script_schedules WHERE id=? AND tenant_id=?'),
            'automation' => tenant_prepare($pdo, 'SELECT * FROM automations WHERE id=? AND tenant_id=?'),
            default      => null,
        };
        if ($st === null) return null;
        $st->execute([$id, tenant_require()]);
        $row = $st->fetch() ?: null;
        if ($kind === 'automation' && is_array($row) && function_exists('self_healing_v2_policy_attach')) {
            $row = self_healing_v2_policy_attach($pdo, $row);
        }
        return $row;
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;   // a seam refusal is a mis-scoped caller, never "subject not found"
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Current approval STATE + canonical fingerprint of a subject. For a schedule/automation this reports the
 * SUBJECT'S OWN state (the referenced-script state is applied by the enable/dispatch gate). Fail closed.
 * Returns ['state'=>string, 'fingerprint'=>string, 'script_state'=>string] (script_state is '' for a script).
 */
function automation_approval_state(string $kind, int $id, bool $includeStanding = true): array
{
    $standing = $includeStanding ? automation_approval_display_policy() : null;
    if ($kind === 'script') {
        $script    = automation_approval_fetch_subject('script', $id);
        $decisions = $script === null ? null : automation_approval_decisions_for('script', $id);
        $fp        = $script === null ? '' : automation_approval_script_fingerprint($script);
        $states = automation_approval_material_states($kind, $script, $script, $decisions, $decisions, $standing);
        return (isset($states['rejection_note']) ? ['policy_note' => $states['rejection_note']] : [])
            + ['state' => $states['subject_state'], 'fingerprint' => $fp, 'script_state' => '']
            + array_intersect_key($states, ['standing_approval' => true]);
    }
    $subject  = automation_approval_fetch_subject($kind, $id);
    $scriptId = $subject !== null ? (int)($subject['script_id'] ?? 0) : 0;
    $script   = $scriptId > 0 ? automation_approval_fetch_subject('script', $scriptId) : null;
    $subjDec  = $subject === null ? null : automation_approval_decisions_for($kind, $id);
    $scrDec   = $script === null ? null : automation_approval_decisions_for('script', $scriptId);

    $fp = '';
    if ($subject !== null && $script !== null && automation_approval_v2_contract_valid($kind, $subject, $script)) {
        $sfp = automation_approval_script_fingerprint($script);
        $fp  = $kind === 'schedule'
            ? automation_approval_schedule_fingerprint($subject, $sfp)
            : automation_approval_automation_fingerprint($subject, $sfp);
    }
    $states = automation_approval_material_states($kind, $subject, $script, $subjDec, $scrDec, $standing);
    $note = $states['rejection_note'] ?? ($standing === null ? null
        : automation_standing_blocked_note($kind, $subject, $script, $states, $standing));
    return ($note === null ? [] : ['policy_note' => $note])
        + ['state' => $states['subject_state'], 'fingerprint' => $fp, 'script_state' => $states['script_state']]
        + array_intersect_key($states, ['standing_approval' => true]);
}

/**
 * Read-only preview of the enable/dispatch decision for a schedule or automation.
 * The actual switch and dispatchers repeat the evaluation under locks in automation_approval_guarded.
 */
function automation_approval_can_enable(string $kind, int $id): array
{
    if (!in_array($kind, ['schedule', 'automation'], true) || $id <= 0) {
        return ['ok' => false, 'reason' => 'missing_reference', 'error' => automation_approval_refusal('missing_reference'),
                'subject_state' => MP_APPROVAL_MISSING_REFERENCE, 'script_state' => MP_APPROVAL_MISSING_REFERENCE];
    }
    $subject  = automation_approval_fetch_subject($kind, $id);
    $scriptId = $subject !== null ? (int)($subject['script_id'] ?? 0) : 0;
    $script   = $scriptId > 0 ? automation_approval_fetch_subject('script', $scriptId) : null;
    $subjDec  = $subject === null ? null : automation_approval_decisions_for($kind, $id);
    $scrDec   = $script === null ? null : automation_approval_decisions_for('script', $scriptId);

    $states = automation_approval_material_states($kind, $subject, $script, $subjDec, $scrDec, automation_approval_display_policy());
    return automation_approval_gate($states['subject_state'], $states['script_state']) + $states;
}

/** Current server-recomputed canonical fingerprint of a subject (never trust a browser-submitted one), or ''. */
function automation_approval_current_fingerprint(string $kind, int $id): string
{
    return (string)(automation_approval_state($kind, $id, false)['fingerprint'] ?? '');
}

/**
 * ONE internally-consistent review context for the admin approval page. It fetches the CURRENT subject row,
 * the CURRENT referenced script row (== the subject for a script), and both decision lists in a single pass,
 * then derives the canonical current fingerprint and the subject/script/effective states FROM THOSE SAME rows.
 * The page renders EVERY operator-visible material field (title/version/language/platform/risk/AI flags/body
 * for a script; name/scope/cadence/enabled/referenced-script for a schedule/automation), the badges, the
 * append-only decision 'history', AND the review token's expected fingerprint — all from this ONE context, so
 * the revision the administrator sees and the fingerprint the decision is later bound to cannot diverge, and no
 * potentially-stale collection-row value is ever shown. Read-only; never writes. ok=false (with fingerprint '')
 * when the subject or its referenced script is missing or malformed, so the page issues no usable token for an
 * unreviewable item. 'history' is the subject's own append-only decision list (newest first), or null when
 * approval storage is unavailable — the badge's "matches current revision?" label compares each history row's
 * fingerprint against this same 'fingerprint', with NO separate current-fingerprint fetch. Fingerprint drift
 * between GET and POST is still caught under lock inside automation_approval_record().
 */
function automation_approval_review_context(string $kind, int $id): array
{
    $blank = ['ok' => false, 'kind' => $kind, 'id' => $id, 'subject' => null, 'script' => null, 'fingerprint' => '',
              'subject_state' => MP_APPROVAL_MISSING_REFERENCE, 'script_state' => MP_APPROVAL_MISSING_REFERENCE,
              'effective_state' => MP_APPROVAL_MISSING_REFERENCE, 'history' => null];
    if (!in_array($kind, ['script', 'schedule', 'automation'], true) || $id <= 0) return $blank;
    $standing = automation_approval_display_policy();

    if ($kind === 'script') {
        $script = automation_approval_fetch_subject('script', $id);
        if ($script === null) return $blank;
        $dec   = automation_approval_decisions_for('script', $id);
        $states = automation_approval_material_states($kind, $script, $script, $dec, $dec, $standing);
        $state = $states['script_state'];
        $fp    = automation_approval_script_fingerprint($script);
        return ['ok' => ($fp !== ''), 'kind' => $kind, 'id' => $id, 'subject' => $script, 'script' => $script,
                'fingerprint' => $fp, 'subject_state' => $state, 'script_state' => $state, 'effective_state' => $state,
                'history' => $dec] + $states;
    }

    $subject = automation_approval_fetch_subject($kind, $id);
    if ($subject === null) return $blank;
    $scriptId = (int)($subject['script_id'] ?? 0);
    $script   = $scriptId > 0 ? automation_approval_fetch_subject('script', $scriptId) : null;
    $subjDec  = automation_approval_decisions_for($kind, $id);
    $scrDec   = $script === null ? null : automation_approval_decisions_for('script', $scriptId);
    $states = automation_approval_material_states($kind, $subject, $script, $subjDec, $scrDec, $standing);
    $subjState = $states['subject_state'];
    $scrState = $states['script_state'];
    $eff       = automation_approval_effective_state($subjState, $scrState);
    $note = $standing === null || isset($states['rejection_note']) ? null
        : automation_standing_blocked_note($kind, $subject, $script, $states, $standing);
    $fp = '';
    if ($script !== null && automation_approval_v2_contract_valid($kind, $subject, $script)) {
        $sfp = automation_approval_script_fingerprint($script);
        if ($sfp !== '') {
            $fp = $kind === 'schedule'
                ? automation_approval_schedule_fingerprint($subject, $sfp)
                : automation_approval_automation_fingerprint($subject, $sfp);
        }
    }
    return ['ok' => ($fp !== ''), 'kind' => $kind, 'id' => $id, 'subject' => $subject, 'script' => $script,
            'fingerprint' => $fp, 'subject_state' => $subjState, 'script_state' => $scrState, 'effective_state' => $eff,
            'history' => $subjDec] + $states + ($note === null ? [] : ['policy_note' => $note]);
}

/* ── Transactionally-stable approval context (closes the approve/edit → execute race). ─────────────── */

/**
 * PURE enable-refusal that NAMES what blocks, in plain words (UX sweep 2026-07-29 — field-found: "Open
 * the Approvals page and click Approve" was useless when you could not tell WHICH item to approve:
 * "Approval on what? Click Approve on what? Then turn what on?"). Names come from the LOCKED subject /
 * script rows and are escaped at render; no fingerprints, bodies, paths, or secrets.
 */
function mp_named_enable_refusal(string $kind, array $subject, array $script, string $subjectState, string $scriptState, string $fallback): string
{
    $kindLabel = $kind === 'schedule' ? 'schedule' : 'alert-triggered fix';
    $sName = trim((string)($subject['name'] ?? '')) !== '' ? (string)$subject['name'] : ('#' . (int)($subject['id'] ?? 0));
    $xName = trim((string)($script['name'] ?? '')) !== '' ? (string)$script['name'] : ('#' . (int)($script['id'] ?? 0));
    $need = [];
    if ($subjectState !== MP_APPROVAL_APPROVED) {
        $need[] = 'the ' . $kindLabel . ' "' . $sName . '"' . ($subjectState === MP_APPROVAL_STALE ? ' (its approval expired because it changed)' : '');
    }
    if ($scriptState !== MP_APPROVAL_APPROVED) {
        $need[] = 'the script "' . $xName . '"' . ($scriptState === MP_APPROVAL_STALE ? ' (its approval expired because it changed)' : '');
    }
    if (!$need) return $fallback;
    return 'Approve ' . implode(' and ', $need)
        . ' on the Approvals page (top menu) — open the matching name, click Approve — then come back and turn on the '
        . $kindLabel . ' "' . $sName . '".';
}

/**
 * Owns the transaction for a page enable or dispatch reservation. All four production callers pass true
 * to lock the active tenant FOR UPDATE first. The optional false path skips only that tenant check.
 * Next lock the subject, its script and their decision ranges FOR UPDATE, then read the policy FOR SHARE.
 * Both approvals must pass before $protected receives the PDO and locked subject and script. Commit only
 * on a successful callback. A refusal or error rolls back the transaction.
 */
function automation_approval_guarded(string $kind, int $id, callable $protected, bool $lockTenantFirst = false): array
{
    if (!in_array($kind, ['schedule', 'automation'], true) || $id <= 0) {
        return ['ok' => false, 'reason' => 'missing_reference', 'error' => automation_approval_refusal('missing_reference')];
    }
    try {
        $pdo = db();
    } catch (Throwable $e) {
        return ['ok' => false, 'reason' => 'storage_unavailable', 'error' => automation_approval_refusal('storage_unavailable')];
    }
    if ($pdo->inTransaction()) {   // never nest — fail closed rather than disturb an outer transaction
        return ['ok' => false, 'reason' => 'storage_unavailable', 'error' => automation_approval_refusal('storage_unavailable')];
    }
    try {
        $pdo->beginTransaction();
    } catch (Throwable $e) {
        return ['ok' => false, 'reason' => 'storage_unavailable', 'error' => automation_approval_refusal('storage_unavailable')];
    }
    try {
        if ($lockTenantFirst) {
            if (!function_exists('tenant_require')) throw new RuntimeException('tenant scope unavailable');
            $tenant = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
            if (!$tenant instanceof PDOStatement || $tenant->execute([tenant_require()]) !== true
                || $tenant->fetchColumn() !== 'active') {
                $pdo->rollBack();
                return ['ok' => false, 'reason' => 'safety_blocked',
                        'error' => 'The tenant is not active, so this operation was refused.'];
            }
        }
        $result = automation_approval_guarded_locked($pdo, $kind, $id, $protected);
        if (empty($result['ok'])) {
            $pdo->rollBack();
        } else {
            $pdo->commit();
        }
        return $result;
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) { /* connection lost */ }
        return ['ok' => false, 'reason' => 'internal_error', 'error' => automation_approval_refusal('storage_unavailable')];
    }
}

/** Join the request transaction. The caller owns the tenant lock and must roll back a refusal or exception. */
function automation_approval_guarded_locked(PDO $pdo, string $kind, int $id, callable $protected): array
{
    if (!$pdo->inTransaction() || $pdo !== db()) throw new LogicException('Approval requires the active request transaction');
    $missing = ['ok' => false, 'reason' => 'missing_reference', 'error' => automation_approval_refusal('missing_reference')];
    if (!in_array($kind, ['schedule', 'automation'], true) || $id <= 0) return $missing;
    $subjTable = $kind === 'schedule' ? 'script_schedules' : 'automations';
    $subject = mp_lock_row($pdo, $subjTable, $id, false);
    if ($subject === null) return $missing;
    $scriptId = (int)($subject['script_id'] ?? 0);
    $script = $scriptId > 0 ? mp_lock_row($pdo, 'scripts', $scriptId) : null;
    if ($script === null) return $missing;
    // Read the profile from current material even if the caller already owns an MVCC snapshot.
    // Parent then script then profile also matches the editor when a missing profile range is locked.
    if ($kind === 'automation' && function_exists('self_healing_v2_policy_attach')) {
        $subject = self_healing_v2_policy_attach($pdo, $subject, true);
    }
    $subjDec = mp_lock_decisions($pdo, $kind, $id);
    $scrDec  = mp_lock_decisions($pdo, 'script', $scriptId);
    $standing = function_exists('automation_standing_read') ? automation_standing_read($pdo, true) : null;
    $states = automation_approval_material_states($kind, $subject, $script, $subjDec, $scrDec, $standing);
    $subjectState = $states['subject_state'];
    $scriptState = $states['script_state'];
    if ($subjectState !== MP_APPROVAL_APPROVED || $scriptState !== MP_APPROVAL_APPROVED) {
        $gate = automation_approval_gate($subjectState, $scriptState) + ['subject_state' => $subjectState, 'script_state' => $scriptState];
        $gate['error'] = mp_named_enable_refusal($kind, $subject, $script, $subjectState, $scriptState, (string)$gate['error']);
        return $gate;
    }
    $res = $protected(['pdo' => $pdo, 'subject' => $subject, 'script' => $script]);
    if (!is_array($res) || empty($res['ok'])) return is_array($res) ? $res : ['ok' => false, 'reason' => 'internal_error'];
    return $res + ['reason' => 'approved'] + array_intersect_key($states, ['standing_approval' => true]);
}

/** Lock ONE row FOR UPDATE (whitelisted table). Returns the locked row, or null if absent. Must run in a txn. */
function mp_lock_row(PDO $pdo, string $table, int $id, bool $attachPolicy = true): ?array
{
    if ($id <= 0) return null;
    // Literal statements, not "FROM $table": an interpolated table name is invisible to both
    // tenancy scanners, so the whitelist becomes three explicit branches. Scripts lock with the
    // catalogue form — a built-in (NULL-tenant) script is lockable by the tenant approving it.
    $st = match ($table) {
        'scripts'          => tenant_prepare($pdo, 'SELECT * FROM scripts WHERE id=? AND (tenant_id IS NULL OR tenant_id=?) FOR UPDATE'),
        'script_schedules' => tenant_prepare($pdo, 'SELECT * FROM script_schedules WHERE id=? AND tenant_id=? FOR UPDATE'),
        'automations'      => tenant_prepare($pdo, 'SELECT * FROM automations WHERE id=? AND tenant_id=? FOR UPDATE'),
        default            => null,
    };
    if ($st === null) return null;
    $st->execute([$id, tenant_require()]);
    $row = $st->fetch() ?: null;
    if ($table === 'automations' && $attachPolicy && is_array($row) && function_exists('self_healing_v2_policy_attach')) {
        // All application policy mutations lock this parent row first, so the attached policy cannot change
        // between approval verification and the protected enable/dispatch callback.
        $row = self_healing_v2_policy_attach($pdo, $row);
    }
    return $row;
}

/**
 * Lock the append-only decision RANGE for (type, id) FOR UPDATE via the covering index. InnoDB next-key
 * locking gap-locks the range, so a concurrent approve/reject INSERT for the same subject blocks until this
 * transaction commits — the no-existing-row case is serialized safely, never a silent race. Must run in a txn.
 */
function mp_lock_decisions(PDO $pdo, string $type, int $id): array
{
    if (!in_array($type, ['script', 'schedule', 'automation', 'assistant'], true) || $id <= 0) return [];
    $st = tenant_prepare($pdo, 'SELECT id, fingerprint, decision FROM automation_approval_decisions WHERE subject_type=? AND subject_id=? AND tenant_id=? ORDER BY id FOR UPDATE');
    $st->execute([$type, $id, tenant_require()]);
    return $st->fetchAll();
}

/** Built-in run claims share catalog/decision reads across tenants; never upgrade these locks. */
function mp_lock_builtin_script_shared(PDO $pdo, int $id): ?array
{
    if (!$pdo->inTransaction()) throw new LogicException('Shared catalog read requires a transaction');
    $st = tenant_prepare($pdo, 'SELECT * FROM scripts WHERE id=? AND tenant_id IS NULL FOR SHARE');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function mp_lock_script_decisions_shared(PDO $pdo, int $id): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Shared decision read requires a transaction');
    $st = tenant_prepare($pdo, "SELECT id, fingerprint, decision FROM automation_approval_decisions
        WHERE subject_type='script' AND subject_id=? AND tenant_id=? ORDER BY id FOR SHARE");
    $st->execute([$id, tenant_require()]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Canonical fingerprint of a locked subject (+ its locked referenced script for schedule/automation), or ''. */
function mp_locked_fingerprint(string $kind, array $subject, ?array $script): string
{
    if ($kind === 'script') return automation_approval_script_fingerprint($subject);
    if ($script === null)   return '';
    if (!automation_approval_v2_contract_valid($kind, $subject, $script)) return '';
    $sfp = automation_approval_script_fingerprint($script);
    if ($sfp === '') return '';
    return $kind === 'schedule'
        ? automation_approval_schedule_fingerprint($subject, $sfp)
        : automation_approval_automation_fingerprint($subject, $sfp);
}

/**
 * Re-prove the exact v2 automation/script revision and both operator approvals while the caller owns
 * the tenant transaction. The returned booleans are deliberately presentation-safe: fingerprints and
 * script bodies never leave this lock-scoped helper.
 *
 * @return array{contract_current:bool,approval_current:bool}
 */
function automation_approval_claim_gates_locked(
    PDO $pdo,
    int $automationId,
    string $expectedFingerprint
): array {
    if (!$pdo->inTransaction()) throw new LogicException('claim approval gates require an existing transaction');
    $closed = ['contract_current' => false, 'approval_current' => false];
    if ($automationId <= 0 || !preg_match('/^[0-9a-f]{64}$/D', $expectedFingerprint)) return $closed;

    $automation = mp_lock_row($pdo, 'automations', $automationId);
    if (!is_array($automation) || !is_array($automation['v2_policy'] ?? null)) return $closed;
    $scriptId = (int)($automation['script_id'] ?? 0);
    $script = $scriptId > 0 ? mp_lock_row($pdo, 'scripts', $scriptId) : null;
    if (!is_array($script)) return $closed;

    $automationDecisions = mp_lock_decisions($pdo, 'automation', $automationId);
    $scriptDecisions = mp_lock_decisions($pdo, 'script', $scriptId);
    $currentFingerprint = mp_locked_fingerprint('automation', $automation, $script);
    $contractCurrent = preg_match('/^[0-9a-f]{64}$/D', $currentFingerprint) === 1
        && hash_equals($expectedFingerprint, $currentFingerprint);
    if (!$contractCurrent) return $closed;
    $standing = function_exists('automation_standing_read') ? automation_standing_read($pdo, true) : null;
    $states = automation_approval_material_states('automation', $automation, $script, $automationDecisions, $scriptDecisions, $standing);
    $approvalCurrent = $states['subject_state'] === MP_APPROVAL_APPROVED && $states['script_state'] === MP_APPROVAL_APPROVED;
    $result = ['contract_current' => true, 'approval_current' => $approvalCurrent];
    if ($approvalCurrent && isset($states['standing_approval'])) $result['standing_approval'] = $states['standing_approval'];
    return $result;
}

final class AutomationApprovalRecordRefused extends RuntimeException
{
    public function __construct(public readonly array $response) { parent::__construct('Decision refused'); }
}

/**
 * APPEND a decision (approve/reject) TRANSACTIONALLY. Within one transaction it locks the material subject
 * row (and, for a schedule/automation, its referenced script row) and the subject decision range FOR UPDATE,
 * computes the fingerprint from the LOCKED rows, inserts the append-only decision, reads it back and confirms
 * every field, recomputes the fingerprint while the rows remain locked and confirms it is unchanged, confirms
 * the inserted row is the newest decision for that fingerprint, computes the SAFE EFFECTIVE state, and commits
 * ONLY after all confirmation succeeds. Any mismatch / concurrent-state anomaly / failure rolls the insert
 * back, returns a generic safe error, writes no audit, and reports no success. Rejection needs a bounded
 * reason. Never stores a script body. The returned 'state' is the EFFECTIVE state — an approved decision may
 * still be blocked by AI review or an unapproved referenced script — so the caller must not imply it can run.
 *
 * $expectedFp BINDS the decision to the exact revision the administrator reviewed: it is the server-stored
 * fingerprint issued with the review token when the page was rendered (never a browser value). It is MANDATORY
 * — a missing or malformed value (not a 64-hex fingerprint) is refused BEFORE any database work, so no
 * decision-recording path can operate without a reviewed-revision fingerprint. Under lock it is ALWAYS compared
 * against the fingerprint recomputed from the locked rows; if they differ the revision changed since review, so
 * the transaction rolls back and the administrator is told to reload and review the current revision. The
 * fingerprint INSERTED into the decision table is ALWAYS the recomputed locked fingerprint — never $expectedFp
 * and never any browser value. An APPROVAL is also refused, under lock, when it would complete the final
 * prerequisites for an already-live item (mp_approval_activation_guard): approving is never itself the
 * activation. The result additionally carries 'subject_state'/'script_state' so the caller can compose truthful
 * success copy. ($expectedFp keeps a '' default only so obviously-invalid callers fail closed identically.)
 */
function automation_approval_record(string $kind, int $id, string $decision, string $note, ?int $uid, string $expectedFp = ''): array
{
    if (!in_array($kind, ['script', 'schedule', 'automation'], true) || $id <= 0) return ['ok' => false, 'error' => 'Unknown item.'];
    if (!in_array($decision, ['approved', 'rejected'], true))                      return ['ok' => false, 'error' => 'Unknown decision.'];
    if ($decision === 'rejected' && trim($note) === '') return ['ok' => false, 'error' => 'A reason is required to reject.'];
    // FAIL CLOSED without a reviewed-revision fingerprint. Every production decision-recording path must carry
    // the server-stored expected fingerprint from a review token; a missing or malformed value is refused before
    // any DB work, so a decision can never be recorded that is not bound to a reviewed revision.
    if (preg_match('/^[0-9a-f]{64}$/', $expectedFp) !== 1) {
        return ['ok' => false, 'error' => 'No reviewed revision was supplied, so no decision was recorded. Reload the Automation Approvals page and review the current revision before deciding.'];
    }

    $fail = ['ok' => false, 'error' => 'The decision could not be recorded (approval storage unavailable or the item changed).'];
    try { $pdo = db(); } catch (Throwable $e) { return $fail; }
    if ($pdo->inTransaction()) return $fail;
    try {
        require_once __DIR__ . '/script_run_controls.php';
        return script_run_retry_transaction($pdo, static function () use ($pdo, $kind, $id, $decision, $note, $uid, $expectedFp): array {
            // Script decisions must lock tenant -> affected runs -> targets before the catalog.
            $runSets = [];
            if ($kind === 'script') {
                $runSets = script_run_lock_catalog_roots($pdo, $id);
            } else {
                $tenant = $pdo->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE');
                $tenant->execute([tenant_require()]);
                if (!$tenant->fetchColumn()) throw new RuntimeException('Your team is unavailable');
            }
            $subjTable = ['script' => 'scripts', 'schedule' => 'script_schedules', 'automation' => 'automations'][$kind];
            $subject = mp_lock_row($pdo, $subjTable, $id);
            if ($subject === null) { throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'This item no longer exists.']); }
            $script = $kind === 'script' ? $subject : mp_lock_row($pdo, 'scripts', (int)($subject['script_id'] ?? 0));
            if ($kind !== 'script' && $script === null) { throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'The referenced script is missing.']); }
            mp_lock_decisions($pdo, $kind, $id);                       // gap-lock the range we insert into
            $scrDec = $kind === 'script' ? null : mp_lock_decisions($pdo, 'script', (int)$script['id']);

            $fp = mp_locked_fingerprint($kind, $subject, $script);
            if (!preg_match('/^[0-9a-f]{64}$/', $fp)) { throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'This item could not be validated, so no decision was recorded.']); }
            // Bind the decision to the EXACT revision the administrator reviewed. $expectedFp is the server-stored
            // fingerprint from the review token (validated 64-hex above, so this comparison ALWAYS runs); if the
            // locked revision no longer matches it, the item changed since review — roll back and require a fresh
            // review. The inserted fingerprint is ALWAYS $fp (recomputed from the locked rows), never a browser value.
            if (!hash_equals($fp, $expectedFp)) {
                throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'This item changed since you opened it for review. Reload the Automation Approvals page and review the current revision before deciding.']);
            }
            // Approval must never itself complete the prerequisites for an already-live item. Evaluate from the
            // LOCKED subject (its is_enabled) and, for a script, a COUNT of enabled schedules/automations that
            // reference it (a plain read — the referencing rows sit outside this path's lock order, but a concurrent
            // ON toggle needs this same locked script row through automation_approval_guarded, so it cannot enable a
            // referencing item while this transaction holds the lock). Rejection is always allowed.
            if ($decision === 'approved') {
                $refEnabled = 0;
                if ($kind === 'script') {
                    $rc = tenant_prepare($pdo, 'SELECT (SELECT COUNT(*) FROM script_schedules WHERE script_id=? AND is_enabled=1 AND script_schedules.tenant_id=?) + (SELECT COUNT(*) FROM automations WHERE script_id=? AND is_enabled=1 AND automations.tenant_id=?)');
                    $rc->execute([$id, tenant_require(), $id, tenant_require()]);
                    $refEnabled = (int)$rc->fetchColumn();
                }
                $block = mp_approval_activation_guard($kind, $decision, (int)($subject['is_enabled'] ?? 0), $refEnabled);
                if ($block !== null) { throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => $block]); }
            }
            $noteVal = mb_substr(trim($note), 0, 500);   // bounded operator note (never a body); reached only when the DB is available

            // Stamped (R2): decisions are recorded only from session-authed admin pages, so the acting
            // operator's tenant owns the row. Computed here, inside the transaction, so the hermetic
            // fixture (which fails closed at db()) never reaches it.
            tenant_query($pdo, 'INSERT INTO automation_approval_decisions (tenant_id, subject_type, subject_id, fingerprint, decision, note, decided_by) VALUES (?,?,?,?,?,?,?)',
                [tenant_require(), $kind, $id, $fp, $decision, $noteVal, $uid]);
            $newId = (int)$pdo->lastInsertId();

            // Read the inserted row back and confirm every field.
            $rb = tenant_prepare($pdo, 'SELECT id, subject_type, subject_id, fingerprint, decision, decided_by FROM automation_approval_decisions WHERE id=? AND tenant_id=?');
            $rb->execute([$newId, tenant_require()]);
            $row = $rb->fetch();
            if (!$row || (int)$row['id'] !== $newId || (string)$row['subject_type'] !== $kind || (int)$row['subject_id'] !== $id
                || !hash_equals($fp, (string)$row['fingerprint']) || (string)$row['decision'] !== $decision
                || (int)($row['decided_by'] ?? 0) !== (int)($uid ?? 0)) {
                throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'The decision could not be confirmed and was not recorded as applied.']);
            }
            // Recompute the fingerprint while the material rows remain locked and confirm it is unchanged.
            if (!hash_equals($fp, mp_locked_fingerprint($kind, $subject, $script))) { throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'The item changed while recording; no decision was applied.']); }

            // Confirm the inserted row is the NEWEST decision for this fingerprint (no concurrent later decision).
            $bestId = -1;
            foreach (mp_lock_decisions($pdo, $kind, $id) as $d) {
                if (hash_equals($fp, (string)($d['fingerprint'] ?? '')) && (int)$d['id'] > $bestId) $bestId = (int)$d['id'];
            }
            if ($bestId !== $newId) { throw new AutomationApprovalRecordRefused(['ok' => false, 'error' => 'A newer decision was recorded concurrently; please retry.']); }

            // Compute the SAFE EFFECTIVE state from the locked data (subject + referenced-script, incl. AI review),
            // and surface the subject + script states so the caller can compose truthful copy (which side blocks).
            $decNow = mp_lock_decisions($pdo, $kind, $id);
            if ($kind === 'script') {
                $effective   = automation_approval_script_state($script, $decNow);
                $subjStateOut = $effective;
                $scrStateOut  = $effective;
            } else {
                $subjStateOut = automation_approval_subject_state($kind, $subject, $script, $decNow);
                $scrStateOut  = automation_approval_script_state($script, $scrDec);
                $effective    = automation_approval_effective_state($subjStateOut, $scrStateOut);
            }
            if ($kind === 'script' && $decision === 'rejected') {
                [$jobs, $repairs] = script_run_lock_children($pdo, script_run_pending_children($runSets));
                script_run_close_sets($pdo, $runSets, $jobs, $repairs, 'script_withdrawn',
                    (string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), $uid);
            }
            return ['ok' => true, 'error' => null, 'decision_id' => $newId, 'fingerprint' => $fp,
                    'decision' => $decision, 'state' => $effective, 'effective_state' => $effective,
                    'subject_state' => $subjStateOut, 'script_state' => $scrStateOut];
        });
    } catch (AutomationApprovalRecordRefused $refusal) {
        return $refusal->response;
    } catch (Throwable $e) {
        return $fail;
    }
}
