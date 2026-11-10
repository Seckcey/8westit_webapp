<?php
/**
 * Milepost — Guided setup ("wizard"). UX sweep 2026-07-29.
 *
 * Founder directive, verbatim: "When beginning an alert-triggered fix, it should automatically navigate from
 * step to step to get the alert-triggered fix working… I don't know where to look, how to look, what to look
 * at, or what I'm looking at."
 *
 * A tiny session pointer remembers the ONE thing being set up (a just-saved script, schedule, or
 * alert-triggered fix). On every page load the CURRENT step is recomputed from real approval + enabled state —
 * never from a stored step number — so the bar always tells the truth, follows the operator between the
 * Automatic Fixes hub and the Approvals page, and advances itself the moment a step is done. It NEVER
 * approves, enables, schedules, or changes anything by itself; it only points at the exact next click.
 * Names come from the item's ONE review context (the 4A.4 one-fetch discipline) and are escaped at
 * render; no approval hashes, bodies, or config ever leave this file.
 */
declare(strict_types=1);

require_once __DIR__ . '/automation_approval.php';
require_once __DIR__ . '/automation.php';   // scripts_list + schedules_list + automations_list for the no-pointer fallback
require_once __DIR__ . '/script_catalog.php';   // pure helpers: timer vs alert-hook recommendation per script

/** Remember the item being set up (called right after it is created — or approved). */
function mp_guide_set(string $kind, int $id): void
{
    if (!in_array($kind, ['script', 'schedule', 'automation'], true) || $id <= 0) return;
    $_SESSION['mp_guide'] = ['kind' => $kind, 'id' => $id];
    unset($_SESSION['mp_guide_mute']);   // a new thing being set up always takes the bar
}

function mp_guide_clear(): void { unset($_SESSION['mp_guide']); }

/** ?guide_dismiss=1 — clear the pointer (and hush the fallback nudge, if one is showing) and bounce to a clean URL. */
function mp_guide_handle_dismiss(string $selfUrl): void
{
    if (!isset($_GET['guide_dismiss'])) return;
    mp_guide_clear();
    $cand = mp_guide_unfinished();
    if ($cand !== null) $_SESSION['mp_guide_mute'] = ['kind' => $cand[0], 'id' => $cand[1]];
    header('Location: ' . $selfUrl);
    exit;
}

/**
 * The current guide bar, recomputed from live state, or null when there is nothing to show.
 * The session pointer wins. With NO pointer, common sense takes over (founder 2026-07-29: "I approved
 * the script and then nothing happened. It should take me to whatever page is next"): when the ONLY
 * step left for something is "put it on a timer" or "turn it on", the bar points at it anyway — no
 * matter which door the operator came through. Returns ['name','done','step','total','text','href',
 * 'cta','detail'] — text carries item names; everything is escaped at render.
 */
function mp_guide_current(): ?array
{
    $bar = null;
    $g = $_SESSION['mp_guide'] ?? null;
    if (is_array($g) && in_array($g['kind'] ?? '', ['script', 'schedule', 'automation'], true) && (int)($g['id'] ?? 0) > 0) {
        $bar = mp_guide_bar_for((string)$g['kind'], (int)$g['id']);
    } else {
        $cand = mp_guide_unfinished();
        if ($cand === null) return null;
        $mute = $_SESSION['mp_guide_mute'] ?? null;
        if (is_array($mute) && (string)($mute['kind'] ?? '') === $cand[0] && (int)($mute['id'] ?? -1) === $cand[1]) return null;
        $bar = mp_guide_bar_for($cand[0], $cand[1]);
    }
    // The step's on-page landing spot (from its own link) — the bubble docks NEXT TO it on JS pages.
    if (is_array($bar) && ($frag = strrchr((string)$bar['href'], '#')) !== false) $bar['target'] = $frag;
    return $bar;
}

