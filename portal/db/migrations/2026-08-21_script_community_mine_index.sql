/*
  Milepost — Script Community publisher-history index.

  This migration adds one nonunique secondary index for the bounded Mine keyset query:

      WHERE publisher_tenant_id = ? AND id < ? ORDER BY id DESC LIMIT ?

  It requires the exact Script Community foundation, preserves every publication and withdrawal,
  and creates no script, publication, withdrawal, approval, schedule, automation, job, or execution.
  The exact session timeout bounds metadata-lock acquisition, and the explicit online-DDL clauses
  refuse a table-copy or write-blocking fallback.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET SESSION lock_wait_timeout = 5;

ALTER TABLE script_community_publications
  ADD KEY idx_scriptcommunitypub_publisher_id (publisher_tenant_id, id),
  ALGORITHM=INPLACE,
  LOCK=NONE;
