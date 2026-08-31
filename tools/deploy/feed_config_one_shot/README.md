# Milepost authorization-feed config repair (one shot, 20260830)

Status: source only. This directory does not authorize a merge, installation,
production config read, config write, service reload, or deployment.

This is the narrow repair for the single Milepost setting that separates the
signed authorization feed from retired legacy identity-token trust. It is not a
general release framework and it does not restore an HS256 identity-token path.
The parser accepts only a literal ID source value and an RS256-only Milepost
target with the old `suite_sso.sso_secret` absent. It changes only
`suite_sso.authorization_feed_secret`.

## Fixed production boundary and caller identities

The launcher accepts one fixed mode plus a bounded machine identity frame. It
never accepts a caller-provided path, secret, command, URL, config value, or
application archive. Operational modes require exactly two newline-terminated
values on stdin: the 40-lowercase-hex tool revision, then the 64-lowercase-hex
readiness receipt SHA-256. The internal installer-only `install-readiness` mode
accepts only the tool revision. Extra bytes, whitespace, or arguments fail.

Four identities have deliberately different jobs:

- **current-main revision**: the exact current `main` tip whose latest push CI
  is checked by the workflow. It must contain the installed tool revision and
  leave every installed source unchanged, but it never enters a receiver,
  controller, readiness, or operation receipt.
- **installed tool revision**: the immutable merged Milepost commit used to
  build the installed package. The install manifest, readiness receipt,
  lock plan, prepare, pending, and terminal documents all bind it.
- **portal revision**: the already deployed Milepost application commit
  `dafa08808d17b84a366f9e18e940f790bcb35bb4`. This one-shot proves
  `deploy-state/current.sha` is exactly those 40 bytes plus one LF (size 41,
  with no trimming) and never advances it to the tooling-only commit.
- **readiness SHA-256**: the digest of the root-owned readiness receipt created
  after the exact package and post-bootstrap ID layout are proved. Every
  operational call carries and re-proves it.

The compiled paths are:

- tool root: `/srv/8west/apps/milepost/deploy/feed-config-repair-20260830`
- operation vault: `/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830`
- Milepost config: `/srv/8west/apps/milepost/current/config/config.php`
- canonical ID source link: `/srv/8west/apps/ewid/shared/config.php`
- physical ID source: `/srv/8west/apps/ewid/shared/legacy-state-<timestamp>/config/config.php`
- receiver config: `/srv/8west/apps/milepost/deploy/receiver.conf`
- shared-host ID operation lock: `/srv/8west/apps/.ewid-shared-host-operation.lock`
- existing ID deploy lock: `/srv/8west/apps/ewid/.deploy.lock`
- deploy lock: `/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock`
- pilot lock: `/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock`
- public check: `https://support.8westit.com/login.php`
- signed-feed check: `https://id.8westit.com/suite-revocations.php`

Production `/srv/8west/apps/milepost/deploy` is `root:mpdeploy 0750`; the
installer preserves and requires that exact boundary. It creates and verifies
the vault as root-owned
`0700` and the empty, physical, single-link `controller.lock` as root-owned
`0600`; neither is a hand-created prerequisite. The tool root is root-owned
`0700`. `Controller.php`, `StaticConfig.php`, `atomic_ops.py`,
`config_source_exec.py`, `install_tool_package.py`, the install manifest, and
the readiness receipt are root-owned `0600`; `launcher.sh` is root-owned
`0700`. Before either a fresh install or retry, the installer also requires the
entire physical directory chain `/`, `/srv`, `/srv/8west`,
`/srv/8west/apps`, and `/srv/8west/apps/milepost` to be root-owned with no
group/world write bit. On every invocation the launcher independently re-proves
that chain, the exact deploy/tool-root metadata, and physical single-link
root-owned metadata for itself, `Controller.php`, and
`config_source_exec.py` before any root child is executed. Both ID lock files must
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

Installation is owned by the reviewed ID supervisor, not by a general Milepost
SSH or sudo path. The operator-facing ID command is fixed to:

