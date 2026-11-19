<?php
/**
 * Milepost — Script Library v1.3: Built-in Script Catalog (ADMIN-ONLY copy-on-import surface).
 *
 * Shows the code-defined catalog of common operational scripts (portal/lib/script_catalog.php) grouped by
 * category, with each entry's FULL body visible for review before import, and lets an administrator import
 * selected entries into the database script library.
 *
 * Contract: existing HTTPS + session boundary, admin-only. GET renders the catalog + each entry's import
 * status against the current library. A separate CSRF-protected control narrows Westy's use of a built-in fix.
 * The import action
 * creates/updates rows in `scripts` and NOTHING else — it never touches script_schedules, automations,
 * jobs, or any is_enabled column; never runs, schedules, enables, or dispatches anything; and never
 * contacts an agent or an AI provider. An imported script is inert library content: running it stays the
 * existing per-device manual action, and scheduling/automation stays behind the Phase 4A master gates and
 * version-bound approval. Entries whose name collides with an AI-generated script are REFUSED (an AI
 * script's provenance and review status must never be silently overwritten).
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/script_catalog.php';
require_once __DIR__ . '/../lib/repair_recipes.php';
require_once __DIR__ . '/../lib/script_library_navigation.php';
require_once __DIR__ . '/../lib/guide.php';   // UX sweep 2026-07-29 — the Setting-up bar starts here too

enforce_https();
$user = require_admin();                 // admin-only management surface, same boundary as automation_approvals.php
$csrf = csrf_token();
$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);
mp_guide_handle_dismiss('script_catalog.php');

$catalog  = mp_builtin_script_catalog();
$problems = mp_catalog_validate($catalog);

/** Tenant-owned import targets indexed by stable catalog key and current local name. */
$loadExistingIndex = static function (): array {
    try {
        $tenantId = tenant_require();
        try {
            $rows = tenant_query(db(), 'SELECT id, tenant_id, name, description, language, platform, body, risk_level, generated_by_ai, ai_review_status, review_required, version, catalog_key, catalog_revision, catalog_imported_at FROM scripts WHERE tenant_id IS NULL OR tenant_id = ?', [$tenantId]);
        } catch (TenantScopeMissing|TenantNotScoped $e) {
            throw $e;
        } catch (Throwable $e) {
            // Migration-first compatibility: existing rows can still be reviewed as explicit legacy
            // adoption candidates, while POST fails honestly until provenance storage exists.
            $rows = tenant_query(db(), 'SELECT id, tenant_id, name, description, language, platform, body, risk_level, generated_by_ai, ai_review_status, review_required, version FROM scripts WHERE tenant_id IS NULL OR tenant_id = ?', [$tenantId]);
        }
        return mp_catalog_owned_rows_index($rows, $tenantId);
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) { /* tolerate a pre-migration DB: everything shows as not imported */ }
    return ['by_key' => [], 'by_name' => []];
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'westy_recipe_override') {
        try {
            $state = $_POST['disabled'] ?? null;
            if (!in_array($state, ['0','1'], true) || !is_string($_POST['catalog_key'] ?? null)) throw new InvalidArgumentException();
            westy_recipe_override_by_admin(db(), (int)$user['id'], $_POST['catalog_key'], $state === '1');
            $_SESSION['mp_flash'] = ['ok', $state === '1' ? 'Turned off this built-in fix for Westy.' : 'Allowed this built-in fix wherever the current settings permit it.'];
        } catch (Throwable $e) {
            $_SESSION['mp_flash'] = ['err', 'The built-in fix setting could not be saved.'];
        }
    } elseif ($action === 'import') {
        $keys = array_values(array_filter((array)($_POST['keys'] ?? []), 'is_string'));
        if ($problems) {
            // Fail loudly rather than import from a malformed catalog definition.
            $_SESSION['mp_flash'] = ['err', 'The built-in catalog failed validation; nothing was imported. See the validation notice on this page.'];
        } elseif (!$keys) {
            $_SESSION['mp_flash'] = ['err', 'Select at least one script to import.'];
        } else {
            $plan = mp_catalog_import_plan($catalog, $keys, $loadExistingIndex());
            $r = mp_catalog_import(db(), $plan, (int)$user['id'], tenant_require());
            if ($r['ok']) {
                $skippedAi = count(array_filter($r['skipped'], static fn($s) => $s[1] === 'conflict_ai'));
                $skippedUp = count(array_filter($r['skipped'], static fn($s) => $s[1] === 'up_to_date'));
                $skippedConflict = count(array_filter($r['skipped'], static fn($s) => in_array(
                    $s[1] ?? '', ['conflict_name', 'conflict_provenance'], true)));
                // Audit only counts — never a script body.
                audit((int)$user['id'], null, 'catalog_import', 'created ' . (int)$r['created']
                    . ', updated ' . (int)$r['updated'] . ', linked ' . (int)($r['claimed'] ?? 0)
                    . ', skipped ' . count($r['skipped']));
                $changed = (int)$r['created'] + (int)$r['updated'] + (int)($r['claimed'] ?? 0);
                $msg = $changed > 0
                    ? 'Imported ' . (int)$r['created'] . ' new script(s), updated ' . (int)$r['updated']
                        . ', linked ' . (int)($r['claimed'] ?? 0) . ' exact legacy copy/copies.'
                    : 'No scripts were imported, updated, or linked.';
                if ($skippedUp) $msg .= " $skippedUp already up to date.";
                if ($skippedAi) $msg .= " $skippedAi refused (name collides with an AI-generated script).";
                if ($skippedConflict) $msg .= " $skippedConflict refused (local name or catalog identity conflict).";
                $msg .= ' They are saved in your Scripts list only — nothing was turned on, scheduled, or run.';
                // UX sweep 2026-07-29 (field-found: "I didn't see any wizard at all" after a catalog
                // import): start the Setting-up walk on the first selected entry now present in the
                // library — the bar computes the honest next step (approve, then schedule) from live state.
                $after = $loadExistingIndex();
                foreach ($keys as $k0) {
                    foreach ($catalog as $ce0) {
                        if ((string)$ce0['key'] !== $k0) continue;
                        $afterResolution = mp_catalog_entry_resolution(
                            $ce0, $after['by_key'], $after['by_name']);
                        $afterRow = $afterResolution['row'];
                        if ($afterResolution['status'] === 'up_to_date' && is_array($afterRow)) {
                            mp_guide_set('script', (int)$afterRow['id']);
                            $msg .= ' Next: approve it on the Approvals page — the Setting-up bar will walk you from there.';
                            break 2;
                        }
                    }
                }
                $_SESSION['mp_flash'] = ['ok', $msg];
            } else {
                $_SESSION['mp_flash'] = ['err', (string)($r['error'] ?? 'Import failed.')];
            }
        }
    }
    // Post/Redirect/Get — a refresh/Back can't re-run the import.
    header('Location: script_catalog.php');
    exit;
}

