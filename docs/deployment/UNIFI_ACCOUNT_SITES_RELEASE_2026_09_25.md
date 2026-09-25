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

## Owner activation after the original release

At the original release checkpoint, no Site Manager account key or site-to-client mapping had
been created. The owner subsequently connected a Site Manager account and imported 18 sites.
Read-only diagnostics on the same production host and release verified tenant 1 (`8west`),
18 saved sites, 18 provider sites and 21 provider hosts. Each saved site's host ID matched exactly
one returned host ID with a reported console name. All 18 site `meta.name` values were `default`;
some descriptions were also generic. This explains the repeated titles without implying an ID
or client-assignment failure. Diagnostics left saved inventory, credential bytes and revision
unchanged; no raw provider payload or key is retained in this receipt.

Client mapping acceptance remains unverified. Each intended site still requires explicit owner
assignment and signed-in verification. The existing RPM Network key returned Site Manager HTTP 403
in an earlier probe and was preserved. A Site Manager key supplies discovery and saved summary
counts; detailed Network device/client inventory still uses per-client credentials.

## Provider UX and friendly site names — 2026-09-25 UTC

[PR #555](https://github.com/Seckcey/8westit_webapp/pull/555) added clearer UniFi and Bitdefender
review states, and [PR #556](https://github.com/Seckcey/8westit_webapp/pull/556) added bounded
GET-only Site Manager host-name enrichment and responsive site cards. They merged as
`908c2113c8f3d6f0803d396c845db53cfb0da215` and
`b671af852a9ee8f529ec561542e7c1d0a92ead65`, respectively. Both PR checks and
[exact-main CI 36127208160](https://github.com/Seckcey/8westit_webapp/actions/runs/36127208160)
passed at the combined target.

- [Protected pre-audit 36127430646](https://github.com/Seckcey/8westit_webapp/actions/runs/36127430646)
  passed. The live deployable tree matched the starting `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`.
- [Protected application deployment 36127557870](https://github.com/Seckcey/8westit_webapp/actions/runs/36127557870)
  passed at `b671af852a9ee8f529ec561542e7c1d0a92ead65` with `migration=none`, nine changed
  portal files, zero deletions and an unchanged production config hash. Apache reloaded. The
  retained rollback backup is
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260925T110647Z-b671af852a9ee8f529ec561542e7c1d0a92ead65.beJD59`;
  its `deploy-receipt.json` records this application-only change.
- [Protected post-audit 36127690541](https://github.com/Seckcey/8westit_webapp/actions/runs/36127690541)
  passed with zero changed/deleted portal files and the same config hash. The live marker matched
  the target SHA; Apache and MySQL were active. Public login and versioned provider CSS/JS returned
  HTTP 200; anonymous account access redirected to login as designed.

In the signed-in production account page, one ordinary **Refresh discovered sites** at
11:09:25 UTC enriched all 18 previously generic saved sites with readable console names.
The before/after read-only database receipts showed the encrypted key bytes, account revision,
sorted site IDs and zero mapping rows unchanged. The discovery timestamp advanced. No client
assignment, key replacement or provider write was made.

Chrome desktop and 390px checks showed 18 named site cards, search and clear-filter behavior,
single-column mobile layout without horizontal overflow, and keyboard expansion of **Site
identity** with visible focus. The signed-in RPM Bitdefender view showed four managed computers,
one provider computer, three without linked provider reports and a protection-review warning;
one active license is not protection evidence. Its mobile computer rows stacked without overflow.
RPM UniFi Network showed recent saved inventory at 11:11:03 UTC, three network devices (three
reported online), eight connected clients and zero firmware updates; mobile device rows stacked
without overflow. Browser console error/warning checks were empty on the changed pages.
The Network counts are provider-reported saved data, not an independent connectivity test.

The original security-rejected synthetic preview was not retried. This accepted production
release does not establish current Bitdefender protection for every managed computer or complete
the still-zero UniFi site-to-client mappings.

## Rollback boundary

For application rollback, use the retained portal backup through the protected recovery procedure
and disable account reads if necessary. Preserve the additive tables, encryption master and logical
backup; do not drop account history as a shortcut. Recheck the live release marker, schema and
credentials before any recovery. Provider-key onboarding and live mapped-site acceptance are separate
from this verified deployment.
