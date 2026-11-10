<?php
/**
 * Milepost Script Library — admin-only review, default-off import/upgrade, and owner-withdrawal surface.
 *
 * Community and Mine reads come only from the tenant-bound, whitelisted store adapters. Built-in
 * entries come from the code-defined catalog. This page displays library evidence and frozen bodies;
 * a literal-true release gate may offer one separately reviewed import. Mine may issue a separately reviewed
 * owner-withdrawal intent even while new imports and publications are off, so containment remains available.
 * This GET route never changes library, approval, schedule, automation, job, or agent state.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/script_community_store.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
require_once __DIR__ . '/../lib/script_community_review_token.php';

enforce_https();
$user = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    security_headers();
    header('Cache-Control: no-store, private, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(405);
    exit('Method not allowed.');
}

$request = mp_script_library_request($_GET, isset($_SERVER['QUERY_STRING'])
    && is_string($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : null);
$view = !empty($request['ok']) ? (string)$request['view'] : 'community';
$mode = !empty($request['ok']) ? (string)$request['mode'] : 'list';
$result = [
    'ok' => false,
    'reason' => 'invalid_request',
    'error' => 'The script-library request is invalid.',
];
$httpStatus = 400;
$importEnabled = false;

if (!empty($request['ok'])) {
    $importEnabled = mp_script_library_import_enabled(cfg('script_community', null));
    if ($view === 'built-in') {
        $catalog = mp_builtin_script_catalog();
        $result = $mode === 'detail'
            ? mp_script_library_builtin_detail($catalog, (string)$request['entry'])
            : mp_script_library_builtin_list($catalog);
    } else {
        try {
            $pdo = db();
            if ($view === 'mine') {
                $result = $mode === 'detail'
                    ? mp_community_mine_detail($pdo, (string)$request['publication'])
                    : mp_community_mine($pdo, $request['before'], 20);
            } else {
                $result = $mode === 'detail'
                    ? mp_community_detail($pdo, (string)$request['publication'])
                    : mp_community_browse($pdo, $request['before'], 20);
            }
        } catch (Throwable $e) {
            $result = [
                'ok' => false,
                'reason' => 'storage_unavailable',
                'error' => 'Community-library storage is unavailable.',
            ];
        }
    }

    if (!empty($result['ok'])) {
        $httpStatus = 200;
    } else {
        $reason = (string)($result['reason'] ?? 'storage_unavailable');
        if ($reason === 'invalid_request') {
            $httpStatus = 400;
        } elseif ($mode === 'detail' && in_array($reason, ['not_visible', 'not_found'], true)) {
            $httpStatus = 404;
        } elseif (in_array($reason, ['actor_not_admin', 'tenant_inactive', 'tenant_mismatch'], true)) {
            $httpStatus = 403;
        } else {
            $httpStatus = 503;
        }
    }
}

$importIntent = null;
$importIntentUnavailable = false;
if ($httpStatus === 200 && $importEnabled && $view === 'community' && $mode === 'detail'
    && is_array($result['publication'] ?? null)) {
    $publication = $result['publication'];
    $actorId = mp_community_positive_id($user['id'] ?? null);
    try {
        $tenantId = tenant_require();
        $csrf = csrf_token();
        $issued = $actorId === null ? mp_community_review_token_refusal()
            : mp_community_review_token_issue($_SESSION, $tenantId, $actorId, 'import', [
                'publication_id' => $publication['id'] ?? null,
                'catalog_revision' => $publication['catalog_revision'] ?? null,
            ], time());
        if (!empty($issued['ok']) && is_string($issued['token'] ?? null)
            && is_string($csrf) && preg_match('/^[0-9a-f]{64}$/D', $csrf) === 1
            && session_write_close() === true && session_status() !== PHP_SESSION_ACTIVE) {
            $importIntent = ['csrf' => $csrf, 'review_token' => $issued['token']];
        } else {
            $importIntentUnavailable = true;
        }
    } catch (Throwable $e) {
        $importIntentUnavailable = true;
    }
}

$withdrawIntent = null;
$withdrawIntentUnavailable = false;
if ($httpStatus === 200 && $view === 'mine' && $mode === 'detail'
    && is_array($result['publication'] ?? null) && empty($result['publication']['withdrawn'])) {
    $publication = $result['publication'];
    $actorId = mp_community_positive_id($user['id'] ?? null);
    try {
        $tenantId = tenant_require();
        $csrf = csrf_token();
        $issued = $actorId === null ? mp_community_review_token_refusal()
            : mp_community_review_token_issue($_SESSION, $tenantId, $actorId, 'withdraw', [
                'publication_id' => $publication['id'] ?? null,
                'catalog_revision' => $publication['catalog_revision'] ?? null,
            ], time());
        if (!empty($issued['ok']) && is_string($issued['token'] ?? null)
            && is_string($csrf) && preg_match('/^[0-9a-f]{64}$/D', $csrf) === 1
            && session_write_close() === true && session_status() !== PHP_SESSION_ACTIVE) {
            $withdrawIntent = ['csrf' => $csrf, 'review_token' => $issued['token']];
        } else {
            $withdrawIntentUnavailable = true;
        }
    } catch (Throwable $e) {
        $withdrawIntentUnavailable = true;
    }
}

http_response_code($httpStatus);
$riskCatalogue = mp_script_risk_catalogue();
$tabs = [
    'community' => ['Community', 'Shared by other tenants'],
    'mine' => ['Mine', 'This tenant\'s publication history'],
    'built-in' => ['Built-in', 'Milepost-maintained scripts'],
];

$renderRisk = static function (array $item) use ($riskCatalogue): void {
    $declared = (string)($item['risk_level'] ?? 'unknown');
    $class = $declared === 'low' ? 'tag-st-resolved' : ($declared === 'high' ? 'tag-st-open' : 'tag-st-acked');
    ?><span class="tag <?= e($class) ?>">declared risk: <?= e($declared) ?></span><?php
    $signals = is_array($item['risk_signals'] ?? null) ? $item['risk_signals'] : [];
    if ($signals === []) {
        ?><span class="tag">derived signals: none detected</span><?php
        return;
    }
    foreach ($signals as $signal) {
        $key = is_string($signal) ? $signal : '';
        $label = is_array($riskCatalogue[$key] ?? null)
            ? (string)($riskCatalogue[$key]['label'] ?? $key)
            : 'Unrecognized signal';
        ?><span class="tag tag-st-acked">signal: <?= e($label) ?></span><?php
    }
};

$detailHref = static function (string $activeView, array $item): string {
    if ($activeView === 'built-in') {
        return 'script_library.php?view=built-in&entry=' . rawurlencode((string)($item['key'] ?? ''));
    }
    return 'script_library.php?view=' . rawurlencode($activeView)
        . '&publication=' . rawurlencode((string)($item['id'] ?? ''));
};

layout_header('Script Library', $user, false, true);
?>
<div class="page-head">
  <h2>Script Library</h2>
  <a class="btn-sm btn-ghost" href="automation.php">Back to Scripts and fixes</a>
</div>
<p class="page-sub">Scripts built in to Milepost, and scripts other Milepost companies have shared.</p>

<section class="card">
  <div class="seg" role="navigation" aria-label="Script Library views">
    <?php foreach ($tabs as $tabKey => [$tabLabel, $tabTitle]): ?>
      <a class="seg-btn<?= $view === $tabKey ? ' is-on' : '' ?>"
         href="script_library.php?view=<?= e($tabKey) ?>"
         title="<?= e($tabTitle) ?>"
         <?= $view === $tabKey ? 'aria-current="page"' : '' ?>><?= e($tabLabel) ?></a>
    <?php endforeach; ?>
  </div>
  <p class="muted small" style="margin:10px 0 0">
    A shared script cannot run directly. Saving makes a private copy for your company; saving does not run it or
    approve it for scheduled or automatic use. Administrators can still run a saved script on one computer after confirming.
  </p>
</section>

<?php if (empty($result['ok'])): ?>
  <section class="card">
    <div class="card-head"><h3><?= $httpStatus === 404 ? 'Publication unavailable' : 'Script Library unavailable' ?></h3></div>
    <p class="muted"><?= e($httpStatus === 404
        ? 'That publication is not available in this view.'
        : (string)($result['error'] ?? 'The requested library view is unavailable.')) ?></p>
  </section>
<?php elseif ($mode === 'detail'): $item = is_array($result['publication'] ?? null) ? $result['publication'] : []; ?>
  <section class="card">
    <div class="card-head">
      <div>
        <h3><?= e((string)($item['name'] ?? 'Untitled script')) ?></h3>
        <p class="muted small" style="margin:4px 0 0"><?= e((string)($item['description'] ?? '')) ?></p>
      </div>
      <a class="btn-sm btn-ghost" href="script_library.php?view=<?= e($view) ?>">Back to <?= e($tabs[$view][0]) ?></a>
    </div>
    <p style="display:flex;gap:6px;flex-wrap:wrap">
      <?php $renderRisk($item); ?>
      <span class="tag"><?= e((string)($item['language'] ?? 'unknown')) ?></span>
      <span class="tag"><?= e((string)($item['platform'] ?? 'unknown')) ?></span>
      <?php if (!empty($item['review_required'])): ?><span class="tag tag-st-acked">review required</span><?php endif; ?>
      <?php if ($view === 'mine' && !empty($item['withdrawn'])): ?><span class="tag tag-st-open">withdrawn</span><?php endif; ?>
    </p>
    <?php if ($view !== 'built-in'): ?>
      <p class="muted small"><?= $view === 'mine' ? 'Shared by your company' : 'Shared by another Milepost company' ?><?php if (!empty($item['published_at'])): ?> on <span data-utc="<?= e(substr((string)$item['published_at'], 0, 16)) ?>"><?= e((string)$item['published_at']) ?> UTC</span><?php endif; ?>.</p>
      <details class="mp-adv"><summary>Technical details</summary>
      <dl class="muted small" style="display:grid;grid-template-columns:max-content 1fr;gap:4px 12px">
        <dt>Publication</dt><dd><?= e((string)($item['id'] ?? '')) ?></dd>
        <dt>Publisher</dt><dd><?= e('Tenant #' . (string)($item['publisher_tenant_id'] ?? '')) ?></dd>
        <dt>Source version</dt><dd><?= e((string)($item['source_script_version'] ?? '')) ?></dd>
        <dt>Published</dt><dd><?= e((string)($item['published_at'] ?? '')) ?> UTC</dd>
        <dt>Revision</dt><dd style="overflow-wrap:anywhere"><?= e((string)($item['catalog_revision'] ?? '')) ?></dd>
        <?php if ($view === 'mine' && !empty($item['withdrawn'])): ?>
          <dt>Withdrawn</dt><dd><?= e((string)($item['withdrawn_at'] ?? '')) ?> UTC</dd>
          <dt>Reason</dt><dd><?= e((string)($item['withdrawal_reason'] ?? '')) ?></dd>
        <?php endif; ?>
      </dl>
      </details>
    <?php else: ?>
      <p class="muted small">Category: <?= e((string)($item['category'] ?? '')) ?> · catalog key: <?= e((string)($item['key'] ?? '')) ?></p>
    <?php endif; ?>
    <h4>Script</h4>
    <pre style="white-space:pre-wrap;word-break:break-word;overflow:auto;max-height:520px;border:1px solid var(--border,#ccc);padding:10px;border-radius:6px"><?= e((string)($item['body'] ?? '')) ?></pre>
    <p class="muted small">Declared risk and derived signals are review evidence, not an approval or a safety verdict.</p>
    <?php if ($view === 'community'): ?>
      <div class="mp-panel" style="margin-top:14px">
        <div class="mp-panel-title">Save a private copy for your company</div>
        <?php if (is_array($importIntent)): ?>
          <p class="muted small">This copies the exact reviewed revision only. Import does not run the copy or approve it for scheduled or automatic use. Administrators can still run saved scripts manually from a device after confirming that action.</p>
          <form method="post" action="script_library_import.php" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= e((string)$importIntent['csrf']) ?>">
            <input type="hidden" name="action" value="import">
            <input type="hidden" name="review_token" value="<?= e((string)$importIntent['review_token']) ?>">
            <button type="submit" class="btn-sm btn-primary">Save reviewed private copy</button>
          </form>
        <?php elseif ($importIntentUnavailable): ?>
          <p class="muted small">Import is temporarily unavailable. Reload and review the current publication before trying again.</p>
        <?php else: ?>
          <p class="muted small">Tenant-to-tenant import is currently off on this Milepost server.</p>
        <?php endif; ?>
        <p class="muted small" style="margin-top:10px">
          Already saved an older private copy?
          <a href="script_library_upgrade_review.php?publication=<?= e(rawurlencode((string)($item['id'] ?? ''))) ?>">Review a confirmed replacement</a>.
        </p>
      </div>
    <?php endif; ?>
    <?php if ($view === 'mine' && empty($item['withdrawn'])): ?>
      <div class="mp-panel" style="margin-top:14px">
        <div class="mp-panel-title">Withdraw this publication</div>
        <?php if (is_array($withdrawIntent)): ?>
          <p class="muted small">Withdrawal immediately removes this publication from Community discovery and new imports. It cannot be reversed, and it does not delete private copies another tenant already saved.</p>
          <form method="post" action="script_library_withdraw.php" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= e((string)$withdrawIntent['csrf']) ?>">
            <input type="hidden" name="action" value="withdraw">
            <input type="hidden" name="review_token" value="<?= e((string)$withdrawIntent['review_token']) ?>">
            <label>Reason
              <select name="reason_code" required>
                <option value="" selected disabled>Choose a reason</option>
                <option value="safety_concern">Safety concern</option>
                <option value="incorrect_behavior">Incorrect behavior</option>
                <option value="superseded">Replaced by a newer publication</option>
                <option value="no_longer_supported">No longer supported</option>
              </select>
            </label>
            <button type="submit" class="btn-sm btn-danger">Withdraw publication</button>
          </form>
        <?php elseif ($withdrawIntentUnavailable): ?>
          <p class="muted small">Withdrawal is temporarily unavailable. Reload and review the current publication before trying again.</p>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>
<?php else: $items = is_array($result['items'] ?? null) ? $result['items'] : []; ?>
  <section class="card">
    <div class="card-head"><h3><?= e($tabs[$view][0]) ?> <span class="muted small">(<?= count($items) ?> on this page)</span></h3></div>
    <?php if ($items === []): ?>
      <div class="mp-empty"><?= e($view === 'mine'
          ? 'This tenant has no publication history.'
          : ($view === 'community' ? 'No shared publications are currently visible.' : 'No built-in scripts are available.')) ?></div>
    <?php else: ?>
      <?php foreach ($items as $item): if (!is_array($item)) continue; ?>
        <article class="mp-panel" style="margin-top:10px">
          <div class="mp-panel-title">
            <a href="<?= e($detailHref($view, $item)) ?>"><?= e((string)($item['name'] ?? 'Untitled script')) ?></a>
            <?php $renderRisk($item); ?>
            <?php if ($view === 'mine' && !empty($item['withdrawn'])): ?><span class="tag tag-st-open">withdrawn</span><?php endif; ?>
          </div>
          <div class="mp-panel-sub muted small"><?= e((string)($item['description'] ?? '')) ?></div>
          <div class="muted small" style="margin-top:6px">
            <?= e((string)($item['language'] ?? 'unknown')) ?> · <?= e((string)($item['platform'] ?? 'unknown')) ?>
            <?php if ($view !== 'built-in'): ?>
              · <?= e('Tenant #' . (string)($item['publisher_tenant_id'] ?? '')) ?>
              · <?= e((string)($item['published_at'] ?? '')) ?> UTC
            <?php else: ?>
              · <?= e((string)($item['category'] ?? '')) ?>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
    <?php $next = $result['next_before_id'] ?? null; if (is_string($next) && $next !== ''): ?>
      <p style="margin-top:12px"><a class="btn-sm btn-ghost" href="script_library.php?view=<?= e($view) ?>&amp;before=<?= e(rawurlencode($next)) ?>">Older publications</a></p>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php layout_footer(true);
