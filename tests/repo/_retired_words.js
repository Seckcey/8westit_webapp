'use strict';

const fs = require('node:fs');
const path = require('node:path');
const GLOSSARY = path.resolve(__dirname, '../../portal/lib/glossary.php');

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

module.exports = { GLOSSARY, retired, count };
