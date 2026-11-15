'use strict';

/**
 * Agent WS authentication (spec §2.3).
 *
 * The backend cannot verify the bearer token itself (no DB), so on `hello` it
 * asks the portal via POST /api/svc/verify_agent.php. Results are cached IN
 * MEMORY for VERIFY_CACHE_TTL_SECS, keyed on sha256(token) — never the raw
 * token. The raw token is used transiently for the portal call and never
 * logged or persisted.
 *
 * Hello v2 (docs/TERMINAL_USER_SHELL_DESIGN.md §6.1): a current agent sends
 * { agent_uid, rt_cred } instead of its token, where rt_cred is an HMAC derived
 * from the token. This backend never receives the token at all; it forwards the
 * pair to the portal, which recomputes rt_cred from the stored token hash.
 */

const crypto = require('crypto');

function sha256Hex(s) {
  return crypto.createHash('sha256').update(s, 'utf8').digest('hex');
}

/** The identity fields the portal's verify_agent answer carries (both hello versions). */
function identityFrom(resp) {
  return {
    agent_id: resp.agent_id,
    client_id: resp.client_id,
    site_id: resp.site_id,
    site: resp.site,
    hostname: resp.hostname,
    display_name: resp.display_name,
    is_archived: resp.is_archived === true,
    policy_etag: resp.policy_etag || null,
    // T-5: the device's tenant, asserted by the portal. null on pre-T-5 portal responses.
    tenant_id: Number.isInteger(resp.tenant_id) && resp.tenant_id > 0 ? resp.tenant_id : null,
  };
}

class AgentAuthenticator {
  /**
   * @param {object} portalClient  PortalClient instance
   * @param {object} cfg
   * @param {object} logger
   * @param {object} [deps] { now } injectable clock for tests (ms)
   */
  constructor(portalClient, cfg, logger, deps = {}) {
    this.portal = portalClient;
    this.cfg = cfg;
    this.log = logger;
    this.ttlMs = cfg.VERIFY_CACHE_TTL_SECS * 1000;
    // Hello v2 results are kept for less time (default 60 s), and never longer than the general TTL:
    // after a token rotation the old credential must stop being accepted from the cache quickly.
    const v2Secs = Number.isFinite(cfg.VERIFY_CACHE_TTL_V2_SECS) && cfg.VERIFY_CACHE_TTL_V2_SECS >= 0
      ? cfg.VERIFY_CACHE_TTL_V2_SECS : 60;
    this.ttlV2Ms = Math.min(this.ttlMs, v2Secs * 1000);
    // A bound on the cache, so a flood of different credentials cannot grow it without limit.
    this.maxEntries = Number.isInteger(cfg.VERIFY_CACHE_MAX_ENTRIES) && cfg.VERIFY_CACHE_MAX_ENTRIES > 0
      ? cfg.VERIFY_CACHE_MAX_ENTRIES : 10000;
    this.now = deps.now || (() => Date.now());
    this.cache = new Map(); // tokenHash -> { result, expiresAt }
  }

  _cacheGet(hash) {
    const ent = this.cache.get(hash);
    if (!ent) return undefined;
    if (ent.expiresAt <= this.now()) {
      this.cache.delete(hash);
      return undefined;
    }
    return ent.result;
  }

  _cacheSet(hash, result, ttlMs = this.ttlMs) {
    if (ttlMs <= 0) return;   // nothing would ever be served from it
    this.cache.delete(hash);  // re-inserting moves it to the newest position
    if (this.cache.size >= this.maxEntries) {
      const now = this.now();
      for (const [key, ent] of this.cache) if (ent.expiresAt <= now) this.cache.delete(key);
      // Still full of live results: drop the oldest ones (a Map keeps insertion order).
      while (this.cache.size >= this.maxEntries) this.cache.delete(this.cache.keys().next().value);
    }
    this.cache.set(hash, { result, expiresAt: this.now() + ttlMs });
  }

  /**
   * Verify a raw bearer token via the portal (cached).
   *
   * @param {string} rawToken
   * @returns {Promise<{ok:true, identity:object}|{ok:false, reason:string}>}
   *   identity = { agent_id, client_id, site_id, site, hostname, display_name,
   *                policy_etag }
   */
  async verify(rawToken) {
    if (typeof rawToken !== 'string' || rawToken.length === 0) {
      return { ok: false, reason: 'missing token' };
    }
    const hash = sha256Hex(rawToken);

    const cached = this._cacheGet(hash);
    if (cached !== undefined) {
      return cached;
    }

    let resp;
    try {
      // verify_agent is a read; prioritize so reconnect storms aren't dropped
      // by the write rate bucket, but it is still a portal round-trip.
      resp = await this.portal.post('verify_agent', { token: rawToken }, { priority: true });
    } catch (e) {
      // Portal unreachable: DO NOT cache; surface as a transient failure so the
      // backend can close 1011 (agent keeps polling and retries WS later).
      this.log.warn('verify_agent portal call failed', { code: e.code, status: e.status });
      return { ok: false, reason: 'portal_unreachable', transient: true };
    }

    if (resp && resp.ok === true) {
      const result = { ok: true, identity: identityFrom(resp) };
      this._cacheSet(hash, result);
      return result;
    }

    // Known bad token: cache the negative result so a flood of the same revoked
    // token doesn't hammer the portal. (Cleared naturally on TTL expiry.)
    const result = { ok: false, reason: 'unknown_token' };
    this._cacheSet(hash, result);
    return result;
  }

  /**
   * Verify a hello v2 credential via the portal (cached). Shape-checked here; the portal is the
   * verifier. Same result shape as verify().
   */
  async verifyV2(agentUid, rtCred) {
    if (typeof agentUid !== 'string' || !/^[A-Za-z0-9-]{1,64}$/.test(agentUid)
        || typeof rtCred !== 'string' || !/^[a-f0-9]{64}$/.test(rtCred)) {
      return { ok: false, reason: 'missing token' };
    }
    const hash = sha256Hex('hello-v2|' + agentUid + '|' + rtCred);
    const cached = this._cacheGet(hash);
    if (cached !== undefined) return cached;
    let resp;
    try {
      resp = await this.portal.post('verify_agent', { agent_uid: agentUid, rt_cred: rtCred }, { priority: true });
    } catch (e) {
      this.log.warn('verify_agent portal call failed', { code: e.code, status: e.status });
      return { ok: false, reason: 'portal_unreachable', transient: true };
    }
    if (resp && resp.ok === true) {
      const result = { ok: true, identity: identityFrom(resp) };
      this._cacheSet(hash, result, this.ttlV2Ms);
      return result;
    }
    const result = { ok: false, reason: 'unknown_token' };
    this._cacheSet(hash, result, this.ttlV2Ms);
    return result;
  }

  /** Invalidate a cached entry (e.g. after a 4401 observed elsewhere). */
  invalidate(rawToken) {
    this.cache.delete(sha256Hex(rawToken));
  }

  /** Expose hashing so callers never key on raw tokens. */
  static hash(rawToken) {
    return sha256Hex(rawToken);
  }
}

module.exports = { AgentAuthenticator, sha256Hex };
