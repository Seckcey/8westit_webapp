/*
  Milepost — Phase 6 build 6.0a: script-signal alerts — dispatch attribution.

  cron/script_dispatch.php writes ONE row per dispatched job (same transaction as the job insert):
  which schedule + script that job serves. The job-completion hook (api/jobs.php POST and
  api/svc/job_result.php) reads this table to attribute a finished run's output back to its schedule,
  so a script that prints an MP-ALERT: line opens an alert (and via Phase 8.1, a Safeharbor ticket),
  and a later clean run resolves it. No attribution row = not a scheduled-script job = no-op.

  HOW TO RUN: cPanel > phpMyAdmin > select the DB (qygiabte_8westit_webapp) >
  Import tab > upload this file > Go. Block comments are used throughout, so
  this ALSO runs correctly pasted into the SQL tab (lost line breaks cannot
  swallow a following statement).

  ADDITIVE and backward compatible: one brand-new table; existing rows, tables, and code paths are
  untouched. Pre-migration code simply finds no rows (or no table — the dispatcher's attribution
  insert and the completion hook both tolerate that) and no-ops; post-migration the completion hook
  still does nothing until a script prints an MP-ALERT: line.

  NO foreign keys BY DESIGN: the link must never block the dispatch hot path on a lock, and job
  retention/deletion must not cascade into attribution history. Rows are data, not constraints.
*/
CREATE TABLE IF NOT EXISTS script_dispatch_links (
  job_id      INT UNSIGNED NOT NULL,
  schedule_id INT UNSIGNED NOT NULL,
  script_id   INT UNSIGNED NOT NULL,
  agent_id    INT UNSIGNED NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (job_id),
  /* the completion-hook lookup is by job_id (PRIMARY); this index supports per-schedule audits */
  KEY ix_script_dispatch_links_sched (schedule_id, agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
