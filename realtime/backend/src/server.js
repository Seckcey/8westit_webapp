'use strict';

/**
 * Milepost real-time backend — entry point.
 *
 * Responsibilities:
 *  - WebSocket server (ws) on ws://BIND:PORT WS_PATH (TLS terminates at Caddy).
 *  - Agent auth on `hello` via the portal (wsAuth), short verify cache.
 *  - Presence/connection registry (hub), latest-metrics store (liveStore).
 *  - Command push + result handling (dispatch).
 *  - Portal-facing REST: /internal/dispatch, /internal/presence, /healthz —
 *    guarded by the shared service secret (serviceSign).
 *  - Ping/pong keepalive + dead-connection cleanup.
 *  - Throttled, batched metrics snapshot flush to the portal.
 *  - Graceful shutdown.
 *
 * Config is strictly via .env (config.js).
 */

const http = require('http');
const crypto = require('crypto');
const protocol = require('./protocol');
const { WebSocketServer } = require('ws');

const { loadDotEnv, buildConfig, validateConfig } = require('./config');
const { createLogger } = require('./logger');
const { PortalClient } = require('./portalClient');
const { AgentAuthenticator } = require('./wsAuth');
const { LiveStore } = require('./liveStore');
const { Dispatcher } = require('./dispatch');
const { ConnectionHub } = require('./hub');
const { AgentConnection } = require('./connection');
const { TerminalManager, BrowserTermConnection } = require('./terminal');
const serviceSign = require('./serviceSign');

/**
 * Construct the backend (without starting listeners). Exported for tests.
 * @param {object} [overrides] { cfg, portalClient } for injection in tests
 * @returns {object} app with { cfg, log, start, stop, server, wss, ... }
 */
