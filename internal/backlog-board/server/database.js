import { emptyPlan, parsePlan } from '../src/model.js';

export async function head(db, owner) {
  const row = await db.prepare('SELECT plan_json FROM backlog_revisions WHERE owner_id = ? ORDER BY sequence DESC LIMIT 1').bind(owner).first();
  return row ? parsePlan(row.plan_json) : emptyPlan();
}
export async function receipt(db, owner, operation) {
  return db.prepare('SELECT operation_id, request_hash, saved_at FROM backlog_revisions WHERE owner_id = ? AND operation_id = ?').bind(owner, operation).first();
}
export async function imported(db, owner, fingerprint) {
  return db.prepare('SELECT operation_id, import_mapping FROM backlog_revisions WHERE owner_id = ? AND import_digest = ?').bind(owner, fingerprint).first();
}
export async function importDigests(db, owner) {
  const rows = await db.prepare('SELECT import_digest FROM backlog_revisions WHERE owner_id = ? AND import_digest IS NOT NULL').bind(owner).all();
  return rows.results.map(row => row.import_digest);
}
export async function insertRevision(db, owner, request, hash, plan) {
  // Compare and append in ONE SQL statement. No read-then-unconditional-write.
  const result = await db.prepare(`INSERT INTO backlog_revisions
    (owner_id, sequence, operation_id, request_hash, plan_json, saved_at, import_digest, import_mapping)
    SELECT ?, COALESCE((SELECT MAX(sequence) FROM backlog_revisions WHERE owner_id = ?), 0) + 1, ?, ?, ?, ?, ?, ?
    WHERE COALESCE((SELECT operation_id FROM backlog_revisions WHERE owner_id = ? ORDER BY sequence DESC LIMIT 1), '') = ?
    ON CONFLICT DO NOTHING`).bind(owner, owner, request.operationId, hash, JSON.stringify(plan), plan.updatedAt, request.importDigest || null, request.importDigest ? JSON.stringify(request.importMapping || {}) : null, owner, request.expectedRevision).run();
  return result.meta.changes === 1;
}
