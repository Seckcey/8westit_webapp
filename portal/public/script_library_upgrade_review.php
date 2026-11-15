<?php
/** Review a complete unchanged private copy beside one newer frozen publication before replacement. */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/script_community_store.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
require_once __DIR__ . '/../lib/script_library_comparison.php';
require_once __DIR__ . '/../lib/script_community_review_token.php';

enforce_https();
$user = require_admin();

security_headers();
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(405);
    exit('Method not allowed.');
}

$request = mp_script_library_upgrade_review_request(
    $_GET,
    isset($_SERVER['QUERY_STRING']) && is_string($_SERVER['QUERY_STRING'])
        ? $_SERVER['QUERY_STRING']
        : null
);
$result = [
    'ok' => false,
    'reason' => 'invalid_request',
    'error' => 'The replacement review request is invalid.',
];
$httpStatus = empty($request['ok']) ? 400 : 200;

if (!empty($request['ok'])) {
    try {
        $pdo = db();
        $result = mp_community_upgrade_review($pdo, (string)$request['publication_id']);
    } catch (Throwable $e) {
        $result = ['ok' => false, 'reason' => 'storage_unavailable',
            'error' => 'The replacement review is temporarily unavailable.'];
    }
    if (empty($result['ok'])) {
        $reason = (string)($result['reason'] ?? 'storage_unavailable');
        if ($reason === 'not_visible') $httpStatus = 404;
        elseif (in_array($reason, ['actor_not_admin', 'tenant_inactive', 'tenant_mismatch'], true)) $httpStatus = 403;
        elseif (in_array($reason, [
            'local_copy_missing', 'stale_local', 'lineage_mismatch', 'not_forward', 'version_exhausted',
        ], true)) $httpStatus = 409;
        else $httpStatus = 503;
    }
}

$local = !empty($result['ok']) && is_array($result['local'] ?? null) ? $result['local'] : null;
$target = !empty($result['ok']) && is_array($result['target'] ?? null) ? $result['target'] : null;
$upgradeAvailable = is_array($local) && is_array($target)
    && ($result['action'] ?? null) === 'update'
    && ($result['reason'] ?? null) === 'upgrade_available';
$differenceLabels = [];
if (is_array($local) && is_array($target)) {
    foreach ([
        'name' => 'name',
        'description' => 'description',
        'language' => 'language',
        'platform' => 'platform',
        'risk_level' => 'declared risk',
        'review_required' => 'review requirement',
        'source_script_version' => 'source version',
        'catalog_revision' => 'frozen revision',
        'body' => 'script body',
    ] as $field => $label) {
        if (($local[$field] ?? null) !== ($target[$field] ?? null)) $differenceLabels[] = $label;
    }
    $localSignals = is_array($local['risk_signals'] ?? null) ? $local['risk_signals'] : [];
    $targetSignals = is_array($target['risk_signals'] ?? null) ? $target['risk_signals'] : [];
    if ($localSignals !== $targetSignals) $differenceLabels[] = 'derived risk signals';
}
$upgradeEnabled = mp_script_library_upgrade_enabled(cfg('script_community', null));
$upgradeIntent = null;
$upgradeIntentUnavailable = false;
if ($httpStatus === 200 && $upgradeAvailable && $upgradeEnabled) {
    $actorId = mp_community_positive_id($user['id'] ?? null);
    try {
        $tenantId = tenant_require();
        $csrf = csrf_token();
        $issued = $actorId === null ? mp_community_review_token_refusal()
            : mp_community_review_token_issue($_SESSION, $tenantId, $actorId, 'upgrade', [
                'local_script_id' => $local['id'] ?? null,
                'publication_id' => $target['id'] ?? null,
                'local_fingerprint' => $local['fingerprint'] ?? null,
                'catalog_revision' => $target['catalog_revision'] ?? null,
            ], time());
        if (!empty($issued['ok']) && is_string($issued['token'] ?? null)
            && is_string($csrf) && preg_match('/^[0-9a-f]{64}$/D', $csrf) === 1
            && session_write_close() === true && session_status() !== PHP_SESSION_ACTIVE) {
            $upgradeIntent = ['csrf' => $csrf, 'review_token' => $issued['token']];
        } else {
            $upgradeIntentUnavailable = true;
        }
    } catch (Throwable $e) {
        $upgradeIntentUnavailable = true;
    }
}

