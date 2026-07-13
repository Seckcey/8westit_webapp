'use strict';

/**
 * CI WORKFLOW SAFETY GUARD — Phase 1B (test-only).
 *
 * `.github/workflows/ci.yml` is the one file in this repository that GitHub executes on its own
 * infrastructure, on every pull request, including pull requests from people we do not know. It is
 * therefore the most security-sensitive file we have, and it is the easiest to weaken by accident:
 * adding one `secrets.*` line, one `pull_request_target`, or one unpinned action changes the trust model
 * completely while still looking like a small, reasonable diff.
 *
 * This guard asserts SECURITY PROPERTIES, not formatting. It is written to survive reformatting — a
 * dangerous change rewritten across several lines, quoted differently, or dressed up as a list must still
 * be caught. The synthetic self-tests at the bottom prove exactly that.
 *
 * Two scanning surfaces, deliberately:
 *
 *   CODE          — comments stripped. Used for STRUCTURE (triggers, permissions, pinning, jobs).
 *                   Necessary because this workflow's own comments explain why `pull_request_target`,
 *                   secrets, and self-hosted runners are banned — so a naive raw scan would fail on the
 *                   documentation that exists to keep us safe.
 *
 *   ACTIVE_LINES  — every line that is NOT a whole-line comment, kept RAW. Used for DANGEROUS COMMANDS.
 *                   Comment-stripping alone would be exploitable here: `run: echo "#"; rsync ...` has its
 *                   payload hidden after a `#`, and stripping would erase the rsync along with it. So the
 *                   command scan never strips — it only skips lines that are entirely a comment.
 *
 * Reads files only. No network, no database, no production system, no Mission Control.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

const WORKFLOW_REL = '.github/workflows/ci.yml';
const WORKFLOW_ABS = path.join(REPO_ROOT, WORKFLOW_REL);

const RAW = fs.existsSync(WORKFLOW_ABS) ? fs.readFileSync(WORKFLOW_ABS, 'utf8') : '';

/** Strip `# …` comments (whole-line and trailing). Structure only — never used for command scanning. */
function stripComments(yaml) {
  return yaml.replace(/(^|\s)#.*$/gm, '$1');
}

/** Lines that carry actual workflow content, kept verbatim. A whole-line comment is not content. */
function activeLines(yaml) {
  return yaml
    .split(/\r?\n/)
    .filter((l) => !/^\s*#/.test(l));
}

const CODE = stripComments(RAW);
const ACTIVE = activeLines(RAW);
const ACTIVE_TEXT = ACTIVE.join('\n');

/* ── Dangerous-pattern definitions, shared by the real scan and the synthetic self-tests ─────────── */

/** Remote-access / deploy / publish tooling. Matched as COMMANDS, not as English words. */
const DANGEROUS_COMMANDS = [
  { name: 'ssh', re: /(^|[\s;&|(`$])ssh\s/m },
  { name: 'scp', re: /(^|[\s;&|(`$])scp\s/m },
  { name: 'sftp', re: /(^|[\s;&|(`$])sftp\s/m },
  { name: 'rsync', re: /(^|[\s;&|(`$])rsync\s/m },
  { name: 'ftp', re: /(^|[\s;&|(`$])ftp\s/m },
  { name: 'lftp', re: /(^|[\s;&|(`$])lftp\s/m },
  { name: 'git push', re: /(^|[\s;&|(`$])git\s+push\b/m },
  { name: 'gh release', re: /(^|[\s;&|(`$])gh\s+release\b/m },
  { name: 'npm publish', re: /(^|[\s;&|(`$])npm\s+publish\b/m },
  { name: 'docker push', re: /(^|[\s;&|(`$])docker\s+(push|login)\b/m },
  { name: 'aws cli', re: /(^|[\s;&|(`$])aws\s/m },
  { name: 'kubectl', re: /(^|[\s;&|(`$])kubectl\s/m },
  { name: 'systemctl / service restart', re: /(^|[\s;&|(`$])(systemctl|service)\s/m },
  { name: 'msiexec', re: /(^|[\s;&|(`$])msiexec\b/mi },
  { name: 'signtool', re: /(^|[\s;&|(`$])signtool\b/mi },
  { name: 'artifact upload action', re: /uses:\s*\S*upload-artifact/m },
  { name: 'release/publish action', re: /uses:\s*\S*(create-release|action-gh-release|publish)/m },
  { name: 'WiX / MSI build', re: /(^|[\s;&|(`$])(candle|light|wix)\b|build-templates\.ps1|\.wxs\b|\.msi\b/mi },
];

/** 8 West infrastructure. None of it may appear in a file GitHub executes. */
const INFRA_REFS = [
  { name: 'portal host', re: /support\.8westit\.com/i },
  { name: 'Mission Control host', re: /mc\.8westit\.com/i },
  { name: 'realtime host', re: /rt\.8westit\.com/i },
  { name: 'any 8westit host', re: /\b[\w.-]*8westit\.com\b/i },
  { name: 'Mission Control IP', re: /\b45\.33\.125\.99\b/ },
  { name: 'production docroot', re: /public_html/i },
  { name: 'milepost-rt checkout path', re: /\/opt\/milepost/i },
  { name: 'hosting provider', re: /\b(hostgator|cpanel|linode)\b/i },
  { name: 'RustDesk relay', re: /\b(hbbs|hbbr)\b/i },
];

/** Untrusted, attacker-authored text that must never reach a shell. */
const UNTRUSTED_CONTEXTS = [
  { name: 'github.event.*', re: /\$\{\{\s*github\.event\./ },
  { name: 'github.head_ref', re: /\$\{\{\s*github\.head_ref/ },
];

/* ── 1. Existence ───────────────────────────────────────────────────────────────────────────────── */

test('the CI workflow exists', () => {
  assert.ok(fs.existsSync(WORKFLOW_ABS), `${WORKFLOW_REL} must exist`);
  assert.ok(RAW.trim().length > 0, `${WORKFLOW_REL} must not be empty`);
});

/* ── 2-3. Triggers ──────────────────────────────────────────────────────────────────────────────── */

test('only the approved triggers are configured', () => {
  const onBlock = CODE.match(/^on:\s*$([\s\S]*?)^(?=\S)/m);
  assert.ok(onBlock, 'the workflow must declare an `on:` block');

  const triggers = [...onBlock[1].matchAll(/^\s{2}([a-z_]+):/gm)].map((m) => m[1]).sort();
  assert.deepEqual(
    triggers, ['pull_request', 'push', 'workflow_dispatch'].sort(),
    'Only pull_request, push (to main) and workflow_dispatch are approved. Found: ' + triggers.join(', ')
  );

  // `push` must be scoped to main — an unscoped push trigger would run on every branch.
  assert.ok(
    /push:\s*\n\s*branches:\s*\[\s*main\s*\]/.test(CODE) || /push:\s*\n\s*branches:\s*\n\s*-\s*main\s*\n/.test(CODE),
    'the push trigger must be limited to the main branch'
  );
});

test('no privileged or scheduled trigger is present', () => {
  const BANNED = ['pull_request_target', 'workflow_run', 'schedule', 'repository_dispatch', 'release', 'deployment', 'deployment_status'];
  const found = BANNED.filter((t) => new RegExp(`^\\s{2}${t}\\s*:`, 'm').test(CODE));
  assert.deepEqual(
    found, [],
    'BANNED trigger(s) present: ' + found.join(', ') + '\n' +
      'pull_request_target in particular runs with the BASE repository\'s token and secrets while checking\n' +
      'out code a fork controls — it is the single most common way CI gets compromised.'
  );
});

/* ── 4. Permissions ─────────────────────────────────────────────────────────────────────────────── */

test('the workflow token is read-only and grants no write scope', () => {
  assert.ok(
    /^permissions:\s*\n\s+contents:\s*read\s*$/m.test(CODE),
    'the workflow must declare top-level `permissions:` with `contents: read`'
  );
  const writes = [...CODE.matchAll(/^\s*([a-z-]+):\s*write\s*$/gm)].map((m) => m[1]);
  assert.deepEqual(
    writes, [],
    'A write permission is granted: ' + writes.join(', ') + '. The CI baseline must never write —\n' +
      'no contents, packages, deployments, id-token, checks, or pull-requests write scope.'
  );
});

/* ── 5-7. Secrets, environments, runners ────────────────────────────────────────────────────────── */

test('no secret is referenced anywhere', () => {
  assert.ok(
    !/\$\{\{\s*secrets\./.test(CODE),
    'The workflow references ${{ secrets.* }}. The CI baseline must carry NO secrets: a pull_request run\n' +
      'from a fork must have nothing worth stealing.'
  );
});

test('no protected environment is configured', () => {
  assert.ok(
    !/^\s*environment:\s*\S/m.test(CODE),
    'An `environment:` is configured. Environments carry secrets and deployment protection rules; this\n' +
      'workflow deploys nothing and must not reference one.'
  );
});

test('no self-hosted runner is used', () => {
  assert.ok(
    !/self-hosted/i.test(CODE),
    'A self-hosted runner is referenced. A self-hosted runner would execute UNTRUSTED pull-request code\n' +
      'on 8 West hardware. GitHub-hosted runners only.'
  );
  const runners = [...CODE.matchAll(/runs-on:\s*(.+)$/gm)].map((m) => m[1].trim());
  assert.ok(runners.length > 0, 'at least one job must declare runs-on');
  for (const r of runners) {
    assert.ok(
      /^(ubuntu|windows|macos)-[\d.]+/.test(r),
      `runs-on "${r}" must be a fixed GitHub-hosted image label (e.g. ubuntu-24.04), not a floating or self-hosted label`
    );
  }
});

/* ── 8-10. Checkout and action pinning ──────────────────────────────────────────────────────────── */

test('every checkout disables credential persistence', () => {
  const checkouts = (CODE.match(/uses:\s*actions\/checkout@/g) || []).length;
  const disabled = (CODE.match(/persist-credentials:\s*false/g) || []).length;
  assert.ok(checkouts > 0, 'the workflow must check out the repository somewhere');
  assert.equal(
    disabled, checkouts,
    `${checkouts} checkout step(s) but only ${disabled} set persist-credentials: false. A persisted token\n` +
      'is left on disk in the workspace, where any subsequent step — including one a PR author added — can use it.'
  );
});

test('every action is pinned to a full 40-character commit SHA', () => {
  const uses = [...CODE.matchAll(/uses:\s*([^\s]+)/g)].map((m) => m[1]);
  assert.ok(uses.length > 0, 'the workflow must use at least one action');

  const unpinned = uses.filter((u) => !/@[0-9a-f]{40}$/.test(u));
  assert.deepEqual(
    unpinned, [],
    'Action(s) not pinned to a full commit SHA: ' + unpinned.join(', ') + '\n' +
      'A tag is mutable — whoever controls the action repo can repoint v4 at new code, which then runs\n' +
      'with our token. A SHA cannot be moved.'
  );
});

test('no floating action tag is used', () => {
  const floating = [...CODE.matchAll(/uses:\s*[^\s]+@(v?\d+(\.\d+)*|main|master|latest|HEAD)\s*$/gm)].map((m) => m[0].trim());
  assert.deepEqual(floating, [], 'Floating action ref(s): ' + floating.join(', '));
});

/* ── 11-13. No deployment, no infrastructure, no database ───────────────────────────────────────── */

test('no remote-access, deployment, packaging or publishing command exists', () => {
  const hits = DANGEROUS_COMMANDS.filter((d) => d.re.test(ACTIVE_TEXT)).map((d) => d.name);
  assert.deepEqual(
    hits, [],
    'Prohibited command/action in the workflow: ' + hits.join(', ') + '\n' +
      'CI is TEST-ONLY. It has no deployment path, builds no installer, signs nothing, and publishes nothing.'
  );
});

test('no production, Mission Control, or 8 West infrastructure reference exists', () => {
  const hits = INFRA_REFS.filter((d) => d.re.test(ACTIVE_TEXT)).map((d) => d.name);
  assert.deepEqual(
    hits, [],
    'Infrastructure reference in the workflow: ' + hits.join(', ') + '\n' +
      'A file GitHub executes must not name production hosts, Mission Control, or deployment paths.'
  );
});

test('no database service container is configured', () => {
  assert.ok(
    !/^\s*services:\s*$/m.test(CODE),
    'A `services:` block is configured. Phase 1B runs no database: every DB-dependent test is excluded.'
  );
  assert.ok(
    !/\b(mysql|mariadb|postgres|postgresql|mongo|redis)\b\s*:\s*$/mi.test(CODE),
    'A database service appears to be configured.'
  );
});

/* ── 14. No error swallowing ────────────────────────────────────────────────────────────────────── */

test('no mechanism turns a failing test green', () => {
  assert.ok(!/continue-on-error/i.test(CODE), '`continue-on-error` must not be used — a failing test must fail the build');
  assert.ok(!/\|\|\s*true\b/.test(ACTIVE_TEXT), '`|| true` must not be used — it swallows the exit code');
  assert.ok(!/\|\|\s*exit\s+0\b/.test(ACTIVE_TEXT), '`|| exit 0` must not be used');
  assert.ok(!/set\s+\+e\b/.test(ACTIVE_TEXT), '`set +e` must not be used');
});

test('shells run in strict mode', () => {
  const bashRuns = (CODE.match(/shell:\s*bash/g) || []).length;
  const strictBash = (CODE.match(/set -euo pipefail/g) || []).length;
  assert.ok(bashRuns > 0, 'the workflow must use bash somewhere');
  assert.ok(
    strictBash >= bashRuns,
    `${bashRuns} bash step(s) but only ${strictBash} use \`set -euo pipefail\`. Without it, an unset variable\n` +
      'or a failure mid-pipeline passes silently.'
  );
  const pwshRuns = (CODE.match(/shell:\s*pwsh/g) || []).length;
  if (pwshRuns > 0) {
    const strictPwsh = (CODE.match(/\$ErrorActionPreference\s*=\s*'Stop'/g) || []).length;
    assert.ok(
      strictPwsh >= pwshRuns,
      `${pwshRuns} pwsh step(s) but only ${strictPwsh} set $ErrorActionPreference = 'Stop'`
    );
  }
});

/* ── 15-18. Jobs, gate, and the commands they must actually run ─────────────────────────────────── */

test('the four substantive jobs exist', () => {
  for (const job of ['repo-guards', 'realtime-backend', 'php-lint', 'agent-windows']) {
    assert.ok(new RegExp(`^\\s{2}${job}:\\s*$`, 'm').test(CODE), `job "${job}" must exist`);
  }
});

test('ci-gate exists, depends on every substantive job, and cannot be bypassed by a skip', () => {
  assert.ok(/^\s{2}ci-gate:\s*$/m.test(CODE), 'the ci-gate job must exist');

  const needs = CODE.match(/ci-gate:[\s\S]*?needs:\s*\[([^\]]+)\]/);
  assert.ok(needs, 'ci-gate must declare `needs:`');
  const list = needs[1].split(',').map((s) => s.trim()).sort();
  assert.deepEqual(
    list, ['agent-windows', 'php-lint', 'realtime-backend', 'repo-guards'],
    'ci-gate must depend on ALL four substantive jobs. Found: ' + list.join(', ')
  );

  // always() is what stops a skipped/cancelled dependency from silently presenting as green.
  assert.ok(
    /ci-gate:[\s\S]*?if:\s*\$\{\{\s*always\(\)\s*\}\}/.test(CODE),
    'ci-gate must use `if: ${{ always() }}` so it still runs — and fails — when a dependency is skipped or cancelled'
  );
  assert.ok(
    /ci-gate:[\s\S]*?permissions:\s*\{\}/.test(CODE),
    'ci-gate must hold no permissions'
  );
  assert.ok(
    !/ci-gate:[\s\S]*?uses:\s*actions\/checkout/.test(CODE),
    'ci-gate must not check out the repository'
  );
  // It must actually compare against "success" — not merely depend on the jobs.
  assert.ok(
    /ci-gate:[\s\S]*?"success"|ci-gate:[\s\S]*?'success'|ci-gate:[\s\S]*?=\s*success/.test(CODE),
    'ci-gate must explicitly require each dependency to have concluded `success`'
  );
});

test('the required test commands are actually present', () => {
  const REQUIRED = [
    ['repository guards', /node --test "tests\/repo\/\*\.test\.js"/],
    ['locked, script-free install', /npm ci --ignore-scripts/],
    ['real-time backend tests', /npm test/],
    ['PHP syntax lint', /php -l/],
    ['tracked-file enumeration via git', /git ls-files/],
    ['agent Release build', /dotnet build agent\/EightWestAgent\/EightWestAgent\.csproj -c Release/],
    ['assertion harness', /EightWestAgent\.Tests\.exe/],
    ['all 95 assertions', /ALL 95 ASSERTIONS PASSED/],
  ];
  const missing = REQUIRED.filter(([, re]) => !re.test(CODE)).map(([n]) => n);
  assert.deepEqual(missing, [], 'Required CI command(s) missing: ' + missing.join(', '));
});

/* ── 19. Untrusted input must never reach a shell ───────────────────────────────────────────────── */

test('no untrusted pull-request text is interpolated anywhere', () => {
  const hits = UNTRUSTED_CONTEXTS.filter((d) => d.re.test(CODE)).map((d) => d.name);
  assert.deepEqual(
    hits, [],
    'Untrusted context interpolated: ' + hits.join(', ') + '\n' +
      'A PR title/body/branch name is attacker-authored. Interpolated into a `run:` block it is shell\n' +
      'injection with the runner\'s privileges. If such a value is ever genuinely needed, pass it through\n' +
      '`env:` and quote it — never inline it into the script body.'
  );
});

/* ── 20. GUARD SELF-TESTS ───────────────────────────────────────────────────────────────────────
 *
 * A guard nobody has attacked is a guess. These prove the scanners catch dangerous fragments even when
 * reformatted, and that they stay quiet on the safe constructs this very workflow uses — including its own
 * comments, which necessarily name every banned thing.
 * ─────────────────────────────────────────────────────────────────────────────────────────────── */

test('guard self-test: dangerous fragments are caught however they are written', () => {
  const scanCode = (yaml) => stripComments(yaml);
  const scanActive = (yaml) => activeLines(yaml).join('\n');

  const MUST_CATCH = [
    ['pull_request_target (inline)', (y) => /^\s{2}pull_request_target\s*:/m.test(scanCode(y)),
      'on:\n  pull_request_target:\n  push:\n'],
    ['pull_request_target (reformatted, with a value)', (y) => /^\s{2}pull_request_target\s*:/m.test(scanCode(y)),
      'on:\n\n  pull_request_target:\n    types:\n      - opened\n'],
    ['secrets reference', (y) => /\$\{\{\s*secrets\./.test(scanCode(y)),
      'env:\n  TOKEN: ${{ secrets.DEPLOY_KEY }}\n'],
    ['secrets reference with odd spacing', (y) => /\$\{\{\s*secrets\./.test(scanCode(y)),
      'env:\n  TOKEN: ${{     secrets.MY_TOKEN }}\n'],
    ['write permission', (y) => /^\s*([a-z-]+):\s*write\s*$/m.test(scanCode(y)),
      'permissions:\n  contents: read\n  packages: write\n'],
    ['self-hosted runner (list form)', (y) => /self-hosted/i.test(scanCode(y)),
      'jobs:\n  x:\n    runs-on: [self-hosted, linux]\n'],
    ['unpinned action', (y) => [...scanCode(y).matchAll(/uses:\s*([^\s]+)/g)].some((m) => !/@[0-9a-f]{40}$/.test(m[1])),
      '    steps:\n      - uses: actions/checkout@v4\n'],
    ['action pinned to a branch', (y) => [...scanCode(y).matchAll(/uses:\s*([^\s]+)/g)].some((m) => !/@[0-9a-f]{40}$/.test(m[1])),
      '    steps:\n      - uses: some/action@main\n'],
    ['continue-on-error', (y) => /continue-on-error/i.test(scanCode(y)),
      '    steps:\n      - run: npm test\n        continue-on-error: true\n'],
    ['|| true', (y) => /\|\|\s*true\b/.test(scanActive(y)),
      '    steps:\n      - run: npm test || true\n'],
    // The evasion that comment-stripping alone would MISS: payload hidden after a `#`.
    ['rsync hidden behind an inline #', (y) => DANGEROUS_COMMANDS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - run: echo "#"; rsync -az ./ user@host:/var/www\n'],
    ['ssh deploy across lines', (y) => DANGEROUS_COMMANDS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - run: |\n          set -e\n          ssh deploy@host "systemctl restart milepost"\n'],
    ['MSI build', (y) => DANGEROUS_COMMANDS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - run: ./agent/build-templates.ps1\n'],
    ['artifact upload', (y) => DANGEROUS_COMMANDS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - uses: actions/upload-artifact@aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n'],
    ['production host', (y) => INFRA_REFS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - run: curl https://support.8westit.com/api/health\n'],
    ['Mission Control IP', (y) => INFRA_REFS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - run: nc -z 45.33.125.99 443\n'],
    ['database service', (y) => /^\s*services:\s*$/m.test(scanCode(y)),
      '    services:\n      db:\n        image: mysql:8\n'],
    ['shell injection via PR title', (y) => UNTRUSTED_CONTEXTS.some((d) => d.re.test(scanCode(y))),
      '    steps:\n      - run: echo "${{ github.event.pull_request.title }}"\n'],
    ['shell injection via head_ref', (y) => UNTRUSTED_CONTEXTS.some((d) => d.re.test(scanCode(y))),
      '    steps:\n      - run: git checkout ${{ github.head_ref }}\n'],
    ['protected environment', (y) => /^\s*environment:\s*\S/m.test(scanCode(y)),
      '  deploy:\n    environment: production\n'],
  ];

  const missed = MUST_CATCH.filter(([, detect, yaml]) => !detect(yaml)).map(([n]) => n);
  assert.deepEqual(
    missed, [],
    'The CI guard FAILED to catch these dangerous fragments, so the workflow could be weakened without any\n' +
      'test failing:\n  ' + missed.join('\n  ')
  );
});

test('guard self-test: safe constructs are not falsely flagged', () => {
  const scanCode = (yaml) => stripComments(yaml);
  const scanActive = (yaml) => activeLines(yaml).join('\n');

  const MUST_IGNORE = [
    // The real workflow's own comments name every banned thing. If these tripped the guard, the guard
    // would be unusable and someone would delete it — the exact failure it exists to prevent.
    ['a comment explaining why pull_request_target is banned',
      (y) => /^\s{2}pull_request_target\s*:/m.test(scanCode(y)),
      '# pull_request_target: is BANNED because it exposes secrets to forks.\non:\n  pull_request:\n'],
    ['a comment mentioning secrets',
      (y) => /\$\{\{\s*secrets\./.test(scanCode(y)),
      '# Never reference ${{ secrets.ANYTHING }} in this workflow.\npermissions:\n  contents: read\n'],
    ['a comment mentioning self-hosted runners',
      (y) => /self-hosted/i.test(scanCode(y)),
      '# A self-hosted runner would run untrusted PR code on our hardware.\njobs:\n  x:\n    runs-on: ubuntu-24.04\n'],
    ['a comment mentioning ssh and rsync',
      (y) => DANGEROUS_COMMANDS.some((d) => d.re.test(scanActive(y))),
      '# This workflow performs no ssh, scp or rsync of any kind.\n    steps:\n      - run: npm test\n'],
    ['a comment naming the production host',
      (y) => INFRA_REFS.some((d) => d.re.test(scanActive(y))),
      '# CI never contacts support.8westit.com.\n    steps:\n      - run: npm test\n'],
    ['a release-tag comment next to a SHA pin',
      (y) => [...scanCode(y).matchAll(/uses:\s*([^\s]+)/g)].some((m) => !/@[0-9a-f]{40}$/.test(m[1])),
      '    steps:\n      - uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0 # v7.0.0\n'],
    ['read-only permissions',
      (y) => /^\s*([a-z-]+):\s*write\s*$/m.test(scanCode(y)),
      'permissions:\n  contents: read\n'],
    ['an empty permissions map on the gate job',
      (y) => /^\s*([a-z-]+):\s*write\s*$/m.test(scanCode(y)),
      '  ci-gate:\n    permissions: {}\n'],
    // The gate legitimately echoes the WORD "deployment" in prose. A guard that matched English words
    // rather than commands would flag this.
    ['an echo containing the word deployment',
      (y) => DANGEROUS_COMMANDS.some((d) => d.re.test(scanActive(y))),
      '    steps:\n      - run: echo "green CI does not authorize deployment"\n'],
    ['github.ref used in a concurrency group (not a shell)',
      (y) => UNTRUSTED_CONTEXTS.some((d) => d.re.test(scanCode(y))),
      'concurrency:\n  group: ${{ github.workflow }}-${{ github.ref }}\n'],
  ];

  const falsePositives = MUST_IGNORE.filter(([, detect, yaml]) => detect(yaml)).map(([n]) => n);
  assert.deepEqual(
    falsePositives, [],
    'The CI guard flagged safe constructs. False positives get guards deleted:\n  ' + falsePositives.join('\n  ')
  );
});
