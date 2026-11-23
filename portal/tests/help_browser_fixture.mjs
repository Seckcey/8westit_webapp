import { cp } from 'node:fs/promises';
import path from 'node:path';

export async function copyPageHelp(portal, root) {
  for (const entry of ['lib/help_page.php', 'lib/help_catalog.php', 'resources/help']) {
    await cp(path.join(portal, entry), path.join(root, entry), { recursive: true });
  }
}
