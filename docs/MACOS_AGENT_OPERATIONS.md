# macOS agent 0.5.0 operations

Milepost macOS agent 0.5.0 adds authenticated native telemetry and one-at-a-time native jobs to the
existing presence, inventory, host-health, and Remote In readiness agent. The first rollout remains one
8 West pilot Mac. Repository tests and Darwin cross-builds do not count as native endpoint acceptance.
The active Mac mini agent row is 9; archived duplicate row 8 must remain archived.

## Capabilities and cadence

The installed agent advertises `native_jobs_macos` and `native_telemetry_macos`. It advertises
`native_command_macos` only while running as root and the isolated `_milepostjobs` account resolves.
It advertises `native_privileged_macos` only while running as root with a valid root-only local operations
policy. It advertises `native_update_macos` only when the pinned update key, independent watchdog binary,
watchdog plist, and loaded watchdog service all pass their root ownership and mode checks.

Telemetry posts every 60 seconds to `/api/native_telemetry.php`, independently of heartbeat and job work.
It uses `milepost.native_telemetry.v1` and reports bounded load, memory, root-volume capacity, process and
launch-service counts, hardware/kernel identity, and the existing FileVault/SIP/firewall observations.
Unknown observations remain null or carry a `collection_status`; package availability stays `not_run`
until an explicit job performs a scan. Portal receipt time is authoritative.

## Job contract and crash behavior

The agent claims `macos_operation` from `GET /api/jobs.php`. Its payload is a JSON string with the exact
root shape `{schema:"milepost.native_job.v1", operation, args, timeout_seconds}`. Unknown fields,
operations, argument fields, invalid bounds, and non-object `args` are refused. Overall timeouts are 1–900
seconds; `command` is capped at 300 seconds and a 32,768-byte script.

Supported arguments are:

| Operation | `args` |
| --- | --- |
| `diagnostics` | `sections?: ["system"|"network"|"storage"|"security"]` |
| `command` | `script: string` |
| `services` | `names?: [launchd label]` |
| `service_control` | `name`, `action: "start"|"stop"|"restart"` |
| `logs` | `source: "system"|"install"|"application"`, `lookback_minutes: 1..1440`, `lines: 1..500` |
| `processes` | `limit: 1..200`, `sort: "cpu"|"memory"` |
| `package_scan` | empty object |
| `package_install` | `kind:"softwareupdate"`, `label`, `restart:"never"` |
| `reboot` | `delay_seconds: 60..300` |
| `agent_update` | empty object |

A claim is written atomically to `native-job-journal.json` before execution. `claimed` or `running` work
found after a process restart is reported as outcome-unknown and is never executed again. A completed
result stays in the same journal until the portal acknowledges the identical result; retries do not rerun
the operation. Output is valid UTF-8 and at most 65,536 bytes including the truncation marker. Heartbeat,
console-session safety, telemetry, and job work run on separate loops.

## Local privilege boundary

Arbitrary `command` scripts always use `/bin/sh -s` under `_milepostjobs`, with no supplemental groups,
`HOME=/var/empty`, a fixed minimal `PATH`, and a fresh per-job directory below `/var/tmp/milepost-jobs`.
The root-only support directory containing `config.json`, `state.json`, the bearer, and enrollment material
is not readable by that identity. Version 1 provides no caller-selected executable, environment, working
directory, UID, URL, or hash.

The root LaunchDaemon handles only fixed native actions. Service start/stop/restart additionally requires
the exact label in root-owned `operations-policy.json`; the Milepost agent label itself is refused because
restarting it during its own job would leave an outcome-unknown journal. The pilot installer creates an
empty service allowlist and `allow_reboot:true`. A reboot still requires a separately approved portal admin
job with a 60–300 second delay, which gives the result outbox time to persist and post. No Apple privacy,
SIP, security, or third-party service is allowlisted. `softwareupdate --install <label>` never adds
the restart option or supplies a password. Apple silicon volume-owner, authentication, consent, and restart
requirements are surfaced from `softwareupdate` as errors rather than bypassed. FileVault, SIP, application
firewall, and Apple privacy observations do not assert that the agent or RustDesk has TCC consent.

