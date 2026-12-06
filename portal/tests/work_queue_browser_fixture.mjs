import { copyFile } from 'node:fs/promises';
import path from 'node:path';

export async function copyWorkQueuePage(portal, root) {
  for (const file of [
    'public/work_queue.php', 'lib/work_queue.php', 'lib/activity_events.php', 'lib/operator_language.php',
    'lib/alert_ignore.php', 'lib/freshness.php', 'lib/suite_preferences.php',
    'lib/westy_desk_findings.php', 'lib/westy_intake_notice.php', 'lib/westy_stop.php',
  ]) {
    await copyFile(path.join(portal, file), path.join(root, file));
  }
}
