#!/usr/bin/env node
/**
 * Reads the screens gallery manifest and fails when a table is wider than the card it sits in.
 *
 *   node portal/tests/screens_gallery_table_check.mjs <path to manifest.json>
 *
 * The gallery records, for every screenshot, each visible table that does not fit (`wide_tables`):
 *   - sticks_out: the table reaches past its card with nothing to contain it (it is drawn over the page);
 *   - clipped:    a box with hidden overflow cuts the table off, and the rest cannot be reached at all;
 *   - scrolls:    the table sits in a box that scrolls sideways, and some of it is out of view;
 *   - hinted:     that scrolling box carries the shared "Scroll sideways to see more" line.
 *
 * What fails:
 *   - any view: a table that sticks out of its card, or is clipped;
 *   - a phone:  a table that scrolls sideways without the hint (the shared behaviour promises one);
 *   - desktop:  a table that needs sideways scrolling at all, unless its screen is listed below with the
 *               reason. A button that cannot shrink any more makes its table wider instead; before this
 *               check only a page wider than its screen was caught, and a table scrolling inside its
 *               card went unnoticed.
 * A screenshot without a reading is reported too: a check that silently skips its subject proves nothing.
 */
import { readFile } from 'node:fs/promises';

/** Screens whose table is meant to scroll sideways on a desktop screen, each with the reason. */
export const SCROLLS_ON_DESKTOP = {
};

/** Runs in the page: every visible table in the page content that does not fit where it sits. */
export function scanWideTables() {
  const wide = [];
  let tables = 0;
  for (const table of document.querySelectorAll('main table')) {
    const box = table.getBoundingClientRect();
    if (box.width === 0 || box.height === 0) continue;
    // a closed <details> keeps its content's size in Chromium, but nothing of it is on screen
    if (typeof table.checkVisibility === 'function' && !table.checkVisibility()) continue;
    tables++;
    const frame = table.closest('.card') || document.querySelector('main');
    const frameBox = frame.getBoundingClientRect();
    // the nearest box, the table itself included, that scrolls or cuts off sideways
    let holder = null;
    let cuts = false;
    for (let el = table; el && el !== document.body; el = el.parentElement) {
      const ox = getComputedStyle(el).overflowX;
      if (ox === 'auto' || ox === 'scroll') { holder = el; break; }
      if (ox === 'hidden' || ox === 'clip') { holder = el; cuts = true; break; }
      if (el === frame) break;
    }
    const out_of_view = holder ? holder.scrollWidth - holder.clientWidth : 0;
    const past_card = holder ? 0 : Math.round(box.right - frameBox.right);
    if (past_card <= 1 && out_of_view <= 4) continue;
    const name = [...table.querySelectorAll('thead th')].map((th) => th.textContent.replace(/\s+/g, ' ').trim()).filter(Boolean).slice(0, 3).join(', ');
    wide.push({
      table: (name || table.className || 'table').slice(0, 60),
      sticks_out: past_card > 1 ? past_card : 0,
      clipped: cuts && out_of_view > 4 ? out_of_view : 0,
      scrolls: !cuts && out_of_view > 4 ? out_of_view : 0,
      hinted: Boolean(holder && holder.classList.contains('mp-scrolls')),
    });
  }
  return { tables, wide };
}

/** Pure: returns the list of problems for a parsed manifest (empty when everything is fine). */
export function tableProblems(manifest, allowed = SCROLLS_ON_DESKTOP) {
  const shots = Array.isArray(manifest && manifest.shots) ? manifest.shots : [];
  const problems = [];
  for (const s of shots) {
    if (s.tech_refused || s.ok === false || s.capture_error || !s.file) continue;
    const width = Number(String(s.viewport || '').split('x')[0]) || 0;
    const where = `${s.screen} (${s.role}, ${s.state}, ${width} wide, ${s.theme})`;
    const reading = s.wide_tables;
    if (!reading || !Array.isArray(reading.wide)) { problems.push(`${where}: the manifest has no table reading`); continue; }
    for (const t of reading.wide) {
      if (t.sticks_out > 0) problems.push(`${where}: the table "${t.table}" sticks ${t.sticks_out}px out of its card`);
      else if (t.clipped > 0) problems.push(`${where}: the table "${t.table}" is cut off, ${t.clipped}px cannot be reached`);
      else if (t.scrolls > 0 && width > 0 && width < 781) {
        if (!t.hinted) problems.push(`${where}: the table "${t.table}" scrolls sideways (${t.scrolls}px out of view) without the hint`);
      } else if (t.scrolls > 0 && !allowed[s.screen]) {
        problems.push(`${where}: the table "${t.table}" is ${t.scrolls}px wider than its card and scrolls sideways`);
      }
    }
  }
  return problems;
}

if (process.argv[1] && import.meta.url.endsWith(process.argv[1].replace(/\\/g, '/').split('/').pop())) {
  const file = process.argv[2];
  if (!file) { console.error('usage: screens_gallery_table_check.mjs <manifest.json>'); process.exit(2); }
  let manifest;
  try { manifest = JSON.parse(await readFile(file, 'utf8')); }
  catch (e) { console.error(`Cannot read the gallery manifest at ${file}: ${e.message}`); process.exit(2); }
  const problems = tableProblems(manifest);
  if (problems.length) {
    console.error('Tables that are wider than their card:');
    for (const p of problems) console.error('  - ' + p);
    process.exit(1);
  }
  const listed = Object.keys(SCROLLS_ON_DESKTOP);
  console.log(`Every table fits its card${listed.length ? ` (meant to scroll on a desktop: ${listed.join(', ')})` : ''}.`);
}
