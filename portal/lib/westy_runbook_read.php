<?php
/** The reviewer, diagnostic planner and staff chat use the same live fix identity. */
declare(strict_types=1);
require_once __DIR__.'/tenancy.php';
require_once __DIR__.'/repair_recipes.php';
require_once __DIR__.'/westy_capability_policy.php';
require_once __DIR__.'/automation_approval.php';

function westy_runbook_current_fix(PDO $pdo, int $tenantId, string $kind, string $key): ?array
{
    if ($kind === 'recipe') {
        if (tenant_require() !== $tenantId) throw new TenantBindInvalid('Runbook recipe settings must belong to the bound MSP.');
        $recipe = westy_repair_recipe($key);
        if (!$recipe) return null;
        // Even the legacy policy fallback treats the spooler as installed by default. Respect an explicit config limit here.
        $limits = cfg('westy_repairs', [])['recipes'] ?? [];
        if (!is_array($limits) || (array_key_exists($recipe['catalog_key'],$limits) && $limits[$recipe['catalog_key']] !== true)
            || !westy_repair_recipe_enabled($recipe, $pdo)) return null;
        return ['title'=>$recipe['title'], 'catalog_key'=>$recipe['catalog_key']];
    }
    if ($kind !== 'catalog' || $key === '') return null;
    $script = automation_approved_catalog_script($pdo, $tenantId, $key);
    if (!$script) return null;
    return ['title'=>$script['name'], 'catalog_key'=>$key, 'script_sha256'=>hash('sha256', $script['body'])];
}

function westy_runbook_matches_fix(array $record, ?array $fix): bool
{
    return $fix !== null && $record['catalog_key'] === $fix['catalog_key']
        && (!isset($fix['script_sha256']) || hash_equals($fix['script_sha256'], $record['script_sha256']));
}

function westy_runbook_fix_resolves(PDO $pdo, int $tenantId, array $runbook): bool
{
    if ($tenantId < 1 || (int)($runbook['tenant_id'] ?? 0) !== $tenantId) return false;
    return westy_runbook_matches_fix($runbook, westy_runbook_current_fix($pdo, $tenantId, $runbook['fix_kind'], $runbook['fix_key']));
}

function westy_runbook_read(PDO $pdo, int $tenantId, int $id): ?array
{
    $row = tenant_query($pdo, "SELECT id,tenant_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,title,body
        FROM westy_runbooks WHERE tenant_id=? AND id=? AND status='approved'", [$tenantId,$id], $tenantId)->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if (westy_runbook_fix_resolves($pdo, $tenantId, $row)) return $row;
    // Only invalidate the approved version we checked. A concurrent withdrawal or new fix wins.
    tenant_query($pdo, "UPDATE westy_runbooks SET status='stale' WHERE tenant_id=? AND id=? AND status='approved'
        AND fix_kind=? AND fix_key=? AND catalog_key=? AND script_sha256=?",
        [$tenantId,$id,$row['fix_kind'],$row['fix_key'],$row['catalog_key'],$row['script_sha256']], $tenantId);
    return null;
}

/** One atomic, replay-safe insert for the complete runbooks that fit in this case's recall. */
function westy_runbook_record_recalls(PDO $pdo, int $tenantId, string $caseId, array $ids): void
{
    $values = implode(',', array_fill(0, count($ids), '(?,?,?)'));
    $params = [];
    foreach ($ids as $id) array_push($params, $tenantId, $caseId, $id);
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $duplicate = $sqlite ? ' ON CONFLICT(tenant_id,case_id,runbook_id) DO NOTHING'
        : ' ON DUPLICATE KEY UPDATE runbook_id=westy_runbook_recalls.runbook_id';
    try {
        tenant_query($pdo, 'INSERT INTO westy_runbook_recalls(tenant_id,case_id,runbook_id) VALUES '.$values.$duplicate,
            $params, $tenantId);
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02' && !($sqlite && str_contains($error->getMessage(), 'no such table: westy_runbook_recalls'))) throw $error;
    }
}

function westy_runbook_recall_block(PDO $pdo, int $tenantId, string $cause, ?string $caseId, int $bytes): string
{
    $bytes -= strlen(WESTY_RUNBOOK_RECALL_SEPARATOR.'[]');
    if ($bytes <= 0) return '';
    $ids = tenant_query($pdo, "SELECT id FROM westy_runbooks WHERE tenant_id=? AND status='approved'
        AND cause_code=? AND LENGTH(cause_code)=LENGTH(?) ORDER BY successes DESC,client_count DESC,id",
        [$tenantId,$cause,$cause], $tenantId)->fetchAll(PDO::FETCH_COLUMN);
    $included = [];
    foreach ($ids as $id) {
        $row = westy_runbook_read($pdo, $tenantId, (int)$id);
        if (!$row || $row['cause_code'] !== $cause) continue;
        $json = westy_case_reference_json(['id'=>(int)$id,'cause_code'=>$cause,'title'=>$row['title'],'body'=>$row['body']]);
        $cost = strlen($json) + ($included ? 1 : 0);
        if ($cost > $bytes) continue;
        $included[(int)$id] = $json;
        $bytes -= $cost;
        if (count($included) === 2) break;
    }
    if (!$included) return '';
    if ($caseId !== null) westy_runbook_record_recalls($pdo, $tenantId, $caseId, array_keys($included));
    return WESTY_RUNBOOK_RECALL_SEPARATOR.'['.implode(',', $included).']';
}
