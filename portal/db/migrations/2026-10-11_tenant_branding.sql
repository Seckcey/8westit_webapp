/* Additive tenant branding. Apply only through the pinned protected migration catalog.
   Requires the released T-6 tenant_settings table; preserves alert settings and rows.
   One ALTER avoids an ambiguous partially applied multi-statement column change. */
SET NAMES utf8mb4;
ALTER TABLE tenant_settings
  ADD COLUMN brand_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN brand_logo MEDIUMBLOB NULL,
  ADD COLUMN brand_logo_mime VARCHAR(32) NULL,
  ADD COLUMN brand_logo_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN brand_logo_width INT UNSIGNED NULL,
  ADD COLUMN brand_logo_height INT UNSIGNED NULL;
