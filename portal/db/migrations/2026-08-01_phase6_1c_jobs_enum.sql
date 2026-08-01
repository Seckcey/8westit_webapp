-- 8 West IT RMM — migration: Phase 6.1c jobs.job_type ENUM widen (i3 drill repair)
--
-- Applied ONLY through the protected migration mechanism (tools/deploy/remote_migrate.sh +
-- apply_phase6_1c_jobs_enum_migration.php), which verifies this file's pinned checksums, takes a
-- verified logical backup first, and writes a bounded receipt. Never import by hand.
--
-- Why this exists (root cause, evidenced 2026-08-01): the 6.1c i1 migration
-- (2026-07-31_phase6_1c_isolation.sql) widened tool_actions.job_type — the quick-actions REGISTRY —
-- to admit the two dedicated isolation job types, but the jobs DISPATCH table's own job_type ENUM
-- was never widened. The first drill-2 dispatch therefore died at job mint:
--   PHP Fatal error: Uncaught PDOException: SQLSTATE[01000]: Warning: 1265 Data truncated for
--   column 'job_type' at row 1 in lib/jobs.php:87 (mp_job_insert <- mp_job_dispatch_rt <-
--   tool_invoke <- public/tools_action.php) — HTTP 500, invocation stranded 'approved', no job row.
-- The catalog can know about a job type the dispatch table cannot store; this migration closes
-- that gap so registry and dispatch admit exactly the same isolation job types.
--
-- What it does: widens jobs.job_type — the EXISTING fourteen production job kinds, preserved
-- verbatim and in order, plus 'host_isolate' and 'host_isolate_lift' appended — nothing else.
-- An ENUM widen rewrites no job rows; every historical job is preserved. The widen is naturally
-- idempotent (re-applying the same MODIFY COLUMN is a no-op), and the applier verifies the live
-- post-state matches the expected ENUM EXACTLY before reporting success.
--
-- Deploy order is safe EITHER way: portal code already shipped (fa60b27/9d3c4be) mints isolation
-- jobs only through the governed quick-action path, which failed CLOSED (no partial job, no rule
-- written on any agent) while this ENUM was narrow. Old code never produces the new job types.
--
-- The runtime guard's "no autonomous trigger" promise is unaffected: this file contains one ALTER
-- and nothing else — no trigger, no event, no seed row.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE jobs
  MODIFY COLUMN job_type enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift') NOT NULL DEFAULT 'powershell';
