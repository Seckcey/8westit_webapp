# Deploying the Milepost portal

One script ships the Milepost portal: `deploy/deploy.sh`. Run it from Git Bash in a clone of this
repo. It reaches the server through the `milepost-ec2` SSH alias.

```bash
bash deploy/deploy.sh --check      # what would change; changes nothing
bash deploy/deploy.sh              # ship the newest merged code
bash deploy/deploy.sh --rollback   # undo the last deploy
```

## What a deploy does

1. Packs `portal/lib`, `portal/public`, `portal/resources` and `portal/cron` for the commit straight
   from git. Only code that is on `main` can ship. `bash deploy/deploy.sh <commit>` ships an older
   commit from `main`, which is also how to go back more than one step. The server always runs
   `origin/main`'s copy of `deploy.sh`, so what runs as root is the reviewed script, not whatever is
   checked out (`DEPLOY_LOCAL_SCRIPT=1` overrides that for testing a change to the script itself).
2. On the server, takes a lock so only one deploy of any app runs on the box at a time, then backs up
   every file it is about to replace or remove, with owners, modes and ACLs, into
   `/srv/8west/apps/milepost/deploy-state/backups/<time>-<from>-to-<to>/`.
3. Pauses the cron files that run Milepost code (`/etc/cron.d/milepost`), the 365 sign-up timer
   (`8west-suite-onboarding.timer`) and the every-minute desktop cleanup
   (`8west-desktop-cleanup-milepost.timer`), and waits for running jobs to finish. After 10 minutes of
   waiting it stops without changing anything.
4. Stops `8west-php-milepost.service`. Only the portal goes offline for that moment; agents retry
   their check-ins, and every other site keeps running.
5. With `--migrate`, checks there is room, dumps the database into the backup folder, and applies the
   SQL files in the order given. Then it copies the changed files into `lib/`, `public/`,
   `resources/` and `cron/`. Each file gets the owner, mode and ACL of the file it replaces (a new
   file copies a neighbour), so the private-runtime rules stay exactly as they are:
   `mpdeploy:eightwest-milepost`, folders `0750`, files `0640`.
6. Checks that the runtime user can read every new file and that PHP parses it, starts the runtime,
   and loads `https://support.8westit.com/login.php` and one stylesheet through the server's own
   HTTPS.
7. If any step after the stop fails, it puts the backup back, starts the runtime and says so.
   Paused jobs are always resumed.

The release owns those four folders and nothing else: `config/config.php`, `installers/` and
everything else under `/srv/8west/apps/milepost/current` are never written or deleted. The live
commit is recorded in `deploy-state/current.sha` (agent publishing reads it);
`deploy-state/history.log` has one line per deploy and `deploy-state/last-run.log` the full output of
the latest run. A deploy refuses to start while the SNMP health pilot is running or stopping.

For an SNMP release, record the active opt-ins, disable rules before interfaces (also disable
alerts and LLDP), then Stop and verify cleanup before deploying. After audit/start, restore
interfaces and LLDP with the same device sets, then scanning if previously on, then alerts and
rules. The new enables insert missing notification literals into the recognized composed overlay.
Before older-source rollback, disable rules and alerts on the new code and verify their inserted
overlay literals are removed; the old parser rejects those keys even when false.
Stop alone leaves the four extra literals on, so run their disable steps before audit/start even
after an emergency Stop. Follow the [notification release recipe](../docs/deployment/SNMP_ALERTS_RULES_RELEASE.md)
and verify two natural health polls per target before handback. This code needs no new migration;
the controller refuses activation if its existing notification/interface/history schema is missing.


## Database changes

Ship a database change together with its code:

```bash
bash deploy/deploy.sh --migrate portal/db/migrations/2026-10-20_example.sql
```

Only `.sql` files are accepted. While the portal is stopped, the script reads the database name from
the server's `config/config.php`, dumps the database, applies the SQL (it gives up rather than wait
more than a minute for a table lock), then ships the code. Write migrations so the previous code still
works with the new schema: add tables and columns, and leave renames or drops for a later release.
`--rollback` puts the code back but never the database; the dump in the backup folder is there if a
person decides the data must go back too.

One old file is not plain SQL: `portal/db/migrations/2026-08-29_managed_customer_identity_outbox.sql`
has trigger bodies without `DELIMITER` lines, so `--migrate` cannot apply it. It keeps its own applier,
`tools/deploy/apply_managed_customer_identity_outbox_migration.php`, for any database that does not have it yet.

## Rollback

`bash deploy/deploy.sh --rollback` undoes the most recent deploy from its backup and records the
earlier commit as live. Run it again to step back one more deploy. To return to any older commit on
`main`, deploy that commit.

## If something looks wrong

- `bash deploy/deploy.sh --check` shows the live commit, what a deploy would change, which jobs it
  would pause, what is running right now, and whether the site passes its check.
- A deploy refuses to start while another deploy (of any app) or a cold-window operation is still
  open.
- If your connection drops mid-deploy, the server carries on and finishes or undoes the deploy by
  itself. Run `--check` a minute later to see where it ended.
- If a deploy was killed outright (power cut, out of memory), it leaves
  `deploy-state/in-progress` behind. `--check` warns about it and changes nothing; the next deploy or
  `--rollback` first puts the version from before it back, resumes its paused jobs, and stops so you
  can run your command again.

## Server facts

- Code: `/srv/8west/apps/milepost/current`, owned `mpdeploy:eightwest-milepost`, folders `0750`,
  files `0640`; `public/` is the web root.
- Runtime: `8west-php-milepost.service`, running as `eightwest-milepost`.
- Deploy state and backups: `/srv/8west/apps/milepost/deploy-state`, outside the code folder.
- SSH: `ssh milepost-ec2`. The alias points at the origin IP; the hostname sits behind Cloudflare
  and its port 22 times out. The key and the IP never go into git.

Agent installers are published separately with the tools in `tools/mac-release/` and
`tools/linux-release/`; publish them after the portal commit they were built from is live.
