<?php
/** Network page contracts for picking computers, reviewing an install and following its results. */
declare(strict_types=1);
require_once __DIR__ . '/lan_install.php';

/** Resolve a review POST for this administrator and return either a public view or a typed error flash. */
function lan_install_review(#[\SensitiveParameter] array $post, array $user): array
{
    throw new LogicException('not implemented');
}

/** Recheck a confirm POST and return a fresh public review or a typed flash for the redirect. */
function lan_install_confirm(#[\SensitiveParameter] array $post, array $user): array
{
    throw new LogicException('not implemented');
}

/** Handle either POST on the supplied connection and clock using the current portal configuration. */
function lan_install_page_request(PDO $pdo, #[\SensitiveParameter] array $post, array $user, bool $confirm, int $now): array
{
    throw new LogicException('not implemented');
}

/** Resolve reviewed facts in order from current, tenant-owned records and the verified package. */
function lan_install_selection(PDO $pdo, #[\SensitiveParameter] array $post, array $user, int $now): array
{
    throw new LogicException('not implemented');
}

/** In one transaction lock the active tenant then the sender, check live targets with a locking read, queue and audit. */
function lan_install_queue_reviewed(PDO $pdo, array $selection, int $userId, #[\SensitiveParameter] ?array $onceAccount): array
{
    throw new LogicException('not implemented');
}

/** Return the chosen path and its eligible sending computer for this client's network. */
function lan_install_network_route(PDO $pdo, int $tenantId, int $clientId, string $ip, string $method): array
{
    throw new LogicException('not implemented');
}

/** Refuse an old-form POST unless its actual targets belong to this client's fallback network. */
function lan_install_legacy_refusal(PDO $pdo, #[\SensitiveParameter] array $post, string $method): ?array
{
    throw new LogicException('not implemented');
}

/** Return this client's latest targets keyed by IP and the old jobs whose IP has no newer-format target. */
function lan_install_verdict_sources(PDO $pdo, int $tenantId, int $clientId, array $legacyJobs): array
{
    throw new LogicException('not implemented');
}

/** Convert a target and its current matched computer's first check-in to ip, label, cls, text and done. */
function lan_install_target_status(array $row, ?int $enrolledTs, int $now): array
{
    throw new LogicException('not implemented');
}

/** Build the authorized JSON response or an indistinguishable 404 object before the page layout starts. */
function lan_install_status_response(mixed $jobId, ?array $user, bool $deployOn, string $method, ?PDO $pdo = null, ?int $now = null): array
{
    throw new LogicException('not implemented');
}

/** Render the new deploy account card, including eligible account types and last use. */
function lan_install_accounts_html(array $clients, array $accountsByClient, string $csrf, ?int $selectedClient): string
{
    throw new LogicException('not implemented');
}

/** Render this network's pick form or its explanation for an older or unavailable install. */
function lan_install_pick_html(array $route, string $formId, int $clientId, string $s24, array $deployments,
    array $accounts, string $csrf, ?int $selectedClient): string
{
    throw new LogicException('not implemented');
}

/** Render one form-associated, labeled node-ID checkbox when the discovered computer is eligible. */
function lan_install_checkbox_html(string $formId, array $node): string
{
    throw new LogicException('not implemented');
}

/** Render the reviewed identities, choices, notice, Back link and explicit confirm form. */
function lan_install_review_html(array $view, string $csrf): string
{
    throw new LogicException('not implemented');
}

/** Render the per-computer chip from the same label, class and sentence used in status JSON. */
function lan_install_chip_html(array $display): string
{
    throw new LogicException('not implemented');
}

/** Render the job's targets and mark the panel for polling while any target is unfinished. */
function lan_install_progress_html(array $job, int $now): string
{
    throw new LogicException('not implemented');
}

/** Load the versioned Network selection and progress script on the new page only. */
function lan_install_script_html(): string
{
    throw new LogicException('not implemented');
}
