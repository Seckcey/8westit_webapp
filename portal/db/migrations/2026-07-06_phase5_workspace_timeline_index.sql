/*
  Milepost — Phase 5 (Tier B): Technician Workspace Timeline — index only.

  The device Timeline (public/agent_timeline.php) pulls the audit_log KEEP-LIST for ONE agent, newest
  first: WHERE agent_id=? AND action IN(...) ORDER BY created_at DESC. The base schema indexes
  audit_log only on (created_at), so that per-agent scan has no supporting index. This adds a composite
  (agent_id, created_at) index so the Timeline query stays cheap as the audit log grows.

  INDEX-ONLY. No schema/data change. Nothing else in Tier B needs a migration (the Workspace reuses
  existing tables + the already-seeded tool_actions/tool_invocations; jobs/alerts/automation_runs are
  already indexed by agent_id).

  HOW TO RUN: cPanel > phpMyAdmin > select the DB (qygiabte_8westit_webapp) > Import > this file > Go.
  Block comments throughout, so a phpMyAdmin SQL-tab paste is also safe.

  MySQL 8 (HostGator) has NO "CREATE INDEX IF NOT EXISTS" (MariaDB-only), so this is a plain CREATE
  INDEX. If re-run it reports "Duplicate key name 'idx_audit_agent_created'" — that means it already
  applied: skip it. The index name is unique per database.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE INDEX idx_audit_agent_created ON audit_log (agent_id, created_at);
