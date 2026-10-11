'use strict';

/**
 * ConnectionHub — the live registry of authenticated agent connections.
 * One connection per agent_id; a new connection for an already-connected agent
 * closes the OLDER socket with 4409 (spec §1.5, "duplicate connection").
 */

const { CLOSE } = require('./connection');

class ConnectionHub {
  constructor(logger) {
    this.log = logger;
    this.byAgent = new Map(); // agentId -> AgentConnection
    this.viewers = new Map(); // agentId -> { tenantId, leases: Map(viewer -> expiry) }
  }

  /** Register a freshly-welcomed connection; evict any older one (4409). */
  register(conn) {
    const existing = this.byAgent.get(conn.agentId);
    if (existing && existing !== conn) {
      this.log.info('duplicate connection; closing older socket', { agent_id: conn.agentId });
      existing.close(CLOSE.DUPLICATE, 'duplicate connection');
    }
    this.byAgent.set(conn.agentId, conn);
    this.refreshCadence(conn.agentId);
  }

  unregister(agentId) {
    this.byAgent.delete(agentId);
    this.viewers.delete(agentId);
  }

  /** Portal-authenticated, tenant-bound visible viewers; crashed tabs expire without cleanup. */
  watch(agentId, tenantId, viewer, active, now = Date.now()) {
    const conn = this.current(agentId);
    if (!conn || conn.state !== 'online' || !Number.isInteger(tenantId) || tenantId <= 0 ||
        conn.tenantId !== tenantId || !/^[a-f0-9]{64}$/.test(viewer)) return false;
    let entry = this.viewers.get(agentId);
    if (!entry || entry.tenantId !== tenantId) entry = { tenantId, leases: new Map() };
    for (const [key, expiry] of entry.leases) if (expiry <= now) entry.leases.delete(key);
    if (active && (entry.leases.has(viewer) || entry.leases.size < 100)) entry.leases.set(viewer, now + 15000);
    else entry.leases.delete(viewer);
    this.viewers.set(agentId, entry);
    this.refreshCadence(agentId, now);
    return true;
  }

  refreshCadence(agentId, now = Date.now()) {
    const conn = this.current(agentId);
    if (!conn || conn.state !== 'online') return;
    const entry = this.viewers.get(agentId);
    if (entry) for (const [key, expiry] of entry.leases) if (expiry <= now) entry.leases.delete(key);
    const watching = entry && entry.tenantId === conn.tenantId && entry.leases.size > 0;
    const seconds = watching ? conn.minMetricsInterval : conn.cfg.DEFAULT_METRICS_INTERVAL_SECS;
    if (conn.metricsInterval !== seconds) conn.setMetricsInterval(seconds);
  }

  /** The current registered connection for an agent (or undefined). */
  current(agentId) {
    return this.byAgent.get(agentId);
  }

  isOnline(agentId) {
    const c = this.byAgent.get(agentId);
    return !!c && c.state === 'online';
  }

  count() {
    return this.byAgent.size;
  }

  all() {
    return [...this.byAgent.values()];
  }
}

module.exports = { ConnectionHub };
