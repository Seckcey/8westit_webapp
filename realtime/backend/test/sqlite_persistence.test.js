'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { LiveStore } = require('../src/liveStore');

// Exercise the native module and durable outbox; in-memory fallback cannot pass.
test('SQLite preserves metrics and unacknowledged results across restart', (t) => {
  // Shared CI deliberately installs with --ignore-scripts. Its optional native
  // binding can be absent; the production-image qualification requires it.
  try {
    const Database = require('better-sqlite3');
    const probe = new Database(':memory:');
    probe.close();
  } catch (error) {
    if (process.env.MILEPOST_RT_REQUIRE_SQLITE === '1') throw error;
    if (error.code === 'MODULE_NOT_FOUND' || error.message.startsWith('Could not locate the bindings file.')) {
      t.skip('optional native SQLite binding unavailable; production image runs this test with MILEPOST_RT_REQUIRE_SQLITE=1');
      return;
    }
    throw error;
  }
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-rt-sqlite-'));
  const cfg = { SQLITE_PATH: path.join(dir, 'cache.sqlite'), METRICS_SNAPSHOT_THROTTLE_SECS: 60 };
  const log = { info() {}, warn() {}, debug() {} };
  let store;
  try {
    store = new LiveStore(cfg, log, { now: () => 1700000000000 });
    assert.ok(store.db, 'native SQLite must be available');
    store.recordMetrics(42, { cpu: 12, mem: 34, disk_c: 56, uptime_secs: 78 }, 7);
    store.persistResult({ job_id: 101, agent_id: 42, status: 'success', exit_code: 0, output: 'synthetic result' });
    store.close();

    store = new LiveStore(cfg, log);
    assert.ok(store.db);
    assert.equal(store.db.pragma('integrity_check', { simple: true }), 'ok');
    assert.equal(store.presence.get(42).cpu, 12);
    assert.deepEqual(store.getPresence([42], 7), { 42: { online: false } });
    assert.deepEqual(store.pendingResults(), [{ job_id: 101, agent_id: 42, status: 'success', exit_code: 0,
      output: 'synthetic result', created_at: 1700000000 }]);
    store.clearResult(101);
    store.close();

    store = new LiveStore(cfg, log);
    assert.deepEqual(store.pendingResults(), []);
  } finally {
    if (store) store.close();
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
