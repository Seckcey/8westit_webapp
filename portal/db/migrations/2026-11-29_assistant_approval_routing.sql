-- Routing approved by an administrator for the Assistant. One snapshot per human approval.
-- Only the application can capture the signed routes that match the approved fingerprint.
-- db() pins created_at to UTC.
CREATE TABLE IF NOT EXISTS assistant_approval_routing (
  decision_id  BIGINT UNSIGNED NOT NULL,
  tenant_id    INT UNSIGNED NOT NULL,
  routing_json TEXT NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (decision_id),
  KEY idx_assistant_approval_routing_tenant_id (tenant_id),
  CONSTRAINT fk_assistant_approval_routing_decision_id FOREIGN KEY (decision_id)
    REFERENCES automation_approval_decisions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_assistant_approval_routing_tenant_id FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