```text
deploy/install_milepost_feed_config_tool.sh <physical-package-dir> <40-lowercase-tool-sha> <64-lowercase-manifest-sha256>
```

It streams the exact seven source files plus generated
`install-manifest.json` to the single literal supervisor operation
`milepost-feed-config-install-20260830`. On the host, the package is the
physical root-owned `0700` directory
`/root/ewid-milepost-feed-config-install-<32-lowercase-hex-run-id>` with only
that fixed eight-entry inventory. Installer stdin is exactly 106 bytes:
tool SHA, LF, manifest SHA-256, LF.

The trusted transport is produced only by
`.github/workflows/milepost-feed-config-package.yml` from the exact merged
`main` commit. Pull requests build and prove the package without publishing it;
only a `push` to `main` uploads the seven-day artifact named
`milepost-feed-config-install-<tool-revision>`. Its content root contains only
`package/` and `package-provenance.json`. Before upload, `package/` is `0700`
and contains exactly these physical, single-link `0600` files in the canonical
digest order: `Controller.php`, `StaticConfig.php`, `atomic_ops.py`,
`config_source_exec.py`, `install_tool_package.py`, `launcher.sh`,
`receiver.sh`, and `install-manifest.json`.

`package-provenance.json` is compact canonical ASCII JSON plus LF with key
order `schema`, `tool_revision`, `manifest_sha256`, `package_tree_sha256` and
schema `8west.milepost.feed-config-repair.package-provenance.v1`. The package
tree digest is SHA-256 of compact canonical ASCII JSON plus LF with key order
`schema`, `package_mode`, `files`, schema
`8west.milepost.feed-config-repair.package-tree.v1`, decimal package mode 448,
and the eight file keys in the order above. Each file record has key order
`mode`, `size`, `sha256` and decimal mode 384. Downloaded ZIP metadata is never
trusted or claimed to retain those modes. The protected ID-side verifier first
rejects links and extras, proves every source byte against the exact Git commit,
verifies both canonical digests, reapplies `0700`/`0600` only to this allowlist,
re-proves the physical metadata, and only then invokes the
fixed three-argument ID transport. No ad-hoc SSH copy or production Git build
is an alternate installation path. The workflow receipt records the bare
64-lowercase-hex upload-artifact digest together with its artifact ID, URL,
repository, workflow, run, attempt, name, merged SHA, manifest digest, and tree
digest.

The ID supervisor is the sole install-time lock owner. It passes the already
locked shared-host file as fd 7, ID deploy file as fd 8, canonical Milepost
deploy marker directory as fd 30, and pilot marker directory as fd 31. Both
marker directory open descriptions carry an exclusive `FLOCK`; a same-inode
descriptor reopened later has no such record and is rejected. The common
supervision flags, 32-hex run ID, and decimal device/inode identities are
validated against the named paths and inherited descriptors. The installer
passes exactly fds 7, 8, 30, and 31 plus the sanitized common/marker identity
environment to `install-readiness`; it never passes fd 10 or either completion
receipt variable.

The four supervision flags are each exactly `1`; the lock run ID is exactly 32
lowercase hexadecimal characters; and every object identity is canonical
unsigned decimal `device:inode` with no sign, spaces, or leading zero. Those
values are compared to independently proved named paths and fstats, not merely
syntax-checked. fd 10 is separately bound by its receipt identity, must be a
single-link FIFO opened write-only, and is never inherited by the launcher.

During this install handoff, both marker parents are `mpdeploy:mpdeploy 0750`,
the marker directories are `mpdeploy:mpdeploy 0755`, and their sole `owner`
files are physical, single-link `mpdeploy:mpdeploy 0644` files containing the
exact supervisor token plus LF. This legacy cross-project shape is temporary
supervisor evidence; it does not weaken the stricter repair-owned marker shape
used later by `atomic_ops.py`. On failure the supervisor evidence and staging
remain in place. On success, after a final independent tool, vault,
`controller.lock`, readiness, and four-lock proof, the installer emits one
canonical JSON line and then writes exactly `C` to the supervisor's private
write-only fd 10 pipe, immediately closes fd 10, and performs no further
fallible action. The supervisor accepts completion only after reading `C` and
then EOF; a retained writer or descendant leak fails.

