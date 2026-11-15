<?php
/**
 * Home's one-time "Find your way around" card (audit D, D11): the four places a person new to Milepost
 * needs first, each one click away. "Got it" puts it away for good (public/find_your_way.php).
 * Presentation only; Home decides who sees it.
 *
 * Input: ?array $findYourWayComputer, the computer whose page the second row opens (['id' => int,
 * 'name' => string]), or null when there is none yet, and the row opens All computers instead.
 * Uses e(), mp_nav_icon() and csrf_token() from render.php.
 */
declare(strict_types=1);
$wayComputer = isset($findYourWayComputer) && is_array($findYourWayComputer) && (int)($findYourWayComputer['id'] ?? 0) > 0
    ? $findYourWayComputer : null;
?>
<section class="home-panel home-find-way" aria-labelledby="home-find-way-title" data-home-find-way>
  <div class="home-panel-heading"><h2 id="home-find-way-title">Find your way around</h2>
    <form method="post" action="find_your_way.php"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><button type="submit" class="btn btn-ghost btn-sm">Got it</button></form>
  </div>
  <article class="home-work-row">
    <span class="home-work-icon is-neutral" aria-hidden="true"><?= mp_nav_icon('alerts') ?></span>
    <div class="home-work-copy"><h3>Needs attention</h3>
      <p>What needs you now: alerts, computers that stopped checking in, waiting updates and commands that failed.</p></div>
    <a class="btn btn-ghost btn-sm home-review" href="work_queue.php">Open<span class="sr-only"> Needs attention</span></a>
  </article>
  <article class="home-work-row">
    <span class="home-work-icon is-neutral" aria-hidden="true"><?= mp_nav_icon('computers') ?></span>
    <div class="home-work-copy"><h3>A computer's page</h3>
      <p>Everything for one computer is on its own page: connect, commands, scripts and updates are its tabs.</p></div>
    <?php if ($wayComputer !== null): ?>
    <a class="btn btn-ghost btn-sm home-review" href="agent.php?id=<?= (int)$wayComputer['id'] ?>">Open <?= e((string)$wayComputer['name']) ?></a>
    <?php else: ?>
    <a class="btn btn-ghost btn-sm home-review" href="computers.php">All computers</a>
    <?php endif; ?>
  </article>
  <article class="home-work-row">
    <span class="home-work-icon is-neutral" aria-hidden="true"><?= mp_nav_icon('fixes') ?></span>
    <div class="home-work-copy"><h3>Scripts and fixes</h3>
      <p>Run a script on one computer or many, and set a fix that runs by itself when an alert comes in.</p></div>
    <a class="btn btn-ghost btn-sm home-review" href="automation.php">Open<span class="sr-only"> Scripts and fixes</span></a>
  </article>
  <article class="home-work-row">
    <span class="home-work-icon is-neutral" aria-hidden="true"><?= mp_nav_icon('search') ?></span>
    <div class="home-work-copy"><h3>Find anything with <kbd data-mp-palette-key>Ctrl K</kbd></h3>
      <p>From any page, find a computer, a client or a page by typing part of its name.</p></div>
    <button type="button" class="btn btn-ghost btn-sm home-review" data-mp-palette-open>Search</button>
  </article>
</section>
