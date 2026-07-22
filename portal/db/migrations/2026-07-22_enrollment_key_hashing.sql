-- ============================================================================
-- Milepost — enrollment key hashing at rest (2026-07-22)
-- ============================================================================
-- WHAT. Converts every stored enrollment key into the SHA-256 of itself. From this
--       point on enrollment_keys.key_value holds LOWER(SHA2(raw_key, 256)) — never
--       the raw key. (The column keeps its name: the 64-hex shape is unchanged, and
--       repo guards pin the schema.sql column set. Treat key_value as "key_hash"
--       from here on — every code path that reads it hashes the presented key first.)
--
-- WHY.  A database read (backup leak, SQLi elsewhere, console compromise) previously
--       yielded every raw enrollment key — enough to mint agent tokens and re-home
--       devices. Raw keys are now show-once (deploy.php displays the link only at
--       creation); agents and ?k= download links keep presenting the RAW key, which
--       the portal hashes before lookup, so existing links and pending installs keep
--       working unchanged.
--
-- ⚠ RUN EXACTLY ONCE. A second run would hash the hashes and invalidate every key.
--   Snapshot the table first (mysqldump <db> enrollment_keys) so a mistake is
--   recoverable. Deploy the matching code in the SAME window as this migration:
--   pre-change code looks keys up raw (would stop finding hashed rows), post-change
--   code looks them up hashed (would stop finding raw rows).
--
-- Re-run recovery (only if you are CERTAIN it already ran): restore the snapshot, or
-- re-create affected deployments from deploy.php.
-- ============================================================================
SET NAMES utf8mb4;
SET time_zone = '+00:00';

UPDATE enrollment_keys
   SET key_value = LOWER(SHA2(key_value, 256))
 WHERE key_value <> '';
