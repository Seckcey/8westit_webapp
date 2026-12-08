<?php
declare(strict_types=1);
require_once __DIR__.'/script_catalog_pins.php';

const WESTY_ALLOW_RECIPES = ['maint_clear_temp', 'fix_compact_os'];

final class WestyRecipeNotAllowed extends RuntimeException {}

function westy_recipe_allowed(PDO $pdo, int $clientId, string $catalogKey): bool
{
    return false;
}

function westy_recipe_allow_key_for_payload(string $payload): ?string
{
    // The approval library loads bootstrap. Pure Autonomy readers can run without application configuration.
    require_once __DIR__.'/automation_approval.php';
    $hash = mp_approval_body_hash($payload);
    foreach (WESTY_ALLOW_RECIPES as $key) {
        if (isset(MP_SCRIPT_CATALOG_PINS[$key]) && hash_equals(MP_SCRIPT_CATALOG_PINS[$key], $hash)) return $key;
    }
    return null;
}

function westy_recipe_allow_guard(PDO $pdo, int $agentId, string $payload, array $opts): void
{
    if (westy_recipe_allow_key_for_payload($payload) !== null) {
        throw new WestyRecipeNotAllowed('An administrator has not allowed this fix to run by itself for this client.');
    }
}

function westy_recipe_allow_delivery_ok(PDO $pdo, array $receipt, array $job, array $agent): bool
{
    if (westy_recipe_allow_key_for_payload($job['payload'] ?? '') !== null) return false;
    return true;
}

function westy_recipe_allow_cancel_queued(PDO $pdo, int $clientId, string $catalogKey): int
{
    throw new LogicException('Recipe cancellation is not available yet.');
}

function westy_recipe_allow_skip(PDO $pdo, int $agentId, string $body): bool
{
    return westy_recipe_allow_key_for_payload($body) !== null;
}
