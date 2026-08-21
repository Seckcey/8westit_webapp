/*
  Milepost — Script Library provenance foundation.

  MySQL 8.0.46. This migration adds inert origin metadata to tenant-owned script copies.
  It does not publish, import, activate, or backfill any script. Existing rows retain NULL
  provenance, including product-shipped rows whose tenant_id is NULL.

  A provenance tuple is either wholly absent or wholly present. Present tuples are restricted
  to tenant-owned rows, a stable lowercase catalog key, a lowercase SHA-256 revision, and the
  UTC import timestamp supplied by the copy-on-import workflow.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE scripts
  ADD COLUMN catalog_key         VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER review_required,
  ADD COLUMN catalog_revision    CHAR(64)    CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER catalog_key,
  ADD COLUMN catalog_imported_at DATETIME                                             NULL DEFAULT NULL AFTER catalog_revision,
  ADD UNIQUE KEY uq_scripts_tenant_catalog_key (tenant_id, catalog_key),
  ADD CONSTRAINT ck_scripts_catalog_provenance CHECK (
    CASE
      WHEN catalog_key IS NULL
       AND catalog_revision IS NULL
       AND catalog_imported_at IS NULL
        THEN 1
      WHEN tenant_id IS NOT NULL
       AND catalog_key IS NOT NULL
       AND catalog_revision IS NOT NULL
       AND catalog_imported_at IS NOT NULL
       AND CHAR_LENGTH(catalog_key) BETWEEN 3 AND 64
       AND catalog_key NOT REGEXP '[^a-z0-9_]'
       AND CHAR_LENGTH(catalog_revision) = 64
       AND catalog_revision NOT REGEXP '[^0-9a-f]'
        THEN 1
      ELSE 0
    END = 1
  );
