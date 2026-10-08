import { integer, primaryKey, sqliteTable, text, uniqueIndex } from 'drizzle-orm/sqlite-core';

export const revisions = sqliteTable('backlog_revisions', {
  ownerId: text('owner_id').notNull(),
  sequence: integer('sequence').notNull(),
  operationId: text('operation_id').notNull(),
  requestHash: text('request_hash').notNull(),
  planJson: text('plan_json').notNull(),
  savedAt: text('saved_at').notNull(),
  importDigest: text('import_digest'),
  importMapping: text('import_mapping'),
}, table => [
  primaryKey({ columns: [table.ownerId, table.sequence] }),
  uniqueIndex('backlog_owner_operation').on(table.ownerId, table.operationId),
  uniqueIndex('backlog_owner_import').on(table.ownerId, table.importDigest),
]);
