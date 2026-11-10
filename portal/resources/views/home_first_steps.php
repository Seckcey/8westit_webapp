<?php
/**
 * Home's first-run steps for a workspace with no computer yet: add a client, connect its first
 * computer, invite the team. Presentation only; the caller decides when to show it.
 *
 * Inputs: bool $canAddClient (administrator); bool $clientsKnown (the client list loaded);
 * bool $hasClient (at least one client can take a computer, so step 1 is done; only meaningful when
 * $clientsKnown); string $inviteUrl (8 West ID's people page). Uses e() from render.php.
 */
declare(strict_types=1);
$clientsKnown = $clientsKnown ?? true;
$firstDone = $clientsKnown && $hasClient;
$firstNow = $clientsKnown && !$hasClient;
?>
<ol class="home-route" aria-label="First steps" data-home-first-steps>
  <li class="<?= $firstDone ? 'is-done' : ($firstNow ? 'is-now' : '') ?>">
    <span class="home-route-mark" aria-hidden="true"><?= $firstDone ? '✓' : '1' ?></span>
    <div class="home-route-copy">
      <b><?php if ($firstDone): ?><span class="sr-only">Done: </span><?php endif; ?>Add a client</b>
      <p>A client is a business you support.</p>
      <?php if (!$clientsKnown): ?><p class="home-route-note">The client list could not load. Refresh to try again.</p>
      <?php elseif (!$firstDone && !$canAddClient): ?><p class="home-route-note">Ask an administrator to add the client first.</p><?php endif; ?>
    </div>
    <?php if ($firstNow && $canAddClient): ?><a class="btn-primary btn-sm" href="clients.php?add=1">Add client</a><?php endif; ?>
  </li>
  <li class="<?= $firstDone ? 'is-now' : '' ?>">
    <span class="home-route-mark" aria-hidden="true">2</span>
    <div class="home-route-copy">
      <b>Connect its first computer</b>
      <p>Choose the client, then follow the setup steps on that computer.</p>
    </div>
    <a class="<?= $firstDone ? 'btn-primary' : 'btn-ghost' ?> btn-sm" href="deploy.php">Add computer</a>
  </li>
  <li>
    <span class="home-route-mark" aria-hidden="true">3</span>
    <div class="home-route-copy">
      <b>Invite your team <span class="tag">Optional</span></b>
      <p>Each person signs in with their own 8 West ID account.</p>
    </div>
    <?php if ($canAddClient): ?><a class="btn-ghost btn-sm" href="<?= e($inviteUrl) ?>" rel="noopener">Invite a teammate</a><?php endif; ?>
  </li>
</ol>
