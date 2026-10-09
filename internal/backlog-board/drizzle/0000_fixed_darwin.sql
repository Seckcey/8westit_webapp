CREATE TABLE `backlog_revisions` (
	`owner_id` text NOT NULL,
	`sequence` integer NOT NULL,
	`operation_id` text NOT NULL,
	`request_hash` text NOT NULL,
	`plan_json` text NOT NULL,
	`saved_at` text NOT NULL,
	`import_digest` text,
	`import_mapping` text,
	PRIMARY KEY(`owner_id`, `sequence`)
);
--> statement-breakpoint
CREATE UNIQUE INDEX `backlog_owner_operation` ON `backlog_revisions` (`owner_id`,`operation_id`);--> statement-breakpoint
CREATE UNIQUE INDEX `backlog_owner_import` ON `backlog_revisions` (`owner_id`,`import_digest`);