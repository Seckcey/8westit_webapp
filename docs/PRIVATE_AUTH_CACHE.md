# Private authentication caches: source and release contract

This source change addresses the cache primitives in audit G01 (M01-01,
S01-01, I06-05) and prepares the cache side of G02. It is not proof of production
isolation. No key, password, token, user record or live configuration changes
are part of the source patch. The coordinator owns integration and release.

## October 16, 19:07 Pacific: normal runtime accepted

ID's minimal existing role/metadata corrections resolved the three producer
failures through natural schedules: two successful cleanup runs each reached
the existing `healthy=true` rule; onboarding completed with exit `0` and
`Result=success`. There were no source changes or manual job runs. Current
receipt SHA-256 is `9ade6e3e29d31b70536dcea0c2e35340570a09ec9ea5074d7082e92f08f6b3e1`.
Runtime `09e5c2ad` and canonical `UNKNOWN` are unchanged; Frankie's
provider/customer acceptance remains pending. The original snapshot below and
its failure evidence remain retained; see the linked release addendum.

## October 16, 19:01 Pacific deployment snapshot: three failed producers

The existing E1 package prerequisite completed: the exact reviewed FPM package
was configured, stock FPM stayed masked and dormant, its stock pool was parked,
and the owned temporary policy and suite lock were released before ID's private
operation. ID's final native receipt records four active private PHP-FPM
runtimes, matching-role `0700` cache/session directories and five passing real
public HTTPS checks with their expected markers. Both application commit
commands returned `0`; cron and the six prior timers were restored. Safeharbor's
report schedule is active with the new release binding and original delivery
evidence. All nineteen locks were released, the native caller exited `0` and
was reaped, and custody closed at 19:01:05 Pacific.

Resumed Milepost cleanup, Safeharbor cleanup and suite-onboarding jobs returned
exit `1`; their causes and pre-existing-versus-regression status are unqualified.
No forced replay was performed. A91 attempt 1 remains `3 / base_mode`; separately
authorized attempt 2 returned `0 / worker_read=1`, and the intended Website
processor completed normally as UID/GID `1605`. No further private installer
invocation or investigation read/hash, or fresh validation mail/canary/report,
is claimed. Passing web checks do not make the overall
release fully healthy.