http_response_code($httpStatus);
$riskCatalogue = mp_script_risk_catalogue();
$renderSignals = static function (array $item) use ($riskCatalogue): void {
    $signals = is_array($item['risk_signals'] ?? null) ? $item['risk_signals'] : [];
    if ($signals === []) {
        ?><span class="tag">derived signals: none detected</span><?php
        return;
    }
    foreach ($signals as $signal) {
        $key = is_string($signal) ? $signal : '';
        $definition = $riskCatalogue[$key] ?? null;
        $label = is_array($definition) ? (string)($definition['label'] ?? $key) : 'Unrecognized signal';
        ?><span class="tag tag-st-acked">signal: <?= e($label) ?></span><?php
    }
};

$comparison = is_array($local) && is_array($target)
    ? mp_script_line_comparison((string)($local['body'] ?? ''), (string)($target['body'] ?? ''))
    : null;

layout_header('Replace private script copy', $user, false, true);
?>
<link rel="stylesheet" href="assets/css/script-comparison.css?v=<?= e(MP_ASSET_VER) ?>-compare1">
<?php mp_page_head('Review private-copy replacement', [
    'crumbs' => [['Scripts and fixes', 'automation.php'], ['Fix library', 'automation.php?tab=library'], ['Shared by others', 'script_library.php?view=community']],
    'summary' => "Compare every script line and the source evidence before choosing whether to replace your tenant's saved copy.",
]); ?>

<?php if (!is_array($local) || !is_array($target)): ?>
  <section class="card">
    <div class="card-head"><h3><?= $httpStatus === 404 ? 'Publication unavailable' : 'Replacement unavailable' ?></h3></div>
    <p class="muted"><?= e($httpStatus === 404
        ? 'That publication is not available to this tenant.'
        : ($httpStatus === 409
            ? 'This tenant does not have an unchanged older private copy that can be safely replaced by this publication.'
            : (string)($result['error'] ?? 'The replacement review is temporarily unavailable.'))) ?></p>
  </section>
