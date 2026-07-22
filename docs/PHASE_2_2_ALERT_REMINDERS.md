# Phase 2.2 slice — unacked-alert reminder chain (escalation v1, DEFAULT OFF)

**Scope:** the escalation-chain gap in capability 2.2. An alert that stays **open and
unacknowledged** should not rot unseen in a mailbox — after a configured age it is re-notified,
optionally on a repeat cadence, until someone acknowledges or the condition resolves. Shipped
**DEFAULT OFF** with no schema change, no new sender, no new channel, and byte-identical behaviour
while unconfigured.

## How it works

- **Config (`config.php` → `alerts.escalation`), ABSENT = OFF:**
  `['after_min' => 30, 'repeat_min' => 60, 'severity' => 'critical']` — first reminder after 30
  unacked minutes, repeating hourly; `repeat_min => 0` = one reminder only; `severity 'any'`
  widens beyond critical. Parsing **fails closed**: absent, malformed, or nonsensical config is
  OFF, never "remind constantly". Floors clamp (`after_min ≥ 5`, `repeat_min ≥ 5` when repeating).
- **Pure decisions** in `portal/lib/alert_reminders.php` (`mp_reminder_config`,
  `mp_reminder_severity_match`, `mp_reminder_due`) — proven hermetically.
- **The sweep** lives in the existing every-minute `cron/alerts_dispatch.php`, between the offline
  sweep and the outbox drain. Candidates are `status='open'` alerts only — **acknowledging an
  alert stops its reminders** (that is what acknowledgement means). Devices inside a maintenance
  window are skipped, symmetric with detection. The sweep is bounded (`LIMIT 200`).
- **Delivery reuses everything:** a due reminder calls the existing `alert_enqueue(…, 'open')` —
  same recipients snapshot, same email + webhook channels, same retry/backoff, same
  maintenance-window hold in the drain. A reminder *is* the open notification, re-sent; the body's
  "Opened: …" timestamp makes its age obvious.
- **No schema change.** "Has a reminder already gone out, and when?" is derived from the outbox
  itself: an `event='open'` delivery row created more than 2 minutes after `opened_at` can only be
  a reminder, because the original open enqueue happens in the same detection second. The guard
  pins this derivation predicate.

## Why event='open' and not a new event value

`alert_deliveries.event` is an ENUM whose `'escalate'` value already means *severity escalation*
(warning worsens to critical — implemented in the state machine). Adding a `'reminder'` value
would be a schema change (approval-gated migration); re-sending the open notification carries the
right meaning without one. A future migration may add a distinct event value and a "REMINDER" tag
in the subject — cosmetic, deliberately deferred.

## Tests

- `portal/tests/alert_reminder_test.php` — hermetic: fail-closed config parsing (6 invalid
  shapes), clamps and defaults, the severity filter, the full due-ness timeline (first reminder,
  repeat cadence, once-only, boundary instants), and degenerate/hostile inputs.
- `tests/repo/phase2_2_alert_reminders.test.js` — runs the hermetic suite in CI and pins: lib
  purity + decisions-only posture; the cron section gated on the fail-closed parse (absent config
  = byte-identical); `status='open'` candidacy (ack stops reminders); maintenance symmetry;
  outbox-only delivery (no new sender/channel/table); the bounded sweep; and the sample config
  shipping the example **commented out**.

## Activation

Turning reminders on = adding `alerts.escalation` to production `config.php`, which is an operator
config decision on an already-gated subsystem (`alerts.enabled`) — same class as configuring
`email_to` or a webhook. Recommended first setting: `after_min 30, repeat_min 60, critical`.

## Follow-up slice (same capability): escalation tiers (v2)

Multi-tier escalation targets: optional `tiers` inside `alerts.escalation` — as an unacked alert
ages past each tier's `after_min`, that tier's addresses are **added** to subsequent reminders
(union of all reached tiers; the base recipients always stay included — escalation widens the
audience, never replaces it). Parsing is tolerant-fail-closed per tier (bad shape/no plausible
address ⇒ the tier is dropped — invalid config can only ever mean "no extra recipients", never
"spam someone unintended"), tiers sort ascending and cap at 5, and `alert_enqueue()` gained an
optional additive-recipients parameter (back-compatible; same outbox, same channels, same
backoff). Hermetic coverage in the reminder suite (section T); the guard pins the tier fn, the
widened enqueue call, and the fail-closed posture.

## Follow-up slice (same capability): Microsoft Teams channel

A second bounded 2.2 slice added `'teams'` to the webhook types: `webhook_target_string()`
accepts it (same https-only rule), and `webhook_send()` delivers the **Adaptive Card envelope**
the Teams Workflows incoming-webhook mechanism expects — built by the pure, hermetically-tested
`mp_teams_webhook_payload()` (`lib/webhook_payloads.php`), where everything flows through
`json_encode` so alert text can never inject card structure. Configured like every other webhook
(commented example in the sample config); guard: `tests/repo/phase2_2_teams_channel.test.js`.

## Mission Control

Nothing MC reads was touched: no schema change, no new table; only additional rows in the
portal's own `alert_deliveries` outbox when explicitly configured.
