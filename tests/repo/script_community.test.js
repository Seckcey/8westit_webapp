'use strict';

/** Community-script runtime guard for reviewed publish/import/upgrade and always-available owner withdrawal. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const rel = {
  lib: 'portal/lib/script_community.php',
  store: 'portal/lib/script_community_store.php',
  reviewIntent: 'portal/lib/script_community_review_token.php',
  surfaceLib: 'portal/lib/script_library_surface.php',
  surfacePage: 'portal/public/script_library.php',
  publishReviewPage: 'portal/public/script_library_publish_review.php',
  publishPage: 'portal/public/script_library_publish.php',
  importPage: 'portal/public/script_library_import.php',
  withdrawPage: 'portal/public/script_library_withdraw.php',
  upgradeReviewPage: 'portal/public/script_library_upgrade_review.php',
  upgradePage: 'portal/public/script_library_upgrade.php',
  surfaceProof: 'portal/tests/script_library_surface_test.php',
  controllerProof: 'portal/tests/script_library_controller_test.php',
  publishReviewProof: 'portal/tests/script_library_publish_review_controller_test.php',
  importControllerProof: 'portal/tests/script_library_import_controller_test.php',
  managementControllerProof: 'portal/tests/script_library_management_controller_test.php',
  upgradeReviewProof: 'portal/tests/script_library_upgrade_review_controller_test.php',
  importSessionProof: 'portal/tests/script_community_import_session_test.php',
  managementSessionProof: 'portal/tests/script_community_management_session_test.php',
  riskProof: 'portal/tests/script_risk_declaration_test.php',
  pure: 'portal/tests/script_community_test.php',
  reviewIntentProof: 'portal/tests/script_community_review_token_test.php',
  runtimeDb: 'portal/tests/script_community_runtime_db_test.php',
  migration: 'portal/db/migrations/2026-08-21_script_community_foundation.sql',
  db: 'tools/deploy/tests/script_community_foundation_migration_db_test.php',
  mineMigration: 'portal/db/migrations/2026-08-21_script_community_mine_index.sql',
  mineContract: 'tools/deploy/script_community_mine_index_migration_contract.php',
  mineApplier: 'tools/deploy/apply_script_community_mine_index_migration.php',
  mineVerifier: 'tools/deploy/tests/script_community_mine_index_verifier_test.php',
  mineDb: 'tools/deploy/tests/script_community_mine_index_migration_db_test.php',
  doc: 'docs/SCRIPT_COMMUNITY_FOUNDATION.md',
  catalogDoc: 'docs/SCRIPT_LIBRARY_V1_CATALOG.md',
  nextDoc: 'NEXT.md',
};

const communityMutationApis = [
  'mp_community_publish',
  'mp_community_withdraw',
  'mp_community_import',
  'mp_community_upgrade',
];

const communityHubReadApis = [
  'mp_community_browse',
  'mp_community_detail',
  'mp_community_mine',
  'mp_community_mine_detail',
];
const communityReadApis = [...communityHubReadApis, 'mp_community_upgrade_review'];
const communityApis = [...communityMutationApis, ...communityReadApis];

const communityReviewTokenApis = [
  'mp_community_review_token_issue',
  'mp_community_review_token_consume',
];

function read(file) { return fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n'); }
function stripComments(source) {
  return source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}
function communityTableWrites(source) {
  const normalized = stripComments(source).replace(/`/g, '');
  const matches = normalized.match(
    /(?:^|['"])\s*(?:INSERT|REPLACE|UPDATE|DELETE|TRUNCATE|LOAD)\b[^;]{0,1000}\bscript_community_(?:publications|withdrawals)\b/gim
  ) || [];
  return matches.map((statement) => statement.replace(/^['"]\s*/, ''));
}

test('every community-runtime artifact exists and the database-free proofs pass', (t) => {
  for (const file of Object.values(rel)) assert.ok(fs.existsSync(path.join(REPO_ROOT, file)), `${file} must exist`);
  for (const proof of [rel.pure, rel.reviewIntentProof, rel.surfaceProof, rel.controllerProof,
    rel.publishReviewProof, rel.importControllerProof, rel.managementControllerProof,
    rel.upgradeReviewProof, rel.importSessionProof, rel.managementSessionProof, rel.riskProof]) {
    try {
      const out = execFileSync('php', [proof], { cwd: REPO_ROOT, encoding: 'utf8' });
      assert.match(out, /(?:ALL \d+ (?:ASSERTIONS|CHECKS) PASSED|\d+ passed, 0 failed)/, out);
    } catch (error) {
      if (error && error.code === 'ENOENT' && process.env.GITHUB_ACTIONS !== 'true') {
        t.skip('php CLI is unavailable locally');
        return;
      }
      assert.fail(`${proof} failed:\n${(error.stdout || '') + (error.stderr || '')}`);
    }
  }
});

