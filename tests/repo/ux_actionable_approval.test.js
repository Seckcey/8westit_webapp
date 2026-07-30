'use strict';

/**
 * UX SWEEP — ACTIONABLE APPROVAL GUIDANCE GUARD (test-only; founder directive 2026-07-29).
 *
 * Field-found: the founder saved a ready-made fix, saw "Script not reviewed", and had no way to know
 * what to do next ("this thing is SO hard to use and understand"). A state message is a DEAD END
 * unless it tells you the next click. Slice 2 field-found the second half: "Approval on WHAT? Click
 * Approve on WHAT? Then turn WHAT on?" — the blocker must be NAMED and the Approve button VISIBLE.
 * This guard pins the guidance layer on the Automatic Fixes hub AND the Approvals page:
 *
 *   1. saving a ready-made fix tells you the next step (approve it, then schedule it);
 *   2. every approval badge that is NOT "Approved" deep-links to its OWN review panel on the
 *      Approvals page (admin view), anchor included;
 *   3. enable-refusals NAME the blocking item(s) — "Approve the schedule "X" and the script "Y" …" —
 *      with plain-words generic fallbacks kept; no "administrator", no "production-approved" robot-speak;
 *   4. Westy can answer the exact question: his grounding explains the full loop, the "Needs your OK"
 *      list, the "Review & approve / reject" fold, and what "approval: Not reviewed" means;
 *   5. the Approvals page itself carries the visible path: a "Needs your OK" list naming what waits,
 *      anchored panels, review folds rendered OPEN + ringed server-side on a deep link (this page runs
 *      no JavaScript — the 4A.4 contract forbids any <script> on it), and the blue-ring CSS.
 *
 * The approval STATE vocabulary itself ('Not reviewed' etc., pinned by the 4A hermetic suites) is
 * deliberately unchanged — this slice adds guidance around it, not new states.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const PAGE = readN('portal/public/automation.php');
const APPROVAL = readN('portal/lib/automation_approval.php');
const APPROVALS = readN('portal/public/automation_approvals.php');
const CSS = readN('portal/public/assets/css/app.css');
const WESTY = readN('portal/lib/westy.php');

test('saving a ready-made fix names the next step', () => {
  const i = PAGE.indexOf("playbook_add', \$tpl['name'])");
  assert.ok(i >= 0, 'the playbook_add handler must exist');
  const flash = PAGE.slice(i, i + 400);
  assert.match(flash, /Next: approve it on the Approvals page \(top menu\)/,
    'the success flash must say what to do next (approve), not just "added"');
  assert.match(flash, /Scheduled tasks tile/, 'the flash must point at the schedule step too');
});

test('a not-approved badge deep-links to its OWN review panel, never a dead end', () => {
  assert.match(PAGE, /if \(\$state !== MP_APPROVAL_APPROVED && \$isAdmin\)/,
    'the link applies to every non-approved state (and stays admin-only)');
  assert.match(PAGE, /\$href = 'automation_approvals\.php' \. \(\$kind !== '' && \$id > 0 \? \('\?focus=' \. \$kind \. '-' \. \$id \. '#' \. \$kind \. '-' \. \$id\) : ''\)/,
    'the link must carry the item focus + anchor so it lands on its own open panel');
  assert.match(PAGE, /title="Needs approval before it can run — click to open its review on the Approvals page"/,
    'the badge title must say the click opens ITS review, not just a page');
  assert.match(PAGE, /\$approvalBadge\(\$approvalStateOf\('script', \(int\)\$s\['id'\]\), 'script', \(int\)\$s\['id'\]\)/,
    'script rows must pass their kind + id');
  assert.match(PAGE, /\$approvalBadge\(\$scEff, 'schedule', \(int\)\$sc\['id'\]\)/,
    'schedule rows must pass their kind + id');
  assert.match(PAGE, /\$approvalBadge\(\$auEff, 'automation', \(int\)\$au\['id'\]\)/,
    'automatic-fix rows must pass their kind + id');
});

test('enable refusals NAME the blocking item, with plain-words fallbacks', () => {
  assert.match(APPROVAL, /function mp_named_enable_refusal\(/,
    'the named-refusal builder must exist');
  assert.match(APPROVAL, /'Approve ' \. implode\(' and ', \$need\)/,
    'the message must name every blocking item');
  assert.match(APPROVAL, /on the Approvals page \(top menu\) — open the matching name, click Approve — then come back and turn on the/,
    'the named refusal must say where, what to click, and what to turn on after');
  assert.match(APPROVAL, /\$gate\['error'\] = mp_named_enable_refusal\(/,
    'the guarded enable path must actually use the named refusal');
  // Generic fallbacks stay plain too (missing reference / storage / non-itemized buckets):
  assert.match(APPROVAL, /Open the Approvals page \(top menu\) and click Approve, then turn it on\./,
    'the generic not-approved refusal must say where and what to click');
  assert.match(APPROVAL, /its approval expired for safety\. Open the Approvals page \(top menu\)/,
    'the stale-approval refusal must explain the expiry in plain words');
  assert.doesNotMatch(APPROVAL, /An administrator must approve the exact current revision/,
    'robot-speak must not come back');
  assert.doesNotMatch(APPROVAL, /not production-approved/,
    '"production-approved" jargon must not come back');
});

test('Westy can answer "it says Script not reviewed" AND "approve WHAT?"', () => {
  // Reconstruct the RUNTIME prompt from its PHP concatenation segments before matching sentences.
  const PROMPT = WESTY.replace(/'\s*\n\s*\.\s*'/g, '');
  assert.match(PROMPT, /The full loop is: save the fix, approve the script, create the schedule, approve the schedule, turn it on\./,
    'his grounding must carry the whole loop in one breath');
  assert.match(PROMPT, /approval: Not reviewed" means the item needs that one-click approval/,
    'he must explain the badge as a one-click step, not homework');
  assert.match(PROMPT, /nobody needs to read any code/, 'he must defuse the word "reviewed"');
  assert.match(PROMPT, /Needs your OK" list at the top names what is waiting/,
    'he must point at the named waiting list, not a bare page');
  assert.match(PROMPT, /click Approve inside "Review & approve \/ reject"/,
    'he must name the exact fold the Approve button lives in');
  assert.match(PROMPT, /clicking the badge opens its exact review panel/,
    'he must know the badge is a deep link');
});

test('the Approvals page NAMES what waits and lands you on the Approve button', () => {
  assert.match(APPROVALS, /👉 Needs your OK \(/, 'the named waiting list must head the page');
  assert.match(APPROVALS, /id="assistant"/, 'the Assistant panel must be anchored');
  assert.match(APPROVALS, /id="script-<\?= \$sid \?>"/, 'script panels must be anchored');
  assert.match(APPROVALS, /id="schedule-<\?= \$scid \?>"/, 'schedule panels must be anchored');
  assert.match(APPROVALS, /id="automation-<\?= \$auid \?>"/, 'automatic-fix panels must be anchored');
  assert.match(APPROVALS, /<details class="mp-adv mp-decide"<\?= \$open \? ' open' : '' \?>>/,
    'the review fold must be openable server-side for the focused item');
  assert.match(APPROVALS, /<summary>👀 Review &amp; approve \/ reject<\/summary>/,
    'the fold summary must say Approve, not the vague "decide"');
  assert.doesNotMatch(APPROVALS, /<summary>Review &amp; decide<\/summary>/, 'the old vague label must not come back');
  // Server-side focus, NO JavaScript — the 4A.4 page contract forbids any <script> tag on this page:
  assert.match(APPROVALS, /\$_GET\['focus'\]/, 'the page must read the focus target from the link');
  assert.match(APPROVALS, /preg_match\('\/\^\(script\|schedule\|automation\)-\[1-9\]/, 'the focus target must be whitelist-validated');
  assert.match(APPROVALS, /' mp-focus' : ''/, 'the focused panel must be ringed server-side');
  assert.match(APPROVALS, /\?focus=<\?= e\(\$anchor\) \?>#/, 'the Needs-your-OK links must carry the focus target');
  assert.doesNotMatch(APPROVALS, /<script/i, 'this page must stay JavaScript-free (no JS network requests)');
  // Names in the waiting list come from each item's ONE review context, never the collection list row:
  assert.match(APPROVALS, /automation_approval_review_context\('script', \$sid\)/, 'the list must use the review context');
  assert.match(CSS, /\.mp-panel\.mp-focus\{outline:2px solid var\(--blue\)/,
    'the blue ring styling must exist');
});
