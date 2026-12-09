'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const areas = ['lib', 'public', 'resources', 'cron'];
const entries = [
  'apply_managed_customer_identity_outbox_migration.php',
  'apply_snmp_health_monitoring_migration.php',
  'seed_agent_update_hold.php',
  'westy_unsent_repair_schema.php',
];
const libraries = [
  'managed_customer_identity_outbox_migration_contract.php',
  'westy_failure_outbox_migration_contract.php',
];

function read(file) {
  return fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n');
}

function finding(file, source, offset, reason) {
  return `${file}:${source.slice(0, offset).split('\n').length}: ${reason}`;
}

const stringLiteral = /'(?:\\[\s\S]|[^'\\])*'|"(?:\\[\s\S]|[^"\\])*"|`(?:\\[\s\S]|[^`\\])*`/;
const blockComment = /\/\*[\s\S]*?(?:\*\/|$)/;
const lineComment = /\/\/[^\n]*/;
const hashComment = /#(?!\[)[^\n]*/;
const sqlComment = /--(?=\s)[^\n]*/;
const markupComment = /<!--[\s\S]*?(?:-->|$)/;
const psComment = /<#[\s\S]*?(?:#>|$)/;
const commentStyles = {
  '.sql': [blockComment, hashComment, sqlComment],
  '.css': [blockComment],
  '.js': [blockComment, lineComment], '.mjs': [blockComment, lineComment],
  '.sh': [hashComment], '.ps1': [psComment, hashComment],
};
function lexemes(file, includeWords = false) {
  const comments = commentStyles[path.extname(file).toLowerCase()] ?? [blockComment, lineComment, hashComment, sqlComment, markupComment, psComment];
  const parts = [stringLiteral, ...comments];
  if (includeWords) parts.push(/<\?php\b|\$?\w+|===|!==|=>|\?\?|\|\||&&|\S/i);
  return new RegExp(parts.map(part => part.source).join('|'), 'gi');
}
const isComment = text => /^(?:\/[/*]|<!--|<#|#|--)/.test(text);
const blank = text => text.replace(/[^\n]/g, ' ');

// An apostrophe in HTML is not the beginning of a PHP string in the next block.
function* sections(file, source) {
  let start = 0;
  if (/\.php$/i.test(file)) {
    const opening = /<\?(?:php\b|=)/gi;
    const closing = new RegExp(lexemes(file).source + '|\\?>', 'gi');
    let tag;
    while ((tag = opening.exec(source))) {
      if (start < tag.index) yield [start, source.slice(start, tag.index)];
      closing.lastIndex = opening.lastIndex;
      let end = source.length;
      let match;
      while ((match = closing.exec(source))) {
        if (match[0] === '?>') { end = closing.lastIndex; break; }
        if (/^(?:\/\/|#)/.test(match[0]) && match[0].includes('?>')) {
          end = match.index + match[0].indexOf('?>') + 2;
          break;
        }
      }
      yield [tag.index, source.slice(tag.index, end)];
      start = opening.lastIndex = end;
    }
  }
  if (start < source.length) yield [start, source.slice(start)];
}

// Keep quoted values intact so braces, keywords and comment markers in strings stay data.
function tokens(source, file = '') {
  const words = [];
  const parts = lexemes(file, true);
  for (const [start, section] of sections(file, source)) {
    for (const match of section.matchAll(parts)) {
      if (!isComment(match[0])) words.push({ value: match[0], at: start + match.index });
    }
  }
  return words;
}

// SQL may be in bare text, a heredoc or several PHP literals. Blank comments in
// place and record each removed quote/dot/quote so findings still cite the source.
function sqlView(file, source) {
  const strings = [];
  const sqlParts = lexemes('query.sql');
  const sourceParts = lexemes(file);
  const masked = Array.from(sections(file, source), ([start, section]) => section.replace(sourceParts, (part, offset) => {
    if (isComment(part)) return blank(part);
    const at = start + offset;
    if (part[0] !== '`') strings.push({ at, end: at + part.length });
    const body = part.slice(1, -1).replace(sqlParts, value => isComment(value) ? blank(value) : value);
    return part[0] + body + part.at(-1);
  })).join('');
  const pieces = [];
  const joins = [];
  let start = 0;
  let removed = 0;
  for (let i = 1; i < strings.length; i++) {
    const left = strings[i - 1].end;
    const right = strings[i].at;
    if (!/^\s*\.\s*$/.test(masked.slice(left, right))) continue;
    pieces.push(masked.slice(start, left - 1));
    start = right + 1;
    joins.push({ at: left - 1 - removed, length: start - (left - 1) });
    removed += start - (left - 1);
  }
  pieces.push(masked.slice(start));
  return { text: pieces.join(''), joins };
}

const objectType = '(?:TABLE|TRIGGER|PROCEDURE|FUNCTION|INDEX|VIEW|DATABASE|SCHEMA|EVENT|USER|ROLE)';
const name = "(?:[`][^`]+[`]|'[^'\\n]*'|\"[^\"\\n]*\"|[\\w$%*-]+)";
const account = name + '(?:\\s*@\\s*' + name + ')?';
const qualified = name + '(?:\\s*\\.\\s*' + name + ')?';
const modifiers = [
  'OR\\s+REPLACE', 'TEMPORARY', 'UNIQUE', 'FULLTEXT', 'SPATIAL', 'AGGREGATE',
  'ALGORITHM\\s*=\\s*\\w+', 'SQL\\s+SECURITY\\s+(?:DEFINER|INVOKER)',
  `DEFINER\\s*=\\s*(?:CURRENT_USER\\s*\\(\\s*\\)|${account})`,
].join('|');
const ddl = `\\b(?:CREATE|ALTER|DROP|TRUNCATE)\\s+(?:(?:${modifiers})\\s+)*${objectType}\\b`;
const rename = `\\bRENAME\\s+${objectType}\\s+${account}(?:\\s*\\.\\s*${name})?\\s+TO\\b`;
const onPrivileges = `[\\w\\s,()*\x60]+?\\s+ON\\s+(?:(?:TABLE|FUNCTION|PROCEDURE)\\s+)?(?:${qualified}|${account})`;
const privileges = `(?:${onPrivileges}|ALL\\s+PRIVILEGES\\s*,\\s*GRANT\\s+OPTION|${account}(?:\\s*,\\s*${account})*)`;
const recipient = `${account}(?=\\s*(?:$|[;,'")\\]]|\\b(?:WITH|AS|REQUIRE|IDENTIFIED|CASCADE|RESTRICT|IGNORE)\\b))`;
const privilegedSql = new RegExp([
  ddl, rename, `\\bGRANT\\s+${privileges}\\s+TO\\s+${recipient}`, `\\bREVOKE\\s+${privileges}\\s+FROM\\s+${recipient}`,
  // The privilege and ON clause are visible even if PHP supplies the target at runtime.
  '\\b(?:GRANT|REVOKE)\\s+[\\w\\s,()`]+?\\s+ON\\b(?=\\s*(?:[\\x22\\x27]\\s*\\.|\\{?\\$))',
  '\\bSET\\s+(?:GLOBAL|PERSIST(?:_ONLY)?)\\b',
  '(?:^|(?<=[\\n;\\x22\\x27`]))[\\t ]*DELIMITER\\b(?=(?:[\\t ]+[^\\s\\x22\\x27`]+)?[\\t ]*(?:$|[\\x22\\x27`]))',
].join('|'), 'gim');

function sqlFindings(file, source) {
  const { text, joins } = sqlView(file, source);
  const problems = [];
  for (const match of text.matchAll(privilegedSql)) {
    if (/^CREATE\b/i.test(match[0]) && /\bSHOW\s+$/i.test(text.slice(0, match.index))) continue;
    // A role grant can read like ordinary prose. Require a statement boundary for that form.
    if (/^(?:GRANT|REVOKE)\b/i.test(match[0]) && !/\bON\b/i.test(match[0])
      && !/(?:^|[\n;'"`]|\b(?:BEGIN|THEN))[\t ]*$/i.test(text.slice(0, match.index))) continue;
    const at = joins.filter(join => join.at <= match.index).reduce((i, join) => i + join.length, match.index);
    problems.push(finding(file, source, at, 'schema-changing or privileged SQL'));
  }
  return problems;
}

// Take one operand, including nested calls, without picking up later arguments or statements.
function operand(words, start) {
  let depth = 0;
  let end = start;
  for (; end < words.length; end++) {
    const value = words[end].value;
    if (!depth && [')', ']', '}', ',', ';'].includes(value)) break;
    if (['(', '[', '{'].includes(value)) depth++;
    if ([')', ']', '}'].includes(value)) depth--;
  }
  return words.slice(start, end);
}

const quoted = word => /^['"`]/.test(word);
const unquote = word => word.slice(1, -1).replace(/\\(['"\\])/g, '$1');
const portalPath = path.posix;
const allowedFolders = [...areas, 'config'].map(area => `/checkout/portal/${area}/`);

// Evaluate only literal concatenation, __DIR__ and dirname(). Never open the target.
function staticPath(expr, directory) {
  let i = 0;
  function term() {
    const word = expr[i++]?.value;
    if (!word) return null;
    if (quoted(word)) return word[0] === '"' && /\$[\w{]/.test(word) ? null : unquote(word);
    if (word.toUpperCase() === '__DIR__') return directory;
    if (word === '(') {
      const value = concat();
      return expr[i++]?.value === ')' ? value : null;
    }
    if (word.toLowerCase() !== 'dirname' || expr[i++]?.value !== '(') return null;
    let value = concat();
    if (value === null) return null;
    let levels = 1;
    if (expr[i]?.value === ',') {
      i++;
      levels = Number(expr[i++]?.value);
      if (!Number.isSafeInteger(levels) || levels < 1) return null;
    }
    while (levels-- > 0 && value !== '/' && value !== '.') value = portalPath.dirname(value);
    return expr[i++]?.value === ')' ? value : null;
  }
  function concat() {
    let value = term();
    while (value !== null && expr[i]?.value === '.') {
      i++;
      const next = term();
      value = next === null ? null : value + next;
    }
    return value;
  }
  const value = concat();
  return i === expr.length ? value : null;
}

const includeWord = /^(?:include|require)(?:_once)?$/i;
const readerWord = /^(?:file_get_contents|file|fopen|readfile|SplFileObject|readFile(?:Sync)?|createReadStream|readAll(?:Text|Lines|Bytes)|open|fetch)$/i;
const sqlFile = /\.sql(?:[?#].*)?$/i;
const tooling = /(?:^|\/)(?:tools|deploy|portal\/(?:db|tests))(?:\/|$)/i;
const literalParts = expr => expr.filter(word => quoted(word.value)).map(word => unquote(word.value).replaceAll('\\', '/'));
const shellRead = /(?:^(?:[ \t]*)|(?<=[;&|])[ \t]*)(?:cat|source|Get-Content|\.)[ \t]+[^\n;|&]*?\.sql(?=['"\s;|&)]|$)|(?<!<)<(?!<)\s*(?:"[^"\n]*\.sql"|'[^'\n]*\.sql'|[^\s;|&<>'"]+\.sql)(?=\s|[;|&)]|$)/gim;

function loadFindings(file, source) {
  const words = tokens(source, file);
  const directory = portalPath.dirname('/checkout/' + file);
  const problems = [];
  const sqlVariables = new Set();
  const hasSql = /\.sql\b/i.test(source);
  for (let i = 0; i < words.length; i++) {
    const { value, at } = words[i];
    if (hasSql && /^\$?\w+$/.test(value) && words[i + 1]?.value === '=' && words[i + 2]?.value !== '=') {
      const expr = operand(words, i + 2);
      const isPath = !expr.some(word => ['[', '{', '=>'].includes(word.value))
        && (sqlFile.test(literalParts(expr).join('')) || (expr.length === 1 && sqlVariables.has(expr[0].value)));
      sqlVariables.delete(value);
      if (isPath) sqlVariables.add(value);
    }
    const include = includeWord.test(value);
    const reader = readerWord.test(value) && words[i + 1]?.value === '(';
    if (hasSql && /^(?:exec|shell_exec|system|passthru|popen|proc_open)$/i.test(value) && words[i + 1]?.value === '(') {
      const command = literalParts(operand(words, i + 2));
      if (command.join(' ').match(shellRead)) problems.push(finding(file, source, at, 'command reads a .sql file'));
    }
    if (!include && !reader) continue;
    const expr = operand(words, i + (include ? 1 : 2));
    const parts = literalParts(expr);
    const literal = parts.join('');
    const mode = words[i + 3 + expr.length]?.value ?? '';
    if (/^(?:fopen|open|SplFileObject)$/i.test(value) && /^(['"])[waxc]b?\1$/.test(mode)) continue;
    if (sqlFile.test(literal) || parts.some(part => sqlFile.test(part)) || expr.some(word => sqlVariables.has(word.value))) {
      problems.push(finding(file, source, at, 'reads a .sql file'));
    } else if (include) {
      const value = staticPath(expr, directory)?.replaceAll('\\', '/');
      const target = value === undefined ? null : portalPath.resolve(directory, value);
      const outside = target !== null && (tooling.test(target) || /^[a-z][\w+.-]*:/i.test(value)
        || !allowedFolders.some(dir => target.startsWith(dir)));
      if (outside || tooling.test(literal) || parts.some(part => tooling.test(part))) {
        problems.push(finding(file, source, at, 'include points outside the release/settings folders or names unshipped tooling'));
      }
    }
  }
  if (hasSql && (/\.(?:sh|bash|ps1|sql)$/i.test(file) || /^#![^\n]*\b(?:sh|bash|pwsh)\b/.test(source))) {
    const shell = source.replace(lexemes(file), part => isComment(part) ? blank(part) : part);
    for (const match of shell.matchAll(shellRead)) problems.push(finding(file, source, match.index, 'reads a .sql file'));
  }
  return problems;
}

function afterGroup(words, start, open, close) {
  let depth = 0;
  for (let i = start; i < words.length; i++) {
    if (words[i].value === open) depth++;
    if (words[i].value === close && --depth === 0) return i + 1;
  }
  return words.length;
}

const pilot = 'portal/cron/snmp_health_pilot.php';
const pilotConstant = 'MP_SNMP_HEALTH_PILOT_APPLIER';
const applierReference = new RegExp(`\\b(?:apply_\\w+_migration\\.php|${pilotConstant})\\b`, 'gi');

// Compare whole tokens. A commented-out call or a call printed in a message cannot qualify.
function matchesAt(words, start, expected) {
  return expected.every((value, i) => {
    const actual = words[start + i]?.value;
    if (value.startsWith("'")) return !!actual && /^['"]/.test(actual) && unquote(actual) === unquote(value);
    return value === actual;
  });
}

function applierFindings(file, source) {
  if (file !== pilot) {
    return Array.from(source.matchAll(applierReference), match => finding(file, source, match.index, 'applier reference outside the SNMP pilot'));
  }
  const words = tokens(source);
  const problems = [];
  let declared = false;
  let calls = 0;
  for (let i = 0; i < words.length; i++) {
    const { value, at } = words[i];
    if (value === pilotConstant && words[i - 1]?.value === 'const' && words[i + 1]?.value === '='
      && /^(['"])\/[^'"$]*\/apply_snmp_health_monitoring_migration\.php\1$/.test(words[i + 2]?.value)
      && words[i + 3]?.value === ';') {
      declared = true;
      i += 3;
      continue;
    }
    if (!value.match(applierReference)) continue;
    const fixedArgv = matchesAt(words, i - 5, ['snmp_health_pilot_process', '(', '[', "'/usr/bin/php'", ','])
      && matchesAt(words, i + 1, [',', "'introspect'", ',', "'--portal-root'", ',', 'MP_SNMP_HEALTH_PILOT_APP_ROOT', ']', ')']);
    if (fixedArgv) calls++;
    else problems.push(finding(file, source, at, 'applier use must pass the fixed introspect command'));
  }
  if (!declared || !calls) problems.push(finding(file, source, 0, 'missing the installed applier or its introspect call'));

  const helper = words.findIndex((word, i) => word.value === 'snmp_health_pilot_process' && words[i - 1]?.value === 'function');
  const body = words.findIndex((word, i) => helper >= 0 && i > helper && word.value === '{');
  let forwarded = false;
  if (body >= 0) {
    const end = afterGroup(words, body, '{', '}');
    for (let i = body + 1; i < end; i++) {
      if (words[i].value !== '$command') continue;
      if (matchesAt(words, i - 2, ['proc_open', '(', '$command', ','])) forwarded = true;
      else if (!matchesAt(words, i - 2, ['count', '(', '$command', ')']) && !matchesAt(words, i, ['$command', '===', '[', ']'])) {
        problems.push(finding(file, source, words[i].at, 'process helper must pass the original argument array'));
      }
    }
  }
  if (!forwarded) problems.push(finding(file, source, words[helper]?.at ?? 0, 'missing direct proc_open of the argument array'));
  return problems;
}

function releaseFindings(source) {
  const file = 'deploy/deploy.sh';
  const problems = [];
  const definitions = [
    ['AREAS', /^[ \t]*AREAS(?:\[[^\]]*\])?\+?=/gm, `AREAS=\\(\\s*${areas.join('\\s+')}\\s*\\)`],
    ['git_paths', /^[ \t]*(?:function\s+)?git_paths\s*(?:\(\s*\)\s*)?\{/gm,
      `git_paths\\s*\\(\\s*\\)\\s*\\{\\s*echo\\s+${areas.map(area => 'portal/' + area).join('\\s+')}\\s*(?:;|\\n)\\s*\\}`],
  ];
  for (const [label, definition, expected] of definitions) {
    const matches = [...source.matchAll(definition)];
    if (!matches.length) problems.push(finding(file, source, 0, 'missing ' + label));
    const exact = new RegExp('^[ \\t]*' + expected + '[ \\t]*(?:#[^\\n]*)?(?:\\n|$)');
    for (const [i, match] of matches.entries()) {
      if (i || !exact.test(source.slice(match.index))) problems.push(finding(file, source, match.index, label + ' must specify only the four shipped folders'));
    }
  }
  return problems;
}

function* shippedFiles(folder) {
  for (const item of fs.readdirSync(path.join(REPO_ROOT, folder), { withFileTypes: true })) {
    const file = folder + '/' + item.name;
    if (item.isDirectory()) yield* shippedFiles(file);
    else {
      assert.ok(item.isFile(), file + ':1: expected a readable repository file');
      const data = fs.readFileSync(path.join(REPO_ROOT, file));
      let source;
      if (data[0] === 0xff && data[1] === 0xfe) source = data.subarray(2).toString('utf16le');
      else if (data[0] === 0xfe && data[1] === 0xff) source = data.subarray(2).swap16().toString('utf16le');
      else if (!data.includes(0)) source = data.toString('utf8');
      if (source !== undefined) yield [file, source.replace(/\r\n/g, '\n')];
    }
  }
}

test('the release script packages only the four shipped folders', () => {
  assert.deepEqual(releaseFindings(read('deploy/deploy.sh')), []);
});

test('every shipped text file keeps migration SQL and privileged tooling outside the app', () => {
  const problems = [];
  let sawPilot = false;
  for (const area of areas) {
    for (const [file, source] of shippedFiles('portal/' + area)) {
      if (file === pilot) sawPilot = true;
      problems.push(...sqlFindings(file, source), ...loadFindings(file, source), ...applierFindings(file, source));
    }
  }
  if (!sawPilot) problems.push(pilot + ':1: missing SNMP pilot');
  assert.deepEqual(problems, []);
});

function checkEntry(file, source) {
  const words = tokens(source);
  const pattern = code => tokens(code).map(word => word.value);
  const header = pattern('<?php declare(strict_types=1);');
  if (!matchesAt(words, 0, header)) return finding(file, source, 0, 'expected the PHP strict-types declaration');
  let i = header.length;

  // The seed defines a function before its direct-script branch. Skip its declaration only.
  if (file.endsWith('/seed_agent_update_hold.php')) {
    if (words[i]?.value === 'function') {
      const body = words.findIndex((word, index) => index > i && word.value === '{');
      if (body >= 0) i = afterGroup(words, body, '{', '}');
    }
    const branch = pattern("if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {");
    if (matchesAt(words, i, branch)) i += branch.length;
    const refusal = pattern("if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) { fwrite(STDERR,");
    const message = i + refusal.length;
    if (matchesAt(words, i, refusal) && /^['"]/.test(words[message]?.value ?? '')
      && matchesAt(words, message + 1, pattern('); exit(1); }'))) return;
  } else {
    const refusal = pattern("if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }");
    if (matchesAt(words, i, refusal)) return;
  }
  return finding(file, source, words[i]?.at ?? source.length, 'expected CLI refusal before entry-point work');
}

test('every top-level PHP deploy tool is classified and refuses non-CLI entry', () => {
  const folder = 'tools/deploy';
  const names = fs.readdirSync(path.join(REPO_ROOT, folder), { withFileTypes: true })
    .filter(item => !item.isDirectory() && /\.php$/i.test(item.name)).map(item => item.name);
  const expected = [...entries, ...libraries];
  const problems = [];
  for (const name of new Set([...names, ...expected])) {
    const file = `${folder}/${name}`;
    if (!expected.includes(name)) problems.push(`${file}:1: classify new deploy tool as an entry script or library`);
    else if (!names.includes(name)) problems.push(`${file}:1: listed deploy tool is missing`);
    else if (entries.includes(name)) {
      const issue = checkEntry(file, read(file));
      if (issue) problems.push(issue);
    }
  }
  assert.deepEqual(problems, []);
});

test('the SQL scanner finds planted statements at their original lines', () => {
  const objects = ['TABLE', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'INDEX', 'VIEW', 'DATABASE', 'SCHEMA', 'EVENT', 'USER', 'ROLE'];
  const samples = objects.flatMap(object => ['CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME']
    .map(verb => `${verb} ${object} old_name${verb === 'RENAME' ? ' TO new_name' : ''};`));
  samples.push(
    'cReAtE\nTeMpOrArY TABLE IF NOT EXISTS sample (id INT);', 'DROP TEMPORARY TABLE IF EXISTS sample;',
    'CREATE OR REPLACE VIEW sample AS SELECT 1;', 'CREATE UNIQUE INDEX sample ON t (id);',
    'CREATE DEFINER = `operator`@`%` TRIGGER sample BEFORE INSERT ON t FOR EACH ROW SET NEW.id = 1;',
    'CREATE OR REPLACE DEFINER=CURRENT_USER() SQL SECURITY INVOKER VIEW sample AS SELECT 1;',
    'GRANT SELECT, UPDATE ON sample.* TO reader;', "REVOKE SELECT ON sample.* FROM 'reader'@'%';",
    'GRANT report_reader TO reader;', 'REVOKE report_reader FROM reader;',
    "GRANT PROXY ON 'old_user'@'%' TO 'new_user'@'%';",
    "GRANT SELECT ON sample.* TO 'reader'@'%' WITH GRANT OPTION;",
    "$sql = 'GRANT SELECT ON ' . $scope . ' TO ' . $reader;",
    'REVOKE ALL PRIVILEGES, GRANT OPTION FROM reader;', 'SET GLOBAL sample = 1;', 'SeT\nPeRsIsT sample = 1;',
    'DELIMITER $$', 'DELIMITER //', "$sql = 'AL' .\n    'TER ' . \"TABLE sample ADD id INT\";",
    "/* before */ $sql = 'DROP ' /* join */ .\n 'VIEW IF EXISTS sample';",
  );
  for (const sample of samples) {
    const issues = sqlFindings('sample.php', `\n\n${sample}`);
    assert.equal(issues.length, 1, sample);
    assert.match(issues[0], /^sample\.php:3:/, sample);
  }
  const heredoc = "<?php\n$query = <<<'SQL'\nSELECT 1;\nALTER\nTABLE sample ADD id INT;\nSQL;";
  assert.match(sqlFindings('sample.php', heredoc).join('\n'), /^sample\.php:4:/);
  assert.match(sqlFindings('sample.php', "$s = 'a' .\n'b';\nDROP TABLE sample;").join('\n'), /^sample\.php:3:/);
});

