'use strict';

/**
 * Grant v2 and the agent's signed open answer (docs/TERMINAL_USER_SHELL_DESIGN.md §5–§6):
 * the cross-language reference values, parseGrant for v2, /svc-term-open relaying a valid
 * answer and refusing a missing or wrong-shaped one (and stopping the agent's shell), and
 * the portal's /svc-term-close.
 */

const { test } = require('node:test');
const assert = require('node:assert');

const { bootBackend, MockAgent, signedRequest, termKey, termCredDigest } = require('./helpers');
const terminal = require('../src/terminal');

const nowSec = () => Math.floor(Date.now() / 1000);
const IDENTITY = { ok: true, agent_id: 42, client_id: 7, site_id: 3, hostname: 'DESK-7', tenant_id: 1 };

async function bootAgentOnline(ctx) {
  const agent = new MockAgent(ctx.wsUrl);
  await agent.open();
  agent.send('hello', { token: 'tok', agent_version: '1.27.0', caps: ['exec', 'metrics', 'terminal', 'terminal_user'] });
  await agent.waitFor('welcome');
  return agent;
}

function v2Tokens({ mode = 'user', role = 'tech', now = nowSec() } = {}) {
  const snonce = terminal.newSnonce();
  return {
    snonce,
    mode,
    grant: terminal.mintGrantV2(termCredDigest(), { agentId: 42, userId: 1, tenantId: 1, mode, role, snonce, exp: now + 120 }),
    ticket: terminal.mintTicket(termKey(), { agentId: 42, tenantId: 1, snonce, iat: now, exp: now + 60 }),
  };
}

function signedAnswer(t, session, user) {
  return {
    mode: t.mode, session, user,
    proof: terminal.ackProof(termCredDigest(), { snonce: t.snonce, mode: t.mode, session, user }),
  };
}

test('cross-language reference values: v2 grant key, grants and proofs', () => {
  // Pinned identically by portal/tests/terminal_grant_test.php (section I) and the agent's C# tests.
  const digest = termCredDigest();
  const snonce = 'AAECAwQFBgcICQoLDA0ODw';
  assert.strictEqual(terminal.TERM_GRANT_V2_KEY_CONTEXT, 'milepost-terminal-grant-v2');
  assert.strictEqual(terminal.grantKeyV2(digest).toString('hex'),
    'b3e07bfb0be64a35dfde9cf911dd85b79af9f215125b38313b47f1ed3596525f');
  const user = terminal.mintGrantV2(digest, { agentId: 42, userId: 7, tenantId: 3, mode: 'user', role: 'tech', snonce, exp: 1767225600 });
  assert.strictEqual(user,
    'v2.42.7.3.user.tech.AAECAwQFBgcICQoLDA0ODw.1767225600.859d808df040a50856a9aff480947a9fa49abdb4d41432090d4efcb88a4b6374');
  assert.strictEqual(terminal.mintGrantV2(digest, { agentId: 42, userId: 7, tenantId: 3, mode: 'system', role: 'admin', snonce, exp: 1767225600 }),
    'v2.42.7.3.system.admin.AAECAwQFBgcICQoLDA0ODw.1767225600.8fcc67850646696379108fa859cb57d300655732aa3f1978b72ccc15be3066a9');
  assert.strictEqual(terminal.ackProof(digest, { snonce, mode: 'user', session: 2, user: 'CONTOSO\\bob' }),
    '8b8249598393a7d3e6c57b25de9f2a99f3785260add44d8c3157d79ec7b1d7da');
  assert.strictEqual(terminal.ackProof(digest, { snonce, mode: 'system', session: 0, user: '' }),
    '6cbe168d444e835876d0a81dd9e39ba6624f5e0470a859dd591fe181ab9e08bf');
  const parsed = terminal.parseGrant(user, 1767225600 - 60);
  assert.deepStrictEqual(parsed, { ok: true, grant: {
    agent_id: 42, user_id: 7, tenant_id: 3, snonce, exp: 1767225600, version: 2, mode: 'user', role: 'tech',
  } });
});

test('parseGrant v2: unknown mode or role, wrong part count and v1/v2 confusion are refused', () => {
  const now = nowSec();
  const good = v2Tokens({ now }).grant;
  assert.strictEqual(terminal.parseGrant(good, now).ok, true);
  assert.strictEqual(terminal.parseGrant(good.replace('.user.tech.', '.root.tech.'), now).ok, false);
  assert.strictEqual(terminal.parseGrant(good.replace('.user.tech.', '.user.owner.'), now).ok, false);
  assert.strictEqual(terminal.parseGrant(good.replace(/^v2\./, 'v1.'), now).ok, false, '9 parts with v1 is not a grant');
  assert.strictEqual(terminal.parseGrant(good.replace('.user.tech.', '.'), now).ok, false, '7 parts with v2 is not a grant');
  assert.strictEqual(terminal.parseGrant(good, now + 200).ok, false, 'expired');
});

