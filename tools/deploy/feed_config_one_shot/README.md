# Milepost authorization-feed config repair (one shot, 20260830)

Status: source only. This directory does not authorize a merge, installation,
production config read, config write, service reload, or deployment.

This is the narrow repair for the single Milepost setting that separates the
signed authorization feed from retired legacy identity-token trust. It is not a
general release framework and it does not restore an HS256 identity-token path.
The parser accepts only a literal ID source value and an RS256-only Milepost
target with the old `suite_sso.sso_secret` absent. It changes only
`suite_sso.authorization_feed_secret`.

## Fixed production boundary

The launcher accepts exactly one mode and no caller-provided path, digest,
secret, revision, command, URL, or value. The compiled paths are:

- tool root: `/srv/8west/apps/milepost/deploy/feed-config-repair-20260830`
- operation vault: `/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830`
- Milepost config: `/srv/8west/apps/milepost/current/config/config.php`
- ID source config: `/srv/8west/apps/ewid/current/config/config.php`
- receiver config: `/srv/8west/apps/milepost/deploy/receiver.conf`
- shared-host ID operation lock: `/srv/8west/apps/.ewid-shared-host-operation.lock`
- existing ID deploy lock: `/srv/8west/apps/ewid/.deploy.lock`
- deploy lock: `/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock`
- pilot lock: `/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock`
- public check: `https://support.8westit.com/login.php`
- signed-feed check: `https://id.8westit.com/suite-revocations.php`

The launcher and vault are root-owned `0700`. `Controller.php`,
`StaticConfig.php`, `atomic_ops.py`, and the empty `controller.lock` are
root-owned `0600`; `launcher.sh` is root-owned `0700`. Both ID lock files must
already exist as root-owned `0600`, single-link, empty regular files. No mode
creates them. Before opening the shared-host lock, the launcher physically
proves `/srv`, `/srv/8west`, and `/srv/8west/apps` are root-owned directories
with no group/world write bit, pins the apps-directory device and inode, then
proves named-file and inherited-fd identity before and after locking. It repeats
that ancestry and fd proof before opening the existing ID deploy lock. The
preimage, prepare, pending receipt, and atomic-owned terminal receipt are
exclusive root-owned `0600` files. The private swap becomes
`mpdeploy:www-data 0640` before the atomic exchange. No artifact or process output contains the
source value.

The global nonblocking lock order is fixed: shared-host ID operation lock on
inherited fd 9, existing ID deploy lock on inherited fd 8, PHP `controller.lock`, Milepost
deploy lock, then pilot lock. The first two descriptors are held for the full
controller process. Apply exits for the separate browser check, so those two
descriptor locks are then released; the canonical Milepost deploy and pilot
markers remain held. The pending receipt binds the exact ID config and approved
source file identities. Finalize takes both ID locks again and refuses if any of
those bytes or identities changed while the browser gate was pending.

`receiver.conf` is read as text. It is never sourced. Only literal selected
root and lock assignments are parsed, and they must resolve to the fixed paths
above. The current release marker and the exact live `auth.php`,
`suite_revocation.php`, and `snmp_health_pilot.php` bytes are re-proved before
the protected configs are read.

The receiver intentionally performs no pre-`sudo` `-f`/`-x` probe of the
root-only tool tree: `mpdeploy` cannot traverse that `0700` directory. It passes
only the fixed launcher path and fixed mode to `sudo`; the root launcher is the
complete fail-closed path, ancestry, metadata, environment, and lock proof.

The deploy and pilot marker parents are `mpdeploy:mpdeploy 0750`. That is a
trusted deployment-protocol boundary, not an immutable root boundary. Reviewed
deploy and migration writers acquire `.mp-deploy.lock` before the pilot marker
and release pilot before deploy; the SNMP controller uses only the pilot marker.
There is no legitimate reverse acquisition. A threat model that treats
`mpdeploy` as malicious would require a separate root-owned persistent flock
protocol adopted by every Milepost writer; this one-shot does not silently add
an incompatible lock.

## Modes

Run only through the fixed launcher, as root, after the separate production
approval for that step:

```text
/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh plan
/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh apply
/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh finalize
/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh rollback
/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh recover
```

- `plan` is strictly read-only. It proves roots, locks, release bytes, config
  shapes, the public login page, and the signed feed. It creates no vault file.
