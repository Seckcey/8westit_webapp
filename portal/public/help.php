<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/help_page.php';
require_once __DIR__.'/../lib/help_votes.php';

enforce_https();
$user = require_login('help.php');
header('Cache-Control: no-store, private');
if (mp_help_audiences($user) === []) {
    http_response_code(403);
    exit('Unavailable');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed');
}

$csrf = csrf_token();
$query = '';
$searchError = false;
if ($method === 'POST') {
    // Keep a rejected search on the Help page, with the same session-issued token as other forms.
    if (count($_POST) === 2 && $_FILES === [] && is_string($_POST['q'] ?? null)
        && is_string($_POST['csrf'] ?? null) && hash_equals($csrf, $_POST['csrf'])) {
        $query = help_catalog_search_query($_POST['q']);
    } else {
        $searchError = true;
    }
}

$articles = mp_help_set($user);
$votes = null;
if ($articles !== []) {
    try {
        $pdo = db();
        if (mp_help_votes_ready($pdo)) $votes = mp_help_votes_for($pdo, tenant_require(), (int)$user['id']);
    } catch (Throwable $error) {
        error_log('[mp-help-vote] request_failed type='.$error::class);
    }
}
$sections = [
    'milepost' => ['title' => 'Milepost', 'apps' => ['milepost' => '']],
    'desk' => ['title' => 'Safeharbor desk', 'apps' => ['safeharbor' => '']],
    'customer' => ['title' => 'Guides for your clients', 'apps' => [
        'id' => '8 West ID', 'safeharbor' => 'Safeharbor portal', 'companion' => 'Westy Companion',
        'milepost' => 'Milepost', 'coastmark' => 'Coastmark', 'all' => 'All apps',
    ]],
];
$groups = [];
foreach ($articles as $article) {
    $groups[$article['section']][$article['app']][] = $article;
}

layout_header('Help', $user);
mp_page_head('Help', ['summary' => 'Step-by-step guides for Milepost, the Safeharbor desk and the apps your clients use.']);
?>
<div class="mp-help">
<form class="card mp-help-search" method="post" action="help.php" role="search">
  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
  <label for="help-q">Search help</label>
  <input type="search" name="q" id="help-q" maxlength="100" autocomplete="off" value="<?= e($query) ?>">
  <button class="btn-primary" type="submit">Search</button>
</form>
<?php if ($searchError): ?><p role="alert">Search could not run. Reload the page and try again.</p><?php endif; ?>
<?php if ($articles === []): ?>
<p>Help is unavailable right now.</p>
<?php else: ?>
<?php if ($query !== ''): $results = help_catalog_search($articles, $query, 10); ?>
<section class="card" id="help-results" aria-live="polite">
  <h2>Search results</h2>
  <?php if ($results === []): ?>
  <p>No guide matches that. Try different words, or ask Westy.</p>
  <?php else: ?>
  <ul>
  <?php foreach ($results as $result): ?>
    <li><a href="<?= e($result['href']) ?>"><?= e($result['title']) ?></a><p><?= e($result['summary']) ?></p></li>
  <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php endif; ?>
<nav class="card" aria-label="Contents">
  <h2>Contents</h2>
  <ul>
  <?php foreach ($sections as $section => $info): ?>
    <li><a href="#help.<?= e($section) ?>"><?= e($info['title']) ?></a></li>
  <?php endforeach; ?>
  </ul>
</nav>
<?php foreach ($sections as $section => $info): ?>
<section class="card" id="help.<?= e($section) ?>">
  <h2><?= e($info['title']) ?></h2>
  <?php if (empty($groups[$section])): ?>
  <p class="muted">No guides are available here yet.</p>
  <?php endif; ?>
  <?php foreach ($info['apps'] as $app => $subhead):
      if (empty($groups[$section][$app])) continue; ?>
  <?php if ($subhead !== ''): ?><h3><?= e($subhead) ?></h3><?php endif; ?>
  <?php foreach ($groups[$section][$app] as $article): ?>
  <article id="<?= e($article['id']) ?>">
    <?php if ($subhead === ''): ?>
    <h3><?= e($article['title']) ?></h3>
    <?php else: ?>
    <h4><?= e($article['title']) ?></h4>
    <?php endif; ?>
    <?php if ($section === 'customer'): ?><p class="muted"><?= e(mp_help_customer_audience($article['audience'])) ?></p><?php endif; ?>
    <?php if ($section === 'milepost' && $article['id'] === 'mp-autonomy'): ?>
    <p>Open <strong>Autonomy</strong> for the client. Under <strong>Westy fixes alerts automatically</strong>,
      an administrator can choose <strong>Turn on</strong> when the server's automatic-fixes master switch is on and an active sponsor has accepted responsibility.
      This clears a client Stop and allows tested fixes. Windows updates and commands Westy writes keep their saved levels.</p>
    <p>Administrators and technicians can choose <strong>Turn off</strong> to require approval for changes and cancel tested fixes waiting to start.
      Read-only checks keep their saved level. The card shows how many alerts Westy fixed this week and which handoffs still need a person.</p>
    <p>Open <strong>Advanced</strong> for the individual settings described below. <strong>Custom</strong> means those settings differ from both switch positions.</p>
    <?php endif; ?>
    <?= mp_help_body_html($article['body']) ?>
    <?php if ($votes !== null): $vote = $votes[$article['id']] ?? null; ?>
    <fieldset class="mp-help-vote">
      <legend>Was this helpful?</legend>
      <button type="button" class="btn-ghost btn-sm" data-helpful="1" aria-pressed="<?= $vote === true ? 'true' : 'false' ?>">Yes</button>
      <button type="button" class="btn-ghost btn-sm" data-helpful="0" aria-pressed="<?= $vote === false ? 'true' : 'false' ?>">No</button>
      <span role="status"></span>
    </fieldset>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
  <?php endforeach; ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
</div>
<?php if ($votes !== null): ?><script src="assets/js/help.js?v=<?= e(MP_ASSET_VER) ?>" defer></script><?php endif; ?>
<?php layout_footer(); ?>
