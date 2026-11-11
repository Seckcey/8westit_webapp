<?php
/** Home-only presentation; the caller supplies operator-scoped history and current presence. */
declare(strict_types=1);
?>
<section class="home-panel home-recent" aria-labelledby="home-recent-title">
  <div class="home-panel-heading"><h2 id="home-recent-title">Recently connected</h2><a href="computers.php">All computers</a></div>
  <?php if (!$recentEndpointsAvailable): ?>
  <div class="home-no-work" role="status"><h3>Recent computers could not load.</h3><p><a href="index.php">Refresh Home</a> to try again, or open <a href="computers.php">all computers</a>.</p></div>
  <?php elseif ($recentEndpoints === []): ?>
  <div class="home-no-work"><h3>No recent connections yet.</h3><p>Computers you connect to will appear here for quick access.</p><a class="btn btn-ghost" href="computers.php">All computers</a></div>
  <?php else: ?>
  <ol class="home-recent-list" aria-label="Your most recently accessed computers">
    <?php foreach ($recentEndpoints as $endpoint):
        $name = $endpoint['display_name'] ?: $endpoint['hostname'];
        $online = !empty($endpoint['_online']);
        $canRemote = in_array($user['role'] ?? '', ['admin', 'tech'], true);
    ?>
    <li class="home-recent-row">
      <div class="home-recent-copy">
        <a class="home-recent-name" href="agent.php?id=<?= (int)$endpoint['id'] ?>"><?= e($name) ?></a>
        <p><?= e($endpoint['client_name'] ?: 'Not linked to a client yet') ?></p>
        <p class="home-recent-meta"><span class="home-recent-status <?= $online ? 'is-online' : '' ?>"><?= $online ? 'Online' : 'Offline' ?></span><span>Opened <?= e(time_ago($endpoint['last_opened_at'])) ?></span></p>
      </div>
      <a class="btn btn-ghost home-recent-open" href="<?= $canRemote ? 'remote.php' : 'agent.php' ?>?id=<?= (int)$endpoint['id'] ?>"><?= $online && $canRemote ? 'Connect' : 'Open' ?><span class="sr-only">: <?= e($name) ?></span></a>
    </li>
    <?php endforeach; ?>
  </ol>
  <p class="home-report-note">The five computers you last opened with remote access. Status as of this page load. <a href="index.php">Refresh</a></p>
  <?php endif; ?>
</section>