- `apply` first asks the atomic helper to create only fixed `locks.json` and
  private lock stages. It acquires the canonical deploy lock and then the pilot
  lock. Only after both are owned does it read either protected config, write
  the immutable preimage/private swap/exact prepare, and perform the atomic
  exchange. It fsyncs and re-reads the result, reloads Apache with the fixed
  `systemctl reload apache2` command, repeats the public login and signed-feed
  checks, and writes the apply-pending receipt. Every artifact is first resumed
  in its deterministic protected `.stage` name, fsynced, and published with
  `renameat2(RENAME_NOREPLACE)`; production never writes a final artifact name
  directly. Both Milepost locks remain held for the human browser check.
- `finalize` is the explicit statement that the separate signed-in browser
  check passed. It re-proves the exact repaired state, pending ID/source
  identities, and machine checks. Atomic seals outcome `finalize` in
  `terminal.json`; the controller audits it and closes pilot, then deploy.
  Finalize does not reload Apache.
- `rollback` is accepted only from the exact pending state. It atomically
  restores the recorded original, reloads Apache, validates the public login
  surface, seals outcome `rollback`, audits it, and closes the locks in reverse
  acquisition order.
- `recover` classifies only exact recorded states. A terminal receipt is replayed
  only to finish its recorded closeout. A valid pending state remains pending.
  An unreceipted repaired state is exchanged back, reloaded, and sealed as
  rollback. An exact original is reloaded and sealed as rollback. A crash after
  a torn preimage, swap, prepare, or pending stage is resumed only from the exact
  expected byte prefix and recorded state. A crash after exact preimage/swap
  publication but before prepare is reconstructed only while
  both recorded locks are owned and the live config is still the exact original.
  A zero-artifact lock attempt is sealed as `abort`. Foreign, malformed,
  mismatched, or extra state is quarantined in place; it is never guessed at or
  overwritten.

`locks.json` contains random ownership tokens. A complete staged plan is reused
byte-for-byte. The only scratch that may be discarded is a proved strict prefix
of that exact plan shape while no lock stage, canonical marker, tombstone, or
config artifact exists. It is then regenerated before any effect. Malformed or
foreign bytes do not receive that exception. Terminal bytes are deterministic
and their fixed stage resumes the same outcome; recovery never upgrades an
unsealed state to finalize.

PHP never writes `terminal.json`; only fixed atomic seal verbs can publish it.
The exact prepare schema contains only operation/lock binding and before/after
file identities. Approved source-code and ID-config evidence is in the private
pending receipt, not prepare. Errors contain only a bounded reason code. A
terminal receipt is durable before either canonical lock can move to its fixed
tombstone. Replays validate the same receipt/config relationship and complete
only unfinished lock closeout or private-swap cleanup.

## Human acceptance gate

After `apply`, sign in to 8 West ID in a fresh browser session and open
Milepost. Confirm it enters Milepost without asking for a second Milepost login.
Do not share a password, one-time code, cookie, or browser-storage value with
the operator. Run `finalize` only after that visible check passes. Run
`rollback` instead if it fails.

## Local verification

The tests use injected in-memory fixture paths and command seams. They never
read a production path or protected config.

```text
php -l tools/deploy/feed_config_one_shot/StaticConfig.php
php -l tools/deploy/feed_config_one_shot/Controller.php
php tools/deploy/feed_config_one_shot/tests/static_config_test.php
php tools/deploy/feed_config_one_shot/tests/controller_test.php
PYTHONDONTWRITEBYTECODE=1 python -B tools/deploy/feed_config_one_shot/tests/atomic_ops_test.py
```

`controller_test.php` includes a native-Linux root test that opens and locks fd
9 before fd 8, re-proves both through PHP without reopening `/proc/self/fd`, and
proves competing processes cannot acquire either lock. It is skipped on Windows
and must pass in Linux CI. The atomic suite also has native Linux cases,
including real `SIGKILL` faults at protected publication boundaries, because the
real primitive uses `renameat2(RENAME_NOREPLACE|RENAME_EXCHANGE)`, directory
file descriptors, `fsync`, and advisory file locking that Windows cannot model.
A Windows-only result is a release NO-GO; both Linux gates must pass before
installation or any production mode.
