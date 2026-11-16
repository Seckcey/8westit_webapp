/** Real-route checks for gallery fixtures whose role, query or refusal is part of the screen. */
import assert from 'node:assert/strict';

export async function galleryRouteContracts(page, { screen, state, role, response }) {
  const status = response?.status();
  if (screen === 'clients.php' && role === 'admin') {
    if (state === 'add-client-more-options') {
      assert.equal(status, 200);
      assert.equal(await page.locator('#customer-more-options').evaluate(el => el.open), true, 'house owner options opened');
      assert.equal(await page.locator('#customer-owner-email').isVisible(), true, 'separate first-owner address is visible');
    } else if (state === 'add-client-empty') {
      assert.equal(status, 200);
      assert.equal(await page.locator('#customer-more-options').count(), 0, 'MSP owner choice stays in the main form');
      assert.equal(await page.locator('#customer-invite-owner').isVisible(), true, 'MSP owner choice is visible without a disclosure');
    }
  }
  if (screen === 'network_map_edit.php') {
    // This is a POST action, not a GET form. Keep its existing screenshots and prove the refusal.
    assert.equal(status, 405, 'a plain visit cannot edit a map');
    assert.equal(response.headers().allow, 'POST');
    assert.equal(await response.text(), 'POST required.');
    return { status: 405, reason: 'Map edits require POST.' };
  }
  if (screen === 'network_topology.php') {
    assert.match(response.headers()['content-type'], /^application\/json\b/);
    const data = await response.json();
    if (role === 'tech') {
      assert.equal(status, 403);
      assert.deepEqual(data, { ok: false, error: 'Forbidden' });
      return { status: 403, reason: 'Network map data is administrator-only.' };
    }
    assert.equal(status, 200, 'the topology fixture names an existing client');
    assert.equal(data.ok, true);
    assert.equal(data.client.id, 30);
    assert.ok(data.topology && typeof data.topology === 'object');
    assert.ok(data.map && typeof data.map === 'object');
  }
  if (screen === 'setup_status.php') {
    assert.match(response.headers()['content-type'], /^application\/json\b/);
    const data = await response.json();
    if (state === 'default') {
      assert.equal(status, 404, 'a missing setup link reveals nothing, for either role');
      assert.deepEqual(data, { ok: false, error: 'Not found' });
      return { status: 404, reason: 'No setup link was supplied.' };
    }
    assert.ok(['waiting', 'first-computer'].includes(state), 'known setup-status fixture');
    assert.equal(role, 'admin');
    assert.equal(status, 200, 'the setup link belongs to the signed-in MSP');
    assert.deepEqual(data, { checked_in: state === 'first-computer' });
    assert.match(response.headers()['cache-control'], /no-store/);
  }
  if (screen === 'setup.php' && state === 'already-finished') {
    assert.equal(status, 403, 'initial administrator setup stays disabled after installation');
    assert.equal((await page.locator('h1').textContent()).trim(), 'Setup is finished.');
    assert.equal(await page.locator('a[href="login.php"]').textContent(), 'Go to sign in.');
    assert.equal(await page.locator('form').count(), 0, 'no second initial administrator form');
    return { status: 403, reason: 'Initial setup is already finished.' };
  }
  return null;
}
