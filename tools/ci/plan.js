'use strict';

// Selection changes work performed, never whether a failure counts. Unknown inputs run everything.
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const ROOT = path.resolve(__dirname, '../..');
const SCOPES = Object.freeze(['portal', 'windows', 'mac', 'linux', 'realtime', 'deploy']);
const SHA = /^[0-9a-f]{40}$/;
const full = (reason, sha = '') => ({ version: 1, sha, reason, ...Object.fromEntries(SCOPES.map(k => [k, true])) });

function classify(paths, sha = '') {
  const plan = { version: 1, sha, reason: 'changed paths', ...Object.fromEntries(SCOPES.map(k => [k, false])) };
  for (const file of paths) {
    // Do not normalize an unexpected path into an apparently harmless one.
    if (typeof file !== 'string' || !file || /[\\\x00-\x1f]/.test(file) || file.startsWith('/') || file.split('/').some(p => p === '.' || p === '..')) return full('unrecognized path', sha);
    if (/^(?:docs\/.*\.md|(?:README|NEXT|DEPLOYMENT|CLAUDE)\.md|agent(?:-mac|-linux)?\/README\.md)$/.test(file) || file === 'agent/signing/README.md' || file === 'tests/repo/production_evidence.json') continue;
    // These manual controllers build fixed PHP packets or sign Windows artifacts.
    // Repository guards still inspect every workflow, source pin and test on every run.
    // Other workflow/test changes remain shared inputs and require full validation.
    if (file === '.github/workflows/sign-private-acceptance.yml') { plan.windows = true; continue; }
    if ([
      '.github/workflows/deploy-manual-admin-backend.yml',
      '.github/workflows/deploy-launch-freshness-backend.yml',
      'tests/repo/westy_12613_backend_deployment.test.js',
      'tests/repo/manual_admin_backend_deploy.test.js',
      'tests/repo/launch_freshness_backend_deploy.test.js',
    ].includes(file)) { plan.portal = true; plan.deploy = true; continue; }
    if (/^(?:\.github\/|tools\/ci\/|tests\/repo\/|scripts\/|portal\/config\/|realtime\/deploy\/)/.test(file) || /(?:^|\/)(?:package(?:-lock)?\.json|go\.(?:mod|sum)|global\.json|Directory\.[^/]+|[^/]+\.sln)$/.test(file)) return full('shared build, configuration or test input', sha);
    if (/^(?:tools\/deploy\/|portal\/db\/)/.test(file)) { plan.deploy = true; plan.portal = true; continue; }
    if (file.startsWith('agent/')) { plan.windows = true; continue; }
    if (file.startsWith('agent-mac/')) { plan.mac = true; continue; }
    if (file.startsWith('agent-linux/')) { plan.linux = true; continue; }
    if (file.startsWith('realtime/')) { plan.realtime = true; continue; }
    if (file.startsWith('portal/')) {
      plan.portal = true;
      // Server-owned PowerShell recipes retain their actual Windows execution proofs.
      if (['portal/lib/script_catalog.php','portal/tests/system_temp_recipe_test.ps1','portal/resources/customer_system_temp.ps1','portal/tests/customer_system_temp_test.ps1','portal/lib/customer_device_recipes.php','portal/tests/customer_health_wire_test.ps1'].includes(file)) plan.windows = true;
      // Installer/bootstrap and shared agent endpoints can change a native agent's contract.
      if (/^portal\/(?:resources\/|lib\/(?:.*(?:agent|enroll|inventory|capabilit|installer|rustdesk|remote|heartbeat|job)|svc_auth)|public\/(?:api\/|[^/]*(?:install|download))|tests\/.*(?:Installer|installer|agent|inventory|enroll|capabilit|remote|heartbeat|job))/.test(file)) {
        plan.windows = plan.mac = plan.linux = true;
      }
      if (/^portal\/lib\/(?:rt_|realtime|svc_)/.test(file)) plan.realtime = true;
      continue;
    }
    return full('unrecognized path', sha);
  }
  return plan;
}

function parsePaths(value) {
  if (typeof value !== 'string' || (value !== '' && !value.endsWith('\0'))) throw new Error('invalid NUL-delimited diff');
  return value === '' ? [] : value.slice(0, -1).split('\0');
}

