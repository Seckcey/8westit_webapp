'use strict';
/**
 * Audit D, D8: retired words must not come back. The vocabulary and the retired words live in
 * portal/lib/glossary.php; this guard reads its 'retired' list and counts each retired word in the text a
 * technician or MSP administrator can see.
 *
 * "Text a person can see" is approximated as in audit D section 2.1:
 *   - in PHP files, the HTML outside PHP blocks (text between tags and the title, placeholder, aria-label,
 *     alt, value and data-confirm* attributes), plus string literals that read like a sentence;
 *   - in JavaScript, string literals that read like a sentence.
 * Comments are ignored. A literal reads like a sentence when it starts with a capital letter and contains a
 * space; SQL is ignored.
 *
 * It is a ratchet. The words on main when the guard was added are counted per file in
 * retired_words_baseline.json. A file may never have more of a retired word than its baseline (a file
 * without an entry has none), so every change can only remove them. When you remove some, you may lower the
 * baseline in the same change: MP_WRITE_RETIRED_BASELINE=1 node --test "tests/repo/retired_words.test.js"
 * rewrites it from the source, and refuses to raise any count. Never raise it by hand: say the new text in
 * the glossary's words instead.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const GLOSSARY = path.join(ROOT, 'portal/lib/glossary.php');
const BASELINE = path.join(__dirname, 'retired_words_baseline.json');
const DIRS = ['portal/public', 'portal/lib', 'portal/resources/views'];
const SKIP_DIRS = new Set(['vendor', 'w365', 'node_modules', 'api']);
const SKIP_FILES = new Set(['portal/lib/glossary.php']);

const QUOTED = String.raw`'((?:[^'\\]|\\.)*)'`;
const ENTRY = new RegExp(String.raw`^\s*` + QUOTED + String.raw`\s*=>\s*\[` + QUOTED
  + String.raw`,\s*\[((?:'(?:[^'\\]|\\.)*'(?:,\s*)?)*)\],\s*(true|false)\],\s*$`);
const unquote = (s) => s.replace(/\\(.)/g, '$1');

/** The retired list, read from glossary.php's one-line entries. */
function retired() {
  const lines = fs.readFileSync(GLOSSARY, 'utf8').split(/\r?\n/);
  const start = lines.findIndex((l) => l.includes("'retired' => ["));
  if (start < 0) throw new Error("glossary.php has no 'retired' list");
  const out = [];
  for (const raw of lines.slice(start + 1)) {
    if (/^\s*\],?\s*$/.test(raw)) break;                          // the end of the list
    if (/^\s*\/\//.test(raw) || !raw.trim()) continue;
    const m = ENTRY.exec(raw);
    if (!m) throw new Error('glossary.php: a retired entry this guard cannot read: ' + raw.trim());
    out.push({ word: unquote(m[1]), instead: unquote(m[2]),
      keep: [...m[3].matchAll(new RegExp(QUOTED, 'g'))].map((k) => unquote(k[1])), caseSensitive: m[4] === 'true' });
  }
  return out;
}
const esc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
function matcher(entry) {
  const plural = /^[A-Za-z]+$/.test(entry.word) ? '(?:e?s)?' : '';
  return new RegExp('(?<![A-Za-z0-9_])' + esc(entry.word) + plural + '(?![A-Za-z0-9_])', entry.caseSensitive ? 'g' : 'gi');
}

function files(dir, out = []) {
  const abs = path.join(ROOT, dir);
  if (!fs.existsSync(abs)) return out;
  for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
    const rel = dir + '/' + entry.name;
    if (entry.isDirectory()) { if (!SKIP_DIRS.has(entry.name)) files(rel, out); }
    else if (/\.(php|js)$/.test(entry.name) && !SKIP_FILES.has(rel)) out.push(rel);
  }
  return out;
}

const SQL = /\b(SELECT|INSERT INTO|UPDATE\s+\w+\s+SET|DELETE FROM|WHERE|JOIN)\b/;
function stripComments(code) {
  return code.replace(/\/\*[\s\S]*?\*\//g, ' ').replace(/(^|[\s;{}])\/\/[^\n]*/g, '$1').replace(/(^|\n)\s*#[^\n]*/g, '$1');
}
/** String literals in code that read like a sentence. */
function sentences(code) {
  const out = [];
  const lit = /'((?:[^'\\\n]|\\.)*)'|"((?:[^"\\\n]|\\.)*)"|`((?:[^`\\]|\\.)*)`/g;
  for (const m of stripComments(code).matchAll(lit)) {
    let s = (m[1] ?? m[2] ?? m[3] ?? '');
    if (s.includes('<')) s = s.replace(/<[^>]*>/g, ' ');
    if (/^\s*[A-Z][\s\S]*\s/.test(s) && !SQL.test(s)) out.push(s);
  }
  return out;
}
/** What a person can see in one HTML stretch: text between tags, and the attributes that are read out. */
function htmlText(html) {
  const out = [];
  const cleaned = html.replace(/<!--[\s\S]*?-->/g, ' ');
  for (const m of cleaned.matchAll(/\s(?:title|placeholder|aria-label|alt|value|data-confirm(?:-body|-ok)?)="([^"]*)"/g)) out.push(m[1]);
  out.push(cleaned.replace(/<script\b[\s\S]*?<\/script>/gi, ' ').replace(/<style\b[\s\S]*?<\/style>/gi, ' ').replace(/<[^>]*>/g, ' '));
  return out;
}
function visibleText(file, src) {
  if (file.endsWith('.js')) return sentences(src);
  const out = [];
  // PHP blocks and the HTML between them; <script> bodies are read as JavaScript.
  for (const part of src.split(/(<\?(?:php|=)[\s\S]*?(?:\?>|$))/)) {
    if (/^<\?(php|=)/.test(part)) { out.push(...sentences(part)); continue; }
    out.push(...htmlText(part));
    for (const s of part.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)) out.push(...sentences(s[1]));
  }
  return out;
}
function count(text, entries) {
  const found = {};
  for (const entry of entries) {
    let t = text;
    for (const keep of entry.keep) t = t.split(keep).join(' ');
    const n = (t.match(matcher(entry)) || []).length;
    if (n) found[entry.word] = n;
  }
  return found;
}
function scan() {
  const entries = retired();
  const result = {};
  for (const f of DIRS.flatMap((d) => files(d)).sort()) {
    const text = visibleText(f, fs.readFileSync(path.join(ROOT, f), 'utf8')).join('\n');
    const found = count(text, entries);
    if (Object.keys(found).length) result[f] = found;
  }
  return { entries, result };
}

