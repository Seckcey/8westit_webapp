'use strict';

/**
 * Hello v2 (docs/TERMINAL_USER_SHELL_DESIGN.md §6.1): a current agent sends { agent_uid, rt_cred }
 * and never its bearer token; the backend forwards the pair to the portal, which verifies it.
 */

const { test } = require('node:test');
const assert = require('node:assert');
const crypto = require('node:crypto');
const { bootBackend, MockAgent } = require('./helpers');

const IDENTITY = { ok: true, agent_id: 42, client_id: 7, site_id: 3, site: 'HQ', hostname: 'DESK-7', display_name: 'DESK-7',
  is_archived: false, policy_etag: 'p-9f3a2c', tenant_id: 1, hello: 2 };
const UID = '6f1c2a40-7d1e-4c55-9b0a-2f3e4d5c6b7a';

/** The agent-side construction, independently: HMAC(raw sha256(token), 'milepost-rt-hello-v1|' + uid). */
function rtCred(token, uid) {
  const digest = crypto.createHash('sha256').update(token, 'utf8').digest();
  return crypto.createHmac('sha256', digest).update('milepost-rt-hello-v1|' + uid, 'utf8').digest('hex');
}

test('reference value shared with the portal PHP and the agent C# tests', () => {
  assert.strictEqual(rtCred('0123456789abcdef'.repeat(4), UID),
    '4bdf2285aa90b656d42d1d29f1a4ad3b6c69a42d3f01cbebe32e187f259afa00');
});

test('a hello v2 is welcomed, and the portal is asked with the uid and credential only', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...IDENTITY }) } });
  try {
    const agent = new MockAgent(ctx.wsUrl);
    await agent.open();
    const cred = rtCred('a-token-the-backend-never-sees', UID);
    agent.send('hello', { agent_uid: UID, rt_cred: cred, agent_version: '1.27.0', caps: ['metrics', 'exec'] });
    const welcome = await agent.waitFor('welcome');
    assert.strictEqual(welcome.d.agent_id, 42);
    const calls = ctx.portal.callsTo('verify_agent');
    assert.strictEqual(calls.length, 1);
    assert.deepStrictEqual(calls[0].payload, { agent_uid: UID, rt_cred: cred });
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('a hello carrying rt_cred is judged on it alone: a token alongside is never forwarded', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...IDENTITY }) } });
  try {
    const agent = new MockAgent(ctx.wsUrl);
    await agent.open();
    agent.send('hello', { agent_uid: UID, rt_cred: rtCred('t', UID), token: ['should', 'not', 'travel'].join('-'), agent_version: '1.27.0' });
    await agent.waitFor('welcome');
    assert.ok(!('token' in ctx.portal.callsTo('verify_agent')[0].payload));
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('a malformed hello v2 is refused without asking the portal', async () => {
  for (const bad of [{ agent_uid: UID, rt_cred: 'A'.repeat(64) }, { agent_uid: 'bad uid!', rt_cred: 'a'.repeat(64) },
    { agent_uid: UID, rt_cred: 'a'.repeat(63) }, { rt_cred: 'a'.repeat(64) }]) {
    const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...IDENTITY }) } });
    try {
      const agent = new MockAgent(ctx.wsUrl);
      await agent.open();
      agent.send('hello', { ...bad, agent_version: '1.27.0' });
      const closed = await agent.waitClose();
      assert.strictEqual(closed.code, 4401);
      assert.strictEqual(ctx.portal.callsTo('verify_agent').length, 0);
    } finally {
      await ctx.close();
    }
  }
});

test('a hello v2 the portal refuses is closed 4401', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ok: false, error: 'unknown token' }) } });
  try {
    const agent = new MockAgent(ctx.wsUrl);
    await agent.open();
    agent.send('hello', { agent_uid: UID, rt_cred: rtCred('wrong', UID), agent_version: '1.27.0' });
    const closed = await agent.waitClose();
    assert.strictEqual(closed.code, 4401);
  } finally {
    await ctx.close();
  }
});