test('the closed community store is the only application writer to immutable shared records', () => {
  const store = stripComments(read(rel.store));
  for (const fn of communityApis) {
    assert.match(store, new RegExp(`function\\s+${fn}\\s*\\(`), `store must expose ${fn}`);
  }
  const exposedApis = [...store.matchAll(/^function\s+(mp_community_(?!store_)[a-z0-9_]+)\s*\(/gim)]
    .map((match) => match[1]);
  assert.deepEqual(exposedApis.sort(), [...communityApis].sort(),
    'the closed store must expose exactly the nine reviewed APIs');
  assert.match(store, /INSERT\s+INTO\s+script_community_publications\b/i,
    'publication must append one frozen record');
  assert.match(store, /INSERT\s+INTO\s+script_community_withdrawals\b/i,
    'withdrawal must append one terminal record');
  const storeWrites = communityTableWrites(store);
  assert.equal(storeWrites.length, 2, 'the store must contain exactly the two append-only shared-table writes');
  for (const statement of storeWrites) {
    assert.match(statement, /^INSERT\b/i, 'shared records may only be created with plain INSERT');
    assert.doesNotMatch(statement, /\bIGNORE\b|\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i,
      'shared-record INSERTs must not ignore or rewrite conflicts');
  }

  const applicationPhp = execFileSync('git', ['ls-files', 'portal'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).split(/\r?\n/).filter((file) => file.endsWith('.php')
    && file !== rel.store
    && !file.startsWith('portal/tests/')
    && !file.startsWith('portal/db/'));
  for (const file of applicationPhp) {
    assert.deepEqual(communityTableWrites(read(file)), [], `${file} must not bypass the closed community store`);
  }
});

test('the shared-table writer guard catches MySQL rewrite and deletion variants', () => {
  const forbidden = [
    'INSERT IGNORE INTO script_community_publications (id) VALUES (1)',
    'REPLACE INTO `script_community_withdrawals` (publication_id) VALUES (1)',
    'UPDATE LOW_PRIORITY `script_community_publications` SET name="changed"',
    'DELETE p FROM `script_community_publications` p WHERE p.id=1',
    'DELETE LOW_PRIORITY QUICK IGNORE w FROM script_community_withdrawals w WHERE w.publication_id=1',
    'TRUNCATE TABLE `script_community_publications`',
    'LOAD DATA INFILE "fixture" INTO TABLE script_community_withdrawals',
  ];
  for (const sql of forbidden) {
    assert.equal(communityTableWrites(sql).length, 1, `guard must catch: ${sql}`);
  }
  assert.deepEqual(
    communityTableWrites('SELECT * FROM `script_community_publications` WHERE id=?'),
    [],
    'read-only access must not be classified as a write'
  );
});

test('community APIs derive tenant context and reach only their exact reviewed entrypoints', () => {
  const store = stripComments(read(rel.store));
  for (const fn of communityApis) {
    const signature = store.match(new RegExp(`function\\s+${fn}\\s*\\(([^)]*)\\)`, 's'));
    assert.ok(signature, `store must define ${fn}`);
    assert.doesNotMatch(signature[1], /tenant/i, `${fn} must not accept caller-supplied tenant identity`);
  }
  assert.match(store, /\btenant_require\s*\(/, 'store mutations must derive the bound tenant server-side');
  assert.match(store, /\bmp_audit_write\s*\(/, 'store mutations must write through the transactional audit seam');
  for (const surface of ['script_schedules', 'automations', 'jobs', 'script_run_on_agent',
    'schedule_save', 'automation_save', 'queue_job']) {
    assert.ok(!store.includes(surface), `dark runtime store must not reach ${surface}`);
  }

  const applicationPhp = execFileSync('git', ['ls-files', 'portal'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).split(/\r?\n/).concat(rel.surfacePage, rel.publishReviewPage, rel.publishPage,
    rel.importPage, rel.withdrawPage, rel.upgradeReviewPage, rel.upgradePage)
    .filter((file, index, files) => files.indexOf(file) === index)
    .filter((file) => file.endsWith('.php')
    && file !== rel.store
    && !file.startsWith('portal/tests/')
    && !file.startsWith('portal/db/'));
  for (const file of applicationPhp) {
    const code = stripComments(read(file));
    if (file === rel.surfacePage) {
      assert.match(code, /script_community_store\.php/,
        'the Script Library page must use the closed store instead of direct shared-table SQL');
      for (const api of communityHubReadApis) {
        assert.equal((code.match(new RegExp(`\\b${api}\\s*\\(`, 'g')) || []).length, 1,
          `the Script Library page must invoke ${api} exactly once`);
      }
      for (const api of communityMutationApis) {
        assert.doesNotMatch(code, new RegExp(`\\b${api}\\s*\\(`),
          `the GET-only Script Library page must not invoke ${api}`);
      }
      continue;
    }
    if (file === rel.upgradeReviewPage) {
      assert.match(code, /script_community_store\.php/,
        'the upgrade review must resolve evidence only through the closed store');
      assert.equal((code.match(/\bmp_community_upgrade_review\s*\(/g) || []).length, 1,
        'the upgrade review must invoke exactly one bounded evidence read');
      for (const api of communityApis.filter((candidate) => candidate !== 'mp_community_upgrade_review')) {
        assert.doesNotMatch(code, new RegExp(`\\b${api}\\s*\\(`), `${file} must not invoke ${api}`);
      }
      continue;
    }
    if (file === rel.importPage) {
      assert.match(code, /script_community_store\.php/,
        'the import action must use the closed store instead of direct shared-table SQL');
      assert.equal((code.match(/\bmp_community_import\s*\(/g) || []).length, 1,
        'the import action must invoke exactly the private-copy operation');
      for (const api of [...communityReadApis, 'mp_community_publish', 'mp_community_withdraw',
        'mp_community_upgrade']) {
        assert.doesNotMatch(code, new RegExp(`\\b${api}\\s*\\(`),
          `the import action must not invoke ${api}`);
      }
      continue;
    }
    if (file === rel.publishPage || file === rel.withdrawPage || file === rel.upgradePage) {
      const expected = file === rel.publishPage ? 'mp_community_publish'
        : (file === rel.withdrawPage ? 'mp_community_withdraw' : 'mp_community_upgrade');
      assert.match(code, /script_community_store\.php/,
        `${file} must use the closed store instead of direct shared-table SQL`);
      assert.equal((code.match(new RegExp(`\\b${expected}\\s*\\(`, 'g')) || []).length, 1,
        `${file} must invoke exactly ${expected}`);
      for (const api of communityApis.filter((candidate) => candidate !== expected)) {
        assert.doesNotMatch(code, new RegExp(`\\b${api}\\s*\\(`), `${file} must not invoke ${api}`);
      }
      continue;
    }
    assert.doesNotMatch(code,
      /script_community_store\.php|\bmp_community_(?:publish|withdraw|browse|detail|mine|mine_detail|import|upgrade|upgrade_review)\s*\(/,
      `${file} must not expose or invoke the community runtime`);
  }
});

test('the Script Library review route stays admin-only, GET-only, escaped, and mutation-free', () => {
  const raw = read(rel.surfacePage);
  const page = stripComments(raw);
  const httpsAt = page.indexOf('enforce_https()');
  const adminAt = page.indexOf('require_admin()');
  const methodAt = page.indexOf("$_SERVER['REQUEST_METHOD']");
  const databaseAt = page.indexOf('db()');
  assert.ok(httpsAt >= 0 && httpsAt < adminAt && adminAt < methodAt && methodAt < databaseAt,
    'HTTPS and admin authority must precede the GET guard, which must precede library gathering');
  assert.match(page, /\$_SERVER\['REQUEST_METHOD'\][^\n]*\?\? 'GET'\) !== 'GET'/,
    'the route must allow only GET');
  assert.match(page, /header\('Allow: GET'\)/);
  assert.match(page, /http_response_code\(405\)/);
  assert.match(page, /mp_script_library_request\(\$_GET, isset\(\$_SERVER\['QUERY_STRING'\]\)/,
    'parsed and raw query values must pass together through the strict pure parser');
  assert.match(page, /layout_header\('Script Library', \$user, false, true\)/,
    'the page must suppress unrelated global-count reads and use the sensitive no-store response policy');
  assert.match(page, /layout_footer\(true\)/,
    'the sensitive review page must not widen its cross-origin surface in the footer');
  assert.match(page,
    /<div class="page-head">\s*<h2>Script Library<\/h2>\s*<a[^>]*>Back to Automatic Fixes<\/a>\s*<\/div>\s*<p class="page-sub">/s,
    'the shared page subtitle must follow the header row so Milepost CSS cannot overlap the heading');
  assert.match(page, /e\(\(string\)\(\$item\['body'\] \?\? ''\)\)/,
    'frozen bodies must cross the HTML boundary only through the shared escaper');
  for (const field of ['name', 'description', 'withdrawal_reason']) {
    assert.match(page, new RegExp(`e\\([^\\n]{0,160}\\$item\\['${field}'\\]`),
      `${field} must be escaped before rendering`);
  }
  assert.match(page, /\$declared = \(string\)\(\$item\['risk_level'\][^\n]+/,
    'declared risk must be read into a presentation-only scalar');
  assert.match(page, /declared risk:[^\n]+e\(\$declared\)/,
    'declared risk must be escaped at the HTML boundary');
  assert.match(page, /That publication is not available in this view\./,
    'missing, foreign, own, withdrawn, and inactive detail must share one neutral response');
  assert.doesNotMatch(page, /\$_(?:POST|REQUEST|FILES)\b|csrf_check\s*\(/i,
    'the GET review page must not parse or handle a state-changing request');
  assert.equal((page.match(/mp_community_review_token_issue\s*\(/g) || []).length, 2,
    'exclusive Community/Mine details may issue one import or owner-withdrawal review intent');
  assert.equal((page.match(/'import'\s*,\s*\[/g) || []).length, 1,
    'Community detail must issue exactly one import action binding');
  assert.equal((page.match(/'withdraw'\s*,\s*\[/g) || []).length, 1,
    'active Mine detail must issue exactly one withdrawal action binding');
  assert.match(page, /mp_script_library_import_enabled\s*\(\s*cfg\('script_community', null\)\s*\)/,
    'the GET surface must use the literal-true fail-closed import gate');
  assert.match(page,
    /<form method="post" action="script_library_import\.php" autocomplete="off">[\s\S]*name="csrf"[\s\S]*name="action" value="import"[\s\S]*name="review_token"[\s\S]*<\/form>/,
    'the reviewed import form must submit only the CSRF value, literal action, and opaque review token');
  assert.match(page,
    /<form method="post" action="script_library_withdraw\.php" autocomplete="off">[\s\S]*name="csrf"[\s\S]*name="action" value="withdraw"[\s\S]*name="review_token"[\s\S]*name="reason_code"[\s\S]*<\/form>/,
    'the reviewed owner-withdrawal form may add only one finite reason choice');
  for (const authority of ['tenant_id', 'uid', 'publication_id', 'catalog_revision']) {
    assert.doesNotMatch(page, new RegExp(`name=["']${authority}["']`, 'i'),
      `the form must not submit ${authority}`);
  }
  assert.doesNotMatch(page, /script_community_(?:publications|withdrawals)|\bmp_community_(?:publish|withdraw|import|upgrade)\s*\(/i,
    'the route must neither issue direct shared-table SQL nor invoke a community mutation');
  for (const call of ['audit', 'script_run_on_agent', 'schedule_save', 'automation_save', 'queue_job']) {
    assert.doesNotMatch(page, new RegExp(`\\b${call}\\s*\\(`),
      `the review page must not reach ${call}`);
  }
  assert.doesNotMatch(page, /\(int\)[^\n]*(?:publication|before|next_before_id)|(?:publication|before|next_before_id)[^\n]*\(int\)/i,
    'unsigned publication identities and cursors must never be narrowed to native integers');
  assert.doesNotMatch(page, /mp_script_library_(?:publish|withdraw)_enabled\s*\(/,
    'the Mine containment path must not depend on a publish or withdrawal release gate');
});

test('the import action burns reviewed intent durably before its one private-copy store call', () => {
  const raw = read(rel.importPage);
  const page = stripComments(raw);
  const sampleConfig = stripComments(read('portal/config/config.sample.php'));
  const httpsAt = page.indexOf('enforce_https()');
  const adminAt = page.indexOf('require_admin()');
  const methodAt = page.indexOf("$_SERVER['REQUEST_METHOD']");
  const parserAt = page.indexOf('mp_script_library_import_request($_POST, $rawBody)');
  const csrfAt = page.indexOf('csrf_check()');
  const gateAt = page.indexOf("mp_script_library_import_enabled(cfg('script_community', null))");
  const tenantAt = page.indexOf('tenant_require()');
  const consumeAt = page.indexOf('mp_community_review_token_consume(');
  const closeAt = page.indexOf('$burnSaved = mp_script_library_session_write_close()', consumeAt);
  const dbAt = page.indexOf('db()');
  const storeAt = page.indexOf('mp_community_import(');
  assert.ok(httpsAt >= 0 && httpsAt < adminAt && adminAt < methodAt && methodAt < parserAt
    && parserAt < csrfAt && csrfAt < gateAt && gateAt < tenantAt && tenantAt < consumeAt && consumeAt < closeAt
    && closeAt < dbAt && dbAt < storeAt,
  'auth, strict request parsing, CSRF, gate, consume, durable close, DB, and store must stay ordered');
  assert.match(page, /MP_SCRIPT_LIBRARY_IMPORT_BODY_MAX_BYTES\s*=\s*512/,
    'the raw form body must have a small fixed byte bound');
  assert.match(sampleConfig,
    /'script_community'\s*=>\s*\[[\s\S]{0,300}'import_enabled'\s*=>\s*false/,
    'the shipped sample gate must remain explicitly off');
  assert.match(page, /header\('Allow: POST'\)/, 'the method refusal must advertise only POST');
  assert.match(page, /Cache-Control: no-store, private, max-age=0/);
  assert.match(page, /Referrer-Policy: no-referrer/);
  assert.match(page, /layout_header\('Script Library import', \$user, false, true\)/);
  assert.match(page, /layout_footer\(true\)/);
  assert.match(page, /CONTENT_TYPE[\s\S]{0,600}application\/x-www-form-urlencoded/,
    'the route must require the exact browser form media type');
  assert.match(page, /\$rawQuery !== '' \|\| \$_GET !== \[\] \|\| \$_FILES !== \[\]/,
    'query and file inputs must be refused');
  assert.match(page, /if \(!\$burnSaved \|\| session_status\(\) === PHP_SESSION_ACTIVE\) \$respond\('storage'\)/,
    'a failed or still-active session close must refuse before storage');
  assert.equal((page.match(/\bmp_community_import\s*\(/g) || []).length, 1,
    'the endpoint may make only one store call');
  assert.match(page,
    /\$pdo = db\(\);\s*\$result = mp_community_import\(\s*\$pdo,\s*\(string\)\$binding\['publication_id'\],\s*\(int\)\$binding\['uid'\],\s*\(string\)\$binding\['catalog_revision'\]\s*\)/s,
    'all mutation arguments must come only from the consumed server-side binding');
  assert.doesNotMatch(page, /\$_POST\s*\[[^\]]*(?:tenant|uid|actor|publication|revision)/i,
    'browser POST values must never supply mutation authority');
  assert.doesNotMatch(page, /\$_REQUEST\b|<form\b/i,
    'the action route must not use collapsed request authority or render another mutation form');
  assert.doesNotMatch(page,
    /script_community_(?:publications|withdrawals)|\(int\)\s*\$binding\['publication_id'\]/i,
    'the action route must not bypass the store or narrow a full-width publication id');
  assert.doesNotMatch(page, /\bmp_community_(?:publish|withdraw|upgrade)\s*\(/,
    'publish, withdraw, and upgrade remain unreachable');
  for (const execution of ['approval_decide', 'script_run_on_agent', 'schedule_save', 'automation_save',
    'queue_job']) {
    assert.doesNotMatch(page, new RegExp(`\\b${execution}\\s*\\(`),
      `the import endpoint must not reach ${execution}`);
  }
  assert.match(page, /'imported' => \[200,/);
  assert.match(page, /'already_imported' => \[200,/);
});

test('the publish review is an escaped GET-only evidence page with a default-off exact-version intent', () => {
  const page = stripComments(read(rel.publishReviewPage));
  const httpsAt = page.indexOf('enforce_https()');
  const adminAt = page.indexOf('require_admin()');
  const methodAt = page.indexOf("$_SERVER['REQUEST_METHOD']");
  const parserAt = page.indexOf('mp_script_library_publish_review_request(');
  const sourceAt = page.indexOf('script_get(');
  const approvalAt = page.indexOf("automation_approval_state('script'");
  const gateAt = page.indexOf("mp_script_library_publish_enabled(cfg('script_community', null))");
  const issueAt = page.indexOf('mp_community_review_token_issue(');
  assert.ok(httpsAt >= 0 && httpsAt < adminAt && adminAt < methodAt && methodAt < parserAt
    && parserAt < sourceAt && sourceAt < approvalAt && gateAt < issueAt,
  'auth, GET guard, strict selector, source, approval, literal gate, and intent must stay ordered');
  assert.match(page, /header\('Allow: GET'\)/);
  assert.match(page, /layout_header\('Share script', \$user, false, true\)/);
  assert.match(page, /layout_footer\(true\)/);
  assert.match(page, /automation_approval_script_fingerprint\(\$script\)/,
    'the displayed source bytes must produce an independently checked fingerprint');
  assert.match(page, /hash_equals\(\$displayedFingerprint, \$approvalFingerprint\)/,
    'the approval read and displayed bytes must agree before an intent is issued');
  assert.match(page, /mp_community_publish_eligibility\(/,
    'the GET review must apply the pure owner, provenance, risk, runtime, and approval contract');
  assert.equal((page.match(/mp_community_review_token_issue\s*\(/g) || []).length, 1);
  assert.match(page,
    /<form method="post" action="script_library_publish\.php" autocomplete="off">[\s\S]*name="csrf"[\s\S]*name="action" value="publish"[\s\S]*name="review_token"[\s\S]*<\/form>/,
    'publish form authority must be only CSRF plus one opaque server-side binding');
  assert.match(page, /e\(\(string\)\(\$script\['body'\] \?\? ''\)\)/,
    'the exact source body must cross the HTML boundary only through the shared escaper');
  assert.doesNotMatch(page, /\$_(?:POST|REQUEST|FILES)\b|csrf_check\s*\(/i,
    'publish review must not accept a state-changing request');
  assert.doesNotMatch(page, /script_community_store\.php|\bmp_community_(?:publish|withdraw|import|upgrade)\s*\(/,
    'publish review must not expose a mutation or shared-table store');
  for (const authority of ['tenant_id', 'uid', 'source_script_id', 'source_fingerprint']) {
    assert.doesNotMatch(page, new RegExp(`name=["']${authority}["']`, 'i'),
      `the browser must not submit publish authority ${authority}`);
  }
});

test('publish and withdrawal POST controllers burn exact bindings before one closed-store mutation', () => {
  const sampleConfig = stripComments(read('portal/config/config.sample.php'));
  const publish = stripComments(read(rel.publishPage));
  const withdraw = stripComments(read(rel.withdrawPage));
  assert.match(sampleConfig,
    /'script_community'\s*=>\s*\[[\s\S]{0,300}'publish_enabled'\s*=>\s*false[\s\S]{0,120}'import_enabled'\s*=>\s*false[\s\S]{0,120}'upgrade_enabled'\s*=>\s*false/,
    'all three outward sharing and replacement switches must ship explicitly off');

  const publishOrder = [
    publish.indexOf('enforce_https()'), publish.indexOf('require_admin()'),
    publish.indexOf("$_SERVER['REQUEST_METHOD']"),
    publish.indexOf('mp_script_library_publish_request($_POST, $rawBody)'), publish.indexOf('csrf_check()'),
    publish.indexOf("mp_script_library_publish_enabled(cfg('script_community', null))"),
    publish.indexOf('tenant_require()'), publish.indexOf('mp_community_review_token_consume('),
    publish.indexOf('$burnSaved = mp_script_library_publish_session_write_close()'),
    publish.indexOf('db()'), publish.indexOf('mp_community_publish('),
  ];
  assert.ok(publishOrder.every((position) => position >= 0)
    && publishOrder.every((position, index) => index === 0 || publishOrder[index - 1] < position),
  'publish must stay ordered auth-parser-CSRF-gate-tenant-consume-close-DB-store');
  assert.equal((publish.match(/\bmp_community_publish\s*\(/g) || []).length, 1);
  assert.match(publish,
    /mp_community_publish\(\s*\$pdo,\s*\(int\)\$binding\['source_script_id'\],\s*\(int\)\$binding\['uid'\],\s*\(string\)\$binding\['source_fingerprint'\]/s,
    'publish mutation authority must come only from the consumed server binding');
  assert.doesNotMatch(publish, /\bmp_community_(?:withdraw|import|upgrade)\s*\(/);

  const withdrawOrder = [
    withdraw.indexOf('enforce_https()'), withdraw.indexOf('require_admin()'),
    withdraw.indexOf("$_SERVER['REQUEST_METHOD']"),
    withdraw.indexOf('mp_script_library_withdraw_request($_POST, $rawBody)'), withdraw.indexOf('csrf_check()'),
    withdraw.indexOf('mp_script_library_withdraw_reason('), withdraw.indexOf('tenant_require()'),
    withdraw.indexOf('mp_community_review_token_consume('),
    withdraw.indexOf('$burnSaved = mp_script_library_withdraw_session_write_close()'),
    withdraw.indexOf('db()'), withdraw.indexOf('mp_community_withdraw('),
  ];
  assert.ok(withdrawOrder.every((position) => position >= 0)
    && withdrawOrder.every((position, index) => index === 0 || withdrawOrder[index - 1] < position),
  'withdraw must stay ordered auth-parser-CSRF-fixed-reason-tenant-consume-close-DB-store');
  assert.equal((withdraw.match(/\bmp_community_withdraw\s*\(/g) || []).length, 1);
  assert.match(withdraw,
    /mp_community_withdraw\(\s*\$pdo,\s*\(string\)\$binding\['publication_id'\],\s*\(int\)\$binding\['uid'\],\s*\(string\)\$binding\['catalog_revision'\],\s*\$withdrawalReason/s,
    'withdrawal authority and revision must be server-bound and its reason server-mapped');
  assert.doesNotMatch(withdraw, /\(int\)\s*\$binding\['publication_id'\]/,
    'withdrawal must preserve the full unsigned BIGINT publication identity');
  assert.doesNotMatch(withdraw, /\bcfg\s*\(|mp_script_library_(?:publish|withdraw)_enabled\s*\(/,
    'publisher withdrawal is containment and must remain reachable without a release gate');
  assert.doesNotMatch(withdraw, /\bmp_community_(?:publish|import|upgrade)\s*\(/);

  for (const [name, page] of [['publish', publish], ['withdraw', withdraw]]) {
    assert.match(page, /header\('Allow: POST'\)/, `${name} must advertise POST only`);
    assert.match(page, /Cache-Control: no-store, private, max-age=0/);
    assert.match(page, /Referrer-Policy: no-referrer/);
    assert.match(page, /if \(!\$burnSaved \|\| session_status\(\) === PHP_SESSION_ACTIVE\) \$respond\('storage'\)/,
      `${name} must fail closed unless the one-time burn is durably saved`);
    assert.doesNotMatch(page, /\$_REQUEST\b|<form\b/i,
      `${name} action must not use collapsed request authority or render another mutation form`);
    assert.doesNotMatch(page, /script_community_(?:publications|withdrawals)/,
      `${name} action must not bypass the closed store`);
    for (const execution of ['approval_decide', 'script_run_on_agent', 'schedule_save', 'automation_save', 'queue_job']) {
      assert.doesNotMatch(page, new RegExp(`\\b${execution}\\s*\\(`), `${name} must not reach ${execution}`);
    }
  }
});

test('confirmed upgrade is a complete old-new GET review followed by one exact default-off replacement', () => {
  const review = stripComments(read(rel.upgradeReviewPage));
  const action = stripComments(read(rel.upgradePage));
  const reviewOrder = [
    review.indexOf('enforce_https()'), review.indexOf('require_admin()'),
    review.indexOf("$_SERVER['REQUEST_METHOD']"),
    review.indexOf('mp_script_library_upgrade_review_request('), review.indexOf('db()'),
    review.indexOf('mp_community_upgrade_review('),
    review.indexOf("mp_script_library_upgrade_enabled(cfg('script_community', null))"),
    review.indexOf('mp_community_review_token_issue('),
  ];
  assert.ok(reviewOrder.every((position) => position >= 0)
    && reviewOrder.every((position, index) => index === 0 || reviewOrder[index - 1] < position),
  'upgrade review must stay ordered auth-GET-parser-closed-read-gate-intent');
  assert.match(review, /header\('Allow: GET'\)/);
  assert.match(review, /layout_header\('Replace private script copy', \$user, false, true\)/);
  assert.match(review, /layout_footer\(true\)/);
  assert.equal((review.match(/\bmp_community_upgrade_review\s*\(/g) || []).length, 1);
  assert.equal((review.match(/\bmp_community_review_token_issue\s*\(/g) || []).length, 1);
  assert.match(review,
    /'upgrade'\s*,\s*\[[\s\S]*'local_script_id'\s*=>\s*\$local\['id'\][\s\S]*'publication_id'\s*=>\s*\$target\['id'\][\s\S]*'local_fingerprint'\s*=>\s*\$local\['fingerprint'\][\s\S]*'catalog_revision'\s*=>\s*\$target\['catalog_revision'\]/,
    'review intent must bind exact server-read local and target evidence');
  assert.match(review, /e\(\(string\)\(\$local\['body'\] \?\? ''\)\)/,
    'the complete current body must be escaped');
  assert.match(review, /e\(\(string\)\(\$target\['body'\] \?\? ''\)\)/,
    'the complete target body must be escaped');
  assert.match(review,
    /<form method="post" action="script_library_upgrade\.php" autocomplete="off">[\s\S]*name="csrf"[\s\S]*name="action" value="upgrade"[\s\S]*name="review_token"[\s\S]*name="confirm" value="replace" required[\s\S]*<\/form>/,
    'replacement form must use only CSRF, opaque binding, literal action, and explicit finite confirmation');
  for (const authority of ['tenant_id', 'uid', 'local_script_id', 'publication_id',
    'local_fingerprint', 'catalog_revision']) {
    assert.doesNotMatch(review, new RegExp(`name=["']${authority}["']`, 'i'),
      `upgrade review form must not submit ${authority}`);
  }

  const actionOrder = [
    action.indexOf('enforce_https()'), action.indexOf('require_admin()'),
    action.indexOf("$_SERVER['REQUEST_METHOD']"),
    action.indexOf('mp_script_library_upgrade_request($_POST, $rawBody)'), action.indexOf('csrf_check()'),
    action.indexOf("mp_script_library_upgrade_enabled(cfg('script_community', null))"),
    action.indexOf('tenant_require()'), action.indexOf('mp_community_review_token_consume('),
    action.indexOf('$burnSaved = mp_script_library_upgrade_session_write_close()'),
    action.indexOf('db()'), action.indexOf('mp_community_upgrade('),
  ];
  assert.ok(actionOrder.every((position) => position >= 0)
    && actionOrder.every((position, index) => index === 0 || actionOrder[index - 1] < position),
  'upgrade must stay ordered auth-parser-confirmation-CSRF-gate-tenant-consume-close-DB-store');
  assert.match(action, /MP_SCRIPT_LIBRARY_UPGRADE_BODY_MAX_BYTES\s*=\s*640/);
  assert.equal((action.match(/\bmp_community_upgrade\s*\(/g) || []).length, 1);
  assert.match(action,
    /\$pdo = db\(\);\s*\$result = mp_community_upgrade\(\s*\$pdo,\s*\(int\)\$binding\['local_script_id'\],\s*\(string\)\$binding\['publication_id'\],\s*\(int\)\$binding\['uid'\],\s*\(string\)\$binding\['local_fingerprint'\],\s*\(string\)\$binding\['catalog_revision'\],\s*true\s*\)/s,
    'all replacement authority must come from the consumed server binding and the parsed finite confirmation');
  assert.doesNotMatch(action, /\(int\)\$binding\['publication_id'\]/,
    'upgrade must preserve the full unsigned target publication identity');
  assert.doesNotMatch(action, /\$_POST\s*\[[^\]]*(?:tenant|uid|actor|script|publication|fingerprint|revision)/i,
    'browser values must never supply replacement authority');
  assert.match(action, /if \(!\$burnSaved \|\| session_status\(\) === PHP_SESSION_ACTIVE\) \$respond\('storage'\)/);
  assert.doesNotMatch(action, /\bmp_community_(?:publish|withdraw|import|upgrade_review)\s*\(/);
  for (const page of [review, action]) {
    for (const execution of ['approval_decide', 'script_run_on_agent', 'schedule_save', 'automation_save', 'queue_job']) {
      assert.doesNotMatch(page, new RegExp(`\\b${execution}\\s*\\(`),
        `confirmed upgrade surfaces must not reach ${execution}`);
    }
  }
});

test('the community library is deterministic and database-free', () => {
  const code = stripComments(read(rel.lib));
  for (const forbidden of [
    /\bPDO\b/, /\bdb\s*\(/, /\btenant_(?:query|prepare|require)\s*\(/,
    /\b(?:SELECT|INSERT|UPDATE|DELETE)\s+(?:FROM|INTO|script_community)/i,
    /\b(?:curl_|file_put_contents|fopen|mail|exec|shell_exec|proc_open)\s*\(/i,
  ]) assert.doesNotMatch(code, forbidden, `dark contract library must remain pure (${forbidden})`);
  for (const surface of ['script_schedules', 'automations', 'jobs', 'is_enabled', 'script_run_on_agent',
    'schedule_save', 'automation_save', 'queue_job']) {
    assert.ok(!code.includes(surface), `dark contract library must not reach ${surface}`);
  }
  assert.match(code, /community_[^'"\n]*[0-9a-f]/i, 'the reserved opaque community-key contract must exist');
  assert.match(code, /262144/, 'shared script bodies must have an explicit byte bound');
});

test('review tokens expose only the reviewed session-array boundary and remain side-effect free', () => {
  const code = stripComments(read(rel.reviewIntent));
  const compact = code.replace(/\s+/g, ' ');
  assert.match(compact,
    /function mp_community_review_token_issue\s*\(\s*array\s*&\$session,\s*int\s*\$tenantId,\s*int\s*\$userId,\s*string\s*\$action,\s*array\s*\$evidence,\s*int\s*\$now\s*\)\s*:\s*array/,
    'issue must accept only the supplied session, server-derived authority, exact evidence, and time');
  assert.match(compact,
    /function mp_community_review_token_consume\s*\(\s*array\s*&\$session,\s*string\s*\$opaqueToken,\s*int\s*\$tenantId,\s*int\s*\$userId,\s*string\s*\$action,\s*int\s*\$now\s*\)\s*:\s*array/,
    'consume must accept only the supplied session, opaque token, server-derived authority, action, and time');
  for (const api of communityReviewTokenApis) {
    assert.equal((code.match(new RegExp(`function\\s+${api}\\s*\\(`, 'g')) || []).length, 1,
      `review-token library must define ${api} exactly once`);
  }
  const dependencies = [...code.matchAll(/\b(?:require_once|require|include_once|include)\b[^;]*;/g)]
    .map((match) => match[0].replace(/\s+/g, ' ').trim());
  assert.deepEqual(dependencies, ["require_once __DIR__ . '/script_community.php';"],
    'the review-token library may depend only on the database-free community contract');
  for (const forbidden of [
    /\$_(?:GET|POST|REQUEST|COOKIE|FILES|SERVER|ENV|SESSION)\b/,
    /\b(?:session_start|session_write_close|setcookie|header|filter_input)\s*\(/i,
    /\bPDO\b/, /\b(?:audit|mp_audit(?:_write)?)\s*\(/, /\bdb\s*\(/,
    /\btenant_(?:query|prepare|require)\s*\(/,
    /\b(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/i,
    /\bmp_community_(?:publish|withdraw|browse|detail|mine|mine_detail|import|upgrade|upgrade_review)\s*\(/,
    /\b(?:curl_|file_put_contents|fopen|mail|exec|shell_exec|proc_open)\s*\(/i,
  ]) assert.doesNotMatch(code, forbidden, `isolated review-token library must remain isolated (${forbidden})`);
  for (const surface of ['script_schedules', 'automations', 'jobs', 'is_enabled', 'script_run_on_agent',
    'schedule_save', 'automation_save', 'queue_job']) {
    assert.ok(!code.includes(surface), `isolated review-token library must not reach ${surface}`);
  }
});

test('review-token APIs reach only exact review issuance and mutation-consumption entrypoints', () => {
  const applicationPhp = execFileSync('git', ['ls-files', 'portal'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).split(/\r?\n/).concat(rel.surfacePage, rel.publishReviewPage, rel.publishPage,
    rel.importPage, rel.withdrawPage, rel.upgradeReviewPage, rel.upgradePage)
    .filter((file, index, files) => files.indexOf(file) === index)
    .filter((file) => file.endsWith('.php')
    && file !== rel.reviewIntent
    && !file.startsWith('portal/tests/')
    && !file.startsWith('portal/db/'));
  for (const file of applicationPhp) {
    const code = stripComments(read(file));
    if (file === rel.surfacePage) {
      assert.equal((code.match(/\bmp_community_review_token_issue\s*\(/g) || []).length, 2);
      assert.doesNotMatch(code, /\bmp_community_review_token_consume\s*\(/);
      continue;
    }
    if (file === rel.publishReviewPage) {
      assert.equal((code.match(/\bmp_community_review_token_issue\s*\(/g) || []).length, 1);
      assert.doesNotMatch(code, /\bmp_community_review_token_consume\s*\(/);
      continue;
    }
    if (file === rel.upgradeReviewPage) {
      assert.equal((code.match(/\bmp_community_review_token_issue\s*\(/g) || []).length, 1);
      assert.doesNotMatch(code, /\bmp_community_review_token_consume\s*\(/);
      continue;
    }
    if ([rel.publishPage, rel.importPage, rel.withdrawPage, rel.upgradePage].includes(file)) {
      assert.equal((code.match(/\bmp_community_review_token_consume\s*\(/g) || []).length, 1);
      assert.doesNotMatch(code, /\bmp_community_review_token_issue\s*\(/);
      continue;
    }
    assert.doesNotMatch(code,
      /script_community_review_token\.php|\bmp_community_review_token_[a-z_]+\s*\(/,
      `${file} must not expose or invoke the isolated review-token boundary`);
  }
});

test('the migration creates frozen publications and separate withdrawals without data DML', () => {
  const sql = stripComments(read(rel.migration));
  assert.doesNotMatch(sql, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/im,
    'the foundation migration must not publish, withdraw, import, or backfill data');
  assert.match(sql, /CREATE TABLE(?: IF NOT EXISTS)? script_community_publications\s*\(/i);
  assert.match(sql, /CREATE TABLE(?: IF NOT EXISTS)? script_community_withdrawals\s*\(/i);
  for (const field of ['publisher_tenant_id', 'source_script_id', 'source_script_version', 'catalog_key',
    'catalog_revision', 'name', 'description', 'language', 'platform', 'risk_level', 'review_required',
    'body', 'published_by', 'published_at']) {
    assert.match(sql, new RegExp(`\\b${field}\\b`, 'i'), `publication snapshot must include ${field}`);
  }
  assert.match(sql, /UNIQUE KEY[\s\S]{0,200}\(publisher_tenant_id\s*,\s*source_script_id\s*,\s*source_script_version\)/i,
    'one exact source version must map to one immutable publication');
  assert.match(sql, /FOREIGN KEY\s*\(publisher_tenant_id\)\s*REFERENCES tenants\s*\(id\)/i,
    'publisher attribution must be tenant-backed');
  assert.match(sql, /PRIMARY KEY\s*\(publication_id\)/i, 'withdrawal must be terminal: one row per publication');
});

test('scripts provenance permits only absent, built-in, or exact community tuples', () => {
  const sql = stripComments(read(rel.migration));
  assert.match(sql, /ALTER TABLE scripts/i);
  assert.match(sql, /DROP CHECK ck_scripts_catalog_provenance/i);
  assert.match(sql, /ADD COLUMN community_publication_id\s+BIGINT UNSIGNED/i);
  assert.match(sql, /ADD COLUMN community_publisher_tenant_id\s+INT UNSIGNED/i);
  assert.match(sql,
    /FOREIGN KEY\s*\(community_publication_id\s*,\s*catalog_key\s*,\s*catalog_revision\s*,\s*community_publisher_tenant_id\)/i,
    'community provenance must point to one exact frozen publication');
  assert.match(sql, /CHAR_LENGTH\(catalog_key\)\s*=\s*42/i,
    'the CHECK must pin the exact community-key length');
  assert.match(sql, /LEFT\(catalog_key\s*,\s*10\)\s*=\s*'community_'/i,
    'the CHECK must reserve the community_ namespace');
  assert.match(sql, /SUBSTRING\(catalog_key\s*,\s*11\)\s+NOT REGEXP\s+'\[\^0-9a-f\]'/i,
    'the CHECK must require a lowercase hexadecimal community-key suffix');
  assert.match(sql, /tenant_id\s*<>\s*community_publisher_tenant_id/i,
    'a community import must belong to a different tenant than its publisher');
  assert.match(sql, /ADD CONSTRAINT ck_scripts_catalog_provenance CHECK/i,
    'the old provenance CHECK must be replaced by the combined contract');
});

test('the separate Mine index payload is one exact online additive ALTER with no data mutation', () => {
  const sql = stripComments(read(rel.mineMigration)).trim();
  const compact = sql.replace(/\s+/g, ' ');
  assert.equal(compact,
    "SET NAMES utf8mb4; SET time_zone = '+00:00'; SET SESSION lock_wait_timeout = 5; "
      + 'ALTER TABLE script_community_publications '
      + 'ADD KEY idx_scriptcommunitypub_publisher_id (publisher_tenant_id, id), '
      + 'ALGORITHM=INPLACE, LOCK=NONE;',
    'the Mine index payload must remain the exact bounded online-DDL statement');
  assert.equal((sql.match(/^\s*ALTER\s+TABLE\b/gim) || []).length, 1,
    'the Mine index payload must contain exactly one ALTER TABLE');
  assert.doesNotMatch(sql,
    /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|LOAD|CREATE|DROP|RENAME)\b/im,
    'the Mine index payload must not mutate data or create/drop/rename another object');

  const contract = read(rel.mineContract);
  assert.match(contract, /const MP_SCMI_MIGRATION_ID = 'script_community_mine_index';/,
    'the protected artifact must pin the Mine migration identity');
  assert.match(contract,
    /const MP_SCMI_MIGRATION_REPO_PATH = 'portal\/db\/migrations\/2026-08-21_script_community_mine_index\.sql';/,
    'the protected artifact must pin the sole Mine migration path');
  assert.match(contract, /const MP_SCMI_INDEX = 'idx_scriptcommunitypub_publisher_id';/,
    'the protected artifact must pin the exact index name');
  assert.match(contract, /const MP_SCMI_LOCK_WAIT_SECONDS = 5;/,
    'the protected artifact must pin a short metadata-lock wait');
  assert.match(read(rel.mineApplier),
    /require_once __DIR__ \. '\/script_community_mine_index_migration_contract\.php';/,
    'the protected applier must load the pinned Mine contract');
  assert.match(contract,
    /function scmi_bound_metadata_lock_wait\(PDO \$pdo\): void[\s\S]*SET SESSION lock_wait_timeout = ' \. MP_SCMI_LOCK_WAIT_SECONDS/,
    'the sole contract must expose the pinned metadata-lock session guard');
  assert.match(read(rel.mineApplier),
    /scmi_bound_metadata_lock_wait\(\$pdo\);/,
    'every applier connection must bound metadata-lock waits before introspection');
  assert.match(contract,
    /function scmi_migration_snapshot\(PDO \$pdo, string \$schema\): array[\s\S]*scmi_bound_metadata_lock_wait\(\$pdo\);[\s\S]*scfm_require_schema_trigger_privilege/,
    'standalone snapshot callers must be bounded before their first metadata read');
  const lockSessionAt = contract.indexOf('$pdo->exec($statements[2]);');
  const preflightAt = contract.indexOf('$pre = scmi_migration_snapshot($pdo, $schema);');
  assert.ok(lockSessionAt >= 0 && preflightAt >= 0 && lockSessionAt < preflightAt,
    'direct contract callers must establish the bounded session before preflight reads');
});

test('Mine uses the exact tenant-leading unsigned keyset queries matched by the new index', () => {
  const store = stripComments(read(rel.store));
  const mineMatch = store.match(
    /function\s+mp_community_mine\s*\([\s\S]*?(?=function\s+mp_community_mine_detail)/
  );
  assert.ok(mineMatch, 'the complete Mine list function must be present');
  const mine = mineMatch[0].replace(/\s+/g, ' ');
  const firstPage = 'FROM script_community_publications WHERE publisher_tenant_id=? ORDER BY id DESC LIMIT 51';
  const nextPage = 'FROM script_community_publications WHERE publisher_tenant_id=? AND id<? ORDER BY id DESC LIMIT 51';
  assert.equal(mine.split(firstPage).length - 1, 1,
    'Mine must have exactly one tenant-scoped first-page query');
  assert.equal(mine.split(nextPage).length - 1, 1,
    'Mine must have exactly one tenant-scoped unsigned-cursor query');
  assert.doesNotMatch(mine, /\bOFFSET\b/i, 'Mine pagination must remain keyset-only');

  const dbProof = read(rel.mineDb);
  for (const proof of [
    /information_schema\.STATISTICS/,
    /idx_scriptcommunitypub_publisher_id/,
    /\[1, 'publisher_tenant_id'\], \[2, 'id'\]/,
    /AUTO_INCREMENT/,
    /INFORMATION_SCHEMA\.TABLES\.AUTO_INCREMENT truncates values above INT64_MAX/,
    /9223372036854775808/,
    /SELECT @@SESSION\.lock_wait_timeout/,
    /\$timeoutDriverCode === 1205/,
    /\$blockedState\['recovery_state'\] \?\? null\) === 'I0'/,
    /FORCE INDEX \(idx_scriptcommunitypub_publisher_id\)/,
    /stripos\(\$extra, 'filesort'\) === false/,
  ]) assert.match(dbProof, proof, `the real-MySQL proof must retain ${proof}`);
  assert.ok(
    dbProof.includes("'SHOW CREATE TABLE `' . $schema . '`.`script_community_publications`'"),
    'the unsigned counter proof must read SHOW CREATE TABLE from the isolated test schema',
  );
  assert.doesNotMatch(dbProof,
    /SELECT CAST\(AUTO_INCREMENT AS CHAR\)[\s\S]*information_schema\.TABLES/,
    'the unsigned counter proof must not use MySQL 8.0\'s signed-width INFORMATION_SCHEMA view');
});

test('ordinary execution surfaces never read shared publication rows', () => {
  const executionFiles = [
    'portal/lib/scripts.php',
    'portal/lib/automation.php',
    'portal/cron/script_dispatch.php',
    'portal/cron/automation_run.php',
    'portal/public/api/jobs.php',
  ];
  for (const file of executionFiles) {
    assert.doesNotMatch(read(file), /script_community_(?:publications|withdrawals)/,
      `${file} must execute only tenant-owned script copies`);
  }
});

test('human scripts declare version-bound risk before tenant sharing', () => {
  const scripts = stripComments(read('portal/lib/scripts.php'));
  const automationLib = stripComments(read('portal/lib/automation.php'));
  const automationPage = stripComments(read('portal/public/automation.php'));
  assert.match(scripts, /array_key_exists\('risk_level', \$meta\)/,
    'script saves must distinguish omitted legacy metadata from an explicit declaration');
  assert.match(scripts,
    /UPDATE scripts SET name=\?, description=\?, language=\?, body=\?, risk_level=\?, review_required=CASE WHEN generated_by_ai=1 THEN 1 ELSE \? END, version=version\+1 WHERE id=\? AND tenant_id=\?/,
    'a human risk change must be versioned and strictly tenant-owned');
  assert.match(scripts, /review_required=CASE WHEN generated_by_ai=1 THEN 1 ELSE \? END/,
    'a human edit must never lower mandatory review on an AI-created script');
  assert.match(scripts, /in_array\(\$risk, \['medium', 'high'\], true\) \? 1 : 0/,
    'medium and high declarations must derive review-required unless an explicit AI policy overrides it');
  assert.match(automationPage, /<select name="risk_level" required>/,
    'the human script editor must require an explicit risk choice');
  assert.match(automationPage,
    /script_library_publish_review\.php\?script=<\?= \(int\)\$s\['id'\] \?>/,
    'tenant-owned script rows must expose the separate share review');
  assert.match(automationPage, /\(\$s\['tenant_id'\] \?\? null\) !== null/,
    'built-in NULL-tenant rows must never expose the tenant publish path');
  assert.match(automationPage, /\['risk_level' => \$_POST\['risk_level'\] \?\? null\]/,
    'the editor must send only its explicit declaration into script_save metadata');
  assert.match(automationLib, /function automation_playbook_risk_level\s*\(/);
  for (const pair of ["'clear_temp' => 'medium'", "'flush_dns' => 'low'", "'restart_spooler' => 'medium'"]) {
    assert.ok(automationLib.includes(pair), `legacy playbook risk map must retain ${pair}`);
  }
});

test('approval and self-healing fail closed on forged community provenance', () => {
  const approval = stripComments(read('portal/lib/automation_approval.php'));
  const catalog = stripComments(read('portal/lib/script_catalog.php'));
  for (const field of ['community_publication_id', 'community_publisher_tenant_id']) {
    assert.match(approval, new RegExp(`\\b${field}\\b`), `approval fingerprint must bind ${field}`);
    assert.match(catalog, new RegExp(`\\b${field}\\b`), `self-healing resolver must inspect ${field}`);
  }
  assert.match(approval, /community_contract/, 'community fingerprints need a distinct contract marker');
});

test('CI runs the pure, audit, schema, and runtime proofs exactly once', () => {
  const ci = read('.github/workflows/ci.yml');
  for (const command of [
    'php portal/tests/script_community_test.php',
    'php portal/tests/script_library_surface_test.php',
    'php portal/tests/script_library_controller_test.php',
    'php portal/tests/script_library_publish_review_controller_test.php',
    'php portal/tests/script_library_import_controller_test.php',
    'php portal/tests/script_library_management_controller_test.php',
    'php portal/tests/script_library_upgrade_review_controller_test.php',
    'php portal/tests/script_community_import_session_test.php',
    'php portal/tests/script_community_management_session_test.php',
    'php portal/tests/script_community_review_token_test.php',
    'php portal/tests/script_risk_declaration_test.php',
    'php portal/tests/audit_write_test.php',
    'php tools/deploy/tests/script_community_foundation_migration_db_test.php',
    'php tools/deploy/tests/script_community_mine_index_verifier_test.php',
    'php tools/deploy/tests/script_community_mine_index_migration_db_test.php',
    'php portal/tests/script_community_runtime_db_test.php',
  ]) {
    assert.equal(ci.split('\n').filter((line) => line.trim() === command).length, 1,
      `${command} must run exactly once`);
  }
});

test('the handoff is honest about the application release, live gates, database foundation, and containment', () => {
  const doc = read(rel.doc).toLowerCase().replace(/\s+/g, ' ');
  for (const phrase of ['application and database foundation are deployed', 'community release gates are live',
    'all three were activated on 2026-08-22', 'admin-only, get-only',
    'no data insert, update, delete, or backfill',
    'publisher history', 'withdrawn publications', 'never silently delete or rewrite',
    'review-token boundary', 'post-only', 'session-lock/concurrency',
    'confirmed upgrade', 'complete current local body', 'single-use reviewed intent', 'sensitive, no-store',
    'withdrawal deliberately has no release gate', 'human-authored scripts now require',
    'all four schemas have been applied to production', 'live receipts',
    'dark portal source deployed', 'default off',
    'twenty-first (21st) fixed protected selection', 'apply milepost script community mine index migration',
    'synced milepost script community mine index tools for <target-sha>', 'algorithm=inplace', 'lock=none',
    'set session lock_wait_timeout = 5', 'pinned five-second session bound', 'metadata lock',
    'temporary space', 'four separate database-only', 'mine-index tail',
    'they built or streamed no portal bytes', 'the later portal deploy']) {
    assert.ok(doc.includes(phrase), `community foundation doc must state: ${phrase}`);
  }
  assert.ok(!/\b\d{1,3}(?:\.\d{1,3}){3}\b/.test(doc), 'the doc must contain no infrastructure address');
});

test('current-state catalog handoff documents do not describe the dark release as undeployed', () => {
  const docs = `${read(rel.catalogDoc)}\n${read(rel.nextDoc)}`.toLowerCase().replace(/\s+/g, ' ');
  for (const phrase of [
    '17b8fadf7eb1f468b7e9760aa32a488c36686b3e',
    '32556446765',
    '32556536097',
    'dark-deployed',
    'community publish/import/upgrade gates are live',
  ]) {
    assert.ok(docs.includes(phrase), `current-state handoff documents must state: ${phrase}`);
  }
  for (const stalePhrase of [
    'application remains source-only',
    'database live; application merged, not deployed',
    'hub and all four actions remain source-only',
    'application portal code remains undeployed',
    'catalog application remains source-ready',
    'feature portal code remains undeployed',
  ]) {
    assert.ok(!docs.includes(stalePhrase), `current-state handoff documents must remove: ${stalePhrase}`);
  }
});
