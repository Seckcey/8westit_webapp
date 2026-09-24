# Native device operations release

This is the implementation and acceptance record for the 2026-09-24 follow-on to PR #529.
The owner authorized implementation, review, integrated release, and the Ventures pilot. It does
not authorize other customers or Central to dispatch native work. Release is still being prepared;
the exact merged revision, workflow receipts and artifact hashes belong in the closeout below.

## Scope and ownership

- Native operations are restricted to tenant 1/client 2, 8 West Ventures, LLC. Linux agent 17 and
  Mac agent 9 retain their identity. Archived Mac agent 8 remains archived. Windows agent 4 and
  Central's read-only device/protection contracts are unchanged. Central test client 11 stays empty.
- `linux_operation` and `macos_operation` are appended job types. Commands run under a separate
  unprivileged identity, with durable claims, bounded output, timeouts and retryable result delivery.
  Windows PowerShell/WinGet paths cannot be selected through the native contract.
- Native requests bind tenant, customer, device, requesting user and exact payload. Claim-time
  authorization repeats the role/capability/scope checks. A late result after an ownership change
  is refused. Devices with native management history must be retired and enrolled with a new
  identity to move customers; ordinary metadata edits remain available.
- Native telemetry uses receipt time, explicit unknowns, a customer-bound latest snapshot and a
  history boundary. Linux/Mac management exposes diagnostics, service/process/log inspection,
  package scans, approved operations, trends and sustained-pressure alerts.
- Westy receives the operator's description and optional, explicitly selected numeric/boolean
  health readings with an exact server-held preview. Stored diagnostic/log/process output is
  never forwarded automatically; an operator may paste a reviewed excerpt. It can request a
  check and propose a script. Every dispatch uses the normal human review form. Existing AI
  approval/rate controls remain.
- Android uses Google Android Device Policy and AMAPI. The release adds enterprise signup,
  enrollment QR/token delivery, immutable policy revisions, managed apps, supported device actions,
  reconciliation and security alerts. No custom Android daemon or screen-control claim is made.

## Protected schema and publication order

1. Merge the reviewed integrated PR and require green main CI at the exact release SHA.
2. Sync and hash-verify the protected migration/deploy tooling from that SHA. Run the protected
   workflow in migrate-only mode for `android_device_operations`, preserving the accepted portal SHA.
3. Run the protected workflow for the integrated portal release with
   `migration=native_agent_operations`. Its first-release guard refuses to ship the native job
   readers without this prerequisite. Both migrations retain verified database backup material;
   partial/unreceipted DDL fails closed for manual recovery.
4. Build source-commit-bound Linux 0.2.0-1 and Mac 0.5.0 bundles in isolated Coastline resources.
   Validate both architectures, publish through the platform release tools, and retain prior
   artifact/config copies. Native binaries and production secrets are never committed.
5. Create the Ed25519 authority once in protected storage outside the portal, readable only by
   the signing process; do not print its contents. `tools/native-release/prepare-config.php`
   stages the four verified artifact pins and exact Ventures scope. Check the base configuration
   hash under the existing production-operation lock before the atomic config replacement.
   Preserve the prior config for rollback. An existing different key is refused, not rotated.
6. Configure the exact Android signup binding for Ventures; no enterprise is invented or bound
   before Google's verified callback. Verify origin callback access-log redaction and the
   upstream Cloudflare logging policy before real signup acceptance. Never retain callback
   enterprise tokens, enrollment tokens, QR payloads, service-account keys, or bearer values.

Native migration: `2026-09-24_native_agent_operations.sql`, 2,642 normalized LF bytes,
full SHA-256 `42e3bbce570f5aa33d719f253330b4421f294d83d07bbd65d871c34780f84c96`,
executable SHA-256 `fc493a600bdd0e35fcb993231436af2e2faf716246738c3bc3a553e5ee54323c`.

Android operations migration: `2026-09-24_android_device_operations.sql`, 12,929 LF bytes,
full SHA-256 `8ef56836d07ab888666579677695845d1023ad86a347d395881bd18586080cb4`,
executable SHA-256 `62c70457bedc81cad86a500d5f04efbddcfef66f2d0be1d0f4581c0a37b7eafc`.

## Acceptance boundaries

Coastline's current Linux 0.1.0 service cannot upgrade itself. Its first 0.2.0 installation requires
the owner's legitimate root installation flow. The SSH account has no passwordless sudo; Docker,
host mounts, alternate credentials or another service must not be used to bypass that boundary.
A read-only execution of the built collector on the real host is useful evidence, but does not
prove the installed root helper, systemd lifecycle, job delivery or package rollback.

Mac requires the owner's one local final installation. The consolidated installer preserves the
existing 0.2.4 config/state and active agent 9, installs the isolated runner and independent update
watchdog, and retains recovery material. Cross-builds and synthetic watchdog tests do not prove
launchd, Apple authorization or physical-device behavior. Developer ID signing/notarization needs
the owner's Apple credentials; see `docs/MACOS_AGENT_OPERATIONS.md` for exact prerequisites.

Android provider/device acceptance waits for Google's quota approval and real device enrollment.
The user-reported Samsung/Android version is not verified. Follow `docs/ANDROID_ACCEPTANCE.md`;
fixture and MySQL tests do not prove Google enrollment, policy enforcement, app installation or wipe.

The Coastline backup completed successfully during preparation. Its SharePoint repository migration
finished copying at 10:26 UTC, then stopped when destination verification could not open the repository
configuration. Migration completion is not accepted; preserve the source repository and recovery
material and do not interfere with Uptime Kuma. All task test containers are labeled
`milepost.task=d2b1` and must be stopped/removed after use, preserving unrelated host workloads.

## Closeout

Origin callback logging was narrowed under the authorized release scope at 10:20 UTC. The active
HTTP and HTTPS Milepost Apache vhosts now record only host, time, method, path, protocol, status
and response size; query strings, Referer and User-Agent are excluded. Existing security-gateway
proxy routing was preserved. `apachectl configtest` and the graceful reload succeeded. A synthetic
public callback probe produced a path-only HTTP 404 record and zero marker occurrences in the
last 1 MiB of each current Apache log. No real enterprise token was used. Protected backups are
`/root/milepost-native-ops-logs-20260924T101837Z` and
`/root/milepost-native-ops-active-logs-20260924T102011Z`. The second includes the original active
SSL vhost, which is a regular enabled file rather than a symlink. Upstream Cloudflare logging
still needs provider-side verification before a real callback is accepted.

Pending: exact PR/main/CI/workflow receipts, published artifact hashes, origin log-redaction proof,
pilot configuration read-back, Linux installed acceptance, Mac one-install instructions and
signed-in portal checks. Record completed and owner/provider-pending evidence separately.