/**
 * The no-pointer fallback: the newest item whose ONLY remaining step is "put it on a timer" or "turn
 * it on" — an approved script that has no schedule yet, or a fully-approved schedule / alert-triggered fix
 * that is still Off. Uses the same list fetchers + ONE review context per candidate as the Approvals
 * page; this file itself never queries the database (the UX guard forbids it) and never approves,
 * enables, or changes anything — it only points.
 */
function mp_guide_unfinished(): ?array
{
    try {
        $scripts     = scripts_list();
        $schedules   = schedules_list();
        $automations = automations_list();
    } catch (Throwable $e) {
        return null;   // a pre-migration database guides nobody
    }
    $hasSchedule = [];
    foreach ($schedules as $sc) $hasSchedule[(int)($sc['script_id'] ?? 0)] = true;
    // 1) newest APPROVED script with no schedule yet — only "put it on a timer" is left.
    $ids = [];
    foreach ($scripts as $s) {
        $sid = (int)($s['id'] ?? 0);
        if ($sid > 0 && empty($hasSchedule[$sid])) $ids[] = $sid;
    }
    rsort($ids);
    foreach ($ids as $sid) {
        $ctx = automation_approval_review_context('script', $sid);
        if ((string)($ctx['script_state'] ?? '') === MP_APPROVAL_APPROVED) return ['script', $sid];
    }
    // 2) newest fully-approved schedule that is still Off — only "turn it on" is left.
    $ids = [];
    foreach ($schedules as $sc) if (empty($sc['is_enabled'])) $ids[] = (int)($sc['id'] ?? 0);
    rsort($ids);
    foreach ($ids as $scid) {
        if ($scid <= 0) continue;
        $ctx = automation_approval_review_context('schedule', $scid);
        if (automation_approval_effective_state((string)($ctx['subject_state'] ?? ''), (string)($ctx['script_state'] ?? '')) === MP_APPROVAL_APPROVED) return ['schedule', $scid];
    }
    // 3) newest fully-approved alert-triggered fix that is still Off — only "turn it on" is left.
    $ids = [];
    foreach ($automations as $au) if (empty($au['is_enabled'])) $ids[] = (int)($au['id'] ?? 0);
    rsort($ids);
    foreach ($ids as $auid) {
        if ($auid <= 0) continue;
        $ctx = automation_approval_review_context('automation', $auid);
        if (automation_approval_effective_state((string)($ctx['subject_state'] ?? ''), (string)($ctx['script_state'] ?? '')) === MP_APPROVAL_APPROVED) return ['automation', $auid];
    }
    return null;
}

/**
 * The bar for ONE item, recomputed from live approval + enabled state on every load — never from a
 * stored step number — so it always tells the truth, follows the operator between the Automatic Fixes
 * hub, the Approvals page, and the Script catalog, and advances itself the moment a step is done. It
 * NEVER approves, enables, schedules, or changes anything by itself; it only points at the exact next
 * click. Names come from the item's ONE review context (the 4A.4 one-fetch discipline) and are escaped
 * at render; no approval hashes, bodies, or config ever leave this file. Clears the pointer when the
 * item is deleted or fully on (celebrates once).
 */