The installer also publishes the only runtime sudo rule at
`/etc/sudoers.d/8west-milepost-feed-config-repair-20260830`. It first proves
the physical `/etc/sudoers.d` parent is exactly `root:root 0750` with link
count 2. The rule is physical, single-link `root:root 0440` and contains exactly
five ordered lines—`plan`, `apply`, `finalize`, `recover`, `rollback`—of this
literal form:

```text
mpdeploy ALL=(root) NOPASSWD:NOSETENV: sha256:<verified-launcher-sha256> /srv/8west/apps/milepost/deploy/feed-config-repair-20260830/launcher.sh <mode>
```

There is exactly one final LF and no wildcard, alias, alternate path,
environment grant, shell wrapper, extra argument, or `install-readiness`
permission. Publication is same-directory, no-replace, `visudo -cf` checked,
durable, and crash-recoverable only from an exact same-inode owned stage. Every
operational mode re-proves the rule bytes, metadata, and launcher digest; the
installer completes every such proof before emitting its success JSON and
terminal `C`+EOF.

This incident operation is valid only after the corrected ID atomic bootstrap
and before a normal ID application release. `/srv/8west/apps/ewid/current`
must point exactly to `/srv/8west/apps/ewid/releases/legacy-<timestamp>`, and
that timestamp must match the physical
`shared/legacy-state-<timestamp>/config/config.php` target. The legacy release
`config/config.php` must point exactly back to `shared/config.php`. Normal
`<sha>-<suffix>` ID releases, pre-bootstrap layouts, interrupted links, extra
hops, and cyclic links fail closed. Python opens every parent with `openat` and
`O_NOFOLLOW`, pins the physical config as fd 7, and only then executes PHP;
PHP reads only `php://fd/7` and re-proves the named chain and fd identity.

The operational nonblocking lock order is separate and fixed: the launcher
acquires the shared-host ID operation lock on fd 9, then the existing ID deploy
lock on fd 8, followed by PHP `controller.lock`, the repair-owned Milepost
deploy marker, and the repair-owned pilot marker. The first two descriptors are
held for the full controller process. Apply exits for the separate browser
check, so those two descriptor locks are then released; the canonical Milepost
deploy and pilot markers remain held. The pending receipt binds the exact ID
config and approved source file identities. Finalize takes both ID locks again
and refuses if any of those bytes or identities changed while the browser gate
was pending.

The production receiver dispatches the five fixed repair commands before it
sources normal deployment `lib.sh` or script-local `receiver.conf`. This keeps
terminal finalize/recover/rollback available if a later unrelated portal deploy
changes either normal dependency. The existing deploy protocol still loads
those files after the repair branch. The root one-shot controller independently
reads that file only as text, parses only literal selected root and lock
assignments, and requires they resolve to the fixed paths above; readiness also
binds the exact file identity and digest. The current release marker and the exact live `auth.php`,
`suite_revocation.php`, and `snmp_health_pilot.php` bytes are re-proved before
the protected configs are read.

The receiver intentionally performs no pre-`sudo` `-f`/`-x` probe of the
root-only tool tree: `mpdeploy` cannot traverse that `0700` directory. It passes
only the fixed launcher path/mode and two-digest identity frame to `sudo`; the
root launcher is the complete fail-closed path, ancestry, metadata,
environment, and lock proof.

The deploy and pilot marker parents are `mpdeploy:mpdeploy 0750`. That is a
trusted deployment-protocol boundary, not an immutable root boundary. Reviewed
deploy and migration writers acquire `.mp-deploy.lock` before the pilot marker
and release pilot before deploy; the SNMP controller uses only the pilot marker.
There is no legitimate reverse acquisition. A threat model that treats
`mpdeploy` as malicious would require a separate root-owned persistent flock
protocol adopted by every Milepost writer; this one-shot does not silently add
an incompatible lock.

