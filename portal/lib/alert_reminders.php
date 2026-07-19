<?php
/**
 * Milepost — Phase 2.2 slice: unacked-alert reminder chain (PURE decision logic).
 *
 * The escalation-chain gap in capability 2.2: an alert that stays OPEN and UNACKNOWLEDGED should
 * be re-notified so it cannot rot unseen in a mailbox. This lib holds only the PURE decisions —
 * config parsing and due-ness — so the hermetic suite proves them; the every-minute
 * cron/alerts_dispatch.php does the reading and enqueues through the existing alert_enqueue()
 * outbox (same recipients, same channels, same retry/backoff, same maintenance-window hold).
 *
 * DEFAULT OFF, fail-closed: reminders exist only when config.php `alerts.escalation` is present
 * and valid. Absent, empty, malformed, or nonsensical config parses to null → the cron section is
 * a no-op and behaviour is byte-identical to before this slice. Acknowledging an alert stops its
 * reminders (that is what acknowledgement is for); resolution obviously does too.
 *
 *   'alerts' => [
 *     'enabled' => true,                     // master gate (unchanged; still required)
 *     ...
 *     'escalation' => [                      // ABSENT = reminders OFF (the default)
 *       'after_min'  => 30,                  // first reminder after 30 unacked minutes (min 5)
 *       'repeat_min' => 60,                  // then every 60 min; 0 = one reminder only
 *       'severity'   => 'critical',          // 'critical' (default) or 'any'
 *     ],
 *   ]
 */
declare(strict_types=1);

const MP_REMINDER_MIN_AFTER  = 5;   // floor: never remind faster than 5 minutes after open
const MP_REMINDER_MIN_REPEAT = 5;   // floor for the repeat interval (0 stays "once only")

/**
 * Parse + validate the escalation config. Returns the normalized config, or null when reminders
 * are OFF (absent / not an array / missing or non-positive after_min — every invalid shape fails
 * CLOSED to off, never to "remind everyone constantly").
 */
function mp_reminder_config(array $alertsCfg): ?array
{
    $e = $alertsCfg['escalation'] ?? null;
    if (!is_array($e)) return null;
    $after = (int)($e['after_min'] ?? 0);
    if ($after < 1) return null;
    $repeat = (int)($e['repeat_min'] ?? 0);
    $sev = ($e['severity'] ?? 'critical') === 'any' ? 'any' : 'critical';
    return [
        'after_min'  => max(MP_REMINDER_MIN_AFTER, $after),
        'repeat_min' => $repeat <= 0 ? 0 : max(MP_REMINDER_MIN_REPEAT, $repeat),
        'severity'   => $sev,
    ];
}

/** Does this alert's severity qualify for reminders under the config? */
function mp_reminder_severity_match(string $severity, array $rcfg): bool
{
    return $rcfg['severity'] === 'any' || $severity === 'critical';
}

/**
 * Is a reminder due NOW for an open, unacknowledged alert?
 *
 * @param int      $openedTs       when the alert opened (UTC epoch)
 * @param int|null $lastReminderTs when the last reminder was enqueued, null if never
 * @param array    $rcfg           mp_reminder_config() output (non-null)
 * @param int      $nowTs          current UTC epoch
 */
function mp_reminder_due(int $openedTs, ?int $lastReminderTs, array $rcfg, int $nowTs): bool
{
    if ($openedTs <= 0 || $nowTs <= $openedTs) return false;
    // Defensive: evidence older than the alert itself cannot be one of ITS reminders (alert ids
    // are never reused, so this should not occur) — treat it as "no reminder yet".
    if ($lastReminderTs !== null && $lastReminderTs < $openedTs) $lastReminderTs = null;
    if ($lastReminderTs === null) {
        return ($nowTs - $openedTs) >= $rcfg['after_min'] * 60;
    }
    if ($rcfg['repeat_min'] <= 0) return false;               // one reminder only — already sent
    return ($nowTs - $lastReminderTs) >= $rcfg['repeat_min'] * 60;
}
