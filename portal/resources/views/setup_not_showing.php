<?php
/**
 * "It didn't show up?": what to check when a computer has not appeared after setup was run, in the
 * order a technician would check it: the computer's own screen first, then the installer's age, then
 * the network, then whether Milepost already knows the computer. Presentation only. Nothing here
 * prints a setup link, an install command or anything else that is secret.
 *
 * Inputs: string $notShowingSystem ('windows', 'mac' or 'linux'); string $notShowingHost (the name
 * this portal is reached by); string $notShowingFresh (the address of the page that has the installer,
 * a row number only); string $notShowingWhere (what to call that page in a sentence: 'this page' on Add
 * a computer itself, and the page's name, 'Add a computer', anywhere else, so the words never point at
 * a page the person is not on). Uses e() from render.php.
 */
declare(strict_types=1);
$notShowingWindows = ($notShowingSystem ?? 'windows') === 'windows';
$notShowingWhere = isset($notShowingWhere) && is_string($notShowingWhere) && $notShowingWhere !== '' ? $notShowingWhere : 'Add a computer';
?>
<ol class="setup-not-showing-list">
  <?php if ($notShowingWindows): ?>
  <li>Look at that computer first. Is the installer still open? If it shows an error, read it there. It names a log file you can send to us.</li>
  <li>Was the installer downloaded more than four hours ago? It stops working after four hours. <a href="<?= e($notShowingFresh) ?>">Download a fresh one from <?= e($notShowingWhere) ?>.</a></li>
  <?php else: ?>
  <li>Look at the Terminal window on that computer first. If the command stopped with an error, the message is there.</li>
  <li>Was the whole command pasted? <a href="<?= e($notShowingFresh) ?>">Copy it again from <?= e($notShowingWhere) ?></a> and run it once more.</li>
  <?php endif; ?>
  <li>Is the computer online? It has to reach <strong><?= e($notShowingHost) ?></strong>. A web filter or firewall at the client can block it.</li>
  <li>Was it already in Milepost under another client? <a href="computers.php">Search All computers</a> for its name.</li>
</ol>
<p class="setup-not-showing-more">Still stuck? <a href="westy.php">Ask Westy</a></p>