test('parseAckProof: only the grant mode, with the right shape for it', () => {
  const p = 'a'.repeat(64);
  assert.ok(terminal.parseAckProof({ mode: 'user', session: 2, user: 'CONTOSO\\bob', proof: p }, 'user'));
  assert.ok(terminal.parseAckProof({ mode: 'system', session: 0, user: '', proof: p }, 'system'));
  assert.strictEqual(terminal.parseAckProof({ mode: 'system', session: 0, user: '', proof: p }, 'user'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'user', session: 0, user: 'bob', proof: p }, 'user'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'user', session: 2, user: 'bob\nx', proof: p }, 'user'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'user', session: 2, user: 'a'.repeat(65), proof: p }, 'user'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'user', session: '2', user: 'bob', proof: p }, 'user'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'user', session: 2, user: 'bob', proof: 'A'.repeat(64) }, 'user'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'system', session: 1, user: '', proof: p }, 'system'), null);
  assert.strictEqual(terminal.parseAckProof({ mode: 'user', session: 2, user: 'bob' }, 'user'), null);
});

test('a v2 open relays the agent\'s signed answer to the portal', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...IDENTITY }) } });
  try {
    const agent = await bootAgentOnline(ctx);
    const t = v2Tokens();
    const openP = agent.waitFor('term_open');
    const resP = signedRequest(ctx.httpBase, 'POST', '/svc-term-open', { agent_id: 42, grant: t.grant, cols: 80, rows: 24 });
    const open = await openP;
    const answer = signedAnswer(t, 2, 'CONTOSO\\bob');
    agent.send('term_open_ack', { sid: open.d.sid, accepted: true, ...answer }, { ref: open.id });
    const res = await resP;
    assert.strictEqual(res.status, 200);
    assert.deepStrictEqual(res.json, { ok: true, opened: true, sid: open.d.sid, ...answer });
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('a v2 open accepted without a valid answer is refused ack_invalid and the agent is told to close', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...IDENTITY }) } });
  try {
    const agent = await bootAgentOnline(ctx);
    const t = v2Tokens();
    const openP = agent.waitFor('term_open');
    const resP = signedRequest(ctx.httpBase, 'POST', '/svc-term-open', { agent_id: 42, grant: t.grant, cols: 80, rows: 24 });
    const open = await openP;
    const closeP = agent.waitFor('term_close');
    // Accepted, but the answer names the SYSTEM shell for a user-shell grant.
    agent.send('term_open_ack', { sid: open.d.sid, accepted: true, mode: 'system', session: 0, user: '', proof: 'a'.repeat(64) }, { ref: open.id });
    const res = await resP;
    assert.deepStrictEqual(res.json, { ok: false, reason: 'ack_invalid' });
    const close = await closeP;
    assert.strictEqual(close.d.sid, open.d.sid);
    assert.strictEqual(close.d.reason, 'ack_invalid');
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('svc-term-close requires the service signature', async () => {
  const ctx = await bootBackend();
  try {
    const res = await signedRequest(ctx.httpBase, 'POST', '/svc-term-close', { agent_id: 42, sid: 'x', reason: 'ack_invalid' }, 'wrong-secret');
    assert.strictEqual(res.status, 401);
  } finally {
    await ctx.close();
  }
});

test('svc-term-close closes only that agent\'s session, and only for an allowed reason', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...IDENTITY }) } });
  try {
    const agent = await bootAgentOnline(ctx);
    const t = v2Tokens({ mode: 'system', role: 'admin' });
    const openP = agent.waitFor('term_open');
    const resP = signedRequest(ctx.httpBase, 'POST', '/svc-term-open', { agent_id: 42, grant: t.grant, cols: 80, rows: 24 });
    const open = await openP;
    agent.send('term_open_ack', { sid: open.d.sid, accepted: true, ...signedAnswer(t, 0, '') }, { ref: open.id });
    assert.strictEqual((await resP).json.ok, true);

    const bad = await signedRequest(ctx.httpBase, 'POST', '/svc-term-close', { agent_id: 42, sid: open.d.sid, reason: 'user_close' });
    assert.strictEqual(bad.status, 400, 'only ack_invalid is a portal close reason');
    const foreign = await signedRequest(ctx.httpBase, 'POST', '/svc-term-close', { agent_id: 43, sid: open.d.sid, reason: 'ack_invalid' });
    assert.deepStrictEqual(foreign.json, { ok: true, closed: false }, 'another agent id closes nothing');

    const closeP = agent.waitFor('term_close');
    const ok = await signedRequest(ctx.httpBase, 'POST', '/svc-term-close', { agent_id: 42, sid: open.d.sid, reason: 'ack_invalid' });
    assert.deepStrictEqual(ok.json, { ok: true, closed: true });
    const close = await closeP;
    assert.strictEqual(close.d.reason, 'ack_invalid');
    const again = await signedRequest(ctx.httpBase, 'POST', '/svc-term-close', { agent_id: 42, sid: open.d.sid, reason: 'ack_invalid' });
    assert.deepStrictEqual(again.json, { ok: true, closed: false });
    agent.close();
  } finally {
    await ctx.close();
  }
});
