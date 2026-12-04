<?php
/** Portal contracts for installing the signed core package over the network. */
declare(strict_types=1);

/** Maximum number of distinct IPv4 targets in one job. */
const LI_MAX_TARGETS = 32;

/** Per-target progress and final states recorded by the portal. */
const LI_STATES = ['queued', 'checking', 'copying', 'starting', 'installing', 'installed', 'failed', 'skipped'];

/** Reason codes shared by final results and progress reports. */
const LI_REASONS = [
    'smb_unreachable', 'mac_changed', 'outside_subnet', 'auth_failed', 'auth_local_account_filtered',
    'task_service_blocked', 'task_create_failed', 'copy_failed', 'msi_exit', 'msi_busy', 'timeout', 'budget',
    'package_untrusted', 'package_revocation_offline', 'package_changed',
];

/** Return the configured LAN install method, defaulting to legacy. */
function li_method(): string
{
    throw new LogicException('not implemented');
}

/** Verify the published core, close its handle and return its package pin, or null if unavailable. */
function li_package_pin(string $appRoot, array $deliveryCfg): ?array
{
    throw new LogicException('not implemented');
}

/** Explain a missing prerequisite to the administrator, or return null when ready. */
function li_not_ready(?array $pin, $appSecret, string $baseUrl): ?string
{
    throw new LogicException('not implemented');
}

/** Select v2, legacy or none from the method and eligible sending computers. */
function li_choose_path(string $method, ?array $v2Sender, ?array $legacySender): string
{
    throw new LogicException('not implemented');
}

/** Bind the reviewed install facts to the reviewer and a limited lifetime. */
function li_review_token(string $subkey, array $facts, int $now, int $ttl = 600): string
{
    throw new LogicException('not implemented');
}

/** Verify the review against the submitted facts and the current time. */
function li_review_verify(string $subkey, string $token, array $facts, int $now): bool
{
    throw new LogicException('not implemented');
}

/** Encode the deployment, bounded targets, pinned package, portal address and account reference. */
function li_build_payload(int $deploymentId, array $targets, array $pin, string $baseUrl, array $account): string
{
    throw new LogicException('not implemented');
}

/** Check whether a target may advance from its recorded state to the reported state. */
function li_state_can_move(string $from, string $to): bool
{
    throw new LogicException('not implemented');
}

/** Describe a target reason for the administrator, including the installer exit code when applicable. */
function li_reason_text(string $code, ?int $msiExit): string
{
    throw new LogicException('not implemented');
}

/** Extract bounded, redacted per-target results from the sending computer's final JSON. */
function li_parse_final(string $output): array
{
    throw new LogicException('not implemented');
}

/** Relate the target's progress and finish time to its matching agent's first enrollment. */
function li_target_verdict(array $targetRow, ?int $enrolledTs, int $now, int $grace = 3600): array
{
    throw new LogicException('not implemented');
}