function createServer(overrides = {}) {
  const cfg = overrides.cfg || buildConfig();
  const log = overrides.logger || createLogger(cfg.LOG_LEVEL);

  const portal = overrides.portalClient || new PortalClient(cfg, log);
  const auth = overrides.auth || new AgentAuthenticator(portal, cfg, log);
  const store = overrides.store || new LiveStore(cfg, log);
  const dispatch = overrides.dispatch || new Dispatcher(portal, store, log);
  const hub = new ConnectionHub(log);
  const nonceStore = new serviceSign.NonceStore(cfg.SERVICE_REPLAY_WINDOW_SECS);
  const terminal = new TerminalManager({ cfg, log, hub });
  const viewerTickets = new Map();
  const viewers = new Set();
  const viewerSockets = new Set();
  function viewerPayload(agentId, tenantId) {
    const conn = hub.current(agentId);
    if (!conn || conn.state !== 'online' || conn.tenantId !== tenantId) return { online: false, metrics_interval: null };
    const data = store.getPresence([agentId], tenantId)[agentId];
    return { ...data, metrics_interval: data.online && conn ? conn.metricsInterval : null };
  }
  store.listeners.add((agentId) => {
    for (const view of viewers) if (view.agentId === agentId && view.ws.readyState === 1 &&
        view.ws.bufferedAmount <= cfg.WS_BUFFER_HIGH_WATER) {
      try { view.ws.send(protocol.encode(protocol.makeEnvelope('metrics_view', viewerPayload(agentId, view.tenantId)))); }
      catch { view.ws.close(); } // A disappearing viewer must not interrupt an agent's metrics frame.
    }
  });

  function openViewer(ws) {
    viewerSockets.add(ws);
    let view = null;
    const deadline = setTimeout(() => ws.close(1008, 'viewer authentication expired'), 10000);
    let expires = null;
    const cleanup = () => {
      clearTimeout(deadline); clearTimeout(expires);
      viewerSockets.delete(ws);
      if (view) { viewers.delete(view); hub.watch(view.agentId, view.tenantId, view.key, false); }
    };
    ws.on('close', cleanup); ws.on('error', cleanup);
    ws.on('message', (raw, isBinary) => {
      if (isBinary) return ws.close(1003, 'text only');
      if (view) return ws.close(1008, 'read only viewer');
      const decoded = protocol.decode(raw);
      if (!decoded.ok) return ws.close(1008, 'invalid viewer');
      const input = decoded.env;
      const ticket = input.t === 'metrics_view' && typeof input.d.ticket === 'string' ? input.d.ticket : '';
      const grant = viewerTickets.get(ticket);
      viewerTickets.delete(ticket); // One use, including failed connection admission.
      if (!grant || grant.expires <= Date.now() || viewers.size >= 1000) return ws.close(1008, 'viewer ticket expired');
      clearTimeout(deadline);
      view = { ws, ...grant, key: crypto.randomBytes(32).toString('hex') };
      viewers.add(view);
      hub.watch(view.agentId, view.tenantId, view.key, true);
      ws.send(protocol.encode(protocol.makeEnvelope('metrics_view', viewerPayload(view.agentId, view.tenantId))));
      expires = setTimeout(() => { cleanup(); ws.close(1000, 'renew portal authorization'); }, overrides.viewerLifetimeMs || 30000);
    });
  }

  const startedAt = Date.now();
  let portalReachable = true;

  const connCtx = { cfg, log, auth, dispatch, store, hub, terminal };

  // ── HTTP server: hosts both the WS upgrade and the /internal + /healthz API.
  const server = http.createServer((req, res) => handleHttp(req, res));

  const wss = new WebSocketServer({
    noServer: true,
    maxPayload: cfg.MAX_WS_PAYLOAD_BYTES,
    handleProtocols: (protocols) => {
      // Pin the subprotocol; reject if the client didn't request milepost.v1.
      const want = require('./protocol').SUBPROTOCOL;
      return protocols.has(want) ? want : false;
    },
  });

  server.on('upgrade', (req, socket, head) => {
    const url = new URL(req.url, 'http://localhost');
    const isAgent = url.pathname === cfg.WS_PATH;
    const isTerm = url.pathname === TERM_WS_PATH;
    if (!isAgent && !isTerm) {
      socket.write('HTTP/1.1 404 Not Found\r\n\r\n');
      socket.destroy();
      return;
    }
    wss.handleUpgrade(req, socket, head, (ws) => {
      if (ws.protocol !== require('./protocol').SUBPROTOCOL) {
        // Subprotocol mismatch -> protocol violation.
        try {
          ws.close(1002, 'subprotocol');
        } catch (e) {
          /* ignore */
        }
        return;
      }
      if (isTerm) {
        // Browser-facing terminal route (Phase 6.4); auth happens on term_hello.
        new BrowserTermConnection(ws, terminal).start();
        return;
      }
      if (url.searchParams.get('view') === 'metrics') { openViewer(ws); return; }
      const conn = new AgentConnection(ws, connCtx);
      conn.start();
    });
  });

  // ── HTTP request router (service-secret guarded except /healthz) ──────────
  function handleHttp(req, res) {
    const url = new URL(req.url, 'http://localhost');
    const pathOnly = url.pathname;

    if (pathOnly === '/healthz' && req.method === 'GET') {
      return sendJson(res, 200, {
        ok: true,
        connections: hub.count(),
        portal_reachable: portalReachable,
        uptime_s: Math.floor((Date.now() - startedAt) / 1000),
      });
    }

    if (pathOnly.startsWith('/internal/') || pathOnly === TERM_OPEN_ROUTE || pathOnly === TERM_CLOSE_ROUTE) {
      return readBody(req, (body) => {
        // Raw query exactly as it arrived on the wire: everything after the
        // first '?' of the request target. Deliberately taken from req.url
        // rather than url.search so the verifier signs the same undecoded,
        // unre-encoded bytes the portal signed (e.g. agent_ids=42%2C43 stays
        // %2C). A request target never contains a fragment, so the first '?'
        // is always the query delimiter.
        const qIdx = req.url.indexOf('?');
        const rawQuery = qIdx === -1 ? '' : req.url.slice(qIdx + 1);
        const check = serviceSign.verify({
          secret: cfg.MILEPOST_SERVICE_SECRET,
          method: req.method,
          path: pathOnly,
          rawQuery,
          body,
          headers: req.headers,
          windowSecs: cfg.SERVICE_REPLAY_WINDOW_SECS,
          nonceStore,
        });
        if (!check.ok) {
          log.warn('service auth rejected', { path: pathOnly, code: check.code });
          return sendJson(res, 401, { ok: false, error: check.msg });
        }
        return routeInternal(req, res, pathOnly, body);
      });
    }

    return sendJson(res, 404, { ok: false, error: 'not found' });
  }

  function routeInternal(req, res, pathOnly, body) {
    if (pathOnly === '/internal/viewer-open' && req.method === 'POST') {
      let request;
      try { request = JSON.parse(body); } catch { return sendJson(res, 400, { ok: false }); }
      if (!request || typeof request !== 'object' || Array.isArray(request)) return sendJson(res, 400, { ok: false });
      const conn = hub.current(request.agent_id);
      if (!Number.isInteger(request.agent_id) || request.agent_id <= 0 ||
          !Number.isInteger(request.tenant_id) || request.tenant_id <= 0 || !conn ||
          conn.state !== 'online' || conn.tenantId !== request.tenant_id)
        return sendJson(res, 200, { ok: false, reason: 'unavailable' });
      for (const [key, grant] of viewerTickets) if (grant.expires <= Date.now()) viewerTickets.delete(key);
      if (viewerTickets.size >= 1000 || viewers.size >= 1000)
        return sendJson(res, 200, { ok: false, reason: 'busy' });
      const ticket = crypto.randomBytes(32).toString('base64url');
      viewerTickets.set(ticket, { agentId: request.agent_id, tenantId: request.tenant_id, expires: Date.now() + 10000 });
      return sendJson(res, 200, { ok: true, ticket, lifetime_secs: 30 });
    }
    if (pathOnly === TERM_OPEN_ROUTE && req.method === 'POST') {
      // Async; sends its own response (never throws past its own catch).
      return routeSvcTermOpen(res, body);
    }
    if (pathOnly === TERM_CLOSE_ROUTE && req.method === 'POST') {
      let request;
      try { request = JSON.parse(body || '{}'); } catch { return sendJson(res, 400, { ok: false, error: 'bad json' }); }
      if (!request || typeof request !== 'object' || !Number.isInteger(request.agent_id) || request.agent_id <= 0
          || typeof request.sid !== 'string' || request.sid.length > 64
          || !TERM_PORTAL_CLOSE_REASONS.includes(request.reason)) {
        return sendJson(res, 400, { ok: false, error: 'bad request' });
      }
      return sendJson(res, 200, { ok: true, closed: terminal.closeForPortal(request.agent_id, request.sid, request.reason) });
    }

    if (pathOnly === '/internal/dispatch' && req.method === 'POST') {
      let job;
      try {
        job = JSON.parse(body || '{}');
      } catch (e) {
        return sendJson(res, 400, { ok: false, error: 'bad json' });
      }
      // Authorization boundary: the agent executes whatever we push as SYSTEM, so
      // validate the request shape here even though /internal is service-secret
      // guarded. job_type is constrained to the known enum (the agent enforces the
      // same allow-list as defense in depth), and ids must be positive integers.
      const ALLOWED_JOB_TYPES = new Set(['powershell', 'cmd', 'restart', 'message']);
      if (!Number.isInteger(job.agent_id) || job.agent_id <= 0 ||
          !Number.isInteger(job.job_id) || job.job_id <= 0) {
        return sendJson(res, 400, { ok: false, error: 'bad agent_id/job_id' });
      }
      if (!ALLOWED_JOB_TYPES.has(String(job.job_type))) {
        log.warn('dispatch refused: unsupported job_type', {
          agent_id: job.agent_id, job_id: job.job_id, job_type: job.job_type,
        });
        return sendJson(res, 400, { ok: false, error: 'unsupported job_type' });
      }
      const conn = hub.current(job.agent_id);
      if (!conn || conn.state !== 'online') {
        // Agent not connected -> portal leaves the job queued for polling.
        return sendJson(res, 200, { ok: true, delivered: false });
      }
      // T-5 routing discipline, hardened in T-7 (pre-flight finding #7): the device tenant the
      // portal names and this connection's portal-verified tenant must AGREE. "Either side
      // unknown = no check" was the T-5 tolerance, and it made the check bypassable BY OMISSION —
      // so a one-sided pair now refuses exactly like a mismatch. delivered:false sends the job to
      // the polling floor, where the device re-authenticates with its own token; nothing is lost.
      // The ONLY tolerated pair is both-absent — a pre-T-5 portal talking to a pre-T-5 connection
      // identity — which is byte-identical to the pre-tenancy wire.
      const reqTenant = Number.isInteger(job.tenant_id) && job.tenant_id > 0 ? job.tenant_id : null;
      const connTenant = Number.isInteger(conn.tenantId) && conn.tenantId > 0 ? conn.tenantId : null;
      if (reqTenant !== connTenant) {
        log.warn('dispatch refused: tenant mismatch or one-sided claim', {
          agent_id: job.agent_id, job_id: job.job_id,
          conn_tenant: connTenant, req_tenant: reqTenant,
        });
        return sendJson(res, 200, { ok: true, delivered: false });
      }
      if (conn.isSaturated()) {
        log.warn('dispatch refused: backpressure', { agent_id: job.agent_id });
        return sendJson(res, 200, { ok: true, delivered: false });
      }
      const ok = dispatch.deliver(conn, {
        job_id: job.job_id,
        job_type: job.job_type,
        payload: job.payload,
        timeout_secs: job.timeout_secs,
        not_after: job.not_after,
        tool_action_id: job.tool_action_id,
      });
      return sendJson(res, 200, { ok: true, delivered: ok });
    }

    if (pathOnly === '/internal/presence' && req.method === 'GET') {
      const url = new URL(req.url, 'http://localhost');
      const idsParam = url.searchParams.get('agent_ids') || '';
      const ids = idsParam
        .split(',')
        .map((s) => parseInt(s.trim(), 10))
        .filter((n) => Number.isFinite(n));
      // T-5 tenant filter, hardened in T-7 (pre-flight finding #7): only agents whose
      // portal-verified tenant AGREES with the filter are reported live; a mismatched OR
      // one-sided pair reads as offline, so omitting the filter can never widen what a caller
      // sees. Both-absent (pre-T-5 caller and identity) stays byte-identical to today.
      const tidParam = url.searchParams.get('tenant_id');
      const tenantId = tidParam !== null && /^\d+$/.test(tidParam) ? parseInt(tidParam, 10) : null;
      const viewer = url.searchParams.get('viewer');
      if (ids.length === 1 && viewer) hub.watch(ids[0], tenantId, viewer, url.searchParams.get('watch') === '1');
      const presence = store.getPresence(ids, tenantId);
      for (const id of ids) if (presence[id] && presence[id].online) {
        const conn = hub.current(id);
        presence[id].metrics_interval = conn ? conn.metricsInterval : null;
      }
      // Re-key as strings to match the spec's JSON ("42": {...}).
      const agents = {};
      for (const [k, v] of Object.entries(presence)) agents[String(k)] = v;
      return sendJson(res, 200, { ok: true, agents });
    }

    return sendJson(res, 404, { ok: false, error: 'unknown internal route' });
  }

  // Phase 6.4: portal-initiated terminal open. Same service-secret guard as
  // /internal/* (see handleHttp); the grant inside the body is the authorization.
  // Domain outcomes are ALL HTTP 200 with an {ok, reason} body — the portal's
  // rt_call maps any non-2xx to a generic error, so the honest reason (in the
  // portal's close-reason vocabulary) can only ride a 200.
  async function routeSvcTermOpen(res, body) {
    let req;
    try {
      req = JSON.parse(body || '{}');
    } catch (e) {
      return sendJson(res, 400, { ok: false, error: 'bad json' });
    }
    const cols = req.cols === undefined ? 120 : req.cols;
    const rows = req.rows === undefined ? 30 : req.rows;
    if (!Number.isInteger(req.agent_id) || req.agent_id <= 0) {
      return sendJson(res, 400, { ok: false, error: 'bad agent_id' });
    }
    if (typeof req.grant !== 'string' || req.grant === '' || req.grant.length > 4096) {
      return sendJson(res, 400, { ok: false, error: 'bad grant' });
    }
    if (!Number.isInteger(cols) || cols < 1 || cols > 1000 ||
        !Number.isInteger(rows) || rows < 1 || rows > 1000) {
      return sendJson(res, 400, { ok: false, error: 'bad cols/rows' });
    }
    try {
      const result = await terminal.open(req.agent_id, req.grant, cols, rows);
      if (result.status === 'opened') {
        // A v2 open relays the agent's signed answer for the portal to verify (design §6).
        const ack = result.ack ? { mode: result.ack.mode, session: result.ack.session, user: result.ack.user, proof: result.ack.proof } : {};
        return sendJson(res, 200, { ok: true, opened: true, sid: result.sid, ...ack });
      }
      return sendJson(res, 200, { ok: false, reason: result.reason });
    } catch (e) {
      log.error('svc-term-open failed', { err: e.message });
      return sendJson(res, 500, { ok: false, error: 'internal' });
    }
  }

  // ── Background timers ────────────────────────────────────────────────────
  let pingTimer = null;
  let snapshotTimer = null;
  let viewerSweepTimer = null;

  function startTimers() {
    viewerSweepTimer = setInterval(() => {
      for (const view of viewers) if (view.ws.readyState === 1) hub.watch(view.agentId, view.tenantId, view.key, true);
      for (const id of hub.viewers.keys()) hub.refreshCadence(id);
      for (const [ticket, grant] of viewerTickets) if (grant.expires <= Date.now()) viewerTickets.delete(ticket);
    }, 5000);
    viewerSweepTimer.unref();
    pingTimer = setInterval(() => {
      const now = Date.now();
      for (const conn of hub.all()) {
        try {
          conn.tick(now);
        } catch (e) {
          log.debug('tick error', { agent_id: conn.agentId, err: e.message });
        }
      }
      // Requeue any delivered-but-unresolved commands so a silently-dropped frame
      // can't leave a job stuck 'running' with no polling fallback.
      dispatch.sweepStale(now).catch((e) => log.debug('sweep error', { err: e.message }));
    }, cfg.PING_INTERVAL_SECS * 1000);
    if (pingTimer.unref) pingTimer.unref();

    // Flush throttled, batched presence/metrics snapshots to the portal.
    snapshotTimer = setInterval(() => {
      flushSnapshots().catch((e) => log.debug('snapshot flush error', { err: e.message }));
    }, Math.max(5, Math.floor(cfg.METRICS_SNAPSHOT_THROTTLE_SECS / 4)) * 1000);
    if (snapshotTimer.unref) snapshotTimer.unref();
  }

  async function flushSnapshots() {
    const items = store.collectDueSnapshots();
    if (items.length === 0) return;
    try {
      await portal.post('metrics_snapshot', { ts: Math.floor(Date.now() / 1000), items });
      portalReachable = true;
    } catch (e) {
      if (e.code === 'RATE_LIMITED') return; // try again next cycle
      portalReachable = false;
      log.warn('metrics_snapshot flush failed', { code: e.code, count: items.length });
    }
  }

  function start() {
    return new Promise((resolve) => {
      server.listen(cfg.PORT, cfg.BIND, () => {
        startTimers();
        log.info('milepost-rt listening', {
          bind: cfg.BIND,
          port: cfg.PORT,
          ws_path: cfg.WS_PATH,
          portal: cfg.PORTAL_BASE_URL,
          sqlite: cfg.SQLITE_PATH || '(in-memory)',
        });
        resolve();
      });
    });
  }

  function stop() {
    return new Promise((resolve) => {
      log.info('shutting down');
      if (pingTimer) clearInterval(pingTimer);
      if (snapshotTimer) clearInterval(snapshotTimer);
      if (viewerSweepTimer) clearInterval(viewerSweepTimer);
      viewerTickets.clear();
      for (const ws of viewerSockets) ws.close(1001, 'server shutdown');
      // Close terminal sessions honestly before dropping agent sockets.
      terminal.closeAll('server_shutdown');
      // Tell agents we're going away (1001), they reconnect with backoff.
      for (const conn of hub.all()) {
        conn.close(1001, 'server shutdown');
      }
      wss.close(() => {
        server.close(() => {
          try {
            store.close();
          } catch (e) {
            /* ignore */
          }
          resolve();
        });
      });
      // Hard cap so shutdown never hangs.
      setTimeout(() => resolve(), 5000).unref?.();
    });
  }

  return { cfg, log, server, wss, hub, store, dispatch, auth, portal, terminal, start, stop, address: () => server.address() };
}

