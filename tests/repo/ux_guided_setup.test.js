'use strict';

/**
 * UX SWEEP — GUIDED SETUP ("WIZARD") GUARD (test-only; founder directive 2026-07-29).
 *
 * Field-found, verbatim: "I think it's turned on. Hard to tell because I don't know where to look,
 * how to look, what to look at, or what I'm looking at… When beginning an automatic fix, it should
 * automatically navigate from step to step to get the automatic fix working."
 *
 * This guard pins the guided setup bar:
 *
 *   1. a session pointer remembers the ONE thing being set up (script / schedule / automation);
 *   2. the current step is RECOMPUTED from live approval + enabled state on every load — never a
 *      stored step number — so the bar can never lie about where you are;
 *   3. creating a script from a ready-made fix, a schedule, or an automatic fix starts the walk;
 *   4. the bar renders on BOTH pages the walk crosses (hub + Approvals), with one button and a
 *      "Stop guiding me" escape;
 *   5. the "Take me to the switch" step deep-links to the exact row on the hub, which opens its
 *      collapsed tile and highlights itself;
 *   6. the bar NEVER approves, enables, or changes anything — it only points (no mutation calls).
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const GUIDE = readN('portal/lib/guide.php');
const HUB = readN('portal/public/automation.php');
const APPROVALS = readN('portal/public/automation_approvals.php');
const CSS = readN('portal/public/assets/css/app.css');
const WESTY = readN('portal/lib/westy.php');
const CATALOG = readN('portal/public/script_catalog.php');

test('a session pointer remembers the one item being set up', () => {
  assert.match(GUIDE, /\$_SESSION\['mp_guide'\] = \['kind' => \$kind, 'id' => \$id\]/,
    'the pointer stores only kind + id (the step itself is never stored)');
  assert.match(GUIDE, /function mp_guide_clear\(\): void \{ unset\(\$_SESSION\['mp_guide'\]\); \}/,
    'there must be a way to clear it');
  assert.match(GUIDE, /if \(!isset\(\$_GET\['guide_dismiss'\]\)\) return;/,
    'the escape hatch must exist');
});

test('the current step is recomputed from live state, never stored', () => {
  assert.match(GUIDE, /\$ctx\s+= automation_approval_review_context\(\$kind, \$id\)/,
    'the bar reads the item ONE review context (4A.4 one-fetch discipline)');
  assert.match(GUIDE, /\$ctx\['script_state'\]/, 'step 1 derives from the referenced-script state');
  assert.match(GUIDE, /\$ctx\['subject_state'\]/, 'step 2 derives from the subject state');
  assert.match(GUIDE, /empty\(\$sub\['is_enabled'\]\)/, 'step 3 derives from the real enabled flag');
  assert.match(GUIDE, /mp_guide_clear\(\);\s*\n\s*return \['name' => \$name, 'done' => true/,
    'a fully-on item celebrates once and stops guiding');
  assert.match(GUIDE, /deleted\/unreadable — stop guiding/,
    'a deleted item stops the walk instead of pointing at a ghost');
});

test('every setup path starts the walk', () => {
  assert.match(HUB, /mp_guide_set\('script', \(int\)\$r\['id'\]\)/,
    'saving a ready-made fix starts at approve-the-script');
  assert.match(HUB, /if \(\$eid === 0\) mp_guide_set\('script', \(int\)\$r\['id'\]\)/,
    'a brand-new manual script starts the walk too');
  assert.match(HUB, /mp_guide_set\('schedule', \(int\)\$r\['id'\]\)/,
    'a new schedule starts its 3-step walk');
  assert.match(HUB, /mp_guide_set\('automation', \(int\)\$r\['id'\]\)/,
    'a new automatic fix starts its 3-step walk');
  assert.match(HUB, /require_once __DIR__ \. '\/\.\.\/lib\/guide\.php';/,
    'the hub must load the guide');
  // The Script catalog import path (field-found gap: "I didn't see any wizard at all"):
  assert.match(CATALOG, /require_once __DIR__ \. '\/\.\.\/lib\/guide\.php';/,
    'the catalog must load the guide');
  assert.match(CATALOG,
    /\$afterResolution\['status'\]\s*===\s*'up_to_date'[\s\S]*mp_guide_set\('script', \(int\)\$afterRow\['id'\]\)/,
    'a catalog import starts the walk only on a post-import row whose provenance is confirmed current');
  assert.match(CATALOG, /Next: approve it on the Approvals page — the Setting-up bar will walk you from there\./,
    'the import flash must say what happens next');
});

test('the bar renders on every page the walk crosses, with one button and an escape', () => {
  for (const [name, page] of [['hub', HUB], ['approvals', APPROVALS], ['catalog', CATALOG]]) {
    assert.match(page, /mp_guide_current\(\)/, `${name} must compute the bar`);
    assert.match(page, /\('Setting up "' \. e\(\$mpGuide\['name'\]\)/, `${name} must name what is being set up`);
    assert.doesNotMatch(page, /🧭|🎉/, `${name} says it in words, with no emoji`);
    assert.match(page, /— step ' \. \(int\)\$mpGuide\['step'\] \. ' of ' \. \(int\)\$mpGuide\['total'\]/,
      `${name} must say which step of how many`);
    assert.match(page, /\?guide_dismiss=1/, `${name} must offer the escape hatch`);
    assert.match(page, /\$mpGuide\['done'\] \? 'All set!' : /, `${name} must say when it is finished`);
  }
  assert.match(HUB, /mp_guide_handle_dismiss\('automation\.php'\)/, 'the hub handles the escape');
  assert.match(APPROVALS, /mp_guide_handle_dismiss\('automation_approvals\.php'\)/, 'approvals handles the escape');
  assert.match(CATALOG, /mp_guide_handle_dismiss\('script_catalog\.php'\)/, 'the catalog handles the escape');
});

test('the switch step deep-links to the exact row, which opens and highlights', () => {
  assert.match(GUIDE, /'href' => 'automation\.php\?focus=' \. \$kind \. '-' \. \$id \. '#' \. \$kind \. '-' \. \$id/,
    'the last step must land on the item row, not a bare page');
  assert.match(HUB, /<tr id="schedule-<\?= \(int\)\$sc\['id'\] \?>">/, 'schedule rows must be anchored');
  assert.match(HUB, /<tr id="automation-<\?= \(int\)\$au\['id'\] \?>">/, 'automatic-fix rows must be anchored');
  assert.match(HUB, /if\(el\.tagName==='DETAILS'\)el\.open=true;var p=el\.parentNode;while\(p\)\{if\(p\.tagName==='DETAILS'\)p\.open=true;p=p\.parentNode;\}/,
    'a deep link must open the target tile itself AND every collapsed tile above it');
  assert.match(HUB, /el\.classList\.add\('mp-focus'\)/, 'the landing row must highlight itself');
  assert.match(CSS, /tr\.mp-focus td\{background:rgba\(31,143,214,\.14\)\}/, 'the row highlight must exist');
});

test('the bar only ever POINTS — it never approves, enables, or mutates', () => {
  for (const forbidden of [/automation_approval_record\s*\(/, /schedule_set_enabled\s*\(/,
    /automation_set_enabled\s*\(/, /mp_set_row_enabled\s*\(/, /script_save\s*\(/, /schedule_save\s*\(/,
    /automation_save\s*\(/, /->prepare\s*\(/, /\bdb\(\)\s*\(/]) {
    assert.doesNotMatch(GUIDE, forbidden, `guide.php must not mutate or touch the DB directly (${forbidden})`);
  }
  assert.doesNotMatch(GUIDE, /fingerprint/, 'the bar never mentions fingerprints');
  // Westy must be able to explain the bar exists and what it does:
  const PROMPT = WESTY.replace(/'\s*\n\s*\.\s*'/g, '');
  assert.match(PROMPT, /"Setting up" bar appears at the top of the page and walks through each remaining step with one button/,
    'Westy must know the bar walks the operator step by step');
  assert.match(PROMPT, /disappears by itself once the item is on/,
    'Westy must know it goes away when done');
});

test('re-saving a fix you already have is a signpost, never a dead end', () => {
  const i = HUB.indexOf("$action === 'playbook_add'");
  assert.ok(i >= 0, 'the playbook_add handler must exist');
  const block = HUB.slice(i, i + 4000);   // the handler is the last action; 4000 chars covers all branches
  // It must find the existing script by name BEFORE attempting a save:
  assert.match(block, /strcasecmp\(\(string\)\(\$s0\['name'\] \?\? ''\), \(string\)\$tpl\['name'\]\) === 0/,
    'the handler must find the existing script by name first');
  // The four truthful branches, each naming the next click:
  assert.match(block, /automation_approval_can_enable\(\$kind, \$use\[3\]\)[^]*if \(!\$gate\['ok'\]\)[^]*scheduled_scripts_enabled\(\) : automation_enabled\(\)[^]*Its current approvals are in place/);
  assert.doesNotMatch(block, /already working/i, 'a switch and approvals alone do not prove successful execution');
  assert.match(block, /is turned off — the Setting-up bar will walk you to the switch/,
    'a disabled user item must route the walk to ITS switch');
  assert.match(block, /is already saved and approved\. Next: put it on a timer/,
    'an approved-but-unused duplicate must point at scheduling');
  assert.match(block, /is already in your script library\. Next: approve it/,
    'an unapproved duplicate must point at approving');
  // The robot dead-end is gone from this path:
  assert.doesNotMatch(block, /A script with that name already exists/,
    'the playbook path must never surface the duplicate-name error');
  // And the tile prevents the confusing click in the first place:
  assert.match(HUB, /In your library ✓/, 'already-saved rows must be marked in the tile');
  assert.match(HUB, /\$scriptNames = array_map\(static fn\(\$s\) => strtolower/,
    'the tile must know which fixes are already saved');
});

test('approving is a door too — it starts the walk at the next step', () => {
  // Field-found, verbatim: "I approved the script and then nothing happened. It should take me to
  // whatever page is next to implement the automatic repair."
  const i = APPROVALS.indexOf("automation_approval_record($kind, $id");
  assert.ok(i >= 0, 'the decision recorder call must exist');
  const block = APPROVALS.slice(i, i + 3000);   // the success branch of the POST handler
  assert.match(block, /mp_guide_set\(\$kind, \$id\)/,
    'a successful approve must start (or advance) the walk for that very item');
  assert.match(block, /The Setting-up bar below shows your next step\./,
    'the approve flash must say where the next step is shown');
  assert.match(block, /\$action === 'approve' && \$kind !== 'assistant'/,
    'only approves of script/schedule/automation start the walk — rejects and the Assistant do not');
});

test('with no pointer, an almost-finished item still gets pointed at (common-sense fallback)', () => {
  assert.match(GUIDE, /function mp_guide_unfinished\(\): \?array/,
    'there must be a no-pointer fallback finder');
  assert.match(GUIDE, /\$cand = mp_guide_unfinished\(\);/,
    'the bar must consult the fallback when no session pointer exists');
  assert.match(GUIDE, /scripts_list\(\)/, 'the fallback reuses the same list fetchers as the Approvals page');
  assert.match(GUIDE, /schedules_list\(\)/, 'the fallback can see which scripts already have a schedule');
  assert.match(GUIDE, /automations_list\(\)/, 'the fallback can see turned-off automatic fixes');
  assert.match(GUIDE, /\$_SESSION\['mp_guide_mute'\] = \['kind' => \$cand\[0\], 'id' => \$cand\[1\]\]/,
    'the escape hatch must hush the fallback too');
  assert.match(GUIDE, /unset\(\$_SESSION\['mp_guide_mute'\]\)/,
    'starting a new setup always unmutes the bar');
});

test('the script catalog speaks plain words — no "library content" robot jargon', () => {
  assert.match(CATALOG, /They are saved in your Scripts list only — nothing was turned on, scheduled, or run\./,
    'the import flash must say what actually happened in plain words');
  assert.doesNotMatch(CATALOG, /Imported scripts are library content only/,
    'the robot flash phrase is gone');
  assert.doesNotMatch(CATALOG, /Importing adds inert library content only/,
    'the intro must not call imports "inert library content" either');
  assert.match(CATALOG, /Importing only saves them into your Scripts list/,
    'the intro says the plain-words version');
});

test('the schedule step lands on an OPEN, pre-filled form — not a collapsed tile mid-page', () => {
  // Field-found, verbatim: "it just jumped to the middle of the page. It didnt open the next step…
  // It needs to open the next step with the task already filled out so all the user has to do is
  // click buttons to enable the self healing."
  assert.match(GUIDE, /'href' => 'automation\.php\?guide_schedule=' \. \$id \. '#sec-sched'/,
    'the schedule step must carry the script id to the hub, not a bare hash');
  assert.match(HUB, /\$_GET\['guide_schedule'\]/, 'the hub must read the prefill request');
  assert.match(HUB, /id="sec-sched"<\?= \$prefillScript > 0 \|\| \$new === 'schedule' \? ' open' : '' \?>>/,
    'the Scheduled tasks tile must render OPEN when the bar sends you there');
  assert.match(HUB, /<div id="sched-adv" class="fx-form">\s*<form method="post" class="rule-editor" style="margin-top:10px" id="sched-form">/,
    'the form inside it is in plain view: there is no second fold to open');
  assert.doesNotMatch(HUB, /<summary>Advanced:/, 'no form on the hub sits behind an "Advanced" fold');
  assert.match(HUB, /if \(\$prefillScript > 0 \|\| \$prefillAuto > 0 \|\| \$focusRow !== '' \|\| \$new === 'schedule' \|\| \$new === 'fix'\) \$tab = 'runs';/,
    'and the tab that holds it is the one shown');
  assert.match(HUB, /\$s\['id'\] === \$prefillScript \? ' selected' : ''/,
    'the script must be pre-picked in the schedule form');
  assert.match(HUB, /id="sc-name" value="<\?= e\(\$prefillName\) \?>"/,
    'the schedule name must be pre-filled from the script name');
});

test('the guide is an on-screen bubble next to the step, not a tile at the top of the page', () => {
  // Field-found, verbatim: "It needs to be a bubble that pops up next to the next step after the
  // camera moves to the next step. Right now the next step is a tile at the top… Nobody will know
  // its there unless its clearly on the screen. Humans are lazy."
  assert.match(CSS, /\.mp-guide\{position:fixed/, 'the bubble must float on-screen, not sit at the top');
  assert.match(CSS, /@keyframes mpGuideIn/, 'it must pop in so it gets noticed');
  for (const [name, page] of [['hub', HUB], ['approvals', APPROVALS], ['catalog', CATALOG]]) {
    assert.match(page, /id="mp-guide" data-target="<\?= e\(\(string\)\(\$mpGuide\['target'\] \?\? ''\)\) \?>"/,
      `${name} must carry the step's landing spot for docking`);
  }
  assert.match(GUIDE, /\$bar\['target'\] = \$frag;/,
    'the bar must derive the landing spot from its own link');
  assert.match(HUB, /getElementById\('mp-guide'\)/, 'the hub docks the bubble beside the step target');
  assert.doesNotMatch(APPROVALS, /getElementById\('mp-guide'\)/,
    'the Approvals page stays 100% JS-free (4A.4) — its bubble parks in the corner');
});

test('how often is pre-filled with the recommended settings', () => {
  // Field-found, verbatim: "how often needs to be preloaded with the recommended settings."
  const CATLIB = readN('portal/lib/script_catalog.php');
  assert.match(CATLIB, /function mp_catalog_schedule_hint_for\(string \$scriptName\): \?array/,
    'the catalog must know a recommended schedule per script');
  assert.match(CATLIB, /default:\s*return null;\s*\/\/ remediation: when needed/,
    'repairs get NO schedule hint — a repair runs when needed, not on a timer');
  assert.match(CATLIB, /case 'diagnostics': return \['recurrence' => 'daily'/,
    'diagnostics recommend a daily digest');
  assert.match(HUB, /mp_catalog_schedule_hint_for\(\$prefillName\)/, 'the hub uses the recommendation');
  assert.match(HUB, /\$prefillRec === 'daily' \? ' selected' : ''/, 'the recurrence is pre-picked');
  assert.match(HUB, /id="sc-at" value="<\?= e\(\$prefillAt\) \?>"/, 'the time is pre-filled');
  assert.match(HUB, /\$i === \$prefillDow \? ' selected' : ''/, 'the weekday is pre-picked');
  assert.match(HUB, /id="sc-int" value="<\?= \(int\)\$prefillInt \?>"/, 'the interval is pre-filled');
  assert.match(HUB, /recommended settings<\/b> are pre-filled/, 'the form must SAY the settings are recommended');
});

test('the step highlights its own button and the opt-out is prominent', () => {
  // Field-found, verbatim: "it needs to tell you what to do by highlighting the button the step is
  // on… There also needs to be an option to dismiss the tutorial and it needs to be prominent."
  assert.match(CSS, /\.mp-btn-highlight\{animation:mpBtnGlow/, 'the step button must glow');
  assert.match(CSS, /\.mp-guide-x\{position:absolute/, 'the dismiss control must be a prominent corner button');
  for (const [name, page] of [['hub', HUB], ['approvals', APPROVALS], ['catalog', CATALOG]]) {
    assert.match(page, /<a class="mp-guide-x" href="\?guide_dismiss=1" title="Stop the tutorial"/,
      `${name} must show the prominent dismiss`);
  }
  assert.match(APPROVALS, /btn-sm btn-primary<\?= \$open \? ' mp-btn-highlight' : '' \?>/,
    'the Approve button glows on the focused review panel — server-side, JS-free');
  assert.match(HUB, /\$focusRow === \('schedule-' \. \(int\)\$sc\['id'\]\) \? ' mp-btn-highlight'/,
    'the schedule Turn on glows on the turn-on step');
  assert.match(HUB, /\$focusRow === \('automation-' \. \(int\)\$au\['id'\]\) \? ' mp-btn-highlight'/,
    'the fix Turn on glows on the turn-on step');
  assert.match(HUB, /btn-sm btn-primary<\?= \$prefillScript > 0 \? ' mp-btn-highlight' : '' \?>">Save schedule/,
    'Save schedule glows when the tutorial sent you there');
  assert.match(HUB, /tag tag-st-resolved" title="Filled in from the recommended settings">recommended/,
    'the recommended option is visibly tagged');
});

test('the tutorial pre-fills the alert-triggered fix form with recommended settings too', () => {
  // Field-found, verbatim: "All automatic fixes, while in the tutorial, should populate the
  // recommended settings so the user just has to click through all the approvals and pop up warnings."
  const CATLIB = readN('portal/lib/script_catalog.php');
  assert.match(CATLIB, /function mp_catalog_automation_recommended_for\(string \$scriptName\): bool/,
    'the catalog must know which scripts are repairs (alert hook) vs routines (timer)');
  assert.match(GUIDE, /mp_catalog_automation_recommended_for\(\$name\)/,
    'the guide routes repairs to the alert-hook form, everything else to the timer');
  assert.match(GUIDE, /'href' => 'automation\.php\?guide_automation=' \. \$id \. '#sec-auto'/,
    'the alert-hook step carries the script id');
  assert.match(HUB, /\$_GET\['guide_automation'\]/, 'the hub reads the automation pre-fill request');
  assert.match(HUB, /id="sec-auto"<\?= \$prefillAuto > 0 \|\| \$new === 'fix' \? ' open' : '' \?>>/, 'the fixes tile opens');
  assert.match(HUB, /<div id="auto-adv" class="fx-form">\s*<form method="post" class="rule-editor" style="margin-top:10px" id="auto-form">/, 'its form is in plain view');
  assert.match(HUB, /\$s\['id'\] === \$prefillAuto \? ' selected' : ''/, 'the script is pre-picked');
  assert.match(HUB, /id="au-cool" value="<\?= \(int\)\$prefillAutoCool \?>"/, 'recommended cooldown is pre-filled');
  assert.match(HUB, /id="au-max" value="<\?= \(int\)\$prefillAutoMax \?>"/, 'recommended daily cap is pre-filled');
  assert.match(HUB, /btn-sm btn-primary<\?= \$prefillAuto > 0 \? ' mp-btn-highlight' : '' \?>">Save alert-triggered fix/,
    'Save automatic fix glows when the tutorial sent you there');
});