function mp_guide_bar_for(string $kind, int $id): ?array
{
    $ctx  = automation_approval_review_context($kind, $id);
    if (!is_array($ctx) || empty($ctx['ok'])) { mp_guide_clear(); return null; }   // deleted/unreadable — stop guiding

    if ($kind === 'script') {
        $sub = is_array($ctx['script'] ?? null) ? $ctx['script'] : null;
        if ($sub === null) { mp_guide_clear(); return null; }
        $name = trim((string)($sub['name'] ?? '')) !== '' ? (string)$sub['name'] : ('script #' . $id);
        if ((string)($ctx['script_state'] ?? '') !== MP_APPROVAL_APPROVED) {
            return ['name' => $name, 'done' => false, 'step' => 1, 'total' => 2,
                    'text' => 'Approve the script "' . $name . '" so Milepost is allowed to use it.',
                    'href' => 'automation_approvals.php?focus=script-' . $id . '#script-' . $id,
                    'cta'  => 'Take me to it',
                    'detail' => 'After the OK, come back here — this bar moves to step 2 by itself.'];
        }
        // The recommended path for THIS script: a REPAIR hooks to an alert (it runs when something
        // breaks); everything else goes on a timer. Both forms open pre-filled with recommended settings.
        if (mp_catalog_automation_recommended_for($name)) {
            return ['name' => $name, 'done' => false, 'step' => 2, 'total' => 2,
                    'text' => 'Now hook "' . $name . '" to an alert, so it runs when something breaks.',
                    'href' => 'automation.php?guide_automation=' . $id . '#sec-auto',
                    'cta'  => 'Open Alert-triggered fixes',
                    'detail' => 'The form opens with the recommended settings already filled in — check them, then Save alert-triggered fix. It saves turned Off; the bubble keeps walking you.'];
        }
        return ['name' => $name, 'done' => false, 'step' => 2, 'total' => 2,
                'text' => 'Now put "' . $name . '" on a timer.',
                'href' => 'automation.php?guide_schedule=' . $id . '#sec-sched',
                'cta'  => 'Open Scheduled tasks',
                'detail' => 'The form opens with the recommended settings already filled in — check them, then Save schedule. It saves turned Off; the bubble keeps walking you.'];
    }

    // schedule | automation — 3 steps: approve the script, approve the thing itself, turn it on.
    $sub = is_array($ctx['subject'] ?? null) ? $ctx['subject'] : null;
    if ($sub === null) { mp_guide_clear(); return null; }
    $kindLabel = $kind === 'schedule' ? 'schedule' : 'alert-triggered fix';
    $name = trim((string)($sub['name'] ?? '')) !== '' ? (string)$sub['name'] : ($kindLabel . ' #' . $id);
    $scrId = (int)($sub['script_id'] ?? 0);
    $scr  = is_array($ctx['script'] ?? null) ? $ctx['script'] : null;
    $scrName = $scr !== null && trim((string)($scr['name'] ?? '')) !== '' ? (string)$scr['name'] : ('#' . $scrId);

    if ((string)($ctx['script_state'] ?? '') !== MP_APPROVAL_APPROVED) {
        return ['name' => $name, 'done' => false, 'step' => 1, 'total' => 3,
                'text' => 'Approve the script "' . $scrName . '" — the ' . $kindLabel . ' "' . $name . '" uses it.',
                'href' => 'automation_approvals.php?focus=script-' . $scrId . '#script-' . $scrId,
                'cta'  => 'Take me to it',
                'detail' => 'This bar moves to the next step by itself when that is done.'];
    }
    if ((string)($ctx['subject_state'] ?? '') !== MP_APPROVAL_APPROVED) {
        return ['name' => $name, 'done' => false, 'step' => 2, 'total' => 3,
                'text' => 'Approve the ' . $kindLabel . ' "' . $name . '" itself.',
                'href' => 'automation_approvals.php?focus=' . $kind . '-' . $id . '#' . $kind . '-' . $id,
                'cta'  => 'Take me to it',
                'detail' => 'One click on Approve — this bar moves on by itself.'];
    }
    if (empty($sub['is_enabled'])) {
        return ['name' => $name, 'done' => false, 'step' => 3, 'total' => 3,
                'text' => 'Last step: turn on the ' . $kindLabel . ' "' . $name . '".',
                'href' => 'automation.php?focus=' . $kind . '-' . $id . '#' . $kind . '-' . $id,
                'cta'  => 'Take me to the switch',
                'detail' => 'Click Turn on, answer "Are you sure?" — that is the whole thing.'];
    }
    // Fully on — celebrate once, then stop guiding.
    mp_guide_clear();
    return ['name' => $name, 'done' => true, 'step' => 3, 'total' => 3,
            'text' => '"' . $name . '" is ON. Nothing else to do — it runs in the background from here.',
            'href' => 'automation.php#sec-activity',
            'cta'  => 'Watch it in Recent activity',
            'detail' => 'It only acts when its conditions are met, and every run is written down there.'];
}
