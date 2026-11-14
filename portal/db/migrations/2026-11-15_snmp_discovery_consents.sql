/* Milepost network scanning consent (2026-11-15).

   One row per recorded client consent to scan a discovery profile's exact address ranges. A scan
   beside live health monitoring may run only while its profile has an unrevoked consent whose
   ranges hash equals the profile's current ranges AND whose approving user is still an active
   admin of the same tenant. Editing ranges therefore needs a new consent, and a removed, disabled
   or demoted admin lapses every consent they gave. Rows are never deleted: revocation keeps who,
   when and what.

   The approving and revoking user ids become NULL if that user row is ever deleted, which lapses the
   consent; the username snapshot keeps the record of who granted it. No credential, community,
   packet or secret is stored here.

   Additive. MySQL 8 compatible. Constraint identifiers are globally unique. Block comments only.
   Sorts after its parent network_scan_profiles (2026-08-13_phase7_3_snmp_foundation.sql).

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   deploy.sh --migrate and Frankie's yes. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_scan_consents (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  client_id            INT UNSIGNED NOT NULL,
  profile_id           INT UNSIGNED NOT NULL,
  ranges_json          JSON NOT NULL,
  ranges_sha256        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  approved_by_user_id  INT UNSIGNED NULL,
  approved_by_username VARCHAR(64) NOT NULL,
  confirm_text         VARCHAR(128) NOT NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at           DATETIME NULL,
  revoked_by_user_id   INT UNSIGNED NULL,
  revoked_by_username  VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netscanconsent_tenant_id (tenant_id, id),
  KEY idx_netscanconsent_profile (tenant_id, client_id, profile_id, revoked_at),
  KEY idx_netscanconsent_approver (approved_by_user_id),
  KEY idx_netscanconsent_revoker (revoked_by_user_id),
  /* MySQL forbids CHECK on columns with a referential action, so the user-id columns are unchecked. */
  CONSTRAINT ck_netscanconsent_hash CHECK (CHAR_LENGTH(ranges_sha256) = 64),
  CONSTRAINT ck_netscanconsent_revoked CHECK (
    (revoked_at IS NULL AND revoked_by_username IS NULL)
    OR (revoked_at IS NOT NULL AND revoked_at >= created_at AND revoked_by_username IS NOT NULL)
  ),
  CONSTRAINT fk_network_scan_consents_tenant_id FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_network_scan_consents_profile_id FOREIGN KEY (tenant_id, client_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_network_scan_consents_approved_by_user_id FOREIGN KEY (approved_by_user_id)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_network_scan_consents_revoked_by_user_id FOREIGN KEY (revoked_by_user_id)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
