-- 8 West IT RMM — migration: Phase 6.1c governed host isolation (portal chain, i1)
--
-- HOW TO RUN: import on the live database (mysql qygiabte_8westit_webapp < this file), ONCE.
-- The referencing code (api/heartbeat.php) tolerates EITHER order: deployed before this migration
-- it takes the 42S22 fallback and keeps storing the legacy field set (never 500s the fleet's
-- heartbeats); this migration applied before the deploy is simply unused until the code lands.
--
-- Two things here, both additive:
--   (1) agents.isolated — the MEASURED isolation state (founder-ruled D5 "Option B"): written only
--       by capable agents on the heartbeat, read by the ISOLATED badge. Never derived from job
--       history. NOT NULL DEFAULT 0: pre-rollout rows read "not isolated", which is true — no
--       shipped agent can isolate yet.
--   (2) the two governed quick-action registry rows, seeded DISABLED (is_enabled=0) — the design's
--       DEFAULT-off promise enforced at birth, not by someone remembering a toggle. Enabling stays
--       the founder's explicit admin toggle (tools_action.php, audited tool_action_toggle).
--
-- MySQL 8 has NO "ADD COLUMN IF NOT EXISTS", so the ALTER is plain. Re-running reports
-- "Duplicate column name 'isolated'" — that means it already applied: skip it. The seed uses
-- INSERT ... ON DUPLICATE KEY UPDATE and deliberately OMITS is_enabled from the UPDATE clause, so
-- re-applying the seed can never flip a founder's enable/disable decision.
--
-- payload_tmpl is EMPTY on purpose: these are dedicated agent job types (compiled C# in the i2
-- agent), not shell templates. The operator's reason lives in tool_invocations.params_json (the
-- governance ledger); the job payload carries NO firewall instructions and NO free text, so there
-- is nothing to inject and nothing to mis-render.
--
-- No FK, no index: reads are "SELECT a.*" per device / fleet scans, never a lookup BY isolated.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE agents
  ADD COLUMN isolated TINYINT(1) NOT NULL DEFAULT 0 AFTER capabilities_json;

INSERT INTO tool_actions (id, display_name, description, job_type, payload_tmpl, params_schema, tier, max_blast_radius, requires_approval, is_enabled) VALUES
 ('host_isolate', 'Isolate host',
    'Quarantine this device: block ALL network traffic except 8 West management (portal, real-time, RustDesk + DNS). Reversible with Lift isolation.',
    'host_isolate', '',
    '{"type":"object","additionalProperties":false,"properties":{"reason":{"type":"string","label":"Reason (optional)","maxLength":200}},"required":[]}',
    'destructive', 1, 1, 0),
 ('host_isolate_lift', 'Lift isolation',
    'Remove the quarantine and restore this device''s prior network access exactly (the agent deletes only its own Milepost Isolation rule group).',
    'host_isolate_lift', '',
    '{"type":"object","additionalProperties":false,"properties":{"reason":{"type":"string","label":"Reason (optional)","maxLength":200}},"required":[]}',
    'destructive', 1, 1, 0)
ON DUPLICATE KEY UPDATE
  display_name     = VALUES(display_name),
  description      = VALUES(description),
  job_type         = VALUES(job_type),
  payload_tmpl     = VALUES(payload_tmpl),
  params_schema    = VALUES(params_schema),
  tier             = VALUES(tier),
  max_blast_radius = VALUES(max_blast_radius),
  requires_approval= VALUES(requires_approval);
