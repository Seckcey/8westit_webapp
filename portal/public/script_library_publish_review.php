<?php
/** Review one exact tenant-owned script version before an optional, default-off Community publication. */
declare(strict_types=1);

require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/scripts.php';
require_once __DIR__ . '/../lib/automation_approval.php';
require_once __DIR__ . '/../lib/script_audit.php';
require_once __DIR__ . '/../lib/script_community.php';
require_once __DIR__ . '/../lib/script_library_surface.php';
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

$request = mp_script_library_publish_review_request(
    $_GET,
    isset($_SERVER['QUERY_STRING']) && is_string($_SERVER['QUERY_STRING'])
        ? $_SERVER['QUERY_STRING']
        : null
);
$script = null;
$approval = ['state' => '', 'fingerprint' => '', 'script_state' => ''];
$eligibility = ['ok' => false, 'reason' => 'invalid_request', 'error' => 'The share request is invalid.'];
$httpStatus = empty($request['ok']) ? 400 : 200;

if (!empty($request['ok'])) {
    try {
        $tenantId = tenant_require();
        $script = script_get((int)$request['script_id']);
        if (!is_array($script)) {
            $httpStatus = 404;
            $eligibility = ['ok' => false, 'reason' => 'not_found', 'error' => 'That script is unavailable.'];
        } else {
            $approval = automation_approval_state('script', (int)$request['script_id'], false);
            $displayedFingerprint = automation_approval_script_fingerprint($script);
            $approvalFingerprint = $approval['fingerprint'] ?? null;
            if (!is_string($approvalFingerprint) || preg_match('/^[0-9a-f]{64}$/D', $approvalFingerprint) !== 1
                || $displayedFingerprint === '' || !hash_equals($displayedFingerprint, $approvalFingerprint)) {
                $eligibility = [
                    'ok' => false,
                    'reason' => 'stale_review',
                    'error' => 'The script changed while its review evidence was gathered. Reload before sharing.',
                ];
            } else {
                $eligibility = mp_community_publish_eligibility(
                    $script,
                    $tenantId,
                    (string)($approval['state'] ?? '')
                );
            }
        }
    } catch (Throwable $e) {
        $httpStatus = 503;
        $script = null;
        $eligibility = [
            'ok' => false,
            'reason' => 'storage_unavailable',
            'error' => 'The script review is temporarily unavailable.',
        ];
    }
}

$publishEnabled = mp_script_library_publish_enabled(cfg('script_community', null));
$publishIntent = null;
$publishIntentUnavailable = false;
if ($httpStatus === 200 && !empty($eligibility['ok']) && $publishEnabled && is_array($script)) {
    $actorId = mp_community_positive_id($user['id'] ?? null);
    try {
        $tenantId = tenant_require();
        $csrf = csrf_token();
        $issued = $actorId === null ? mp_community_review_token_refusal()
            : mp_community_review_token_issue($_SESSION, $tenantId, $actorId, 'publish', [
                'source_script_id' => $script['id'] ?? null,
                'source_fingerprint' => $approval['fingerprint'] ?? null,
            ], time());
        if (!empty($issued['ok']) && is_string($issued['token'] ?? null)
            && is_string($csrf) && preg_match('/^[0-9a-f]{64}$/D', $csrf) === 1
            && session_write_close() === true && session_status() !== PHP_SESSION_ACTIVE) {
            $publishIntent = ['csrf' => $csrf, 'review_token' => $issued['token']];
        } else {
            $publishIntentUnavailable = true;
        }
    } catch (Throwable $e) {
        $publishIntentUnavailable = true;
    }
}

http_response_code($httpStatus);
$riskCatalogue = mp_script_risk_catalogue();
$signals = is_array($script) ? mp_script_risk_signals((string)($script['body'] ?? '')) : [];
layout_header('Share script', $user, false, true);
?>
<?php mp_page_head('Review before sharing', [
    'crumbs' => [['Scripts and fixes', 'automation.php'], ['Fix library', 'automation.php?tab=library']],
    'summary' => 'A publication is a frozen copy that other Milepost tenants may review and save privately.',
]); ?>

<?php if (!is_array($script)): ?>
  <section class="card">
    <div class="card-head"><h3><?= $httpStatus === 404 ? 'Script unavailable' : 'Share review unavailable' ?></h3></div>
    <p class="muted"><?= e((string)$eligibility['error']) ?></p>
  </section>
<?php else: ?>
  <section class="card">
    <div class="card-head"><div>
      <h3><?= e((string)($script['name'] ?? 'Untitled script')) ?></h3>
      <p class="muted small" style="margin:4px 0 0"><?= e((string)($script['description'] ?? '')) ?></p>
    </div></div>
    <p style="display:flex;gap:6px;flex-wrap:wrap">
      <span class="tag">version <?= e((string)($script['version'] ?? '')) ?></span>
      <span class="tag"><?= e((string)($script['language'] ?? 'unknown')) ?></span>
      <span class="tag">declared risk: <?= e((string)($script['risk_level'] ?? 'not set')) ?></span>
      <span class="tag">approval: <?= e((string)($approval['state'] ?? 'unavailable')) ?></span>
      <?php if ($signals === []): ?><span class="tag">derived signals: none detected</span><?php endif; ?>
      <?php foreach ($signals as $signal): $definition = $riskCatalogue[(string)$signal] ?? null; ?>
        <span class="tag tag-st-acked">signal: <?= e(is_array($definition) ? (string)($definition['label'] ?? $signal) : 'Unrecognized signal') ?></span>
      <?php endforeach; ?>
    </p>
    <h4>Exact script body</h4>
    <pre style="white-space:pre-wrap;word-break:break-word;overflow:auto;max-height:520px;border:1px solid var(--border,#ccc);padding:10px;border-radius:6px"><?= e((string)($script['body'] ?? '')) ?></pre>
    <p class="muted small">Risk labels and detected signals are review evidence, not a safety promise. Publishing does not run, schedule, automate, or approve a script for another tenant.</p>

    <div class="mp-panel" style="margin-top:14px">
      <div class="mp-panel-title">Share this exact approved version</div>
      <?php if (is_array($publishIntent)): ?>
        <p class="muted small">Only this reviewed version will be frozen. Later edits require a new approval and a new publication.</p>
        <form method="post" action="script_library_publish.php" autocomplete="off">
          <input type="hidden" name="csrf" value="<?= e((string)$publishIntent['csrf']) ?>">
          <input type="hidden" name="action" value="publish">
          <input type="hidden" name="review_token" value="<?= e((string)$publishIntent['review_token']) ?>">
          <button type="submit" class="btn-sm btn-primary">Publish reviewed version</button>
        </form>
      <?php elseif ($publishIntentUnavailable): ?>
        <p class="muted small">Publishing is temporarily unavailable. Reload and review the current script before trying again.</p>
      <?php elseif (empty($eligibility['ok'])): ?>
        <p class="muted small"><?= e((string)$eligibility['error']) ?></p>
        <p class="muted small">Set a risk level in the script editor, then approve that exact version on the Approvals page.</p>
      <?php else: ?>
        <p class="muted small">Tenant-to-tenant publishing is currently off on this Milepost server.</p>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>
<?php layout_footer(true);