// ── HTTP helpers ────────────────────────────────────────────────────────────
// Phase 6.4 pinned routes: browser WSS path and the portal's terminal-open call
// (service-secret guarded exactly like /internal/*).
const TERM_WS_PATH = '/term';
const TERM_OPEN_ROUTE = '/svc-term-open';
// The portal closes a session whose signed open answer it refused (design §6). Same guard.
const TERM_CLOSE_ROUTE = '/svc-term-close';
const TERM_PORTAL_CLOSE_REASONS = ['ack_invalid'];

function sendJson(res, code, obj) {
  const body = JSON.stringify(obj);
  res.writeHead(code, { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body) });
  res.end(body);
}

function readBody(req, cb) {
  const chunks = [];
  let size = 0;
  req.on('data', (c) => {
    size += c.length;
    if (size > 2 * 1024 * 1024) {
      req.destroy();
      return;
    }
    chunks.push(c);
  });
  req.on('end', () => cb(Buffer.concat(chunks).toString('utf8')));
  req.on('error', () => cb(''));
}

// ── Bootstrap when run directly ──────────────────────────────────────────────
if (require.main === module) {
  loadDotEnv();
  const cfg = buildConfig();
  try {
    validateConfig(cfg);
  } catch (e) {
    process.stderr.write(e.message + '\n');
    process.exit(1);
  }
  const app = createServer({ cfg });
  app.start();

  let shuttingDown = false;
  const shutdown = async (sig) => {
    if (shuttingDown) return;
    shuttingDown = true;
    app.log.info('signal received', { sig });
    await app.stop();
    process.exit(0);
  };
  process.on('SIGTERM', () => shutdown('SIGTERM'));
  process.on('SIGINT', () => shutdown('SIGINT'));
  process.on('uncaughtException', (e) => {
    app.log.error('uncaughtException', { err: e.message, stack: e.stack });
  });
  process.on('unhandledRejection', (e) => {
    app.log.error('unhandledRejection', { err: e && e.message });
  });
}

module.exports = { createServer };