<?php else: ?>
  <section class="card">
    <div class="card-head"><h3>Provenance and risk comparison</h3></div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px">
      <div class="mp-panel">
        <div class="mp-panel-title">Current private copy</div>
        <dl class="muted small" style="display:grid;grid-template-columns:max-content 1fr;gap:4px 12px">
          <dt>Local version</dt><dd><?= e((string)($local['version'] ?? '')) ?></dd>
          <dt>Publication</dt><dd><?= e((string)($local['publication_id'] ?? '')) ?></dd>
          <dt>Publisher</dt><dd><?= e('Tenant #' . (string)($local['publisher_tenant_id'] ?? '')) ?></dd>
          <dt>Source version</dt><dd><?= e((string)($local['source_script_version'] ?? '')) ?></dd>
          <dt>Imported</dt><dd><?= e((string)($local['catalog_imported_at'] ?? '')) ?> UTC</dd>
          <dt>Revision</dt><dd style="overflow-wrap:anywhere"><?= e((string)($local['catalog_revision'] ?? '')) ?></dd>
        </dl>
        <p style="display:flex;gap:6px;flex-wrap:wrap">
          <span class="tag">declared risk: <?= e((string)($local['risk_level'] ?? 'unknown')) ?></span>
          <?php $renderSignals($local); ?>
        </p>
      </div>
      <div class="mp-panel">
        <div class="mp-panel-title">New frozen publication</div>
        <dl class="muted small" style="display:grid;grid-template-columns:max-content 1fr;gap:4px 12px">
          <dt>Publication</dt><dd><?= e((string)($target['id'] ?? '')) ?></dd>
          <dt>Publisher</dt><dd><?= e('Tenant #' . (string)($target['publisher_tenant_id'] ?? '')) ?></dd>
          <dt>Source version</dt><dd><?= e((string)($target['source_script_version'] ?? '')) ?></dd>
          <dt>Published</dt><dd><?= e((string)($target['published_at'] ?? '')) ?> UTC</dd>
          <dt>Revision</dt><dd style="overflow-wrap:anywhere"><?= e((string)($target['catalog_revision'] ?? '')) ?></dd>
        </dl>
        <p style="display:flex;gap:6px;flex-wrap:wrap">
          <span class="tag<?= ($local['risk_level'] ?? null) !== ($target['risk_level'] ?? null) ? ' tag-st-open' : '' ?>">declared risk: <?= e((string)($target['risk_level'] ?? 'unknown')) ?></span>
          <?php $renderSignals($target); ?>
        </p>
      </div>
    </div>
    <p class="muted small">The publisher and catalogue lineage match.</p>
    <p class="muted small">Changed evidence:
      <?php if ($differenceLabels === []): ?><span class="tag">none</span><?php endif; ?>
      <?php foreach ($differenceLabels as $label): ?><span class="tag tag-st-acked"><?= e($label) ?></span><?php endforeach; ?>
    </p>
  </section>

  <section class="card">
    <div class="card-head"><h3>Complete body comparison</h3></div>
    <?php if ($comparison['mode'] === 'invalid_utf8'): ?>
    <p class="muted">This script contains characters that cannot be shown; compare it outside Milepost before approving.</p>
    <?php else: ?>
    <?php if ($comparison['line_endings_only']): ?><p class="muted small">Only line endings changed.</p><?php endif; ?>
    <?php if ($comparison['mode'] === 'plain'): ?><p class="muted small">Too long to compare line by line.</p><?php else: ?>
    <p class="muted small">Lines marked − are removed from the current copy. Lines marked + are added in the replacement. Both complete scripts are shown.</p>
    <?php endif; ?>
    <?php if ($comparison['grouped']): ?><p class="muted small">The changed section is large, so its lines are marked together.</p><?php endif; ?>
    <div class="script-comparison">
      <div>
        <h4>Current: <?= e((string)($local['name'] ?? 'Untitled script')) ?></h4>
        <p class="muted small"><?= e((string)($local['description'] ?? '')) ?></p>
        <pre class="script-comparison-body"<?= $comparison['mode'] === 'plain' ? ' style="white-space:pre-wrap"' : '' ?>><code<?= $comparison['mode'] === 'plain' ? ' style="white-space:pre-wrap"' : '' ?>><?php if ($comparison['mode'] === 'plain'): ?><?= htmlspecialchars((string)($local['body'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?php else: ?><?php foreach ($comparison['current'] as $index => $line): ?><span class="script-comparison-line is-<?= e($comparison['current_states'][$index]) ?>"><?= htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span><?= "\n" ?><?php endforeach; ?><?php endif; ?></code></pre>
      </div>
      <div>
        <h4>Replacement: <?= e((string)($target['name'] ?? 'Untitled script')) ?></h4>
        <p class="muted small"><?= e((string)($target['description'] ?? '')) ?></p>
        <pre class="script-comparison-body"<?= $comparison['mode'] === 'plain' ? ' style="white-space:pre-wrap"' : '' ?>><code<?= $comparison['mode'] === 'plain' ? ' style="white-space:pre-wrap"' : '' ?>><?php if ($comparison['mode'] === 'plain'): ?><?= htmlspecialchars((string)($target['body'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?php else: ?><?php foreach ($comparison['replacement'] as $index => $line): ?><span class="script-comparison-line is-<?= e($comparison['replacement_states'][$index]) ?>"><?= htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span><?= "\n" ?><?php endforeach; ?><?php endif; ?></code></pre>
      </div>
    </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-head"><h3>Confirm replacement</h3></div>
    <?php if (!$upgradeAvailable): ?>
      <p class="muted">This private copy already matches the selected publication. Nothing will be changed.</p>
    <?php elseif (is_array($upgradeIntent)): ?>
      <p>This replaces the saved body and metadata in place and increases the local version by one. Every approval for the old version becomes stale. It does not run, schedule, automate, dispatch, or approve the replacement.</p>
      <form method="post" action="script_library_upgrade.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= e((string)$upgradeIntent['csrf']) ?>">
        <input type="hidden" name="action" value="upgrade">
        <input type="hidden" name="review_token" value="<?= e((string)$upgradeIntent['review_token']) ?>">
        <label style="display:block;margin:12px 0">
          <input type="checkbox" name="confirm" value="replace" required>
          I reviewed both complete bodies and want to replace this unchanged private copy.
        </label>
        <button type="submit" class="btn-sm btn-danger">Replace private copy</button>
      </form>
    <?php elseif ($upgradeIntentUnavailable): ?>
      <p class="muted">Replacement is temporarily unavailable. Reload and review both complete bodies again.</p>
    <?php else: ?>
      <p class="muted">Confirmed private-copy upgrades are currently off on this Milepost server.</p>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php layout_footer(true);