## Installer and rollback

The hosted installer verifies the architecture-specific SHA-256 and exact 0.5.0 version before mutation,
creates the hidden job identity idempotently, and takes private backups of the binary, launchd plist,
watchdog binary/plist, config, local policy, and update public key. On upgrade it leaves existing `config.json` and `state.json`
byte-for-byte unchanged, so the enrolled UUID and bearer continue to identify agent 9. It atomically moves
the binary, bootstraps launchd, checks the service and version, and restores the prior files/service on a
failure. Only a fresh install writes an enrollment config and runs the one-shot enrollment path.

One owner-run local installer is still required. Before accepting the pilot, record the current row 9 UUID
and version without exposing its bearer, run the installer once, confirm row 9 becomes 0.5.0 and continues
heartbeat/telemetry, verify row 8 stays archived, execute one isolated diagnostic or command and one result
retry test, then inspect launchd and the rollback log. No SSH path to the Mac exists, so this evidence cannot
be inferred from portal HTTP success.

## Publishing a Mac agent release

The October 23 pre-rebuild inventory found public 0.6.0 binaries from `83748808` (amd64 `ba133a0f…`,
arm64 `c3fde0d3…`). Offline inspection found no embedded amd64 signature and only Go's ad-hoc linker
CodeDirectory on arm64, with no CMS signature slot; no macOS trust or notarization-service test was run.
The Go 1.26.10 rebuild was published on October 24 from unchanged deployed source
`caa432e3`, preserving that signature form; no macOS trust or notarization test was run.
See [the compiler rebuild record](NATIVE_GO_SECURITY_REBUILD_20261023.md) for the
published pins, actual runtime readback and protected recovery/capture evidence.
Publish with `tools/mac-release/` only after the matching portal source is live:

1. Build from an ordinary clone of the release commit, checked out with LF line endings
   (`core.autocrlf=false`). Go records the commit only when it finds a `.git` folder, so a `git worktree`
   (where `.git` is a file) yields binaries that `build-release.sh` refuses as not bound to the commit.
2. Run `validate-bundle.sh`, then `prepare-stage.sh` and `validate-stage.sh` on the server as root, in a
   private folder outside the portal root.
3. Run `publish-stage.sh` as root with the existing shared deploy lock file `/run/lock/8west-deploy.lock`, with backups
   in `/srv/8west/apps/milepost/deploy-state/backups`, where it keeps the old binaries and config.
   The publisher opens that root-owned `0600` regular file read-only, verifies the same object and its
   observed metadata, then takes its own nonblocking exclusive `flock` on descriptor 8. It releases the
   descriptor without creating, truncating, replacing or unlinking the mutex. An ordinary account cannot
   open the production lock. Do not hold a second descriptor around the publisher; it would contend.

**Config preparation.** `release.php render-config` preserves the live file's tokens, comments, ordering
and `require` of `/etc/8west-westy-backend-20261005/milepost-activation.php`; it does not freeze that file's
settings with a whole-config export. It updates the two `mac_agent` hashes and, when the native Mac platform
is already published at the same version, each architecture's native hash, integer size and source commit.
Other versions, artifact paths, flags, membership, keys, Companion pins and the opposite platform remain
unchanged for an agent-only bundle. An absent native platform stays absent. The staged file is loaded and
compared with the complete expected transition before it is admitted.

**Moving existing Macs (self-update).** The self-update list is `native_agent_management.releases.macos`
in `config.php`: version, SHA-256, size and source commit for each architecture, pointing at the same
installer files. The ordinary renderer now keeps those existing tuples coherent with ordinary delivery.
Do not use the legacy `tools/native-release/prepare-config.php` for 0.6.0: it accepts only Mac 0.5.0,
hardcodes pilot membership, exports the whole config and reads/signs with the production key.
At the initial 0.6.0 publication, eight values were changed in place and checked with
`mp_native_release_manifest`, `mp_native_release_open` and a runtime signature against `update_public_key`;
that historical workaround is replaced by the coherent renderer. Fleet-wide automatic native updates are off
(`agent_update.fleet_wide=false`), so an administrator moves each Mac with **More actions → Update Milepost
agent** and types `RUN <device id>`. Agents before 0.5.0 cannot self-update and need a local reinstall.

