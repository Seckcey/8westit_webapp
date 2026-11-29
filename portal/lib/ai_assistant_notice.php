<?php
/**
 * Milepost — tell administrators when the Assistant approval stops covering the current configuration.
 *
 * The Assistant runs only while an administrator's approval covers its exact current configuration
 * (lib/ai.php, ai_assistant_gate). A model change in 8 West ID, or a release that edits a bound prompt,
 * makes that approval stale and the unattended worker then starts nothing. This file only NOTICES that and
 * emails the people who can fix it. It approves nothing, writes no decision row and changes no setting:
 * every hold in ai_assistant_routing_holds() and the gate itself are untouched.
 *
 * No secret, fingerprint, endpoint, connection reference or prompt text ever enters the email or the audit row.
 */
declare(strict_types=1);

require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/mailer.php';

/** audit_log.action of a notice row. */
const MP_ASSISTANT_NOTICE_ACTION = 'assistant_approval_notice';
/** One notice per configuration inside this window; a configuration still blocked after it gets one reminder. */
const MP_ASSISTANT_NOTICE_LOOKBACK_S = 604800;
/** Failed deliveries of one configuration inside the window before the notice gives up. */
const MP_ASSISTANT_NOTICE_MAX_FAILED = 3;
const MP_ASSISTANT_NOTICE_MAX_RECIPIENTS = 40;

/**
 * PURE: is a notice due? True only when AI is on, the 8 West ID base answer is definitive ('active' or
 * 'internal_legacy'), the state is exactly stale, and the well-formed decision history's newest row is an approval.
 */
function ai_assistant_notice_due(string $state, ?array $decisions, string $contextStatus, bool $aiEnabled): bool
{
    throw new LogicException('ai_assistant_notice_due is not built yet.');
}

/** PURE: the one-way 16-hex reference a notice row carries in place of the fingerprint. '' for a malformed fingerprint. */
function ai_assistant_notice_ref(string $fingerprint): string
{
    throw new LogicException('ai_assistant_notice_ref is not built yet.');
}

/**
 * PURE: 'send' or 'skip', from this tenant's notice rows inside the lookback window.
 * @param list<array{detail:string,created_at:string}> $rows audit rows of MP_ASSISTANT_NOTICE_ACTION (UTC datetimes)
 */
function ai_assistant_notice_plan(array $rows, string $ref, int $now): string
{
    throw new LogicException('ai_assistant_notice_plan is not built yet.');
}

/**
 * PURE: the email. $review is ai_assistant_review_context(); $baseUrl is cfg('base_url').
 * @return array{0:string,1:string} subject and plain-text body
 */
function ai_assistant_notice_message(array $review, string $baseUrl): array
{
    throw new LogicException('ai_assistant_notice_message is not built yet.');
}

/** This tenant's alert recipients plus its active administrators' addresses: valid, unique, at most 40. */
function ai_assistant_notice_recipients(PDO $pdo, int $tenantId): array
{
    throw new LogicException('ai_assistant_notice_recipients is not built yet.');
}

/**
 * The cron seam, for the bound tenant. Returns 'not_due', 'skipped', 'no_recipients', 'sent', 'failed' or
 * 'unavailable'. Never throws, except a tenancy refusal (TenantScopeMissing, TenantNotScoped), which is re-thrown.
 * @param ?callable(array,string,string,?string&):bool $mail test seam; defaults to mailer_send
 */
function ai_assistant_notice_tick(PDO $pdo, ?callable $mail = null, ?int $now = null): string
{
    throw new LogicException('ai_assistant_notice_tick is not built yet.');
}
