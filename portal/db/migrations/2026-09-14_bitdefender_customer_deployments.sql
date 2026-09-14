/* Additive customer identity and package facts for existing dedicated installation jobs.
   No private installer links, provider IDs, credentials, or feature activation.
   Production application requires separate protected migration approval. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS bitdefender_customer_deployments (
 deployment_id BIGINT UNSIGNED NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 job_id INT UNSIGNED NOT NULL,
 tenant_slug VARCHAR(64) NOT NULL,
 customer_id CHAR(36) NOT NULL,
 company_ref VARCHAR(36) NOT NULL,
 mapping_revision BIGINT UNSIGNED NOT NULL,
 package_facts JSON NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (tenant_id, deployment_id),
 UNIQUE KEY uq_bd_customer_deployment_job (tenant_id, job_id),
 CONSTRAINT fk_bd_customer_deployment_receipt FOREIGN KEY (deployment_id) REFERENCES bitdefender_deployments(id) ON DELETE RESTRICT,
 CONSTRAINT fk_bd_customer_deployment_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
 CONSTRAINT fk_bd_customer_deployment_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
 CONSTRAINT fk_bd_customer_deployment_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT,
 CONSTRAINT ck_bd_customer_deployment_revision CHECK (mapping_revision = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
