<?php
/**
 * The first-run route, one component for every place that shows it: Home (a workspace with no computer
 * yet) and Get set up (a new MSP). Add a client, connect its first computer, invite the team.
 * Presentation only; the caller decides when to show it and reads the facts.
 *
 * Inputs: bool $canAddClient (administrator); bool $clientsKnown (the client list loaded);
 * bool $hasClient (at least one client can take a computer, so step 1 is done; only meaningful when
 * $clientsKnown); string $inviteUrl (8 West ID's people page). Uses e() from render.php.
 *
 * Optional array $route, every key optional, so a caller that passes nothing gets the plain route:
 *   client_href    where "Add client" goes (default clients.php?add=1)
 *   computer_href  where step 2's button goes (default deploy.php; a caller that knows the client or a
 *                  setup link passes that address, so the person is not asked again)
 *   client_name    the client step 1 made, shown under the done step
 *   link_ready     a setup link exists and no computer has checked in: step 2 says it is waiting and
 *                  its button continues that link
 *   computer_done  a computer has checked in: step 2 is done
 *   tour           mark the current step's button as the guided tour's target (when steps 1 and 2 are
 *                  done, the one step left: inviting the team), so the target always exists
 *   label          the list's accessible name
 */
declare(strict_types=1);
$clientsKnown = $clientsKnown ?? true;
$route = (isset($route) && is_array($route) ? $route : []) + [
    'client_href' => 'clients.php?add=1', 'computer_href' => 'deploy.php', 'client_name' => '',
    'link_ready' => false, 'computer_done' => false, 'tour' => false, 'label' => 'First steps',
];
$firstDone = $clientsKnown && $hasClient;
$firstNow = $clientsKnown && !$hasClient;
$secondDone = $firstDone && !empty($route['computer_done']);
$secondNow = $firstDone && !$secondDone;
$waiting = $secondNow && !empty($route['link_ready']);
$tourTarget = !empty($route['tour']) ? ' data-mp-tour="onboarding-navigate"' : '';
?>
<ol class="mp-route" aria-label="<?= e($route['label']) ?>" data-home-first-steps>
  <li class="<?= $firstDone ? 'is-done' : ($firstNow ? 'is-now' : '') ?>">
    <span class="mp-route-mark" aria-hidden="true"><?= $firstDone ? '✓' : '1' ?></span>
    <div class="mp-route-copy">
      <b><?php if ($firstDone): ?><span class="sr-only">Done: </span><?php endif; ?>Add a client</b>
      <?php if ($firstDone && (string)$route['client_name'] !== ''): ?><p><?= e($route['client_name']) ?></p>
      <?php else: ?><p>A client is a business you support.</p><?php endif; ?>
      <?php if (!$clientsKnown): ?><p class="mp-route-note">The client list could not load. Refresh to try again.</p>
      <?php elseif (!$firstDone && !$canAddClient): ?><p class="mp-route-note">Ask an administrator to add the client first.</p><?php endif; ?>
    </div>
    <?php if ($firstNow && $canAddClient): ?><a class="btn-primary btn-sm" href="<?= e($route['client_href']) ?>"<?= $tourTarget ?>>Add client</a><?php endif; ?>
  </li>
  <li class="<?= $secondDone ? 'is-done' : ($secondNow ? 'is-now' : '') ?>">
    <span class="mp-route-mark" aria-hidden="true"><?= $secondDone ? '✓' : '2' ?></span>
    <div class="mp-route-copy">
      <b><?php if ($secondDone): ?><span class="sr-only">Done: </span><?php endif; ?>Connect its first computer</b>
      <?php if ($secondDone): ?><p>Your first computer has checked in.</p>
      <?php elseif ($waiting): ?><p>Waiting for the first computer to check in.</p>
      <?php else: ?><p>About five minutes on a Windows PC.</p><?php endif; ?>
    </div>
    <?php if (!$secondDone): ?><a class="<?= $secondNow ? 'btn-primary' : 'btn-ghost' ?> btn-sm" href="<?= e($route['computer_href']) ?>"<?= $secondNow ? $tourTarget : '' ?>><?= $waiting ? 'Continue setup' : 'Add computer' ?></a><?php endif; ?>
  </li>
  <li>
    <span class="mp-route-mark" aria-hidden="true">3</span>
    <div class="mp-route-copy">
      <b>Invite your team <span class="tag">Optional</span></b>
      <p>Each person signs in with their own 8 West ID account.</p>
    </div>
    <?php if ($canAddClient): ?><a class="btn-ghost btn-sm" href="<?= e($inviteUrl) ?>" rel="noopener"<?= $secondDone ? $tourTarget : '' ?>>Invite a teammate</a><?php endif; ?>
  </li>
</ol>