**Signing key access.** Self-update manifests are signed with `/srv/8west/secrets/native/native-update-signing.key`,
which must be owned by the Milepost runtime (`eightwest-milepost`, mode 0600) inside a folder that runtime
can traverse. The 2026-10-16 runtime change missed this, so Mac and Linux self-update signing failed until
2026-10-19, when the key was re-owned and the folder gained a `user:1601:--x` ACL. The prior owner, mode and
ACL are recorded in `deploy-state/backups/native-signing-access-*`.

## Signed releases and self-update boundary

`tools/mac-release/apple-sign-notarize.sh` is an optional controlled-Mac signing step. It requires a real
Apple Developer Program team, a `Developer ID Application` identity with its private key in the signing
keychain, Xcode command-line tools, and a preconfigured `notarytool` keychain profile. It passes no Apple
password or private key on the command line. The script enables hardened runtime and secure timestamping,
submits a ZIP containing both command-line binaries, requires Apple status `Accepted`, then regenerates
the publication hashes. This raw-binary workflow does not claim a stapled ticket. `verify-apple-bundle.sh`
checks the exact TeamIdentifier, code signature, and the current Mac's Gatekeeper decision. The private
notary receipt stays outside the publish bundle.

The current repository has no Apple identity, credential, or acceptance receipt and therefore makes no
claim that 0.5.0 is Developer ID signed or notarized. Apple distinguishes `Developer ID Application` for
Mach-O code from `Developer ID Installer` for flat installer packages. A future `.pkg` needs the latter as
well. Apple requires Developer ID signing, hardened runtime, secure timestamping, and notarization for
current outside-App-Store distribution; `notarytool` replaces the retired `altool` workflow. See Apple's
[Developer ID certificate guide](https://developer.apple.com/help/account/certificates/create-developer-id-certificates),
[notarization requirements](https://developer.apple.com/documentation/security/notarizing-macos-software-before-distribution),
and [custom notary workflow](https://developer.apple.com/documentation/security/customizing-the-notarization-workflow).

The future update endpoint returns an Ed25519-signed `milepost.native_release.v1` manifest. The agent reads
the raw 32-byte public key as canonical base64 from
`/Library/Application Support/Milepost/update-public-key`, permits only the same-origin immutable artifact
manifest request `/api/native_update.php?arch=<arch>` and the exact signed artifact path
`/api/native_update.php?artifact=1&arch=<arch>&version=<version>`, disables redirects, bounds response size, checks issuance/expiry,
requires a newer semantic version, verifies the detached signature over the exact manifest bytes, then
checks size, SHA-256, and Mach-O architecture before atomically staging `milepost-agent.update`. It never
accepts a job-supplied URL, digest, version, or key.

The root-only transaction is serialized and handed to a separate launchd watchdog whose executable is
not the binary being replaced. The watchdog re-verifies the signed manifest and staged bytes, preserves a
hash-bound backup, atomically replaces only the agent executable, and restarts `com.8westit.agent`. The
candidate writes a nonce/version-bound local receipt only after the portal returns HTTP 200 with parsed
JSON `ok:true` to an authenticated heartbeat. The watchdog commits only when that receipt and the live
binary hash match the transaction. A timeout, failed restart, or interrupted replacement restores the
prior binary and restarts it; durable phases resume after a watchdog or host restart. A rollback failure
is reported truthfully and remains retryable. The update never rewrites config, state, enrollment UUID,
bearer, plist, or local policy. The prior binary backup remains in the root-only update directory after
the acknowledged result for operator recovery.
