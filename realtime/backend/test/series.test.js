'use strict';

// Phase 2: the wider metric set rides a generic `series` array that the backend must carry
// opaquely from a `metrics` frame through to the throttled metrics_snapshot payload — without
// changing the snapshot shape for agents that don't send one (pre-1.1.8).

const { test } = require('node:test');
const assert = require('node:assert');
const { LiveStore } = require('../src/liveStore');

const noopLog = { info() {}, warn() {}, debug() {}, error() {} };

function newStore() {
  const t = 1_700_000_000_000; // fixed ms clock (Date-free, deterministic)
  return new LiveStore({ METRICS_SNAPSHOT_THROTTLE_SECS: 60, SQLITE_PATH: '' }, noopLog, { now: () => t });
}

test('series carries through recordMetrics -> collectDueSnapshots', () => {
  const s = newStore();
  s.setOnline(42);
  s.recordMetrics(42, {
    cpu: 10, mem: 20, disk_c: 30,
    series: [
      { k: 'disk_pct', i: 'C:', v: 30.5 },
      { k: 'net_up_kbps', i: '', v: 123.4 },
    ],
  });
  const items = s.collectDueSnapshots();
  assert.equal(items.length, 1);
  assert.equal(items[0].agent_id, 42);
  assert.ok(Array.isArray(items[0].series), 'series should be forwarded');
  assert.equal(items[0].series.length, 2);
  assert.equal(items[0].series[0].k, 'disk_pct');
  assert.equal(items[0].series[0].i, 'C:');
});

test('snapshot omits series for agents that never send one (back-compat)', () => {
  const s = newStore();
  s.setOnline(7);
  s.recordMetrics(7, { cpu: 5, mem: 6, disk_c: 7 });
  const items = s.collectDueSnapshots();
  assert.equal(items.length, 1);
  assert.equal('series' in items[0], false, 'no series key when none was sent');
});

test('a non-array series is ignored (defensive)', () => {
  const s = newStore();
  s.setOnline(9);
  s.recordMetrics(9, { cpu: 1, series: 'not-an-array' });
  const items = s.collectDueSnapshots();
  assert.equal('series' in items[0], false);
});

test('new frames clear unavailable gauges; snapshots keep real receipt time and never repeat cached samples', () => {
  let now = 1700000000000;
  const s = new LiveStore({ METRICS_SNAPSHOT_THROTTLE_SECS: 60, SQLITE_PATH: '' }, noopLog, { now: () => now });
  s.setOnline(42, 7);
  s.recordMetrics(42, { cpu: 11, mem: 22, sampled_at: 1600000000, sample_duration_ms: 20000, series: [{ k: 'net_up_kbps', i: '', v: 10 }] }, 7);
  assert.equal(s.getPresence([42], 7)[42].sample_duration_ms, 20000, 'slow collection remains visible despite a skewed device clock');
  now += 60000; assert.equal(s.collectDueSnapshots()[0].received_at, 1700000000);
  now += 60000; assert.deepEqual(s.collectDueSnapshots(), [], 'no frame means no new history row');
  s.recordMetrics(42, { cpu: null, mem: NaN }, 7);
  const p = s.getPresence([42], 7)[42];
  assert.equal(p.cpu, null); assert.equal(p.mem, null); assert.deepEqual(p.series, []);
  assert.equal(p.sample_duration_ms, null, 'missing duration never carries forward');
  s.setOnline(42, 8);
  assert.equal(s.getPresence([42], 8)[42].cpu, null, 'reconnect never relabels predecessor readings');
  assert.equal(s.getPresence([42], 7)[42].online, false);
});

test('Companion never infers running from installed metadata or forwards private pipe identity', () => {
  const s = newStore(); s.setOnline(42, 7);
  s.recordMetrics(42, { companion_inventory: { schema: 'milepost.companion_inventory.v1', installed_version: '0.1.16.0',
    installed_checked_at: 1700000000, collected_at: 1700000000, running_state: 'reported',
    user_sid: 'private', running: [{ version: '0.1.15.0', reported_at: 1700000000, windows_session: 2, logon_sid: 'private' }] } }, 7);
  const r = s.getPresence([42], 7)[42].companion_inventory;
  assert.equal(r.installed_version, '0.1.16.0'); assert.equal(r.running[0].version, '0.1.15.0');
  assert.equal('user_sid' in r, false); assert.equal('logon_sid' in r.running[0], false);
  s.recordMetrics(42, { companion_inventory: { schema: r.schema, installed_version: '0.1.16.0', running_state: 'reported' } }, 7);
  assert.equal(s.getPresence([42], 7)[42].companion_inventory.running_state, 'unknown');
  s.recordMetrics(42, {}, 7); assert.equal(s.getPresence([42], 7)[42].companion_inventory, null);
});
