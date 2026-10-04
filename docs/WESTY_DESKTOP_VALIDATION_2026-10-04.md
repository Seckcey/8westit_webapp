# Westy desktop candidate validation — 2026-10-04

This is synthetic development evidence, not a release or native acceptance
receipt. No endpoint was installed or controlled, no paid provider was called,
and no production migration or global host mount/swap setting was changed.
The coordinator owns integration and release; the source remains a draft.

## Tested source snapshots

| Archive | SHA-256 |
| --- | --- |
| server-source-v8.tgz | c05e7f023d1e3cfb269e06c80a31986a8aa2052eda3ca365bc752c59ee49b099 |
| sh-source-v7.tgz | f8e9fbdadc86e6d01e7c7e39e9ba3331884a172a3f86dec779e67648639383f9 |
| native-source-v5.tgz | 304a9d75f3eecdc723957f59e8b6807420b22ca6fa3d50944e42ebfed689e235 |
| actual device-policy/tenancy dependency archive | 98f294d96fad7d92b8f12447b78f8fedb0c2eb339ad665f8ab229b947740d02b |

Sources, command scripts and complete output are retained under
`/tmp/westy-desktop-01a106e7` on Coastline and the task's Windows temporary
directory. Principal outputs are `server-v8.log` and `sdk-v5.log`.

## Results

* PHP wire contract: 31 assertions passed.
* Milepost actual MySQL authority/one-use/Stop: 34 assertions passed, including
  cross-client/private-actor refusal, signed nonce replay, wrong native
  capability, local consent, one dispatch, exact approval, revocation, payload
  consumption, expired-payload cleanup, capacity exhaustion, no disk fallback,
  and lease identity bound to the exact consented task and epoch.
* Safeharbor return-path assertions: 9 passed; existing OIDC regression: 65 passed.
* Safeharbor actual MySQL handoff/private binding: 19 assertions passed, including
  browser-session isolation, one-use consume, session rotation, identity erasure,
  current session-version/customer revocation, expiry and original-operation scope.
* Native portable contract: 82 assertions passed. Both net48 projects compiled;
  companion had zero warnings/errors; agent had zero errors and two existing
  SNMP SHA-1 deprecation warnings. No native UI was executed by these tests.
* Signing policy: 42 assertions passed without a certificate or signing tool.
  Authenticode repository guards: 24 passed; final selected repository set: 86
  passed. Selected CI/signing/installer/delivery
  guards passed; the historical Phase 1D-only change-set check correctly skipped.
  PowerShell parser, WiX XML and signing JSON checks passed. These do not prove
  MSI generation, actual signatures, or Windows installation behavior.

## Test host and isolation

All containers ran on verified `ssh coastline`, never Docker Desktop. The task
acquired `/tmp/8west-coastline-heavy-tests.lock` with nonblocking `flock` and
checked MemAvailable inside the lock immediately before starting containers.
The floor was 1,152 MiB; final DB and SDK runs reported 1,712,620 KiB and
1,738,196 KiB respectively. Test DB used 512 MiB, PHP 256 MiB, SDK 768 MiB,
one CPU each and memory-swap equal to memory; DB/PHP and SDK ran sequentially.

The DB used a task-private internal bridge `10.204.234.0/28`, no published ports,
synthetic data in disposable schemas, and tmpfs data storage. Application sources
and the actual policy dependency were read-only mounts in the PHP fixture. No
host network, Docker socket, host devices or production credentials were mounted.
SDK sources were a disposable task-only writable build copy.

Docker 29.6.2 rejected a `noswap` Docker tmpfs option. The fixture therefore used
one isolated PHP container with `SYS_ADMIN` and AppArmor unconfined solely to
mount its own 16 MiB `rw,nosuid,nodev,noexec,noswap,mode=0700` tmpfs in its private
mount namespace. The runtime verified the actual `/proc/mounts` entry, owner and
size. This exception was disclosed to the coordinator and is not a production
deployment recipe. No host mount or global `/dev/shm` configuration changed.

Owned DB/PHP/SDK containers and the private network were removed; post-run Docker
queries returned none. A nonblocking reacquisition printed `desktop-lock-free`.
The lock file itself was not deleted. Task source archives/logs remain for review.

## First failures retained

The initial real DB attempt had a fixture readiness race: a Unix-socket ping
saw MySQL's temporary initialization server. TCP readiness resolved it. Earlier
fixture setup also exposed the unavailable automatic Docker address pool and
unsupported Docker `noswap` option; the bounded internal subnet/private mount
above resolved those without changing shared host configuration.

`server-v5.log` retains a Safeharbor handoff failure for a missing synthetic
`suite_managed_providers` table. The fixture gained that table; production
authentication was not bypassed or weakened. The repository secret scanner
flagged the public cross-language digest next to a variable named `hash`; the
test now names it `digest`, retains the exact public value, and passes unchanged
scanner rules. Full prior output remains in the task temporary directory.

Safeharbor PR 167's first PHP CI run failed the existing portal boundary guard
because its public desktop list endpoint issued a read-only SQL query. The
unchanged scoped query moved into the private helper in follow-up b5148c7; the
guard remained unchanged. `sh-ci-first-failure.txt` retains the failure output.
The handoff snapshot above predates that query-location-only change.

Milepost manual test-only CI run 37208160703 at initial draft 2d177d71 passed
the Windows agent/companion build, existing 919 assertions and real MSI
architecture step. Lifecycle/signing and the final lease follow-up require
their own completed exact-source CI evidence; this interim result is not a
release claim. PR events intentionally skip native lanes in the existing CI
policy, so a normal manual branch run is required for native package proof.

## Open integration and acceptance gates

* Device-policy and selected-provider AI dependencies are separate worker changes.
  Combined exact-source tests, canonical schema and protected migrations remain
  coordinator-owned integration work. Standalone schemas are not auto-applied.
* Windows agent 1.26.0 is provisionally reserved; source/version publication is
  held until integration. Current source cannot be published as a same-version
  replacement MSI. No production target-version or delivery artifact changed.
* Hosted Windows CI must build real MSIs, validate component/Run-entry metadata,
  sign with an ephemeral test identity, verify packaged executable bytes, and
  pass existing cross-architecture/repair/rollback proof. Production signing is
  a separate operation and does not itself authorize installation.
* A specifically assigned isolated Windows VM is still required for genuine
  standard-user browser/companion SSO, native screenshot/input/Stop, delayed
  approval, target refresh, multiuser/lock/UAC, restart and uninstall acceptance.
* Current review is conservative: unknown buttons, Enter and Backspace require
  exact native approval. An observation older than 15 seconds or action older
  than 30 seconds is refused, even after human approval; no fingerprint is
  silently refreshed. Usability with ordinary human delay is not accepted yet.
* Browser UIA identification, existing WebView2 runtime availability and same-leaf
  signer verification between agent and companion need actual Windows evidence.
* Production needs a dedicated app-owned 4–64 MiB `noswap` mount, one-minute
  payload/handoff cleanup, private service credential provisioning, protected
  migrations, a reviewed source gap, verified rollback, and a coordinated window.

The complete protocol and privacy limits are in
[the desktop contract](WESTY_DESKTOP_CONTRACT_V1.md). Successful input dispatch
does not prove that the user's requested task succeeded.
