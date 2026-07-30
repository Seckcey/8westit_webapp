<?php
/**
 * Milepost — Guided setup ("wizard"). UX sweep 2026-07-29.
 *
 * Founder directive, verbatim: "When beginning an automatic fix, it should automatically navigate from
 * step to step to get the automatic fix working… I don't know where to look, how to look, what to look
 * at, or what I'm looking at."
 *
 * A tiny session pointer remembers the ONE thing being set up (a just-saved script, schedule, or
 * automatic fix). On every page load the CURRENT step is recomputed from real approval + enabled state —
 * never from a stored step number — so the bar always tells the truth, follows the operator between the
 * Automatic Fixes hub and the Approvals page, and advances itself the moment a step is done. It NEVER
 * approves, enables, schedules, or changes anything by itself; it only points at the exact next click.
 * Names come from the item's ONE review context (the 4A.4 one-fetch discipline) and are escaped at
 * render; no approval hashes, bodies, or config ever leave this file.
 */
declare(strict_types=1);

require_once __DIR__ . '/automation_approval.php';

/** Remember the item being set up (called right after it is created). */
function mp_guide_set(string $kind, int $id): void
{
    if (!in_array($kind, ['script', 'schedule', 'automation'], true) || $id <= 0) return;
    $_SESSION['mp_guide'] = ['kind' => $kind, 'id' => $id];
}

function mp_guide_clear(): void { unset($_SESSION['mp_guide']); }

/** ?guide_dismiss=1 — clear the pointer and bounce to a clean URL. */
function mp_guide_handle_dismiss(string $selfUrl): void
{
    if (!isset($_GET['guide_dismiss'])) return;
    mp_guide_clear();
    header('Location: ' . $selfUrl);
    exit;
}

/**
 * The current guide bar, recomputed from live state, or null when there is nothing to show.
 * Returns ['name','done','step','total','text','href','cta','detail'] — text carries item names;
 * everything is escaped at render. Clears itself when the item is deleted or fully on.
 */
function mp_guide_current(): ?array
{
    $g = $_SESSION['mp_guide'] ?? null;
    if (!is_array($g) || !in_array($g['kind'] ?? '', ['script', 'schedule', 'automation'], true) || (int)($g['id'] ?? 0) <= 0) return null;
    $kind = (string)$g['kind'];
    $id   = (int)$g['id'];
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
        return ['name' => $name, 'done' => false, 'step' => 2, 'total' => 2,
                'text' => 'Now put "' . $name . '" on a timer: open the Scheduled tasks tile and add a schedule for it.',
                'href' => 'automation.php#sec-sched',
                'cta'  => 'Open Scheduled tasks',
                'detail' => 'Pick the script, how often, and which computers. It saves turned Off — the bar keeps walking you.'];
    }

    // schedule | automation — 3 steps: approve the script, approve the thing itself, turn it on.
    $sub = is_array($ctx['subject'] ?? null) ? $ctx['subject'] : null;
    if ($sub === null) { mp_guide_clear(); return null; }
    $kindLabel = $kind === 'schedule' ? 'schedule' : 'automatic fix';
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
