# Westy desktop candidate validation — 2026-10-04

This is synthetic development evidence, not release or interactive Windows
acceptance. No real endpoint was installed or controlled, no paid provider was
called, and no production migration or global mount/swap setting was changed.
The coordinator owns aggregate integration and release; these component PRs
remain drafts. No Windows test machine has been assigned by Frankie.

## Tested source snapshots

| Archive | SHA-256 |
| --- | --- |
| device-af096ec-lf.tgz (explicit policy prerequisite) | a591786f26962bc89c5e50d2cc97f4b94eca95e93761a6f66926da5ffc6d39eb |
| desktop-overlay-v15.tgz (protected migration chain) | 874c0e1dba3ca88c2a8cb439fbaa52addabc1bdc70be543e24ad72a19564b77c |
| desktop-overlay-v16.tgz (final source, tenancy) | ea1493a561b797bc445e97edadafd1648f6fc42fa90a73731f97c0dd23d0be80 |
| sh-base-3400803.tgz (AI canonical handoff provenance) | 1c7795016e88e0024cb1aa06e37a83beafb99ff20e3c358376efcb100f9f4f90 |
| sh-overlay-v9.tgz (handoff27 and protected20) | c55d3b2b046ea76b6e6160c77cf6cb0e0961a265ec1ce902f01181198ef19754 |
| sh-overlay-v10.tgz (final orphan-receipt refusal) | 820557f889c59edfb77559f40cc2898101630961b9753b00a99640b28af99856 |
| native-source-v7.tgz | 2dec190e69f5a9763c54ac69247c063d97f5f857b8b7e071c9c92c64490caf20 |
| desktop-refusal-v17.tgz (two-file follow-up over v16) | 0621b0174e04df892af32cb8c1cdff9fc3e39ac08c442d1d9730e4334cdca61e |
| desktop-complete-overlay-v18.tgz (all desktop changes from original base) | d01771dea996254c3149867b6e485b84c8759ff9029b780dd2995b76dbf3d4be |

Sources, command scripts and full outputs are retained under
`/tmp/westy-desktop-01a106e7` on Coastline and the corresponding task directory
on Windows. Principal outputs: `server-v13.log`, `server-v15.log`,
`server-v16.log`, `server-v18.log`, and `sdk-v7.log`. Text archives use LF bytes explicitly;
Windows Git archives require `git -c core.autocrlf=false archive` so pinned SQL
bytes match the committed payload. Overlays contain only this worker's changes
and explicitly handed-off spans, applied over the named dependency snapshot.

## Results

* PHP wire contract: 31 assertions passed.
* Milepost actual MySQL authority: 67 passed at v18. Includes tenant/private actor,
  one-use pairing, consent/lease identity, exact approval, revoked/expired
  authority, immediate Stop erasure, claimed outcome uncertainty, 90-day new
  metadata cleanup, private volatile payload consumption/capacity/no disk
  fallback, current SYSTEM conflict, new conflict at claim, current human
  takeover, resolved history, and unavailable ownership refusal. Ownership
  history uses the real validator with synthetic transport; it is not a live
  customer or signed production request.
* Safeharbor actual MySQL handoff/private binding: 27 passed, including ambiguous
  context refusal, browser-session isolation, current session/customer version,
  one-use consume, identity erasure, expiry, original conversation/operation,
  and a restricted runtime account permitted to DELETE only the two new tables.
  Legacy clients/events/receipts DELETE and DDL remain denied.
* Milepost actual protected runner: inherited policy 34 checks and desktop 27
  checks passed. Exact payload/catalog, prerequisite queue and policy receipts,
  selected DB, real backup/intent/receipt, empty/populated partial boundaries,
  non-prefix state, changed original evidence, replay, catalog drift, retained
  history, and full fresh canonical-module/additive parity were exercised.
* Safeharbor protected CLI: 21 checks passed at final v10, including orphan
  receipt refusal before backup/DDL. Uses a real local-root MySQL socket and
  mysqldump, selected DB confirmation, protected evidence directory, exact
  catalog, partial/replay/drift refusal and full canonical schema parity.
  A mysqldump process failure was not separately injected in this suite.
