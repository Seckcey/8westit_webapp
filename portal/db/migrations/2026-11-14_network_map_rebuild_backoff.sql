/* Milepost: rebuild backoff for automatic network maps. Additive: two columns on network_maps.

   rebuild_failures   Consecutive failed rebuilds for the client (reset to 0 by the next good one).
   rebuild_failed_at  When the last one failed. A page view does not try again until a backoff of
                      5, 10, 20, 40 and then at most 60 minutes has passed; the cron job keeps trying.

   Sorts after 2026-11-13_network_maps.sql, which creates the table. Plain ALTER (MySQL 8.0 has no
   ADD COLUMN IF NOT EXISTS). Until this is applied the code simply has no backoff.

   AUTHORIZATION: this file in the repo is not authorization to apply it. Apply it with
   deploy.sh --migrate only after the owner approves the migration. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE network_maps
  ADD COLUMN rebuild_failures SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER changed_at,
  ADD COLUMN rebuild_failed_at DATETIME NULL AFTER rebuild_failures;
