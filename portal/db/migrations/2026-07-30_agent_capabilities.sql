-- 8 West IT RMM — migration: agent capability advertisement storage (Phase 6 readiness R3)
--
-- HOW TO RUN: import on the live database (mysql qygiabte_8westit_webapp < this file), ONCE.
-- The referencing code (api/heartbeat.php) tolerates EITHER order: deployed before this migration
-- it takes the 42S22 fallback and keeps storing the legacy field set (never 500s the fleet's
-- heartbeats); this migration applied before the deploy is simply unused until the code lands.
--
-- MySQL 8 has NO "ADD COLUMN IF NOT EXISTS", so this is a plain ALTER. Re-running reports
-- "Duplicate column name 'capabilities_json'" — that means it already applied: skip it.
--
-- Everything here is ADDITIVE and backward-compatible: the column is nullable, existing rows are
-- untouched (NULL = never reported a capability set — the honest pre-rollout state), and old code
-- reads none of it. No FK, no index (read pattern is "SELECT a.*" per device + the NOC fleet read,
-- never a lookup BY capability). MySQL-8 + MariaDB compatible.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE agents
  ADD COLUMN capabilities_json TEXT NULL AFTER rustdesk_status_json;