test('the SQL scanner accepts read-only queries, ordinary words and comments', () => {
  for (const sample of [
    'SELECT TABLE_NAME FROM information_schema.TABLES;', 'SHOW CREATE TABLE sample;',
    "['grant' => true, 'revoke' => false]", 'You can grant access to this computer.',
    "echo 'Operators can grant access to devices';",
    'dragAndDropTable(); dropTarget.addEventListener("drop", handleDrop);', 'preALTER TABLE sample;',
    "throw new Error('The rename event was recorded');", 'delimiterKey = ",";',
    '// CREATE TABLE t (id INT);', '# GRANT ALL ON sample.* TO reader;',
    '/* DROP TRIGGER t;\nSET GLOBAL sample=1; */', '-- DROP TABLE sample;',
    'echo "A link with // in it"; // ALTER TABLE t ADD id INT;',
    'query("SELECT 1 /* DROP TABLE sample */");',
    'echo "Delimiter for CSV columns";',
  ]) assert.deepEqual(sqlFindings('sample.php', sample), [], sample);
  assert.match(sqlFindings('sample.css', '#theme { content: "DROP TABLE sample"; }').join('\n'), /sample\.css:1:/);
});

test('includes stay in release or settings folders and SQL file names are only data', () => {
  const file = 'portal/lib/sample.php';
  for (const source of [
    "include '../config/config.php';", "require_once dirname(__DIR__) . '/public/index.php';",
    "include_once(__DIR__ . '/../resources/example.txt');", "require $file;",
    "echo 'Apply ../db/migrations/x.sql first';", "log_message('x.sql'); file_get_contents('x.txt');",
    "file_get_contents('x.sql.example');", "fopen('export.sql', 'wb');", "echo 'cat x.sql for details';",
    "// require '../../tools/deploy/x.php';", "echo \"include '../tests/x.php';\";",
  ]) assert.deepEqual(loadFindings(file, source), [], source);
  for (const source of [
    "include '../../tools/deploy/x.php';", "require_once __DIR__ . '/../db/migrations/x.sql';",
    "include_once(dirname(__DIR__) . '/tests/x.php');", "require (__DIR__ . '/../../unshipped/x.php');",
    "include $root . '/portal/db/x.php';", "require $root . '/portal/tests/x.php';",
    "require get_root($base) . '/deploy/x.php';", "include ($which ? 'safe.php' : 'tools/x.php');",
    "require_once $root . '/lib/tools/x.php';", "include_once $base . '/deploy/x.php';",
    "require __DIR__ . '/de' . 'ploy/x.php';", "require '/outside.php';",
    "file_get_contents(__DIR__ . '/x.sql');", "readfile('x.sql');", "fopen($folder . '/x.sql', 'rb');",
    "file('x.sql');", "include './x.sql';", "fs.readFileSync('x.sql', 'utf8');", "shell_exec('cat x.sql');",
  ]) assert.match(loadFindings(file, '\n' + source).join('\n'), /^portal\/lib\/sample\.php:2:/, source);
  assert.match(loadFindings(file, "$file = __DIR__ . '/x.sql';\nfile_get_contents($file);").join('\n'), /sample\.php:2:/);
  const mixed = "<p>Don't load tools here.</p>\n<?php echo '?>'; include __DIR__ . '/../../other/x.php'; ?>\n<p>It's done.</p>";
  assert.match(loadFindings(file, mixed).join('\n'), /sample\.php:2:/);
  for (const shell of ["cat 'x.sql'", "mysql < x.sql", 'while read -r row; do echo "$row"; done < input.sql']) {
    assert.match(loadFindings('portal/cron/sample.sh', shell).join('\n'), /sample\.sh:1:/, shell);
  }
});

