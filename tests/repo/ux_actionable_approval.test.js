'use strict';

/**
 * UX SWEEP — ACTIONABLE APPROVAL GUIDANCE GUARD (test-only; founder directive 2026-07-29).
 *
 * Field-found: the founder saved a ready-made fix, saw "Script not reviewed", and had no way to know
 * what to do next ("this thing is SO hard to use and understand"). A state message is a DEAD END
 * unless it tells you the next click. This guard pins the guidance layer on the Automatic Fixes hub:
 *
 *   1. saving a ready-made fix tells you the next step (approve it, then schedule it);
 *   2. every approval badge that is NOT "Approved" links straight to the Approvals page (admin view);
 *   3. the enable-refusal messages are plain words naming the exact page — no "administrator",
 *      no "production-approved" robot-speak;
 *   4. Westy can answer the exact question: his grounding prompt explains the full loop AND what
 *      "approval: Not reviewed" means (needs one click, not homework).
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
const WESTY = readN('portal/lib/westy.php');

test('saving a ready-made fix names the next step', () => {
  const i = PAGE.indexOf("playbook_add', \$tpl['name'])");
  assert.ok(i >= 0, 'the playbook_add handler must exist');
  const flash = PAGE.slice(i, i + 400);
  assert.match(flash, /Next: approve it on the Approvals page \(top menu\)/,
    'the success flash must say what to do next (approve), not just "added"');
  assert.match(flash, /Scheduled tasks tile/, 'the flash must point at the schedule step too');
});

test('a not-approved badge is a link to the Approvals page, never a dead end', () => {
  assert.match(PAGE, /if \(\$state !== MP_APPROVAL_APPROVED && \$isAdmin\)/,
    'the link applies to every non-approved state (and stays admin-only)');
  assert.match(PAGE, /<a href="automation_approvals\.php" title="Needs approval before it can run/,
    'the badge links straight to the page where it is fixed, with a plain-words title');
});

test('enable refusals are plain words naming the exact page', () => {
  assert.match(APPROVAL, /Open the Approvals page \(top menu\) and click Approve, then turn it on\./,
    'the not-approved refusal must say where and what to click');
  assert.match(APPROVAL, /its approval expired for safety\. Open the Approvals page \(top menu\)/,
    'the stale-approval refusal must explain the expiry in plain words');
  assert.doesNotMatch(APPROVAL, /An administrator must approve the exact current revision/,
    'robot-speak must not come back');
  assert.doesNotMatch(APPROVAL, /not production-approved/,
    '"production-approved" jargon must not come back');
});

test('Westy can answer "it says Script not reviewed"', () => {
  // Reconstruct the RUNTIME prompt from its PHP concatenation segments before matching sentences.
  const PROMPT = WESTY.replace(/'\s*\n\s*\.\s*'/g, '');
  assert.match(PROMPT, /The full loop is: save the fix, approve the script, create the schedule, approve the schedule, turn it on\./,
    'his grounding must carry the whole loop in one breath');
  assert.match(PROMPT, /approval: Not reviewed" means the item needs that one-click approval/,
    'he must explain the badge as a one-click step, not homework');
  assert.match(PROMPT, /nobody needs to read any code/, 'he must defuse the word "reviewed"');
});
