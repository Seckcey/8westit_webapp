# Private authentication caches: source candidate and release contract

This source candidate addresses the cache primitives in audit G01 (M01-01,
S01-01, I06-05) and prepares the cache side of G02. It is not proof of production
isolation. No key, password, token, user record or live configuration changes
are part of the source patch. The coordinator owns integration and release.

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
   membership. Keep code root-owned and runtime-nonwritable. Confirm each pool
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
6. Apply reviewed cache paths, isolated runtime and exact consumer source in a
   serialized per-app window, preserving agent callbacks, active jobs/holds,
   current actor/session/device bindings, the dedicated deployment receiver,
   gateway `ProxyPass` routes and app-specific schedulers. Verify a cold JWKS
   fetch, normal sign-in, current revocation, ordinary authorized work and
   expected refusal on an unsafe cache. Avoid shared Apache shutdown.
7. Only after all sibling users fail actual issuer-config/key/cache and FPM
   socket access tests may G02 isolation be claimed. Native signing still needs
   its separately reviewed protected signer; web-UID isolation alone does not
   close the native update-signing issue. Rotation follows isolation and
   compatible consumer/key-transition acceptance, never the reverse.

## Backup and rollback gate

Before changing runtime/config, the coordinator verifies a root-only backup of
exact source, loaded vhosts, handlers/modules, pool configuration, config/secret
metadata, cache/latch state, session paths, cron definitions and ownership/ACLs.
Record installed FPM package versions/extensions, syntax checks and restore
commands. Test rollback in isolation before the window. New service accounts
and directories are additive; leave existing ones in place through acceptance.

On a failed gate, hold only the affected app, restore its exact source/config/
handler/pool/permission state from that backup, syntax-test before graceful
reload, and verify sessions/ordinary routes/jobs. Restoring a shared identity
reopens the risk and must be recorded as such. Never clear credentials, remove
another app's files, restart an intentionally stopped service, or weaken a
revocation/signature policy to recover availability.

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

Still pending: frozen-head full CI, Safeharbor disposable-MySQL sign-in/tenant
regressions, reviewed all-PHP process/IPC migration and package/rollback proof,
production cache provisioning, per-app source deployment and live acceptance.