* Native portable contract: 99 assertions passed at v7; both net48 projects
  compiled. Companion: zero warnings/errors; agent: zero errors and two existing
  SNMP SHA-1 deprecation warnings. No native UI was executed by this fixture.
* Final Milepost two-tenant database suite: 160 passed, zero failed, including
  all three desktop tables refusing an unsafe house-only rollback.
* Local final endpoint/CI/desktop protected repository checks: 39 passed;
  exact closed migration catalog and confirmation checks: 2 passed. Desktop is
  the 48th fixed migration ID, preserving the device worker's de3a0dc guard.
  Target-source confirmation examines the target Git blob; an untracked local
  desktop marker cannot authorize the desktop tail.
* Earlier compatible checks: Safeharbor return-path 9 and OIDC 65; signing
  policy 42; selected CI/signing/installer/delivery guards 86; PowerShell parser,
  WiX XML and signing JSON validation. These are not aggregate final-head CI.

## Test host and isolation

All containers ran on verified `ssh coastline`, never Docker Desktop. Each
packet acquired `/tmp/8west-coastline-heavy-tests.lock` with nonblocking flock
and checked MemAvailable immediately before starting containers. Floor:
1,152 MiB; protected v15 reported 1,742,500 KiB, final SDK v7 1,462,428 KiB,
and final DB v16 reported 1,604,308 KiB; authority v18 reported 1,649,296 KiB.
DB was limited to 512 MiB, PHP to 256 MiB, SDK to 768 MiB; one CPU each and
memory-swap equal to memory. DB/PHP and SDK ran sequentially. Windows remained
an editor and browser host.

The DB uses private internal network `10.204.234.0/28`, no published ports,
synthetic disposable schemas, and tmpfs data. Sources are read-only for PHP;
SDK builds use a disposable writable copy. A task-owned Unix-socket directory
is shared only between the two test containers for the actual SH protected
CLI. No host network, Docker socket, host devices or production credentials.

Pinned images: MySQL 8.0.46
`sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b`;
PHP fixture
`sha256:63429ca87befbf9f6e48bb7bdfca391b558823a8d7a657a8424d4eb11aba857c`;
.NET 8 SDK
`sha256:78235e09001f52b6592c458ac010775ebac6725422e80cd0c1650590f67b2743`.

Docker rejected its `noswap` tmpfs option. One isolated PHP container therefore
uses SYS_ADMIN and AppArmor unconfined solely to mount a 16 MiB
`rw,nosuid,nodev,noexec,noswap,mode=0700` tmpfs in its private mount namespace.
The application verifies the actual mount/owner/size. The coordinator was
informed; this is not a production recipe. Global host mounts/swap were untouched.

Cleanup traps remove only owned DB/PHP/SDK containers and private network;
post-run queries and nonblocking lock reacquisition verify release. The lock
file is retained. Source archives and logs remain for review.

## First failures retained

* Initial MySQL Unix-socket readiness saw the temporary initialization server;
  TCP readiness corrected the fixture. Docker address pool/noswap constraints
  required the bounded subnet and private mount above, not host reconfiguration.
* SH v5 lacked synthetic `suite_managed_providers`; the fixture gained the table
  without weakening authentication. Secret scanning mistook a public digest
  beside a variable named `hash`; renaming the variable retained the same value
  and unchanged scanner rules.
* SH PR 167 first CI rejected SQL in a public endpoint. The unchanged scoped
  query moved to its private helper (b5148c7). Its later exact DELETE inventory
  needs the complete desktop and AI integration; there is no global grant.
* Server v12 omitted the fixture DB-user environment required by an inherited
  repair test. Explicit synthetic root/empty password fixed that setup.
* Server v13 authority63/SH27/protected20 passed before the MP protected chain
  rejected CRLF-expanded prerequisite SQL (4118 versus pinned4036 bytes).
  LF archive creation fixed this without changing pins.
* Server v14 passed policy34 but desktop shape validation confused the ordinary
  `event` column with CREATE EVENT. Statement-specific matching corrected the
  scanner; payload and catalog pins stayed unchanged. V15 policy34+desktop27
  passed the actual protected chain.
