<?php
/**
 * Phase 1F.2 — Policy authoring write-side helpers (validation + scoped etag refresh).
 *
 * Kept SEPARATE from lib/policy.php on purpose: policy.php stays the pure/read-side inheritance
 * core (Phase 1F.1); this file owns everything a WRITE surface needs. Only policies.php (the
 * admin authoring page) should require it.
 *
 * CONTAINMENT: policy_validate_doc() is a strict ALLOWLIST over the agent-operational keys.
 * `thresholds` and `patch_settings` are deliberately NOT writable through this path — they have
 * their own dedicated, validated writers (alerts_action.php / patches_action.php). Unknown keys
 * are rejected outright, so this surface can never smuggle new behavior into policy docs.
 */
declare(strict_types=1);
require_once __DIR__ . '/policy.php';

/** Scope types an assignment may use (mirrors the policy_assignments ENUM). */
function policy_admin_scope_types(): array
{
    return ['global', 'client', 'site', 'group', 'device'];
}

/**
 * Validate an authored policy document (decoded array) against the strict allowlist.
 * Returns ['ok' => true, 'doc' => normalizedDoc] or ['ok' => false, 'error' => plainMessage].
 * Pure — hermetically testable.
 */
function policy_validate_doc(array $doc): array
{
    $out = [];
    foreach ($doc as $key => $value) {
        switch ($key) {
            case 'metrics_interval_s':
                if (!is_int($value) || $value < 15 || $value > 3600) {
                    return ['ok' => false, 'error' => 'metrics_interval_s must be a whole number of seconds between 15 and 3600.'];
                }
                $out[$key] = $value;
                break;
            case 'allow_remote':
                if (!is_bool($value)) return ['ok' => false, 'error' => 'allow_remote must be true or false.'];
                $out[$key] = $value;
                break;
            case 'allowed_tools':
            case 'deny':
                if (!is_array($value) || policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => "$key must be a list of tool names."];
                }
                $clean = [];
                foreach ($value as $item) {
                    if (!is_string($item) || $item === '' || !preg_match('/^[a-z0-9_.-]{1,64}$/i', $item)) {
                        return ['ok' => false, 'error' => "$key entries must be short tool names (letters, numbers, _ . -)."];
                    }
                    $clean[] = $item;
                }
                $out[$key] = array_values(array_unique($clean));
                break;
            case 'auto_approve_tiers':
                if (!is_array($value) || policy_is_assoc($value)) {
                    return ['ok' => false, 'error' => 'auto_approve_tiers must be a list.'];
                }
                foreach ($value as $tier) {
                    if (!in_array($tier, ['read', 'mutate'], true)) {
                        return ['ok' => false, 'error' => "auto_approve_tiers may only contain 'read' and 'mutate'."];
                    }
                }
                $out[$key] = array_values(array_unique($value));
                break;
            case 'max_blast_radius':
                if (!is_int($value) || $value < 1 || $value > 100) {
                    return ['ok' => false, 'error' => 'max_blast_radius must be a whole number between 1 and 100.'];
                }
                $out[$key] = $value;
                break;
            default:
                // Unknown keys — including thresholds/patch_settings, which have their own
                // dedicated writers — are refused, never silently dropped.
                return ['ok' => false, 'error' => "'" . (string)$key . "' is not an authorable policy setting on this page."];
        }
    }
    if ($out === []) return ['ok' => false, 'error' => 'The policy document must set at least one setting.'];
    return ['ok' => true, 'doc' => $out];
}

/**
 * Agent ids affected by a scope (for etag refresh after a mutation). Read-only SELECTs.
 */
function policy_agents_for_scope(string $scopeType, ?int $scopeId): array
{
    try {
        switch ($scopeType) {
            case 'global':
                $stmt = db()->query('SELECT id FROM agents WHERE is_archived = 0');
                break;
            case 'client':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND client_id = ?');
                $stmt->execute([(int)$scopeId]);
                break;
            case 'site':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND site_id = ?');
                $stmt->execute([(int)$scopeId]);
                break;
            case 'group':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND group_id = ?');
                $stmt->execute([(int)$scopeId]);
                break;
            case 'device':
                $stmt = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND id = ?');
                $stmt->execute([(int)$scopeId]);
                break;
            default:
                return [];
        }
        return array_map('intval', array_column($stmt->fetchAll(), 'id'));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Recompute + persist policy etags for every agent a scope touches. Called after every mutation
 * so the realtime backend (and polling agents) learn about the change. Returns the count.
 */
function policy_refresh_scope_etags(string $scopeType, ?int $scopeId): int
{
    $ids = policy_agents_for_scope($scopeType, $scopeId);
    foreach ($ids as $id) {
        refresh_agent_policy_etag($id);
    }
    return count($ids);
}