const { entries, result } = scan();
if (process.env.MP_WRITE_RETIRED_BASELINE === '1') {
  const old = fs.existsSync(BASELINE) ? JSON.parse(fs.readFileSync(BASELINE, 'utf8')) : null;
  // Rewriting may only lower counts, unless this is the first baseline.
  if (old) for (const [f, words] of Object.entries(result)) for (const [w, n] of Object.entries(words)) {
    if (n > ((old[f] || {})[w] || 0)) throw new Error(`Refusing to raise the baseline: ${f} "${w}" ${(old[f] || {})[w] || 0} -> ${n}`);
  }
  fs.writeFileSync(BASELINE, JSON.stringify(result, null, 2) + '\n');
}
const baseline = JSON.parse(fs.readFileSync(BASELINE, 'utf8'));

test('the glossary lists the decided words and readable retired entries', () => {
  const words = entries.map((e) => e.word);
  for (const w of ['endpoint', 'machine', 'customer', 'tenant', 'patch', 'Remote In', 'Dashboard', 'Users & Techs', 'Automatic Fixes', 'NOC', 'Westy capabilities', 'Computer security']) {
    assert.ok(words.includes(w), 'glossary.php retires "' + w + '"');
  }
  const src = fs.readFileSync(GLOSSARY, 'utf8');
  for (const w of ["'computer'", "'client'", "'alert'", "'updates'", "'Connect'", "'Home'", "'Team'", "'Protection'", "'Scripts and fixes'", "'Health board'", "'Recent computers'", "'Westy settings'"]) {
    assert.ok(src.includes(w + ' '), 'glossary.php defines ' + w);
  }
  for (const e of entries) assert.ok(e.instead.length > 1, e.word + ' says what to use instead');
});

test('the guard sees visible text and leaves code, comments and kept phrases alone', () => {
  const e = (word, keep = [], caseSensitive = false) => ({ word, instead: 'x', keep, caseSensitive });
  const php = "<?php $x = db()->prepare('SELECT * FROM endpoints WHERE tenant_id=?'); // the endpoint\n$y = 'patch_settings'; ?>\n"
    + "<h2>Recent endpoints</h2><p title=\"Pick a machine\">Endpoint protection is on.</p><?= e('Ask your customer first.') ?>"
    + "<script>el('p', '', 'Two patches are waiting.'); /* a tenant */</script>";
  const text = visibleText('x.php', php).join('\n');
  assert.deepEqual(count(text, [e('endpoint', ['Endpoint protection']), e('machine'), e('customer'), e('tenant'), e('patch')]),
    { endpoint: 1, machine: 1, customer: 1, patch: 1 });
  assert.deepEqual(count('The NOC board. A noc. Users & Techs', [e('NOC', [], true), e('Users & Techs')]), { NOC: 1, 'Users & Techs': 1 });
  assert.deepEqual(count('dispatch patchy patches', [e('patch')]), { patch: 1 });
});

test('no page, view or script has more retired words than it had (the counts may only go down)', () => {
  const grown = [];
  for (const [f, words] of Object.entries(result)) {
    for (const [w, n] of Object.entries(words)) {
      const allowed = (baseline[f] || {})[w] || 0;
      if (n > allowed) {
        const entry = entries.find((x) => x.word === w);
        grown.push(`${f}: "${w}" ${n} (was ${allowed}); say "${entry.instead}" instead`);
      }
    }
  }
  assert.deepEqual(grown, [], 'Retired words came back. Use the glossary\'s words (portal/lib/glossary.php).');
});

test('every baseline entry is a retired word (a file that is gone simply has none)', () => {
  const words = new Set(entries.map((e) => e.word));
  for (const [f, ws] of Object.entries(baseline)) {
    for (const w of Object.keys(ws)) assert.ok(words.has(w), f + ': "' + w + '" is in the glossary');
  }
});
