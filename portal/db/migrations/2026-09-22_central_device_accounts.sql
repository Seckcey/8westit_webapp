-- Reviewed administrative bindings only. Never populated by the read route.
-- Every remapping MUST advance binding_version in both Central and Milepost.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE IF NOT EXISTS central_device_accounts (
    account_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tenant_id BIGINT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    owner_sub VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    id_tenant_id VARCHAR(19) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    binding_version INT UNSIGNED NOT NULL DEFAULT 1,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (account_ref),
    UNIQUE KEY uq_central_owner (owner_sub, id_tenant_id),
    UNIQUE KEY uq_central_customer (tenant_id, customer_id),
    KEY idx_central_client (tenant_id, client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