* A local legacy Node test selected Windows' WSL `bash` launcher and failed
  before /bin/bash existed. No Docker command/container ran locally and no
  WSL/Docker settings changed. Subsequent shell tests explicitly used Git Bash;
  heavy tests remained on Coastline.
* Authority v17 used a dependency base plus an incremental desktop overlay that
  omitted the previously committed desktop contract helper. The complete v18
  desktop delta from original base 5c7ffc over device af096ec corrected the
  fixture assembly; all 67 authority checks then passed.

Milepost manual test-only CI run 37208160703 at initial draft 2d177d71 passed
native agent/companion builds, 919 existing and 80 desktop assertions, actual
MSI architecture and ephemeral signing/package/upgrade/repair/rollback lanes.
Overall CI was red on repository guards, subsequently repaired in source.
This old-head native evidence is not final-head approval. PR events intentionally
skip native lanes; a manual branch run is required for current package proof.

Manual run 37211858650 at e1b5773 passed Windows agent/companion assertions and
Authenticode readiness, including real MSI architecture, ephemeral signatures,
packaged executable comparison and cross-architecture lifecycle. Linux/macOS,
browser, PHP lint and ShellCheck also passed. The component DB job refused the
absent device dependency `westy_capability_policy_mysql_test.php`; aggregate
integration must supply the frozen device files and run the full suite. The
subsequent refusal-cleanup repair changes PHP only; native/installer bytes are
unchanged. This package evidence still does not establish interactive usability.

Read-only device review found that a temporary-store cleanup error could roll a
conflict refusal back to queued. The follow-up catches cleanup errors, retains
terminal refusal with a metadata-only cleanup-needed event, and tests recovered
storage plus cleared conflict without replay. All 67 actual-DB checks passed,
including metadata-only cleanup evidence and later abandoned-payload pruning.

## Open integration and acceptance gates

* Coordinator must assemble final device/AI/desktop sources with provenance and
  run whole aggregate CI. Component branches intentionally do not contain all
  dependency runtime files. Final AI canonical receipt block/parser is still
  owned by that worker; neither intermediate block nor isolated tests prove the
  final combined schema. Historical MP schema stays frozen; post-prerequisite
  modules carry new tables. Protected migrations are never auto-applied.
* Final SH root/socket protected CLI tests currently have manual synthetic proof;
  the ordinary TCP-service CI does not execute this socket fixture. Aggregate
  verification must preserve that distinction or provide an equivalent fixture.
* Agent 1.26.0 is provisionally reserved after integration. Current source still
  uses 1.25.2; never publish a different same-version MSI. No target-version or
  production delivery artifact changed.
* Aggregate final-head hosted Windows package/signing lifecycle proof is pending.
  Component native evidence above must be matched to that integrated tree;
  ephemeral signing is separate from production signing and real installation.
* Frankie must name an isolated Windows machine for genuine standard-user
  companion/SSO/browser navigation, screenshot/input/Stop, delayed approval,
  target refresh, multiuser/lock/UAC, restart and uninstall acceptance. No VM
  was started, assigned, or repurposed by this worker.
* Conservative review still requires exact local approval for unknown buttons,
  Enter and Backspace. Observations expire after 15 seconds, queued actions
  after 30 seconds, including approval delay; fingerprints never silently
  refresh. Routine navigation and human-delay usability remain unaccepted.
* Controller URLs and normalized path variants are refused even if locally
  approved. UIA address controls must be browser chrome outside Document
  ancestry. Actual browser UIA behavior, WebView2 availability and agent/companion
  signer checks require Windows acceptance; portable tests cannot prove them.
* Production requires a dedicated private 4–64 MiB noswap mount, one-minute
  bounded payload/handoff cleanup with failure/full-batch alerting, the fixed
  new-feature 90-day metadata limit, private service credential provisioning,
  reviewed migrations/grants/source gap/rollback, and a coordinated release.

The [desktop contract](WESTY_DESKTOP_CONTRACT_V1.md) defines privacy and authority.
Successful input dispatch does not prove the user's requested task succeeded.
