# UniFi account sites and provider dashboards — production release

On September 25, 2026 UTC, Milepost deployed source `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`
to `milepost-ec2` (`ip-172-31-31-195`). [PR #551](https://github.com/Seckcey/8westit_webapp/pull/551)
polishes the existing client UniFi and Bitdefender pages and adds tenant-owned UniFi Site Manager
site discovery with explicit client mappings. [PR #552](https://github.com/Seckcey/8westit_webapp/pull/552)
made its pinned migration selectable in the protected workflow;
[PR #553](https://github.com/Seckcey/8westit_webapp/pull/553) admitted only that migration's
exact SQL filename in the archive gate. Neither follow-up changed the SQL or application behavior.

## Release and recovery evidence

- [Exact-main CI 36120264116](https://github.com/Seckcey/8westit_webapp/actions/runs/36120264116)
  passed on attempt 2 at the release SHA. Attempt 1 had one timing-sensitive Windows RustDesk
  assertion failure among 919 assertions; the unchanged Windows job passed on one ordinary
  failed-job rerun. No check or protection was bypassed.
- [Protected pre-audit 36121256179](https://github.com/Seckcey/8westit_webapp/actions/runs/36121256179)
  accepted the pinned `unifi_account_sites` package and matched the prior live tree
  `144ee6666a936eb1a88459ba3ef7b5eff495fcd0`. The migration plan did not connect to the database.
- [Protected migration and deployment 36121401928](https://github.com/Seckcey/8westit_webapp/actions/runs/36121401928)
  verified a logical backup, created `unifi_accounts` and `unifi_account_site_maps` with zero rows,
  verified their exact S2 schema, and deployed the same release SHA. The existing `unifi_connections`
  table remained exact S2 with its one working connection. The migration receipt is
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-migration-receipt-20260925T095857Z-1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3.json`.
- The verified logical backup is
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-dbbackup-20260925T095857Z-1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3.sql`
  (148,584,716 bytes; SHA-256 `3ddf32d004108bbeb9d03e21dd2c1ae487af1a0b462951bce5923db47d4e6334`,
  matching the receipt). The portal rollback backup is
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260925T095905Z-1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3.xHY0wF`.
  Its deploy receipt records ten changed files, zero deletions and an unchanged `config.php` hash.
- [Protected post-audit 36121612447](https://github.com/Seckcey/8westit_webapp/actions/runs/36121612447)
  passed with zero changed or deleted portal files and the same config hash. The host release marker
  matched `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`; Apache and MySQL were active.

Host and public HTTPS login checks returned 200. Anonymous UniFi account and Bitdefender pages
redirected to login. In the signed-in Chrome session, the new UniFi account page rendered its empty
key/setup state without browser console errors. Bitdefender's product view, all-client directory
(three of nine connected) and RPM client view rendered; RPM's provider detail status was **unknown**,
which is not proof of protection. RPM's existing UniFi Network page remained connected with saved
three-device/eight-client inventory and a 09:56 UTC last-success time. Its manual refresh returned a
bounded not-due/paused/recent message, so this release does not claim a new provider refresh.

## Remaining activation and rollback boundary

No Site Manager account key or site-to-client mapping was created. An owner must enter a key with
permission to list account sites, verify discovery, and explicitly map each intended site through
the signed-in administrator page. The existing RPM Network key returned Site Manager HTTP 403 in a
prior read-only probe and was preserved. A single Site Manager key supplies discovery and saved
summary counts only; detailed Network device/client inventory still uses per-client credentials.

For application rollback, use the retained portal backup through the protected recovery procedure
and disable account reads if necessary. Preserve the additive tables, encryption master and logical
backup; do not drop account history as a shortcut. Recheck the live release marker, schema and
credentials before any recovery. Provider-key onboarding and live mapped-site acceptance are separate
from this verified deployment.