/* ── GET: render the catalog with per-entry status against the current library. ── */
$existing = $loadExistingIndex();
$cats     = mp_catalog_categories();
$byCat    = [];
foreach ($catalog as $e) $byCat[(string)$e['category']][] = $e;

$recipeRules = [];
foreach (westy_repair_recipes() as $rule => $recipe) {
    $recipeRules[$recipe['catalog_key']][] = match ($rule) {
        'disk_pct:C:' => 'high system drive use',
        'disk_free_gb:C:' => 'low free space on the system drive',
        default => $recipe['title'],
    };
}
$statusMeta = [
    'not_imported' => ['Not imported', 'tag-st-acked'],
    'up_to_date'   => ['Imported · up to date', 'tag-st-resolved'],
    'differs'      => ['Imported · differs (import overwrites)', 'tag-st-acked'],
    'legacy_exact' => ['Exact legacy copy · link provenance', 'tag-st-acked'],
    'conflict_ai'  => ['Name conflict with an AI script (refused)', 'tag-st-open'],
    'conflict_name' => ['Name conflict with a local script (refused)', 'tag-st-open'],
    'conflict_provenance' => ['Conflicting catalog identity (refused)', 'tag-st-open'],
];
$riskMeta = ['low' => 'tag-st-resolved', 'medium' => 'tag-st-acked', 'high' => 'tag-st-open'];

