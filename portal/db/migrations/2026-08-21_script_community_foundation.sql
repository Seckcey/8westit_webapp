/*
  Milepost — Script Community Library, dark schema foundation.

  This migration creates immutable-by-contract publication snapshots and terminal,
  insert-only-by-contract withdrawals. It does not publish, withdraw, import, approve,
  activate, or backfill anything. The two new tables are deliberately global control-plane
  records; an executable script remains a tenant-owned row in `scripts`, and execution code
  must never fetch a body from either community table.

  `source_script_id`, `source_script_version`, `published_by`, and `withdrawn_by` are historical
  scalar evidence, not live references. In particular, there is no source-script foreign key:
  changing or deleting the publisher's private source must not change or delete a publication.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS script_community_publications (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  catalog_key           VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  catalog_revision      CHAR(64)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  publisher_tenant_id   INT UNSIGNED NOT NULL,
  source_script_id      INT UNSIGNED NOT NULL,
  source_script_version INT UNSIGNED NOT NULL,
  name                  VARCHAR(160) NOT NULL,
  description           VARCHAR(500) NOT NULL DEFAULT '',
  language              ENUM('powershell','cmd') NOT NULL,
  platform              VARCHAR(40) NOT NULL,
  risk_level            ENUM('low','medium','high') NOT NULL,
  review_required       TINYINT(1) NOT NULL,
  body                  MEDIUMTEXT NOT NULL,
  published_by          INT UNSIGNED NOT NULL,
  published_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_scriptcommunitypub_source_version
    (publisher_tenant_id, source_script_id, source_script_version),
  UNIQUE KEY uq_scriptcommunitypub_key_revision
    (catalog_key, catalog_revision),
  UNIQUE KEY uq_scriptcommunitypub_identity
    (id, catalog_key, catalog_revision, publisher_tenant_id),
  CONSTRAINT ck_scriptcommunitypub_catalog_key CHECK (
    CHAR_LENGTH(catalog_key) = 42
    AND LEFT(catalog_key, 10) = 'community_'
    AND SUBSTRING(catalog_key, 11) NOT REGEXP '[^0-9a-f]'
  ),
  CONSTRAINT ck_scriptcommunitypub_catalog_revision CHECK (
    CHAR_LENGTH(catalog_revision) = 64
    AND catalog_revision NOT REGEXP '[^0-9a-f]'
  ),
  CONSTRAINT ck_scriptcommunitypub_source CHECK (
    publisher_tenant_id > 0
    AND source_script_id > 0
    AND source_script_version > 0
    AND published_by > 0
  ),
  CONSTRAINT ck_scriptcommunitypub_snapshot CHECK (
    CHAR_LENGTH(name) BETWEEN 1 AND 160
    AND CHAR_LENGTH(platform) BETWEEN 1 AND 40
    AND platform = language
    AND OCTET_LENGTH(body) BETWEEN 1 AND 262144
    AND (
      (risk_level = 'low' AND review_required = 0)
      OR (risk_level IN ('medium','high') AND review_required = 1)
    )
  ),
  CONSTRAINT fk_scriptcommunitypub_publisher FOREIGN KEY (publisher_tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS script_community_withdrawals (
  publication_id      BIGINT UNSIGNED NOT NULL,
  catalog_key         VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  catalog_revision    CHAR(64)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  publisher_tenant_id INT UNSIGNED NOT NULL,
  reason              VARCHAR(500) NOT NULL,
  withdrawn_by        INT UNSIGNED NOT NULL,
  withdrawn_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (publication_id),
  KEY idx_scriptcommunitywithdrawal_publication
    (publication_id, catalog_key, catalog_revision, publisher_tenant_id),
  CONSTRAINT ck_scriptcommunitywithdrawal_evidence CHECK (
    CHAR_LENGTH(TRIM(reason)) BETWEEN 1 AND 500
    AND withdrawn_by > 0
  ),
  CONSTRAINT fk_scriptcommunitywithdrawal_publication FOREIGN KEY
    (publication_id, catalog_key, catalog_revision, publisher_tenant_id)
    REFERENCES script_community_publications
      (id, catalog_key, catalog_revision, publisher_tenant_id)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE scripts
  ADD COLUMN community_publication_id       BIGINT UNSIGNED NULL DEFAULT NULL AFTER catalog_imported_at,
  ADD COLUMN community_publisher_tenant_id  INT UNSIGNED    NULL DEFAULT NULL AFTER community_publication_id,
  ADD KEY idx_scripts_community_publication
    (community_publication_id, catalog_key, catalog_revision, community_publisher_tenant_id),
  ADD KEY idx_scripts_community_publisher_tenant (community_publisher_tenant_id),
  DROP CHECK ck_scripts_catalog_provenance,
  ADD CONSTRAINT ck_scripts_catalog_provenance CHECK (
    CASE
      /* Legacy/private or product-shipped row: no provenance of either kind. */
      WHEN catalog_key IS NULL
       AND catalog_revision IS NULL
       AND catalog_imported_at IS NULL
       AND community_publication_id IS NULL
       AND community_publisher_tenant_id IS NULL
        THEN 1

      /* Built-in catalog copy: complete legacy tuple, never the reserved community namespace. */
      WHEN tenant_id IS NOT NULL
       AND catalog_key IS NOT NULL
       AND catalog_revision IS NOT NULL
       AND catalog_imported_at IS NOT NULL
       AND community_publication_id IS NULL
       AND community_publisher_tenant_id IS NULL
       AND CHAR_LENGTH(catalog_key) BETWEEN 3 AND 64
       AND catalog_key NOT REGEXP '[^a-z0-9_]'
       AND LEFT(catalog_key, 10) <> 'community_'
       AND CHAR_LENGTH(catalog_revision) = 64
       AND catalog_revision NOT REGEXP '[^0-9a-f]'
        THEN 1

      /* Community copy: complete exact publication tuple on a tenant-owned script. */
      WHEN tenant_id IS NOT NULL
       AND catalog_key IS NOT NULL
       AND catalog_revision IS NOT NULL
       AND catalog_imported_at IS NOT NULL
       AND community_publication_id IS NOT NULL
       AND community_publication_id > 0
       AND community_publisher_tenant_id IS NOT NULL
       AND community_publisher_tenant_id > 0
       AND tenant_id <> community_publisher_tenant_id
       AND CHAR_LENGTH(catalog_key) = 42
       AND LEFT(catalog_key, 10) = 'community_'
       AND SUBSTRING(catalog_key, 11) NOT REGEXP '[^0-9a-f]'
       AND CHAR_LENGTH(catalog_revision) = 64
       AND catalog_revision NOT REGEXP '[^0-9a-f]'
        THEN 1
      ELSE 0
    END = 1
  ),
  ADD CONSTRAINT fk_scripts_community_publication FOREIGN KEY
    (community_publication_id, catalog_key, catalog_revision, community_publisher_tenant_id)
    REFERENCES script_community_publications
      (id, catalog_key, catalog_revision, publisher_tenant_id)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT fk_scripts_community_publisher_tenant FOREIGN KEY (community_publisher_tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE RESTRICT;