function makePlan(env, readEvent, git, successfulRuns) {
  const sha = env.GITHUB_SHA || '';
  try {
    if (env.GITHUB_ACTIONS !== 'true' || env.GITHUB_EVENT_NAME === 'workflow_dispatch') return full('manual or local full validation', sha);
    if (!SHA.test(sha)) throw new Error('invalid head');
    const event = readEvent();
    let base;
    if (env.GITHUB_EVENT_NAME === 'pull_request') {
      base = event.pull_request?.base?.sha;
    } else if (env.GITHUB_EVENT_NAME === 'push' && env.GITHUB_REF === 'refs/heads/main') {
      // A previous push may have failed or been cancelled. Never assume event.before was tested.
      const runs = successfulRuns();
      if (!Array.isArray(runs)) throw new Error('invalid prior runs');
      // The API returns newest runs first. A newer failed/cancelled rerun revokes an older
      // success for that SHA; never search only successful rows or resurrect that old result.
      const seen = new Set();
      const run = runs.find(r => {
        if (r.event !== 'push' || r.head_branch !== 'main' || !SHA.test(r.head_sha || '') || seen.has(r.head_sha)) return false;
        seen.add(r.head_sha);
        return r.status === 'completed' && r.conclusion === 'success' && r.head_sha !== sha && git(['merge-base', '--is-ancestor', r.head_sha, sha]).ok;
      });
      if (!run) throw new Error('no verified ancestor');
      base = run.head_sha;
    } else return full('unsupported event', sha);
    if (!SHA.test(base || '') || /^0+$/.test(base)) throw new Error('invalid base');
    if (!git(['rev-parse', '--verify', '--quiet', `${base}^{commit}`]).ok) throw new Error('missing base');
    // --no-renames includes both sides of a move as delete+add, including cross-scope moves.
    const diff = git(['diff', '--no-renames', '--name-only', '-z', base, sha]);
    if (!diff.ok) throw new Error('diff failed');
    return { ...classify(parsePaths(diff.out), sha), base };
  } catch (_) { return full('selection unavailable: full validation', sha); }
}

function validPlan(plan, sha) {
  return plan && plan.version === 1 && plan.sha === sha && SHA.test(sha || '') && SCOPES.every(k => typeof plan[k] === 'boolean');
}

function selected(scope, env = process.env) {
  if (!SCOPES.includes(scope)) throw new Error('unknown CI scope');
  if (env.GITHUB_ACTIONS !== 'true') return true;
  try {
    const plan = JSON.parse(env.MILEPOST_CI_PLAN);
    return validPlan(plan, env.GITHUB_SHA) ? plan[scope] : true;
  } catch (_) { return true; }
}

if (require.main === module) {
  const env = process.env;
  const git = args => {
    try { return { ok: true, out: execFileSync('git', args, { cwd: ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }) }; }
    catch (_) { return { ok: false, out: '' }; }
  };
  const plan = makePlan(env, () => JSON.parse(fs.readFileSync(env.GITHUB_EVENT_PATH, 'utf8')), git, () => {
    if (!/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(env.GITHUB_REPOSITORY || '')) throw new Error('invalid repository');
    const endpoint = `repos/${env.GITHUB_REPOSITORY}/actions/workflows/ci.yml/runs?branch=main&event=push&per_page=100`;
    // GET only, bounded, no token or raw API response in logs. The job grants actions:read only.
    const response = execFileSync('gh', ['api', endpoint, '--jq', '[.workflow_runs[] | {event,head_branch,head_sha,status,conclusion}]'],
      { cwd: ROOT, encoding: 'utf8', timeout: 30000, maxBuffer: 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
    return JSON.parse(response);
  });
  if (env.GITHUB_OUTPUT) fs.appendFileSync(env.GITHUB_OUTPUT, `plan=${JSON.stringify(plan)}\n${SCOPES.map(k => `${k}=${plan[k]}`).join('\n')}\n`);
  console.log(JSON.stringify(plan));
}

module.exports = { SCOPES, classify, parsePaths, makePlan, selected, validPlan };
