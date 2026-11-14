<?php
declare(strict_types=1);
/**
 * A computer's history on its Activity tab, the same on Windows, Mac and Linux (P16 slice 4): what to show,
 * the rows by day and "Show earlier". assets/js/computer_activity.js reads agent_timeline.php and fills it.
 * The page around it gives the heading, the Refresh button ([data-tl-refresh]) and the open alerts block.
 */

/**
 * @param array{platform:string, jobs:array<int, array{0:string,1:string,2:string}>}|null $native On the Mac
 *        and Linux page: its platform and the checks and actions it names by job id, each with its title, the
 *        link to its result on that page and its operation (mp_native_activity_jobs()). The history is read
 *        at once there. On the Windows page (null) it is read when the Activity tab first opens.
 */
function mp_computer_activity_feed(int $agentId, ?array $native = null): void
{
    $more = '';
    if ($native !== null) {
        $more = ' data-tl-auto data-tl-platform="' . e((string)$native['platform']) . '" data-tl-jobs="'
            . e((string)json_encode((object)$native['jobs'], JSON_UNESCAPED_SLASHES)) . '"';
    } ?>
      <div class="ws-timeline" data-timeline="<?= $agentId ?>"<?= $more ?>>
        <?php // What to show. It narrows what has been read so far, and what "Show earlier" reads next. ?>
        <div class="mp-range tl-filter" role="group" aria-label="Show in history" data-tl-filters>
          <?php foreach (['all' => 'All', 'alerts' => 'Alerts', 'run' => 'Commands and tools', 'updates' => 'Updates', 'remote' => 'Remote access', 'changes' => 'Changes'] as $kind => $kindLabel): ?>
            <button type="button" data-tl-filter="<?= $kind ?>"<?= $kind === 'all' ? ' class="active" aria-pressed="true"' : ' aria-pressed="false"' ?>><?= e($kindLabel) ?></button>
          <?php endforeach; ?>
        </div>
        <ol class="ws-tl-list" data-tl-list></ol>
        <p class="muted small" data-tl-status>Loading…</p>
        <div class="ws-tl-foot"><button type="button" class="btn-sm btn-ghost" data-tl-more hidden>Show earlier</button></div>
      </div>
<?php
}
