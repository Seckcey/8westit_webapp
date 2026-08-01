-- 8 West IT RMM — migration: Phase 6.1c governed host isolation (portal chain, i1)
--
-- Applied ONLY through the protected migration mechanism (tools/deploy/remote_migrate.sh +
-- apply_phase6_1c_migration.php), which verifies this file's pinned checksums, takes a verified
-- logical backup first, and writes a bounded receipt. Never import by hand.
--
-- Deploy order is tolerated EITHER way: the referencing code (api/heartbeat.php) takes the 42S22
-- fallback and keeps storing the legacy field set (never 500s the fleet's heartbeats) when deployed
-- before this migration; this migration applied before the code deploy is simply unused until the
-- code lands.
--
-- Revision 2 (2026-07-31, repair after protected run 30668426490). The first revision assumed a
-- tool_actions shape this database does not have: the Phase 5 quick-actions seed migration
-- (2026-07-05_phase5_quickactions_seed.sql) was never applied to the EC2 production database, so
-- live tool_actions has NO description column and its job_type ENUM admits only
-- ('powershell','cmd','restart','message'). The failed run applied the agents ALTER exactly, then
-- refused at the seed — the verified backup milepost-dbbackup-20260731T215926Z-31151ce5….sql
-- (sha256 5a41e5d6…) is preserved. This revision matches the LIVE schema:
--   (1) agents.isolated — the MEASURED isolation state (founder-ruled D5 "Option B"): written only
--       by capable agents on the heartbeat, read by the ISOLATED badge. Never derived from job
--       history. NOT NULL DEFAULT 0: pre-rollout rows read "not isolated", which is true — no
--       shipped agent can isolate yet.
--   (2) tool_actions.job_type widened to admit the two DEDICATED job types (compiled C# in the i2
--       agent — these are not shell templates).
--   (3) the two governed quick-action registry rows, seeded DISABLED (is_enabled=0) — the design's
--       DEFAULT-off promise enforced at birth, not by someone remembering a toggle. Enabling stays
--       the founder's explicit admin toggle (tools_action.php, audited tool_action_toggle).
--       No description column: it does not exist on this database (the portal renders it as
--       optional — agent.php guards `if (a.description)`).
--
-- The protected applier is partial-state aware: when agents.isolated already exists with the exact
-- pinned shape (the state the failed run left behind) it SKIPS statement (1) and applies only the
-- remainder; a column present in any OTHER shape is refused as drift for manual review. The ENUM
-- widen and the seed are naturally idempotent. The seed's ON DUPLICATE KEY UPDATE deliberately
-- OMITS is_enabled, so re-applying can never flip a founder's enable/disable decision.
--
-- payload_tmpl is EMPTY on purpose: the operator's reason lives in tool_invocations.params_json
-- (the governance ledger); the job payload carries NO firewall instructions and NO free text, so
-- there is nothing to inject and nothing to mis-render.
--
-- No FK, no index on isolated: reads are "SELECT a.*" per device / fleet scans, never a lookup BY
-- isolated.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE agents
  ADD COLUMN isolated TINYINT(1) NOT NULL DEFAULT 0 AFTER capabilities_json;

ALTER TABLE tool_actions
  MODIFY COLUMN job_type enum('powershell','cmd','restart','message','host_isolate','host_isolate_lift') NOT NULL DEFAULT 'powershell';

INSERT INTO tool_actions (id, display_name, job_type, payload_tmpl, params_schema, tier, max_blast_radius, requires_approval, is_enabled) VALUES
 ('host_isolate', 'Isolate host',
    'host_isolate', '',
    '{"type":"object","additionalProperties":false,"properties":{"reason":{"type":"string","label":"Reason (optional)","maxLength":200}},"required":[]}',
    'destructive', 1, 1, 0),
 ('host_isolate_lift', 'Lift isolation',
    'host_isolate_lift', '',
    '{"type":"object","additionalProperties":false,"properties":{"reason":{"type":"string","label":"Reason (optional)","maxLength":200}},"required":[]}',
    'destructive', 1, 1, 0)
ON DUPLICATE KEY UPDATE
  display_name     = VALUES(display_name),
  job_type         = VALUES(job_type),
  payload_tmpl     = VALUES(payload_tmpl),
  params_schema    = VALUES(params_schema),
  tier             = VALUES(tier),
  max_blast_radius = VALUES(max_blast_radius),
  requires_approval= VALUES(requires_approval);
