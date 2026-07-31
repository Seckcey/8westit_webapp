# Phase 6.2c — Westy Drafts: schedules, automatic fixes, alert rules (spec)

Status: **r1 (scheduled tasks) + r2 (automatic fixes) + r3 (alert rules) APPROVED + IMPLEMENTED
2026-07-31** — founder directive ("get them done now"); the 6.2c umbrella is COMPLETE. Umbrella spec
for the three "developer-speak" surfaces named in `PHASE_6_2B_WESTY_DRAFTS.md` §6. Builds on the
6.2b plan-card pattern (proposal → human approves → server re-validates → shared writer persists,
`via=westy` audit). **The 6.2b doctrine is inherited, not re-invented** — this doc only adds what is
new per draft type.

Build order (three stages, each its own PR + hermetic suite):
**r1 = scheduled tasks → r2 = automatic fixes → r3 = alert rules.**

## 1. What it is

Type a wish in plain words — *"run the disk cleanup every Sunday at 2am on the front-desk PCs"*,
*"if the spooler stops, restart it, but only twice a day"*, *"only page me when disk drops under
5%"* — and Westy replies with the same plan card as 6.2b: plain-words summary prominent, machine
document collapsed, **Approve & save / Save as draft / Discard**.

One new truth the card must always speak: **for these three surfaces, saving never turns anything
on.** Phase 4A.2 forces every new schedule and every new fix to be born OFF, and enabling stays a
separate, gated, human toggle. Westy's confirmation says so in words ("Saved — it's off. Flip it on
in Scheduled tasks when you're ready.") and links the exact spot. No surprises, ever.

## 2. Why these three, in this order

