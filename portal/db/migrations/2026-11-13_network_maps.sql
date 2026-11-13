/* Milepost: automatic client network maps (map PR 2). Additive: three new tables, nothing else changes.

   network_maps       One saved map per client. Written only by the map builder (cron/network_map_build.php,
                      or a page view when the saved map is missing or old). map_version goes up only when
                      the map's content changes.
   network_map_nodes  Every device identity the builder has seen for a client, with first and last seen
                      times, so a device that disappears can be shown as "not seen since <date>" and a new
                      one as "new since last look". Written only by the builder.
   network_map_edits  Administrators' adjustments: node positions, labels, types, hidden nodes, decisions on
                      inferred links, manual links, the layout lock and "reviewed". The builder never writes
                      this table, so a rebuild can never wipe an edit.

   Every table carries tenant_id and is registered in tenant_scoped_tables(). MySQL 8.0: no ADD COLUMN IF
   NOT EXISTS, foreign-key names unique per database, no reserved words.

   AUTHORIZATION: this file in the repo is not authorization to apply it. Apply it with
   deploy.sh --migrate only after the owner approves the migration. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_maps (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id        INT UNSIGNED NOT NULL,
  client_id        INT UNSIGNED NOT NULL,
  map_version      INT UNSIGNED NOT NULL DEFAULT 1,
  model_version    SMALLINT UNSIGNED NOT NULL,
  content_sha256   CHAR(64) NOT NULL,
  map_json         JSON NOT NULL,
  node_count       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  link_count       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at       DATETIME NOT NULL,
  built_at         DATETIME NOT NULL,
  changed_at       DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_network_maps_client (tenant_id, client_id),
  KEY idx_network_maps_built (tenant_id, built_at),
  KEY fk_network_maps_client_id (client_id),
  CONSTRAINT fk_network_maps_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_network_maps_client_id FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_map_nodes (
  tenant_id        INT UNSIGNED NOT NULL,
  client_id        INT UNSIGNED NOT NULL,
  node_key         VARCHAR(96) NOT NULL,
  alias_of         VARCHAR(96) NULL,
  first_seen_at    DATETIME NOT NULL,
  last_seen_at     DATETIME NOT NULL,
  last_name        VARCHAR(96) NOT NULL DEFAULT '',
  last_type        VARCHAR(24) NOT NULL DEFAULT 'unknown',
  PRIMARY KEY (tenant_id, client_id, node_key),
  KEY idx_network_map_nodes_seen (tenant_id, client_id, last_seen_at),
  KEY fk_network_map_nodes_client_id (client_id),
  CONSTRAINT fk_network_map_nodes_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_network_map_nodes_client_id FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_map_edits (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id        INT UNSIGNED NOT NULL,
  client_id        INT UNSIGNED NOT NULL,
  edit_kind        ENUM('node_position','node_label','node_type','node_hidden','link_decision',
                        'manual_link','layout_lock','reviewed') NOT NULL,
  subject_key      VARCHAR(200) NOT NULL DEFAULT '',
  value_json       JSON NOT NULL,
  revision         INT UNSIGNED NOT NULL DEFAULT 1,
  created_by       INT UNSIGNED NULL,
  updated_by       INT UNSIGNED NULL,
  created_at       DATETIME NOT NULL,
  updated_at       DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_network_map_edits_subject (tenant_id, client_id, edit_kind, subject_key),
  KEY fk_network_map_edits_client_id (client_id),
  KEY fk_network_map_edits_created_by (created_by),
  KEY fk_network_map_edits_updated_by (updated_by),
  CONSTRAINT fk_network_map_edits_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_network_map_edits_client_id FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_network_map_edits_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_network_map_edits_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