Milepost's committed runtime is `09e5c2ad`, with executable material equal to
merged main `71335650`; [main CI 38982557194](https://github.com/Seckcey/8westit_webapp/actions/runs/38982557194)
passed all twenty jobs. The one-release publication-method exception approved
by Frankie used the existing direct-root cold route, not a GitHub deployment
workflow. The canonical controller's `UNKNOWN` remains unchanged; manual
continuation is recorded separately for operation `fe6a424b14cc46c19f2d796b9d81aa3a`.
ID's final `manual-forward-release.json` SHA-256 is
`4e3dd4f740fe4245debfa8aa8225d6517c8ba55f539f2ef72cf8d3305f8b9392`.
See the [PR #724 release closeout](https://github.com/Seckcey/8westit_webapp/pull/724#issuecomment-6228278589).
Accepted-source/inverse recovery inputs remain retained; no production rollback
is claimed. This does not close historical guest failures or substitute for
Frankie's pending provider/customer acceptance, which is not a new agent test gate.
The component and candidate sections below retain their original evidence scope.

## Suite v2.1 composition (October 15, 2026)

The runtime/cache/mail package composes the original `712b36ab` cache source
with the accepted `394e9a08` fixture-copy corrections on main `6b1ce960`.
The four authentication/cache/revocation libraries retain the original reviewed
Git bytes; current application dependencies and the faster CI remain present.
Original source worktrees and historical receipts stay immutable.

Source integration follows normal exact-head CI, documentation, review and branch
gates, binding the merged result to the reviewed executable bytes. The release
lead's October 16 minimum-release direction retains joined guest run 123 as
failed evidence, not a clean qualification, and does not require a new fixture
campaign or factory execution to merge. Its reported summary was `536/3/0/2`,
with two failures retained. The static Website probe did not require an
on-demand PHP worker; later PHP private-UID evidence was positive. ID's session
file had the expected `1603:1603 0600` metadata, while Secure-cookie behavior
over the fixture's plain HTTP transport remains unqualified. The mailbox
`226/NAMESPACE` result requires the release owner to create the missing empty
denied directory as root `0700` only if absent.

ID owns the actual coordinated release and existing HTTPS acceptance. Its public
package operation precedes private cold-window entry and must be terminal,
dormant and reaped with custody released first. Component history and green source CI do not prove
private-root provisioning, effective runtime identities, FPM/IPC separation,
compatible rollback, or production acceptance. Those runtime gates remain open
until the package's actual execution and verification.

## Trust contract

JWKS are fetched only over validated HTTPS from the configured issuer's origin,
without redirects, credentials in the URL, query strings or fragments. Responses
must be HTTP 200, at most 256 KiB, and a bounded unambiguous RSA signing-key list.
The 512 KiB cache envelope binds the exact source URL and fetched time. Raw
legacy JSON and file modification times are not trust evidence. One-hour fresh
caching, forced unknown-key refresh and the prior maximum 24-hour outage grace
remain; a missing/unsafe cache with no valid fetch fails sign-in with the existing
fixed `jwks_unavailable` reason. There is no credential-clearing startup action.

The shared private-file primitive requires a canonical absolute Unix path,
POSIX effective-UID checks, a pre-provisioned same-UID 0700 parent, and regular
same-UID 0600 single-link files. It checks open-file inode/device identity and
the directory before/after IO, refuses symbolic links and unsafe ancestors,
and uses exclusive temporary creation plus atomic replacement. It never creates
or chmods an existing cache directory. Other ancestors must be root/same-UID
and not group/world writable; a root-owned sticky ancestor can contain a private
test directory. Non-Unix SDK consumers must supply a reviewed equivalent cache
adapter. **Two directories owned by the same web UID do not isolate two apps.**

Signed revocation envelopes, MACs, authority/tenant checks, version latches,
refresh/expiry policy and network body caps are unchanged. The generic file IO
ceiling is 64 MiB so the existing Milepost 16 MiB signed body can fit its bounded
JSON envelope (`2 * 16777216 + 8192` bytes). Safeharbor retains its 5,000,000-byte
body cap and `2 * 5000000 + 16384` envelope bound; the PHP client keeps 2 MiB.
The larger internal IO ceiling does not admit a larger network response.

## Required host preparation and compatible rollout

1. Inventory every executable PHP vhost, alias, handler, cron/worker and CLI
   script on the verified production host. Resolve actual loaded vhost paths
   using `apache2ctl -S`; enabled files are not necessarily symlinks. Record
   versions/extensions, session stores, writable roots, gateways, runtime
   users/groups and current release/config fingerprints without secret bytes.
2. Review all application process identities and frontend IPC together. A
   compromised mod_php app running as `www-data` can reach FPM sockets that
   trust `www-data`; creating only three pools while leaving such PHP in the
   frontend is insufficient. Move all executable PHP out of the frontend
   identity, or prove an equivalent IPC boundary. Other application source or
   runtime changes require an exact shared-runtime impact map and ownership.
3. Use distinct runtime users/groups with no shared frontend/socket/key group
   membership. Keep code owned by its protected deployment authority and
   runtime-nonwritable; preserve the dedicated receiver's ownership. Confirm each pool
   cannot connect to another pool's socket or supply arbitrary `SCRIPT_FILENAME`,
   PHP admin overrides or executable bytes to it. PHP `open_basedir` is defense
   in depth, not an OS process/IPC boundary. Verify actual supplementary groups.
4. Prepare the isolated Milepost UID's `/var/cache/8west/milepost` as 0700 and
   configure `suite_sso.jwks_cache_path` and `suite_sso.revocation_cache_path`
   to `jwks.json` and `suite-revocations-v2.json` in it. Prepare Safeharbor's
   equivalent root and portal-revocation child before its consumer release.
   Secret/config/key readability, sessions, attachments and all cron identities
   need their own explicit permissions map; do not recursively chown app trees.
5. Preserve revocation cutover knowledge. Do not copy untrusted old temp caches.
   Under the app's bounded maintenance gate, warm the new cache from fresh,
   authenticated current issuer authority and verify the expected versioned
   contract before serving sessions. If preserving an old signed snapshot is
   necessary, validate the existing HMAC/MAC, expiry and latch through the
   reviewed verifier and protected config before copying it. Never lose the
   one-way v2 observation or relax strict mode to make migration pass.
6. Apply reviewed cache paths, isolated runtime and exact consumer source only
   inside the root cold maintenance window (R2; see
   [PRIVATE_RUNTIME_ISOLATION.md](security/PRIVATE_RUNTIME_ISOLATION.md)): one
   7200-second operation in which the whole shared frontend is adopted into a
   static-503 maintenance generation by two planned same-parent `USR1` reloads,
   the captured old generation and running scoped jobs finish naturally, the
   cron dispatcher alone is stopped, and only then one `WINCH` closes the
   frontend before any source, UID, cache-path or handler change. Preserve agent
   callbacks, active jobs/holds, current actor/session/device bindings, the
   dedicated deployment receiver, gateway `ProxyPass` routes and app-specific
   schedulers. With public routes still in maintenance, verify through the
   operation-owned loopback acceptance listener a cold JWKS fetch, normal
   sign-in, current revocation, ordinary authorized work and the expected
   refusal on an unsafe cache, then reselect the public routes and verify again.
   The shared Apache frontend is deliberately stopped inside that window; the
   earlier "avoid shared Apache shutdown" guidance is superseded.
7. Only after all sibling users fail actual issuer-config/key/cache and FPM
   socket access tests may G02 isolation be claimed. Native signing still needs
   its separately reviewed protected signer; web-UID isolation alone does not
   close the native update-signing issue. Rotation follows isolation and
   compatible consumer/key-transition acceptance, never the reverse.

## Recovery gate (R2 cold window)

Superseded: the earlier text asked for a new root-only pre-update backup and a
hot graceful reload for recovery. R2 selects instead:

- **Source inverse from the accepted CURRENT source.** The carrier pins the
  source tar and sidecar for the actual accepted running release at execution,
  validates every member, joins each leaf the release replaces or deletes to the
  live baseline and records its exact prior owner/group/mode. No new
  discretionary pre-update copy is taken; Git/tar modes are never treated as
  previous live metadata.
- **Changed-metadata journal only.** Only the selected config/include/unit/
  symlink/account/ACL entries enter the root-only operation journal, each with
  its recorded prior value or prior absence. Private configuration and evolving
  data stay in place; there is no global passwd/ACL/data restore or full
  private-config copy.
- **Independent cold inverse.** Inverse is the preselected explicit branch only:
  before the 90-minute gate, the new runtime is first re-selected into
  maintenance and its own captured generation retired and closed; then the
  source leaves and selected entries are reversed, and the previous runtime
  starts cold. A Milepost source leaf is restored or removed only while it is
  still exactly the after-state this operation journaled (bytes, a regular
  single-link file, the target owner/group/mode and the installed identity; a
  deleted leaf still absent). A leaf the apply never reached keeps its verified
  prior state and is not rewritten. Any other later or foreign change is
  preserved as a HOLD, never overwritten or removed. A Milepost source
  directory the apply created is removed only while it is still exactly the
  directory journaled at its creation (identity, type, owner/group/mode),
  unchanged and empty; otherwise it is preserved as a HOLD. Before any such
  leaf or directory is decided or acted on, its parent chain must be physical
  (no symlinked component, canonically inside the portal root); an entry under
  a substituted ancestor HOLDs, and that ancestor and everything under it stay
  untouched. There is no automatic
  rollback under a running new generation and no hot graceful-reload recovery.
- **Monotonic cache truth survives.** Inverse never resets the v2 revocation
  latch, rewinds a cache to an older snapshot, deletes `/var/cache/8west/<app>`
  state written during acceptance, or relaxes strict mode. A cache directory
  that now holds data is preserved, not removed. New service accounts are kept.
- **Post-update capture** after actual acceptance is a separately identified
  owner operation; it never claims pre-update recoverability.

Restoring a shared identity reopens the risk and must be recorded as such.
Never clear credentials, remove another app's files, restart an intentionally
stopped service, or weaken a revocation/signature policy to recover
availability. An EXPIRED or UNKNOWN operation keeps root custody for the named
owner; nothing retries it.

## Component evidence and remaining gates

The immutable `cache-tests-v4` source snapshot was exercised on isolated
Coastline PHP 8.3.6 with POSIX/OpenSSL/pcntl, no network access beyond its own
loopback TLS fixture, no database, no published ports and a read-only rootfs.
Twelve commands passed **585** assertions: Milepost 242; Safeharbor 181; ID PHP
client 162. Commands, per-command counts, hashes and cleanup are in the external
`evidence/cache-tests-v4-receipt.json` under the worker's owned remediation root.

- Source archive SHA-256: `156fb8847c99eacb86b76227abfd7f67d193644b3a3132d8a87f645533926518`.
- File manifest SHA-256: `9ac310f6ce573b535dcbdcdcd52ece60618132c417d429aae15b3955dedc8b5d`.
- Command script SHA-256: `ca1e53cb7174638de90d33d42d055db989f99a8a20c06d7bf0a167c017787828`.
- Output SHA-256: `7b0cb5f2f031852378f68480a38c48c648e6a6366c0c8602e03c9928a302ff4e`.

The tests include real wrong-UID/permissions/link/FIFO boundaries, ordinary
cache IO, key rollover, legacy mtime poison, source binding, native TLS trust/
hostname/redirect/error/size failures, current auth/revocation/SDK regressions,
and real concurrent Safeharbor v2-versus-legacy cache writes. The exact test
container was removed and the actual shared test flock independently verified
free. Synthetic TLS private keys existed only in removed container tmpfs.

Hosted Linux CI runs the three new cache tests next to the existing suite SSO
tests. The file-cache test reports 31 passing checks and seven explicit skips
when not root; the isolated root-run evidence above exercised all 38. The
test's later skip-reporting change affects output only. JWKS policy and native
TLS tests expect 24 and six checks respectively and fail if their required
POSIX/OpenSSL/pcntl facilities are unavailable. Compare normalized source with
the Windows snapshot and bind release artifacts to the exact frozen Git blobs;
Git normalizes line endings. CI is not proof of production OS isolation.

The later `cache-repair-v5` checkpoint exercised each private-cache copy as root
(38 passes, no skips) and an ordinary UID (31 passes, seven explicit root-only
skips). Milepost source identity and all six LF/CRLF/tamper checks passed,
workspace checks passed 31, and Safeharbor's same signed envelope was refused
at 0644 and accepted at 0600. Safeharbor's disposable-MySQL suite SSO passed
all 60 checks. These are checkpoint results, not tests of later executable edits.

The first v5 Milepost remote-readiness run retained 46 passes and 41 failures:
child PHP did not inherit the parent's private session path. Setting only the
test container's inherited PHP INI to `session.save_path=/tmp` produced 87/87
passes. The initial failed output remains evidence. Both commands used the
same extracted source path, but no live source hash was captured between them.
Independent comparison found all 1,152 archived source files equal to the
reviewed Git source after CRLF/LF normalization; this is not raw-byte identity.
The four explicit LF fixture overlays matched their Git blobs exactly. Raw
file hashes and all ten artifact hashes remain in the receipt. The coordinator
independently verified removal of both containers, network and volume, and the
actual shared flock was free.

- v5 archive SHA-256: `99198433f5e8bfa97c89aa49c8cbbb6913e12191c8d7bb5a921487a337e14ae4`.
- v5 receipt SHA-256: `99e72ba3226898da8372af2dabcde5edb125e4e4aa43a8cd955bdfa6c9ac229d`.

The subsequent `cache-lock-v7` checkpoint covers Milepost's validated lock
acquisition and Safeharbor's repaired positive RS256 fixture and SDK identity
pins. The lock keeps the final version-latch recheck and removes runtime
permission adoption. Actual signed-fetch tests reject unsafe parent modes,
symlink/hardlink, wrong-UID and unsafe-mode locks while preserving target
identity, contents, permissions and directory entries; owned-lock fetch and
the one-way v2 latch still work. Root passed 109 checks with no skips; UID
65534 passed 106 with three explicit root-only skips. Existing Milepost SSO
passed 88, source policy plus six LF/CRLF/tamper controls passed, and both
applications' real loopback TLS suites passed six each. Safeharbor's actual
RS256 wrapper passed under both UIDs without an OpenSSL skip; its portal auth
suite passed 74. The unchanged assertions and loaders remain in force.

All 1,131 raw file hashes in the canonical-LF v7 source manifest matched before
and after all nine commands. The four-second PHP-only run had no database,
network beyond loopback or published ports. The exact container was removed
and the normal flock release plus a subsequent free-lock probe were recorded.
An earlier v6 launch found its command script absent while transfer was still
finishing; it acquired no lock and ran no container or tests. v7 includes the
subsequently approved SDK pin fixture.

- v7 archive SHA-256: `a6db0f8cc6d0b50519633e2e6866a41f32430c4b52955d8d47e4720b0b6911a2`.
- v7 receipt SHA-256: `e8f07ed112f7de24ec7040120269f78d31a57189f5443c46c86c2d75e55d401b`.

PR #724 head `09e5c2ad` passed all 14 selected Milepost CI jobs in run
`38868797337`; the merged head still requires its normal push CI. Production
cache provisioning, coordinated source/runtime transition, compatible inverse
and live HTTPS acceptance remain pending with ID's release sequence. No product
cookie, security or idle-worker behavior change is justified by the retained
fixture limits. The optional Safeharbor Apache stream fixture's assigned-UID
refresh coverage remains a recorded limit, not a new release test assignment.
