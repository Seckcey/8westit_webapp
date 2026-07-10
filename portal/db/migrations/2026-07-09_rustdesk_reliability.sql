/*
  Milepost — RustDesk reliability: verified credential provisioning, version/status
  inventory, and a controlled (pinned, hash-verified) update job.
  Additive. Inert until a 1.6.0+ agent reports the new fields / handles the new job.

  HOW TO RUN: cPanel > phpMyAdmin > select the DB (qygiabte_8westit_webapp) > Import > this file > Go.

  Two changes:
    1) agents — rustdesk_version (fleet-queryable installed version) and
       rustdesk_status_json (sanitized provisioning/update/service diagnostics blob,
       reported by the agent on heartbeat; NEVER contains the password).
    2) jobs.job_type — APPEND 'rustdesk_update' at the END (instant metadata change;
       keep the existing values in order). 'rustdesk_refresh' (credential repair)
       has existed in the ENUM since the base schema.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE agents
  ADD COLUMN rustdesk_version     VARCHAR(32) NOT NULL DEFAULT '',
  ADD COLUMN rustdesk_status_json TEXT NULL;

ALTER TABLE jobs
  MODIFY job_type ENUM('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update')
    NOT NULL DEFAULT 'powershell';