## Modes

Run operational modes only through the manual protected
`milepost-feed-config-repair.yml` workflow after separate production approval.
The workflow requires both the exact current-main SHA and the immutable
installed-tool SHA, plus the readiness receipt SHA-256, one fixed mode, and
that mode's exact human authorization phrase. Before and after protected
environment approval it proves current main has green latest push CI, contains
the installed revision, and has not changed any installed source. It carries
only the installed-tool/readiness identity frame through the restricted
receiver. The logical root invocations are:

```text
printf '<tool-sha>\n<readiness-sha256>\n' | launcher.sh plan
printf '<tool-sha>\n<readiness-sha256>\n' | launcher.sh apply
printf '<tool-sha>\n<readiness-sha256>\n' | launcher.sh finalize
printf '<tool-sha>\n<readiness-sha256>\n' | launcher.sh rollback
printf '<tool-sha>\n<readiness-sha256>\n' | launcher.sh recover
```

Those lines document framing; they are not an alternate manual runbook. The
installer alone calls `install-readiness` after publishing the exact base tree
and while all four inherited supervisor locks are held. No readiness file is
required before that call, so a clean host has no bootstrap circle.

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
PYTHONDONTWRITEBYTECODE=1 python -B tools/deploy/feed_config_one_shot/tests/config_source_exec_test.py
sudo -n env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin LANG=C LC_ALL=C HOME=/root PYTHONDONTWRITEBYTECODE=1 /usr/bin/python3 -B tools/deploy/feed_config_one_shot/tests/install_tool_package_test.py
PYTHONDONTWRITEBYTECODE=1 python -B tools/deploy/feed_config_one_shot/tests/package_provenance_test.py
```

`controller_test.php` includes a native-Linux root test that opens and locks fd
9 before fd 8, re-proves both through PHP without reopening `/proc/self/fd`, and
proves competing processes cannot acquire either lock. It is skipped on Windows
and must pass in Linux CI. The atomic suite also has native Linux cases,
including real `SIGKILL` faults at protected publication boundaries, because the
real primitive uses `renameat2(RENAME_NOREPLACE|RENAME_EXCHANGE)`, directory
file descriptors, `fsync`, and advisory file locking that Windows cannot model.
A Windows-only result is a release NO-GO; all native Linux gates must pass before
installation or any production mode.

The installer suite starts from a clean host with no tool root, readiness
receipt, readiness evidence, vault, or controller lock. It proves the exact
order: verify the Git-bound eight-file package and manifest digest; create the
vault/lock and serialize on it; publish the receiver and base root tree; invoke
the newly installed launcher's readiness-only mode under the four inherited
locks; re-verify the receipt, vault, portal marker, controller lock, and both
revisions; emit one canonical success line; then write the private completion
byte last. Closed, substituted, or same-inode-reopened descriptors, a wrong
completion pipe, concurrent different revisions, missing/extra/tampered/mixed
packages, and same-content/different-revision packages all fail closed.

Because `deploy/receiver.sh` is outside the portal release tree, the installer
also proves it independently before any replacement. The only accepted initial
state is the reviewed `dafa08808d17b84a366f9e18e940f790bcb35bb4` receiver
(6,712 bytes, SHA-256
`3231526ca3c404b7fe2b2e39e744d11a91e936085172e3345fe56608789da3df`) as a
physical, single-link `root:mpdeploy` file with mode `0750`. The installer
accepts that legacy ownership tuple only after independently proving the full
pinned size and digest; it never pre-chowns or pre-chmods the live file. The only
other accepted state is the byte-exact receiver in the verified package as a
physical, single-link `mpdeploy:mpdeploy` file with mode `0755`, which is the
explicit resume state after a crash between receiver publication and tool-root
publication. Atomic publication normalizes the reviewed legacy receiver to that
package ownership and mode. Crossed tuples, unknown bytes, or metadata drift are
never overwritten.