test('the pilot can only pass the fixed introspect arguments to its applier', () => {
  const source = [
    "<?php", "const MP_SNMP_HEALTH_PILOT_APPLIER='/ops/apply_snmp_health_monitoring_migration.php';",
    "function snmp_health_pilot_process(array $command):array { return proc_open($command, [], $pipes); }",
    "snmp_health_pilot_process(['/usr/bin/php', MP_SNMP_HEALTH_PILOT_APPLIER, 'introspect', '--portal-root', MP_SNMP_HEALTH_PILOT_APP_ROOT]);",
  ].join('\n');
  assert.deepEqual(applierFindings(pilot, source), []);
  for (const changed of [
    source.replace("'introspect'", "'apply'"), source.replace("'introspect'", "$mode"),
    source.replace('APP_ROOT]', "APP_ROOT, 'apply']"),
    source + "\nexec(MP_SNMP_HEALTH_PILOT_APPLIER);",
    source + "\nproc_open(['php', '/ops/apply_other_migration.php', 'apply'], [], $pipes);",
    source.replace('return proc_open', "$command[] = 'apply'; return proc_open"),
    source.replace('snmp_health_pilot_process([', '// snmp_health_pilot_process(['),
  ]) assert.ok(applierFindings(pilot, changed).length > 0, changed);
  assert.match(applierFindings('portal/lib/extra.php', '\n// apply_other_migration.php').join('\n'), /extra\.php:2:/);
  assert.match(applierFindings('portal/lib/extra.php', '\nexec(MP_SNMP_HEALTH_PILOT_APPLIER);').join('\n'), /extra\.php:2:/);
});

test('the release check rejects extra areas, archive paths and later overrides', () => {
  const source = 'AREAS=(lib public resources cron)\ngit_paths() { echo portal/lib portal/public portal/resources portal/cron; }\n';
  assert.deepEqual(releaseFindings(source), []);
  for (const [changed, line] of [
    [source.replace('cron)', 'cron db)'), 1], [source.replace('portal/cron;', 'portal/cron tools/deploy;'), 2],
    [source + 'AREAS+=(tests)', 3], [source + 'git_paths() { echo .; }', 3],
  ]) assert.ok(releaseFindings(changed).some(issue => issue.startsWith('deploy/deploy.sh:' + line + ':')), changed);
});