layout_header('Fix library', $user);
?>
<link rel="stylesheet" href="assets/css/fleet-screens.css?v=<?= e(MP_ASSET_VER) ?>-fleet5">
<?php mp_page_head('Fix library', [
    'crumbs' => [['Scripts and fixes', 'automation.php']],
    'actions' => static function (): void { ?>
    <!-- Explorer-style view menu (UX sweep #3). Display-only; persisted as localStorage 'mp-lib-view'. -->
    <div class="seg" data-viewmenu role="group" aria-label="Catalog view">
      <button type="button" class="seg-btn" data-view-set="list">List</button>
      <button type="button" class="seg-btn" data-view-set="details">Details</button>
      <button type="button" class="seg-btn" data-view-set="grid">Grid</button>
    </div>
<?php },
]); ?>
<?= mp_tabs('Scripts and fixes', mp_tab_family('scripts', $user), 'library') ?>
<?php mp_script_library_source_nav('built-in'); ?>
<h3>Built in</h3>
<p class="muted small">A curated, versioned catalog of common operational scripts, defined in the Milepost codebase. Review the full body of each entry, then import the ones you want into the script library. <b>Importing only saves them into your Scripts list</b> — nothing is turned on, scheduled, or run; running a script stays a per-device manual action, and scheduling/automation stays behind its master switches and version-bound approval. Every script is written for the agent's execution context: SYSTEM account, non-interactive, hard 5-minute job window (long operations start detached). Re-importing an entry marked "differs" <b>overwrites</b> that library script with the catalog version.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<?php
/* Guided setup bar — the import above starts it; it follows the operator to the Approvals and Automatic
   Fixes pages. Recomputed from live state; it never approves or changes anything itself. */
$mpGuide = mp_guide_current();
if ($mpGuide): ?>
<section class="card mp-guide<?= $mpGuide['done'] ? ' is-done' : '' ?>" id="mp-guide" data-target="<?= e((string)($mpGuide['target'] ?? '')) ?>">
  <a class="mp-guide-x" href="?guide_dismiss=1" title="Stop the tutorial" aria-label="Stop the tutorial">✕</a>
  <div class="card-head"><h3><?= $mpGuide['done'] ? 'All set!' : ('Setting up "' . e($mpGuide['name']) . '" — step ' . (int)$mpGuide['step'] . ' of ' . (int)$mpGuide['total']) ?></h3></div>
  <p class="muted small" style="margin:6px 0"><?= e($mpGuide['text']) ?> <span class="muted"><?= e($mpGuide['detail']) ?></span></p>
  <p style="margin:6px 0"><a class="btn-sm btn-primary" href="<?= e($mpGuide['href']) ?>"><?= e($mpGuide['cta']) ?></a>
  <?php if (!$mpGuide['done']): ?><a class="btn-sm btn-ghost" href="?guide_dismiss=1">Stop guiding me</a><?php endif; ?></p>
</section>
<?php endif; ?>

<?php if ($problems): ?>
<section class="card">
  <div class="card-head"><h3>Catalog validation failed</h3></div>
  <p class="muted small">The built-in catalog definition has problems; importing is disabled until they are fixed in code:</p>
  <ul class="muted small"><?php foreach ($problems as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul>
</section>
<?php else: ?>

<?php foreach ([0,1] as $off): ?>
<form method="post" id="westy-recipe-<?= $off ?>">
  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
  <input type="hidden" name="action" value="westy_recipe_override">
  <input type="hidden" name="disabled" value="<?= $off ?>">
</form>
<?php endforeach; ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
  <input type="hidden" name="action" value="import">

  <?php foreach ($cats as $catKey => $catLabel): $entries = $byCat[$catKey] ?? []; if (!$entries) continue; ?>
  <section class="card">
    <div class="card-head"><h3><?= e($catLabel) ?> <span class="muted small">(<?= count($entries) ?>)</span></h3></div>
    <div class="mp-cat" data-viewtarget>
    <?php foreach ($entries as $e0):
        $resolution = mp_catalog_entry_resolution($e0, $existing['by_key'], $existing['by_name']);
        $st = $resolution['status'];
        [$stLbl, $stCls] = $statusMeta[$st];
        $importable = in_array($st, ['not_imported', 'differs', 'legacy_exact'], true);
    ?>
    <div class="mp-panel" style="margin-top:10px">
      <div class="mp-panel-title">
        <?php if ($importable): ?>
          <label style="display:inline-flex;align-items:center;gap:6px">
            <input type="checkbox" name="keys[]" value="<?= e((string)$e0['key']) ?>">
            <?= e((string)$e0['name']) ?>
          </label>
        <?php else: ?>
          <?= e((string)$e0['name']) ?>
        <?php endif; ?>
        <span class="tag <?= e($riskMeta[(string)$e0['risk_level']]) ?>"><?= e(ucfirst((string)$e0['risk_level'])) ?> risk</span>
        <span class="tag <?= e($stCls) ?>"><?= e($stLbl) ?></span>
      </div>
      <div class="mp-panel-sub muted small"><?= e((string)$e0['description']) ?></div>
      <?php if (isset($recipeRules[$e0['key']])): ?>
        <p class="small">Westy uses this fix for <?= e(implode(' and ', $recipeRules[$e0['key']])) ?>.
        <?php try { $disabled = westy_recipe_override_disabled(db(), $e0['key']); ?>
          <button type="submit" class="btn-sm btn-ghost" form="westy-recipe-<?= $disabled ? 0 : 1 ?>" name="catalog_key" value="<?= e($e0['key']) ?>"><?= $disabled ? 'Allow when the current settings permit' : 'Turn off for Westy' ?></button>
        <?php } catch (Throwable $e) { ?>The fix setting is unavailable.<?php } ?></p>
      <?php endif; ?>
      <details class="mp-adv"><summary>Show the script (<?= e(['powershell' => 'PowerShell', 'cmd' => 'Command Prompt', 'bash' => 'Bash', 'python' => 'Python'][strtolower((string)$e0['language'])] ?? ucfirst((string)$e0['language'])) ?>)</summary>
        <pre style="white-space:pre-wrap;word-break:break-word;overflow:auto;max-height:340px;border:1px solid var(--border,#ccc);padding:8px;border-radius:6px"><?= e((string)$e0['body']) ?></pre>
      </details>
    </div>
    <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>

  <!-- Sticky action bar: stays visible while ticking entries, so importing never requires scrolling
       back down. Uses the shared .mp-sticky-actions class (UX sweep #7). -->
  <section class="card mp-sticky-actions">
    <p class="muted small">Importing only saves scripts into your list — it cannot turn anything on, schedule, or run anything.</p>
    <button class="btn-sm btn-primary">Import selected scripts</button>
  </section>
</form>
<?php endif; ?>
<?php layout_footer();