- **Scheduled tasks (r1)** — cleanest writer (`schedule_save()`), no approval-chain prerequisites.
  Frankie already felt the pain here ("I don't know how to create the scheduled task that affects
  the other project").
- **Automatic fixes (r2)** — the hardest surface in the product (script library → approval → fix
  rule → gated toggle). Westy drafting the rule *and narrating the prerequisite chain* is the
  single biggest "impossible to understand" killer we can ship.
- **Alert rules (r3)** — thresholds are policy-doc keys owned by the Alerts page
  (`alerts_action.php` `rule_save`). This stage deliberately amends the 6.2b non-goal for
  **`thresholds` only**; `patch_settings` stays banned through Westy, unchanged.

## 3. Hard boundaries (6.2b §3 inherited; additions in bold)

1. Westy never writes to the DB. Proposals only; the human's click persists.
2. The strict validator is the final gate — per type: `schedule_save()`'s own input rules, the
   `automations` writer's input rules, or the thresholds validation in `alerts_action.php`. Invalid
   → "Westy couldn't build that safely" with the plain reason.
3. Approval is a separate, explicit, human click — `api/assistant_apply.php` gains a `kind`
   dispatch (`policy_doc` | `schedule` | `automation` | `alert_rule`); every kind re-validates
   server-side as untrusted input, then calls the SAME writer the owning page uses. One behavior,
   two front doors.
4. Grounding, not imagination — the proposal prompt is seeded from what ACTUALLY exists: the real
   script library (names, ids, approval status), real devices/clients/sites/groups, real metric
   keys from `alert_default_thresholds()`, real alert `rule_key`s for fix triggers.
5. No secrets in chat. Provider keys stay server-side.
6. Scope humility — global-scope proposals keep the 6.2b red EVERY-device confirm line.
7. Rate limits + audit exactly as 6.0c/6.2b; every apply carries `via=westy`.
8. **Saves never activate.** New schedules and fixes are saved OFF (`saved_is_enabled_value`
   doctrine). Westy never calls `schedule_set_enabled()` or `automation_set_enabled()` — those stay
   human-only, gated toggles, and the fix toggle keeps every 4A.2/4A.4 gate (master switch,
   version-bound approvals, atomic-under-lock). Westy drafts; humans arm.
9. **Prerequisite honesty (fixes).** Before rendering a fix card approvable, the server checks the
   chain: script exists? approved at current revision? master gate on? Missing pieces are listed in
   plain words with the exact page to visit ("The script isn't approved yet — open Approvals, click
   Approve, then come back"). The card can still be saved as a draft; it just can't pretend it's
   one click from live.
10. **Alert rules ride the Alerts writer only.** `rule_save` behavior is preserved exactly —
    including its key-stripping rule (a thresholds-only doc passes; operational keys are stripped,
    never smuggled).

## 4. The flows (grounded in the real writers)

### r1 — Scheduled task
Proposal: `{kind:"schedule", name, script_id, scope:{type,id}, recurrence:"interval"|"daily"|"weekly",
interval_min?, at_time?, dow?, human_summary}` → `schedule_save()` → saved OFF.
Card answers: what runs, where, when **in words** ("every 15 minutes" / "Sundays at 2:00 AM UTC"),
that it starts OFF, and that nothing was run.
Westy preloads recommended settings (cadence, off-peak hour) so the human just clicks through —
the tutorial doctrine applied to proposals.

### r2 — Automatic fix
Proposal: `{kind:"automation", name, script_id, match_rule, match_severity, scope:{type,id},
cooldown_min, max_per_day, human_summary}` → `automation_save()` → saved OFF.
Card answers: what triggers it (the alert rule in words), what it runs, where, how often it's
allowed to fire (cooldown + daily cap, preloaded with sensible defaults), the prerequisite chain
status, and that a human enables it through the normal gated toggle.

### r3 — Alert rule
Proposal: `{kind:"alert_rule", name, scope:{type,id}, thresholds:{metric:{op,warning?,critical?,
for_min?}}, human_summary}` → the `alerts_action.php` `rule_save` path (policy-doc carrier,
thresholds keys only).
Card answers: which metric, the warn/critical lines in words ("warn me over 85%, page me over 95%"),
how long it must hold before alerting, where it applies, and what it will never do (it only alerts —
it never repairs).

## 5. Anti-"impossible" checklist (extended)

Every card still answers **what / where / when / what happens / what it will never do** — plus,
for these types: **is it on yet?** (always: "No — you turn it on") and **what's missing before it
can run?** (fixes only). If any answer is missing, the card is not approvable.

## 6. Tests and guards (the usual shape, per stage)

- Hermetic `portal/tests/westy_drafts_automation_test.php`: each kind round-trips schema →
  validator → apply; tampered proposals refused; saved rows are always born OFF; fix prereq
  reporting truthful (unapproved script → card not approvable, draft-save still allowed);
  thresholds-only docs pass and operational keys are stripped; CSRF/auth gates; audit rows bounded
  with `via=westy`.
- Repo guard `tests/repo/phase6_2c_westy_automation.test.js`: the apply endpoint is the only new
  writer and it dispatches to the SAME page writers; `schedule_set_enabled` /
  `automation_set_enabled` are never reachable from any Westy path; grounding prompt seeded from
  real inventory; no secrets in bubble JS; `patch_settings` still absent from every Westy schema.

## Non-goals (explicit)

No enabling anything — ever. No Westy-initiated toggles, approvals, or runs. No new activation
paths around 4A.2/4A.4. No `patch_settings` through Westy. No invented scripts, metrics, or rule
keys. No customer-visible Westy (Safe Harbor remains the boundary). No persisted chat history
(session-only, per 6.0c).

## 7. Production application record

**r3 (alert rules) — COMPLETE 2026-07-31 (UTC).** Branch `feat/phase-6-2c-r3-westy-alert-rules` →
PR **#196** (head `1cbc033`) → merged `30052bd4f7a5fd39bfdc51b08df204153b32397d` → main CI all 7
checks green (ci-gate, Repository guards, PHP lint — which carries `portal/tests/westy_drafts_test.php`
incl. the r3 section — ShellCheck, Real-time backend tests, Authenticode readiness, Windows agent
build) → `deploy-production.yml` dispatch, deploy mode, exact-SHA gate
(`expected_sha=30052bd4…`, `expected_current_sha=0eb54f6c…` read from
`deploy-state/current.sha` before dispatch), no migration (portal code + tests only):

- Deploy run **30621699988**: Validate + build ✅, Deploy over restricted SSH ✅.
- Backup-first verified: `milepost-backup-20260731T095556Z-30052bd4f7a5fd39bfdc51b08df204153b32397d.*`
  in `deploy-state/backups/`.
- Post-deploy verification (read-only, on the host + over HTTPS): `current.sha` =
  `30052bd4f7a5fd39bfdc51b08df204153b32397d`; `MP_ASSET_VER 20260731b` live in
  `lib/render.php`; `alert_rule` present in `lib/westy.php`, `public/api/assistant_apply.php`,
  `public/assets/js/westy.js`; `login.php` → 200; `api/assistant_chat.php` and
  `api/assistant_apply.php` → 401 unauthenticated (fail-closed, as designed); the versioned
  `westy.js?v=20260731b` serves the r3 plan-card code.
- **Dogfood: pending founder session** — in the bubble as admin, "only page me when disk drops
  under 5% on …" should render the alert-rule plan card (warn/page lines in words; "only alerts —
  never repairs"; "starts watching on save"); Approve & save → rule visible in Alerts → Alert rules,
  audit line `alert_rule_save … via=westy`. Evidence lands here when captured.

**r1/r2 deployment context (same night, recorded here so the trail is unbroken):** r1 (#191) and
r2 (#193, incl. the union-enum hotfix #192) were deployed ahead of r3 — deploy runs
**30612312635** (`961f9053`) and **30614561586** (`0eb54f6c`), both success; `0eb54f6c…` was the
verified pre-r3 production baseline above.
