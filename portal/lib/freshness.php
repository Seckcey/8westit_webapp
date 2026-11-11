<?php
/**
 * Milepost: one line that says how fresh a page is, in place of a hedge on every card.
 *
 * A page that lists work, alerts or computers says once, quietly, what it is based on:
 * "Based on reports received by 2:15 pm." The time is when the page read its reports, on the signed-in
 * person's own clock. A quiet state on that page can then say the plain thing ("No open alerts.").
 *
 * This is presentation only. It never turns missing data into a healthy verdict: a page that knows a
 * report did not load says so with mp_fresh_problem(), and a page that cannot know says that once, in
 * its own words, beside this line.
 */
declare(strict_types=1);

/**
 * The time of day on the signed-in person's own clock: their 8 West ID time zone and 12- or 24-hour
 * choice, the rules Audit trail uses ("2:15 pm", or "14:15"). A zone PHP does not know falls back to
 * UTC, as it does there.
 */
function mp_fresh_clock(?int $at = null, ?array $preferences = null): string
{
    // The same source, and the same fallback, as the layout's data-time-zone and data-time-format (render.php):
    // the session's preferences, else the suite's defaults. So a time printed here and a time a page script
    // works out from those attributes are the same time.
    $preferences ??= is_array($_SESSION['suite_preferences'] ?? null) ? $_SESSION['suite_preferences']
        : (function_exists('suite_preferences_defaults') ? suite_preferences_defaults() : []);
    $zone = $preferences['time_zone'] ?? 'UTC';
    if (!is_string($zone) || preg_match('/^[A-Za-z0-9_+\/-]{1,64}$/D', $zone) !== 1) $zone = 'UTC';
    try { $tz = new DateTimeZone($zone); } catch (Throwable $e) { $tz = new DateTimeZone('UTC'); }
    $format = $preferences['time_format'] ?? 'locale';
    $clock24 = $format === '24h' || ($format === 'locale' && ($preferences['locale'] ?? '') === 'en-GB');
    $local = (new DateTimeImmutable('@' . ($at ?? time())))->setTimezone($tz);
    return $clock24 ? $local->format('H:i') : $local->format('g:i a');
}

/**
 * The quiet line. $refreshHref is this page's own address (a literal from the page, never request data);
 * leave it empty where the page has its own Refresh control. $more is one more plain sentence for the
 * same line, already escaped by the caller, or ''.
 */
function mp_fresh_line(string $refreshHref = '', string $more = '', ?int $at = null): void
{
    $at ??= time();
    ?><p class="mp-fresh-line muted small" data-fresh-line>Based on reports received by <time datetime="<?= e(gmdate('Y-m-d\TH:i:s\Z', $at)) ?>" data-fresh-time><?= e(mp_fresh_clock($at)) ?></time>.<?php
    if ($more !== ''): ?> <?= $more ?><?php endif;
    if ($refreshHref !== ''): ?> <a href="<?= e($refreshHref) ?>">Refresh</a><?php endif; ?></p><?php
}

/**
 * A report really did not load: say so, say what it means, and offer one way to try again. A page that
 * knows which report it was says that in $title and $sub (plain text; both are escaped here).
 */
function mp_fresh_problem(string $retryHref, string $title = "Some reports didn't load", string $sub = 'What you see may be incomplete.'): void
{
    ?><div class="mp-panel is-warn mp-fresh-problem" role="status">
      <div class="mp-panel-title"><?= e($title) ?></div>
      <div class="mp-panel-sub"><?= e($sub) ?> <a class="btn-sm" href="<?= e($retryHref) ?>">Try again</a></div>
    </div><?php
}
